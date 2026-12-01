<?php
// [2026-12-01 Võ Hoàng] NT-BH-078 — khách quét QR trên bill: xem / tải PDF hoá đơn đã phát hành + nhận PDF qua email (đóng góp)
/**
 * Trang công khai cho khách (không đăng nhập) xem hoá đơn điện tử ĐÃ PHÁT HÀNH của một bill — Hoàng chốt 01/12/2026 (docs123
 * module-pos/110 + 113-NT-BH-078):
 *   - Hoá đơn phát hành NGAY tại quầy (không điền thì Khách lẻ). Trang này KHÔNG phát hành, KHÔNG sửa người mua, KHÔNG làm hoá đơn
 *     thay thế — chỉ xem / tải PDF và gửi PDF vào email khách gõ.
 *   - Bill in QR `<website shop>/hoa-don/?d=<mã>`; mã = mã đơn PG (UUIDv7, 74 bit ngẫu nhiên, viết liền 32 ký tự) — không đoán được,
 *     không phải số phiếu tuần tự. Đơn PG → phiếu bán WP tra qua bảng bản sao của tgs_pos (`{prefix}tgs_pos_mirror`, role sale).
 *   - Xác thực: khách gõ TỔNG THANH TOÁN in trên bill (= tổng phiếu bán). Sai 5 lần / giờ theo (đơn + IP) → khoá 1 giờ; thêm chốt
 *     chặn dò: một đơn sai 20 lần / giờ (mọi IP) hoặc một IP sai 20 lần / giờ (mọi đơn, kể cả mã không tồn tại) → khoá 1 giờ.
 *     Mã sai và tổng tiền sai trả CÙNG một câu (không lộ mã nào có thật). Mọi lượt ghi nhật ký (bảng tgs_viettel_self_lookup_log).
 *   - Hoá đơn chưa phát hành (thu ngân bấm "Hủy gửi thuế", gửi lỗi, đang chờ) → "Hoá đơn chưa phát hành — liên hệ cửa hàng".
 *   - Gửi mail dùng lại lõi gửi mail của plugin, kênh theo chi nhánh: portal Viettel (bật ở THUE03 / cụm) → gửi tới email khách gõ;
 *     không → kênh mail website (SMTP). Kênh "viettel" (Viettel tự gửi tới email TRÊN hoá đơn) không gửi được tới email khách gõ
 *     → báo khách tải PDF. Tối đa 5 lần gửi / đơn / giờ.
 *   - IP khách: REMOTE_ADDR; website sau Cloudflare khai define('TGS_VIETTEL_BEHIND_CLOUDFLARE', true) trong wp-config thì lấy
 *     header CF-Connecting-IP (không khai thì bỏ qua header, chống giả mạo). Hoàng chốt 01/12.
 *
 * Trang:  GET  /hoa-don/?d=<mã>                       (dựng thẳng, không qua theme; noindex, không cache)
 * REST:   POST /wp-json/tgs-viettel/v1/hoa-don/tra-cuu  { d, tong }         → trạng thái hoá đơn
 *         POST /wp-json/tgs-viettel/v1/hoa-don/pdf      { d, tong }         → { fileName, base64 }
 *         POST /wp-json/tgs-viettel/v1/hoa-don/gui-mail { d, tong, email }  → { message }
 * Mỗi lời gọi đều kiểm lại mã + tổng tiền (không có phiên). Lõi PDF / mail cần quyền máy bán: chỉ trong lời gọi đã xác thực, cho
 * đúng phiếu đó, current_user_can_use_pos() của plugin nhận (acting_sale()).
 */

if (!defined('ABSPATH')) {
    exit;
}

final class TGS_Viettel_Invoice_Self_Lookup
{
    const NS = 'tgs-viettel/v1';
    const SLUG = 'hoa-don';

    const MAX_FAIL_ORDER_IP = 5;
    const MAX_FAIL_ORDER = 20;
    const MAX_FAIL_IP = 20;
    const MAX_MAIL_ORDER = 5;
    const WINDOW = HOUR_IN_SECONDS;
    const LOCK = HOUR_IN_SECONDS;

    const DB_VERSION = '1';
    const DB_OPTION = 'tgs_viettel_self_lookup_db';

    const MSG_WRONG = 'Mã bill hoặc tổng tiền chưa đúng. Kiểm tra lại TỔNG THANH TOÁN in trên bill.';
    const MSG_LOCKED = 'Bạn đã nhập sai quá nhiều lần. Vui lòng thử lại sau %d phút hoặc liên hệ cửa hàng.';
    const MSG_NOT_ISSUED = 'Hoá đơn chưa phát hành — liên hệ cửa hàng.';

    /** Phiếu bán đang được trang này thao tác sau khi đã xác thực (0 = không). */
    private static $acting_sale = 0;

    /** Test: ép bật / tắt "sau Cloudflare" (null = đọc hằng TGS_VIETTEL_BEHIND_CLOUDFLARE). */
    public static $behind_cloudflare = null;

    /** Test: thay hàm gọi lõi PDF / mail (callable($what, $sale_ledger_id, $email) → array|WP_Error). */
    public static $service = null;

    public static function init()
    {
        add_action('rest_api_init', [__CLASS__, 'routes']);
        add_action('parse_request', [__CLASS__, 'maybe_render_page'], 0);
    }

    /** Đường dẫn trang của blog hiện tại (tgs_pos đưa vào boot máy bán để in QR). */
    public static function page_url()
    {
        return home_url('/' . self::SLUG . '/');
    }

    /** current_user_can_use_pos() của plugin hỏi: đang trong lời gọi đã xác thực mã + tổng tiền? */
    public static function acting_sale()
    {
        return (int) self::$acting_sale;
    }

    // ── Trang ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public static function is_page_request()
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $home = (string) parse_url(home_url('/'), PHP_URL_PATH);
        $want = rtrim($home, '/') . '/' . self::SLUG;
        return rtrim($path, '/') === $want;
    }

    public static function maybe_render_page()
    {
        if (!self::is_page_request()) {
            return;
        }
        $code = self::normalize_code(isset($_GET['d']) ? wp_unslash((string) $_GET['d']) : '');
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        $view = [
            'shop' => get_bloginfo('name'),
            'code' => $code,
            'rest' => esc_url_raw(rest_url(self::NS . '/hoa-don/')),
        ];
        include TGS_VIETTEL_INVOICE_PLUGIN_DIR . 'public-views/xem-hoa-don.php';
        exit;
    }

    // ── REST ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public static function routes()
    {
        $args = [
            'd' => ['type' => 'string', 'required' => true],
            'tong' => ['type' => 'string', 'required' => true],
        ];
        foreach (['tra-cuu' => 'rest_lookup', 'pdf' => 'rest_pdf', 'gui-mail' => 'rest_mail'] as $path => $cb) {
            register_rest_route(self::NS, '/hoa-don/' . $path, [
                'methods' => 'POST',
                'callback' => [__CLASS__, $cb],
                // Trang công khai: không cần đăng nhập. Mỗi lời gọi tự kiểm mã + tổng tiền và giới hạn lượt (verify()).
                'permission_callback' => '__return_true',
                'args' => $path === 'gui-mail' ? $args + ['email' => ['type' => 'string', 'required' => true]] : $args,
            ]);
        }
    }

    /** @param WP_REST_Request $r */
    public static function rest_lookup($r)
    {
        $v = self::verify($r, 'tra-cuu');
        if (is_wp_error($v)) {
            return $v;
        }
        $inv = $v['invoice'];
        $out = [
            'issued' => $inv !== null,
            'saleCode' => $v['sale']['code'],
            'saleDate' => $v['sale']['date'],
            'total' => $v['sale']['total'],
            'shop' => get_bloginfo('name'),
        ];
        if ($inv === null) {
            self::log('tra-cuu', $v, 'chua-phat-hanh');
            return rest_ensure_response($out + ['message' => self::MSG_NOT_ISSUED]);
        }
        self::log('tra-cuu', $v, 'ok');
        return rest_ensure_response($out + [
            'invoiceNo' => $inv['invoice_no'],
            'series' => $inv['series'],
            'templateCode' => $inv['template_code'],
            'buyerName' => $inv['buyer_name'] !== '' ? $inv['buyer_name'] : 'Khách lẻ',
            'buyerTaxCode' => $inv['buyer_tax_code'],
            'mail' => self::mail_channel() !== '',
        ]);
    }

    /** @param WP_REST_Request $r */
    public static function rest_pdf($r)
    {
        $v = self::verify($r, 'pdf');
        if (is_wp_error($v)) {
            return $v;
        }
        if ($v['invoice'] === null) {
            self::log('pdf', $v, 'chua-phat-hanh');
            return new WP_Error('chua_phat_hanh', self::MSG_NOT_ISSUED, ['status' => 409]);
        }
        $res = self::call('pdf', $v['sale']['id']);
        if (is_wp_error($res) || empty($res['file_bytes_base64'])) {
            self::log('pdf', $v, 'loi', is_wp_error($res) ? $res->get_error_message() : 'thiếu file');
            return new WP_Error('pdf_loi', 'Chưa lấy được file PDF hoá đơn từ Viettel. Vui lòng thử lại sau ít phút.', ['status' => 502]);
        }
        self::log('pdf', $v, 'ok');
        return rest_ensure_response([
            'fileName' => (string) ($res['file_name'] ?? ($v['invoice']['invoice_no'] . '.pdf')),
            'base64' => (string) $res['file_bytes_base64'],
        ]);
    }

    /** @param WP_REST_Request $r */
    public static function rest_mail($r)
    {
        $v = self::verify($r, 'gui-mail');
        if (is_wp_error($v)) {
            return $v;
        }
        $email = sanitize_email((string) $r['email']);
        if ($email === '' || !is_email($email)) {
            return new WP_Error('email_sai', 'Email chưa đúng — kiểm tra lại.', ['status' => 422]);
        }
        $v['email'] = $email;
        if ($v['invoice'] === null) {
            self::log('gui-mail', $v, 'chua-phat-hanh');
            return new WP_Error('chua_phat_hanh', self::MSG_NOT_ISSUED, ['status' => 409]);
        }
        $channel = self::mail_channel();
        if ($channel === '') {
            self::log('gui-mail', $v, 'khong-kenh');
            return new WP_Error('khong_kenh', 'Cửa hàng chưa bật gửi hoá đơn qua email. Vui lòng bấm "Tải PDF" để lưu hoá đơn.', ['status' => 409]);
        }
        $key = 'mail_' . md5(self::blog_key() . '|' . $v['sale']['id']);
        $sent = self::bucket($key);
        if ($sent['n'] >= self::MAX_MAIL_ORDER) {
            self::log('gui-mail', $v, 'qua-luot');
            return new WP_Error('qua_luot', sprintf('Đơn này đã gửi email %d lần trong 1 giờ. Vui lòng thử lại sau.', self::MAX_MAIL_ORDER), ['status' => 429]);
        }
        $res = self::call($channel, $v['sale']['id'], $email);
        self::bump($key, $sent, 0);
        if (is_wp_error($res)) {
            self::log('gui-mail', $v, 'loi', $channel . ': ' . $res->get_error_message());
            return new WP_Error('mail_loi', 'Chưa gửi được email: ' . $res->get_error_message(), ['status' => 502]);
        }
        self::log('gui-mail', $v, 'ok', $channel);
        return rest_ensure_response(['message' => 'Đã gửi hoá đơn tới ' . $email . '. Kiểm tra cả hộp thư rác (Spam) nếu chưa thấy.']);
    }

    // ── Xác thực + giới hạn lượt ──────────────────────────────────────────────────────────────────────────────────────

    /**
     * Kiểm khoá → mã → tổng tiền. Đúng: ['code', 'ip', 'sale' => {id, code, date, total}, 'invoice' => mảng|null]. Sai: WP_Error
     * (cùng một câu cho mã sai / tổng sai, kèm số lần còn lại).
     *
     * @param WP_REST_Request $r
     * @return array|WP_Error
     */
    public static function verify($r, $action)
    {
        $code = self::normalize_code((string) $r['d']);
        $ip = self::client_ip();
        $ctx = ['code' => $code !== '' ? $code : substr(preg_replace('/[^A-Za-z0-9-]/', '', (string) $r['d']), 0, 40), 'ip' => $ip, 'sale' => null, 'invoice' => null];

        $k_ip = 'ip_' . md5(self::blog_key() . '|' . $ip);
        $k_order = 'od_' . md5(self::blog_key() . '|' . $ctx['code']);
        $k_pair = 'oi_' . md5(self::blog_key() . '|' . $ctx['code'] . '|' . $ip);
        $b_ip = self::bucket($k_ip);
        $b_order = self::bucket($k_order);
        $b_pair = self::bucket($k_pair);
        $until = max($b_ip['lock'], $b_order['lock'], $b_pair['lock']);
        if ($until > time()) {
            self::log($action, $ctx, 'khoa');
            return new WP_Error('bi_khoa', sprintf(self::MSG_LOCKED, max(1, (int) ceil(($until - time()) / 60))), ['status' => 429, 'locked' => true]);
        }

        $sale = $code !== '' ? self::find_sale($code) : null;
        $typed = self::parse_amount((string) $r['tong']);
        if ($sale === null || $typed === null || $typed !== (int) round($sale['total'])) {
            $ctx['sale'] = $sale;
            self::bump($k_ip, $b_ip, self::MAX_FAIL_IP);
            if ($code !== '') {
                self::bump($k_order, $b_order, self::MAX_FAIL_ORDER);
            }
            $left = self::MAX_FAIL_ORDER_IP - self::bump($k_pair, $b_pair, self::MAX_FAIL_ORDER_IP);
            self::log($action, $ctx, $sale === null ? 'khong-thay' : 'sai-tong', 'gõ ' . substr(preg_replace('/[^0-9.,]/', '', (string) $r['tong']), 0, 20));
            if ($left <= 0) {
                return new WP_Error('bi_khoa', sprintf(self::MSG_LOCKED, (int) (self::LOCK / 60)), ['status' => 429, 'locked' => true]);
            }
            return new WP_Error('sai', self::MSG_WRONG . sprintf(' Còn %d lần thử.', $left), ['status' => 403, 'remaining' => $left]);
        }
        // Đúng: xoá đếm sai của (đơn + IP) này.
        delete_transient('tgs_vsl_' . $k_pair);
        $ctx['sale'] = $sale;
        $ctx['invoice'] = self::issued_invoice($sale['id']);
        return $ctx;
    }

    /** Đếm trong cửa sổ 1 giờ: ['n' => số lần, 'start' => giây, 'lock' => khoá đến (giây)]. */
    private static function bucket($key)
    {
        $b = get_transient('tgs_vsl_' . $key);
        if (!is_array($b) || (int) ($b['start'] ?? 0) + self::WINDOW < time()) {
            $b = ['n' => 0, 'start' => time(), 'lock' => 0];
        }
        $b['lock'] = (int) ($b['lock'] ?? 0);
        return $b;
    }

    /** Tăng đếm; chạm $max (> 0) thì khoá LOCK giây. Trả số đếm mới. */
    private static function bump($key, array $b, $max)
    {
        $b['n'] = (int) $b['n'] + 1;
        if ($max > 0 && $b['n'] >= $max) {
            $b['lock'] = time() + self::LOCK;
        }
        set_transient('tgs_vsl_' . $key, $b, self::WINDOW + self::LOCK);
        return $b['n'];
    }

    private static function blog_key()
    {
        return (string) get_current_blog_id();
    }

    /** Website đứng sau Cloudflare? Hoàng chốt 01/12: bật bằng define('TGS_VIETTEL_BEHIND_CLOUDFLARE', true) trong wp-config. */
    public static function behind_cloudflare()
    {
        if (self::$behind_cloudflare !== null) {
            return (bool) self::$behind_cloudflare;
        }
        return defined('TGS_VIETTEL_BEHIND_CLOUDFLARE') && TGS_VIETTEL_BEHIND_CLOUDFLARE;
    }

    /**
     * IP khách. Mặc định REMOTE_ADDR — KHÔNG tin header tự khai (ai cũng giả được để né giới hạn lượt).
     * Chỉ khi website khai đang sau Cloudflare (behind_cloudflare) mới lấy header CF-Connecting-IP (IP hợp lệ; sai → REMOTE_ADDR).
     * Vẫn đổi được qua filter tgs_viettel_self_lookup_client_ip.
     */
    public static function client_ip()
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (self::behind_cloudflare()) {
            $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
            if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
                $ip = $cf;
            }
        }
        $ip = (string) apply_filters('tgs_viettel_self_lookup_client_ip', $ip);
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }

    /** "1.250.000", "1,250,000đ", "1250000" → 1250000. Không có chữ số → null. */
    public static function parse_amount($s)
    {
        $d = preg_replace('/\D+/', '', (string) $s);
        if ($d === '' || strlen($d) > 13) {
            return null;
        }
        return (int) $d;
    }

    /** 32 ký tự hex (có / không gạch) → UUID chữ thường có gạch; sai → ''. */
    public static function normalize_code($s)
    {
        $hex = strtolower(str_replace('-', '', trim((string) $s)));
        if (!preg_match('/^[0-9a-f]{32}$/', $hex)) {
            return '';
        }
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    // ── Dữ liệu ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Đơn PG → phiếu bán WP (bản sao): {id, code, date (d/m/Y H:i), total}. Không có → null. */
    public static function find_sale($uuid)
    {
        global $wpdb;
        $m = $wpdb->prefix . 'tgs_pos_mirror';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $m)) !== $m) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT l.local_ledger_id, l.local_ledger_code, l.local_ledger_total_amount, l.created_at
             FROM {$m} m JOIN {$wpdb->prefix}local_ledger l ON l.local_ledger_id = m.ledger_id
             WHERE m.pg_id = %s AND m.role = 'sale' AND l.is_deleted = 0 LIMIT 1",
            $uuid
        ), ARRAY_A);
        if (!$row) {
            return null;
        }
        // created_at của bản sao = current_time('mysql') (giờ của site) → chỉ đổi dạng, không đổi múi giờ.
        $created = (string) $row['created_at'];
        return [
            'id' => (int) $row['local_ledger_id'],
            'code' => (string) $row['local_ledger_code'],
            'date' => $created !== '' ? (string) mysql2date('d/m/Y H:i', $created) : '',
            'total' => (float) $row['local_ledger_total_amount'],
        ];
    }

    /** Hoá đơn đã phát hành + gửi CQT xong (done, có số) của phiếu bán; chưa → null. Cùng điều kiện lõi xem PDF / gửi mail. */
    public static function issued_invoice($sale_ledger_id)
    {
        global $wpdb;
        if (!defined('TGS_TABLE_LOCAL_VIETTEL_INVOICE')) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT invoice_state, viettel_invoice_no, template_code, invoice_series, buyer_name, buyer_tax_code
             FROM ' . TGS_TABLE_LOCAL_VIETTEL_INVOICE . ' WHERE sale_ledger_id = %d ORDER BY local_viettel_invoice_id DESC LIMIT 1',
            (int) $sale_ledger_id
        ), ARRAY_A);
        if (!$row || (string) $row['invoice_state'] !== 'done' || (string) ($row['viettel_invoice_no'] ?? '') === '') {
            return null;
        }
        return [
            'invoice_no' => (string) $row['viettel_invoice_no'],
            'template_code' => (string) ($row['template_code'] ?? ''),
            'series' => (string) ($row['invoice_series'] ?? ''),
            'buyer_name' => trim((string) ($row['buyer_name'] ?? '')),
            'buyer_tax_code' => trim((string) ($row['buyer_tax_code'] ?? '')),
        ];
    }

    /** Kênh gửi tới email khách gõ: 'portal' (portal Viettel bật) · 'smtp' (mail website bật, kênh SMTP) · '' (không gửi được). */
    public static function mail_channel()
    {
        if (class_exists('TGS_Viettel_Portal_Mailer') && TGS_Viettel_Portal_Mailer::is_enabled()) {
            return 'portal';
        }
        $cfg = class_exists('TGS_Viettel_Mail_Config') ? TGS_Viettel_Mail_Config::get() : ['enabled' => false, 'mode' => 'smtp'];
        return (!empty($cfg['enabled']) && ($cfg['mode'] ?? 'smtp') === 'smtp') ? 'smtp' : '';
    }

    /** Gọi lõi PDF / mail của plugin cho đúng phiếu đã xác thực. @return array|WP_Error */
    private static function call($what, $sale_ledger_id, $email = '')
    {
        if (is_callable(self::$service)) {
            return call_user_func(self::$service, $what, (int) $sale_ledger_id, $email);
        }
        if (!class_exists('TGS_Viettel_Invoice_Pos_Service')) {
            return new WP_Error('khong_san_sang', 'Plugin hoá đơn chưa sẵn sàng.');
        }
        self::$acting_sale = (int) $sale_ledger_id;
        try {
            if ($what === 'pdf') {
                return TGS_Viettel_Invoice_Pos_Service::invoice_pdf($sale_ledger_id);
            }
            if ($what === 'portal') {
                return TGS_Viettel_Invoice_Pos_Service::send_email_portal($sale_ledger_id, [$email]);
            }
            return TGS_Viettel_Invoice_Pos_Service::send_email($sale_ledger_id, $email);
        } finally {
            self::$acting_sale = 0;
        }
    }

    // ── Nhật ký ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public static function log_table()
    {
        global $wpdb;
        return $wpdb->base_prefix . 'tgs_viettel_self_lookup_log';
    }

    public static function install()
    {
        if (get_site_option(self::DB_OPTION) === self::DB_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::log_table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$t} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            blog_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            ip varchar(45) NOT NULL DEFAULT '',
            lookup_code varchar(40) NOT NULL DEFAULT '',
            sale_ledger_id bigint(20) unsigned NOT NULL DEFAULT 0,
            sale_code varchar(64) NOT NULL DEFAULT '',
            action varchar(20) NOT NULL DEFAULT '',
            result varchar(20) NOT NULL DEFAULT '',
            email varchar(190) NOT NULL DEFAULT '',
            detail varchar(255) NOT NULL DEFAULT '',
            user_agent varchar(255) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY blog_code (blog_id, lookup_code),
            KEY blog_time (blog_id, created_at)
        ) {$charset};");
        update_site_option(self::DB_OPTION, self::DB_VERSION);
    }

    private static function log($action, array $ctx, $result, $detail = '')
    {
        global $wpdb;
        self::install();
        $wpdb->insert(self::log_table(), [
            'blog_id' => get_current_blog_id(),
            'created_at' => current_time('mysql'),
            'ip' => substr((string) ($ctx['ip'] ?? ''), 0, 45),
            'lookup_code' => substr((string) ($ctx['code'] ?? ''), 0, 40),
            'sale_ledger_id' => (int) ($ctx['sale']['id'] ?? 0),
            'sale_code' => substr((string) ($ctx['sale']['code'] ?? ''), 0, 64),
            'action' => $action,
            'result' => $result,
            'email' => substr((string) ($ctx['email'] ?? ''), 0, 190),
            'detail' => substr((string) $detail, 0, 255),
            'user_agent' => substr(sanitize_text_field((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255),
        ]);
    }
}
