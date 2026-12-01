<?php
/**
 * NT-BH-078 — trang khách xem hoá đơn qua QR: mã + tổng tiền, khoá khi sai 5 lần, chưa phát hành, gửi mail đúng phiếu.
 * Lõi PDF / mail thay bằng hàm giả (TGS_Viettel_Invoice_Self_Lookup::$service) — không gọi Viettel, không gửi mail.
 * Chạy trên máy dev: WP_HOST=shop2.thegioisua.local php tests/test-self-lookup.php (cần một phiếu bán bản sao của máy bán React;
 * mặc định chọn phiếu đã phát hành, CHUA=1 chọn phiếu mới nhất).
 * Dọn sạch đếm lượt + nhật ký của IP thử (203.0.113.x) cuối bài.
 */
// [2026-12-01 Võ Hoàng] NT-BH-078 — test trang xem hoá đơn qua QR
if (php_sapi_name() !== 'cli') exit;
$_SERVER['HTTP_HOST'] = getenv('WP_HOST') ?: 'shop2.thegioisua.local';
$_SERVER['REQUEST_URI'] = '/';
require dirname(__DIR__, 4) . '/wp-load.php';
$pass = 0; $fail = 0;
function check($name, $ok, $extra = '') { global $pass, $fail; if ($ok) { $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name $extra\n"; } }

$L = 'TGS_Viettel_Invoice_Self_Lookup';
check('lớp đã nạp', class_exists($L));
if (!class_exists($L)) { echo "\n$pass PASS, $fail FAIL\n"; exit(1); }
do_action('rest_api_init');

// ── hàm thuần ──
check('mã 32 ký tự → UUID', $L::normalize_code('01A22F8464E97EAE8A14C8C1795DAF18') === '01a22f84-64e9-7eae-8a14-c8c1795daf18');
check('mã có gạch giữ nguyên', $L::normalize_code('01a22f84-64e9-7eae-8a14-c8c1795daf18') === '01a22f84-64e9-7eae-8a14-c8c1795daf18');
check('mã sai → rỗng', $L::normalize_code('CN02BT10110') === '' && $L::normalize_code("x' OR 1=1") === '');
check('tổng tiền 1.250.000 / 1,250,000đ', $L::parse_amount('1.250.000') === 1250000 && $L::parse_amount('1,250,000đ') === 1250000);
check('tổng tiền rỗng → null', $L::parse_amount('abc') === null);
check('đường dẫn trang', $L::page_url() === home_url('/hoa-don/'));
check('ngoài lời gọi đã xác thực: không có quyền máy bán', $L::acting_sale() === 0);

// IP khách: header CF-Connecting-IP chỉ dùng khi website khai đang sau Cloudflare (Hoàng chốt 01/12).
$_SERVER['REMOTE_ADDR'] = '198.51.100.20'; $_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.99';
$L::$behind_cloudflare = false;
check('không khai Cloudflare: bỏ qua header CF (chống giả mạo)', $L::client_ip() === '198.51.100.20');
$L::$behind_cloudflare = null;
check('mặc định (không define hằng): bỏ qua header CF', defined('TGS_VIETTEL_BEHIND_CLOUDFLARE') ? true : $L::client_ip() === '198.51.100.20');
$L::$behind_cloudflare = true;
check('khai Cloudflare: lấy IP từ CF-Connecting-IP', $L::client_ip() === '203.0.113.99');
$_SERVER['HTTP_CF_CONNECTING_IP'] = 'không-phải-ip';
check('khai Cloudflare, header sai: về REMOTE_ADDR', $L::client_ip() === '198.51.100.20');
unset($_SERVER['HTTP_CF_CONNECTING_IP']);
check('khai Cloudflare, thiếu header: về REMOTE_ADDR', $L::client_ip() === '198.51.100.20');
add_filter('tgs_viettel_self_lookup_client_ip', $f = function () { return '192.0.2.5'; });
check('filter vẫn đổi được IP', $L::client_ip() === '192.0.2.5');
remove_filter('tgs_viettel_self_lookup_client_ip', $f);
$L::$behind_cloudflare = null;

// ── phiếu bán thật trên blog ──
global $wpdb;
$p = $wpdb->prefix;
$row = $wpdb->get_row("SELECT m.pg_id, l.local_ledger_id, l.local_ledger_total_amount FROM {$p}tgs_pos_mirror m JOIN {$p}local_ledger l ON l.local_ledger_id = m.ledger_id
    WHERE m.role = 'sale' AND l.is_deleted = 0 AND l.local_ledger_total_amount > 0
    ORDER BY " . (getenv('CHUA') ? '' : "EXISTS (SELECT 1 FROM " . TGS_TABLE_LOCAL_VIETTEL_INVOICE . " v WHERE v.sale_ledger_id = l.local_ledger_id AND v.invoice_state = 'done') DESC, ") . "l.local_ledger_id DESC LIMIT 1", ARRAY_A);
check('có phiếu bán bản sao để thử', (bool) $row);
if (!$row) { echo "\n$pass PASS, $fail FAIL\n"; exit(1); }
$code = str_replace('-', '', $row['pg_id']);
$total = (int) round($row['local_ledger_total_amount']);
$sale_id = (int) $row['local_ledger_id'];

$ips = [];
function call_route($path, array $body, $ip) {
    global $ips; $ips[] = $ip;
    $_SERVER['REMOTE_ADDR'] = $ip;
    $r = new WP_REST_Request('POST', '/tgs-viettel/v1/hoa-don/' . $path);
    $r->set_header('content-type', 'application/json');
    $r->set_body(wp_json_encode($body));
    $res = rest_do_request($r);
    return [$res->get_status(), $res->get_data()];
}
function reset_ip($code, $ip) {
    // Xoá đếm lượt của (đơn, IP) thử — để mỗi ca bắt đầu sạch.
    $b = (string) get_current_blog_id();
    $c = TGS_Viettel_Invoice_Self_Lookup::normalize_code($code);
    foreach (['ip_' . md5("$b|$ip"), 'od_' . md5("$b|$c"), 'oi_' . md5("$b|$c|$ip"), 'mail_' . md5("$b|" . $GLOBALS['sale_id'])] as $k) delete_transient('tgs_vsl_' . $k);
}

// Ca 1: tổng tiền đúng → trạng thái (đã / chưa phát hành tuỳ phiếu), không lộ gì khi sai.
reset_ip($code, '203.0.113.7');
[$st, $d] = call_route('tra-cuu', ['d' => $code, 'tong' => number_format($total, 0, ',', '.')], '203.0.113.7');
check('tổng đúng → 200', $st === 200, "$st " . wp_json_encode($d));
$issued = $L::issued_invoice($sale_id) !== null;
check('trạng thái khớp bảng hoá đơn', isset($d['issued']) && $d['issued'] === $issued);
if (!$issued) check('chưa phát hành → đúng câu', ($d['message'] ?? '') === 'Hoá đơn chưa phát hành — liên hệ cửa hàng.');

// Ca 2: mã không tồn tại và tổng sai trả CÙNG một câu.
reset_ip($code, '203.0.113.8');
[$s1, $d1] = call_route('tra-cuu', ['d' => str_repeat('0', 32), 'tong' => (string) $total], '203.0.113.8');
[$s2, $d2] = call_route('tra-cuu', ['d' => $code, 'tong' => (string) ($total + 1000)], '203.0.113.8');
check('mã lạ → 403', $s1 === 403);
check('tổng sai → 403, còn 4 lần', $s2 === 403 && ($d2['data']['remaining'] ?? null) === 4, wp_json_encode($d2));
check('mã lạ / tổng sai cùng câu', strpos($d1['message'], 'Mã bill hoặc tổng tiền chưa đúng.') === 0 && strpos($d2['message'], 'Mã bill hoặc tổng tiền chưa đúng.') === 0);

// Ca 3: sai 5 lần / giờ (đơn + IP) → khoá; gõ đúng vẫn bị khoá; IP khác vẫn mở được.
reset_ip($code, '203.0.113.9');
$last = null;
for ($i = 1; $i <= 5; $i++) { $last = call_route('tra-cuu', ['d' => $code, 'tong' => '1'], '203.0.113.9'); }
check('lần sai thứ 5 → 429 khoá', $last[0] === 429 && !empty($last[1]['data']['locked']), wp_json_encode($last));
[$s, $dd] = call_route('tra-cuu', ['d' => $code, 'tong' => (string) $total], '203.0.113.9');
check('đang khoá: gõ đúng vẫn 429', $s === 429 && strpos($dd['message'], 'thử lại sau') !== false);
[$s, $dd] = call_route('pdf', ['d' => $code, 'tong' => (string) $total], '203.0.113.9');
check('đang khoá: PDF cũng 429', $s === 429);
reset_ip($code, '203.0.113.10');
[$s, ] = call_route('tra-cuu', ['d' => $code, 'tong' => (string) $total], '203.0.113.10');
check('IP khác vẫn mở được', $s === 200);

// Ca 4: PDF / mail gọi lõi cho ĐÚNG phiếu, lõi thấy quyền máy bán chỉ trong lúc gọi.
$calls = [];
$L::$service = function ($what, $sid, $email) use (&$calls, $L) { $calls[] = [$what, $sid, $email, $L::acting_sale()]; return ['file_bytes_base64' => base64_encode('%PDF-1.4 thu'), 'file_name' => 'thu.pdf', 'message' => 'ok']; };
reset_ip($code, '203.0.113.11');
add_filter('pre_option_tgs_viettel_mail_config', $mailcfg = function () { return ['enabled' => true, 'mode' => 'smtp']; });
[$s, $dd] = call_route('pdf', ['d' => $code, 'tong' => (string) $total], '203.0.113.11');
if ($issued) {
    check('PDF: 200 + base64', $s === 200 && ($dd['base64'] ?? '') === base64_encode('%PDF-1.4 thu'));
    [$s, $dd] = call_route('gui-mail', ['d' => $code, 'tong' => (string) $total, 'email' => 'khach-thu@example.com'], '203.0.113.11');
    check('mail: 200', $s === 200, wp_json_encode($dd));
    $ch = $L::mail_channel();
    check('mail: lõi gọi đúng phiếu + email + kênh', end($calls)[1] === $sale_id && end($calls)[2] === 'khach-thu@example.com' && end($calls)[0] === $ch, wp_json_encode($calls));
    [$s, $dd] = call_route('gui-mail', ['d' => $code, 'tong' => (string) $total, 'email' => 'không-phải-email'], '203.0.113.11');
    check('mail: email sai → 422', $s === 422);
    for ($i = 0; $i < 6; $i++) { [$s, $dd] = call_route('gui-mail', ['d' => $code, 'tong' => (string) $total, 'email' => 'khach-thu@example.com'], '203.0.113.11'); }
    check('mail: quá 5 lần / giờ → 429', $s === 429, wp_json_encode($dd));
} else {
    check('chưa phát hành: PDF → 409 đúng câu', $s === 409 && $dd['message'] === 'Hoá đơn chưa phát hành — liên hệ cửa hàng.');
    [$s, $dd] = call_route('gui-mail', ['d' => $code, 'tong' => (string) $total, 'email' => 'khach-thu@example.com'], '203.0.113.11');
    check('chưa phát hành: mail → 409', $s === 409);
    check('chưa phát hành: không gọi lõi', !$calls);
}
remove_filter('pre_option_tgs_viettel_mail_config', $mailcfg);
check('sau lời gọi: hết quyền máy bán', $L::acting_sale() === 0);
$L::$service = null;

// Ca 5: kênh "viettel" (gửi tới email TRÊN hoá đơn) không gửi được tới email khách gõ.
add_filter('pre_option_tgs_viettel_mail_config', $vcfg = function () { return ['enabled' => true, 'mode' => 'viettel']; });
add_filter('pre_option_tgs_viettel_portal_config', $pcfg = function () { return ['enabled' => false]; });
check('kênh viettel / portal tắt → không gửi', class_exists('TGS_Viettel_Portal_Mailer') && TGS_Viettel_Portal_Mailer::is_enabled() ? true : $L::mail_channel() === '');
remove_filter('pre_option_tgs_viettel_mail_config', $vcfg);
remove_filter('pre_option_tgs_viettel_portal_config', $pcfg);

// Nhật ký có ghi.
$t = $L::log_table();
$n = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE ip LIKE '203.0.113.%'");
check('có nhật ký', $n >= 10, (string) $n);
$kinds = $wpdb->get_col("SELECT DISTINCT result FROM {$t} WHERE ip LIKE '203.0.113.%'");
check('nhật ký ghi sai-tong / khong-thay / khoa', !array_diff(['sai-tong', 'khong-thay', 'khoa'], $kinds), implode(',', $kinds));

// Dọn.
foreach (array_unique($ips) as $ip) reset_ip($code, $ip);
reset_ip(str_repeat('0', 32), '203.0.113.8');
$wpdb->query("DELETE FROM {$t} WHERE ip LIKE '203.0.113.%'");

echo "\n$pass PASS, $fail FAIL\n";
exit($fail ? 1 : 0);
