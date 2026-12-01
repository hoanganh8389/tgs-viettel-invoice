<?php
// [2026-12-01 Võ Hoàng] NT-BH-078 — trang khách xem / tải PDF hoá đơn qua QR trên bill (đóng góp)
// Dựng bởi TGS_Viettel_Invoice_Self_Lookup::maybe_render_page(); $view = [shop, code, rest]. Không theme, không thư viện ngoài.
if (!defined('ABSPATH')) {
    exit;
}
$cfg = ['rest' => $view['rest'], 'code' => $view['code']];
?><!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title>Hoá đơn điện tử — <?php echo esc_html($view['shop']); ?></title>
<style>
:root { --bg: #f4f6f8; --card: #fff; --text: #1d2430; --muted: #5b6677; --line: #dfe3e8; --brand: #0b6bcb; --ok: #137a3a; --warn: #a15c00; --err: #b42318; }
* { box-sizing: border-box; }
body { margin: 0; background: var(--bg); color: var(--text); font: 16px/1.5 -apple-system, "Segoe UI", Roboto, Arial, sans-serif; }
main { max-width: 520px; margin: 0 auto; padding: 16px; }
h1 { font-size: 20px; margin: 8px 0 2px; }
.shop { color: var(--muted); margin: 0 0 16px; }
.card { background: var(--card); border: 1px solid var(--line); border-radius: 12px; padding: 16px; margin-bottom: 12px; }
label { display: block; font-weight: 600; margin-bottom: 6px; }
.hint { color: var(--muted); font-size: 14px; margin: 6px 0 0; }
input { width: 100%; font-size: 18px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 8px; }
input:focus { outline: 2px solid var(--brand); outline-offset: 1px; }
button, .btn { display: inline-block; font-size: 16px; font-weight: 600; padding: 10px 16px; border-radius: 8px; border: 1px solid var(--brand); background: var(--brand); color: #fff; cursor: pointer; text-decoration: none; text-align: center; }
button.sub, .btn.sub { background: #fff; color: var(--brand); }
button:disabled { opacity: .6; cursor: wait; }
.row { display: flex; gap: 8px; margin-top: 12px; flex-wrap: wrap; }
.row > * { flex: 1 1 auto; }
.msg { margin-top: 10px; font-size: 15px; }
.msg.err { color: var(--err); } .msg.ok { color: var(--ok); } .msg.warn { color: var(--warn); }
dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 12px; margin: 0; }
dt { color: var(--muted); } dd { margin: 0; font-weight: 600; word-break: break-word; }
.big { font-size: 18px; font-weight: 700; color: var(--warn); }
iframe { width: 100%; height: 70vh; border: 1px solid var(--line); border-radius: 8px; margin-top: 12px; }
.note { color: var(--muted); font-size: 13px; }
[hidden] { display: none !important; }
</style>
</head>
<body>
<main>
  <h1>Hoá đơn điện tử</h1>
  <p class="shop"><?php echo esc_html($view['shop']); ?></p>

  <div class="card" id="no-code" <?php echo $view['code'] !== '' ? 'hidden' : ''; ?>>
    <p class="msg err">Đường dẫn thiếu mã bill. Vui lòng quét lại mã QR in trên bill.</p>
  </div>

  <form class="card" id="f-verify" <?php echo $view['code'] === '' ? 'hidden' : ''; ?> novalidate>
    <label for="tong">Nhập TỔNG THANH TOÁN in trên bill</label>
    <input id="tong" name="tong" inputmode="numeric" autocomplete="off" placeholder="Ví dụ: 1.250.000" required>
    <p class="hint">Để bảo vệ thông tin hoá đơn, chỉ người cầm bill mới mở được.</p>
    <div class="row"><button type="submit" id="b-verify">Xem hoá đơn</button></div>
    <p class="msg" id="m-verify" role="status" aria-live="polite"></p>
  </form>

  <div class="card" id="not-issued" hidden>
    <p class="big" id="m-not-issued"></p>
    <dl id="d-sale"></dl>
  </div>

  <div id="issued" hidden>
    <div class="card">
      <dl id="d-inv"></dl>
      <div class="row">
        <button type="button" id="b-pdf">Xem / tải PDF</button>
      </div>
      <div class="row" id="pdf-links" hidden>
        <a class="btn" id="a-download" download>Tải PDF về máy</a>
        <a class="btn sub" id="a-open" target="_blank" rel="noopener">Mở ở thẻ mới</a>
      </div>
      <p class="msg" id="m-pdf" role="status" aria-live="polite"></p>
      <iframe id="pdf-view" title="Hoá đơn PDF" hidden></iframe>
    </div>
    <form class="card" id="f-mail" novalidate>
      <label for="email">Nhận PDF hoá đơn qua email</label>
      <input id="email" name="email" type="email" inputmode="email" autocomplete="email" placeholder="ten@congty.vn" required>
      <div class="row"><button type="submit" id="b-mail">Gửi vào email</button></div>
      <p class="msg" id="m-mail" role="status" aria-live="polite"></p>
    </form>
    <p class="note">Thông tin trên hoá đơn đã phát hành không sửa được ở đây. Cần sửa thông tin người mua, vui lòng liên hệ cửa hàng.</p>
  </div>
</main>
<script>
(function () {
  var CFG = <?php echo wp_json_encode($cfg); ?>;
  var tong = '';
  var $ = function (id) { return document.getElementById(id); };
  function say(id, text, kind) { var el = $(id); el.textContent = text || ''; el.className = 'msg' + (kind ? ' ' + kind : ''); }
  function money(n) { return Number(n || 0).toLocaleString('vi-VN'); }
  function fill(dl, rows) {
    dl.textContent = '';
    rows.forEach(function (r) {
      if (!r[1]) return;
      var dt = document.createElement('dt'); dt.textContent = r[0];
      var dd = document.createElement('dd'); dd.textContent = r[1];
      dl.appendChild(dt); dl.appendChild(dd);
    });
  }
  function post(path, body) {
    body.d = CFG.code; body.tong = tong;
    return fetch(CFG.rest + path, { method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
      .then(function (res) { return res.json().catch(function () { return {}; }).then(function (j) { return { ok: res.ok, status: res.status, data: j }; }); })
      .catch(function () { return { ok: false, status: 0, data: { message: 'Không kết nối được máy chủ. Kiểm tra mạng rồi thử lại.' } }; });
  }
  function busy(btn, on) { btn.disabled = on; }
  function backToForm(msg) {
    $('issued').hidden = true; $('not-issued').hidden = true; $('f-verify').hidden = false;
    say('m-verify', msg, 'err');
  }

  $('tong').addEventListener('input', function (e) {
    var d = e.target.value.replace(/\D+/g, '');
    e.target.value = d ? Number(d).toLocaleString('vi-VN') : '';
  });

  $('f-verify').addEventListener('submit', function (e) {
    e.preventDefault();
    var v = $('tong').value.replace(/\D+/g, '');
    if (!v) { say('m-verify', 'Nhập tổng tiền in trên bill.', 'err'); return; }
    tong = v;
    busy($('b-verify'), true); say('m-verify', 'Đang kiểm tra…');
    post('tra-cuu', {}).then(function (r) {
      busy($('b-verify'), false);
      if (!r.ok) { say('m-verify', r.data.message || 'Chưa mở được hoá đơn.', 'err'); return; }
      var d = r.data;
      $('f-verify').hidden = true;
      var sale = [['Mã bill', d.saleCode], ['Ngày mua', d.saleDate], ['Tổng thanh toán', money(d.total) + ' đ']];
      if (!d.issued) {
        $('m-not-issued').textContent = d.message;
        fill($('d-sale'), sale);
        $('not-issued').hidden = false;
        return;
      }
      fill($('d-inv'), [['Số hoá đơn', d.invoiceNo], ['Ký hiệu', d.series], ['Mẫu số', d.templateCode], ['Người mua', d.buyerName], ['Mã số thuế', d.buyerTaxCode]].concat(sale));
      $('f-mail').hidden = !d.mail;
      $('issued').hidden = false;
    });
  });

  var blobUrl = '';
  $('b-pdf').addEventListener('click', function () {
    busy($('b-pdf'), true); say('m-pdf', 'Đang lấy PDF hoá đơn…');
    post('pdf', {}).then(function (r) {
      busy($('b-pdf'), false);
      if (!r.ok) { if (r.status === 403 || r.status === 429) return backToForm(r.data.message); say('m-pdf', r.data.message || 'Chưa lấy được PDF.', 'err'); return; }
      var bin = atob(r.data.base64), bytes = new Uint8Array(bin.length);
      for (var i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
      if (blobUrl) URL.revokeObjectURL(blobUrl);
      blobUrl = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }));
      $('a-download').href = blobUrl; $('a-download').setAttribute('download', r.data.fileName || 'hoa-don.pdf');
      $('a-open').href = blobUrl;
      $('pdf-links').hidden = false;
      $('pdf-view').src = blobUrl; $('pdf-view').hidden = false;
      say('m-pdf', 'Đã lấy PDF hoá đơn.', 'ok');
    });
  });

  $('f-mail').addEventListener('submit', function (e) {
    e.preventDefault();
    var email = $('email').value.trim();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { say('m-mail', 'Email chưa đúng — kiểm tra lại.', 'err'); return; }
    busy($('b-mail'), true); say('m-mail', 'Đang gửi…');
    post('gui-mail', { email: email }).then(function (r) {
      busy($('b-mail'), false);
      if (!r.ok && (r.status === 403 || (r.status === 429 && r.data.data && r.data.data.locked))) return backToForm(r.data.message);
      say('m-mail', r.data.message || (r.ok ? 'Đã gửi.' : 'Chưa gửi được email.'), r.ok ? 'ok' : 'err');
    });
  });
})();
</script>
</body>
</html>
