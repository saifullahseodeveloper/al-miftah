<?php
/**
 * Donation receipt / payment status page.
 * URL: donation-receipt.php?r=<receipt_token>  (token is a 32-char random secret)
 */
require_once 'admin-panel/db.php';

$token = (string)($_GET['r'] ?? '');
$don = null;
if (preg_match('/^[a-f0-9]{32}$/', $token)) {
    $st = $pdo->prepare("SELECT d.*, c.title AS cause_title FROM custom_donations d LEFT JOIN custom_causes c ON c.id = d.cause_id WHERE d.receipt_token = ? LIMIT 1");
    $st->execute([$token]);
    $don = $st->fetch() ?: null;
}

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

// JSON status for the auto-refresh check
if ($don && isset($_GET['format']) && $_GET['format'] === 'json') {
    header('Content-Type: application/json');
    echo json_encode(['status' => $don['status']]);
    exit;
}

require_once 'header.php';

$status = $don['status'] ?? '';
$isPaid = $status === 'approved';
$isPending = in_array($status, ['created', 'pending', 'review'], true) && !empty($don['gateway_payment_id']);
$isUnpaid = $status === 'created' && empty($don['gateway_payment_id']);
$isFailed = $status === 'failed' || $status === 'rejected';
$isRefunded = $status === 'refunded';

function rc_mask_mobile($m) {
    $m = preg_replace('/\D/', '', (string)$m);
    return strlen($m) >= 10 ? str_repeat('•', strlen($m) - 4) . substr($m, -4) : '';
}
?>
<style>
.am-rc-wrap { background:#faf9f6; padding:60px 15px 80px; min-height:70vh; font-family:'Poppins',-apple-system,BlinkMacSystemFont,sans-serif; }
.am-rc-card { max-width:620px; margin:0 auto; background:#fff; border-radius:22px; border:1px solid #e3ece6; box-shadow:0 10px 40px rgba(13,38,22,0.07); overflow:hidden; }
.am-rc-head { padding:38px 30px 30px; text-align:center; color:#fff; background:linear-gradient(135deg,#0d2616 0%,#153e24 60%,#1b6b3a 100%); }
.am-rc-head.warn { background:linear-gradient(135deg,#5c3d06 0%,#8a5b0b 100%); }
.am-rc-head.bad { background:linear-gradient(135deg,#5b1414 0%,#8f2424 100%); }
.am-rc-icon { width:74px; height:74px; border-radius:50%; background:rgba(255,255,255,0.14); display:flex; align-items:center; justify-content:center; margin:0 auto 16px; font-size:34px; }
.am-rc-head h1 { font-size:26px; font-weight:800; margin:0 0 6px; color:#fff; }
.am-rc-head p { margin:0; color:#d7e8dc; font-size:14.5px; }
.am-rc-amount { font-size:40px; font-weight:800; color:#e5bc6e; margin:14px 0 0; }
.am-rc-body { padding:28px 30px 32px; }
.am-rc-row { display:flex; justify-content:space-between; gap:16px; padding:12px 0; border-bottom:1px dashed #e4ece6; font-size:14px; }
.am-rc-row:last-of-type { border-bottom:none; }
.am-rc-row span:first-child { color:#6b7c70; }
.am-rc-row span:last-child { color:#14301e; font-weight:600; text-align:right; word-break:break-all; }
.am-rc-note { background:#f3f8f4; border-radius:12px; padding:14px 16px; font-size:13.5px; color:#3d5244; margin-top:18px; line-height:1.6; }
.am-rc-actions { display:flex; gap:12px; justify-content:center; flex-wrap:wrap; margin-top:24px; }
.am-rc-btn { display:inline-flex; align-items:center; gap:8px; padding:12px 22px; border-radius:50px; font-weight:700; font-size:14px; text-decoration:none; border:2px solid #1b6b3a; color:#1b6b3a; background:#fff; cursor:pointer; font-family:inherit; }
.am-rc-btn.primary { background:#1b6b3a; color:#fff; }
@media print { header, footer, .am-rc-actions, #preloader { display:none !important; } .am-rc-wrap { padding:0; } .am-rc-card { box-shadow:none; } }
</style>

<div class="am-rc-wrap">
  <div class="am-rc-card">
  <?php if (!$don): ?>
    <div class="am-rc-head bad">
      <div class="am-rc-icon"><i class="fa-solid fa-circle-question"></i></div>
      <h1>Receipt nahi mili</h1>
      <p>Yeh link galat hai ya expire ho chuka hai.</p>
    </div>
    <div class="am-rc-body">
      <div class="am-rc-actions"><a class="am-rc-btn primary" href="donate.php"><i class="fa-solid fa-heart"></i> Donate Page</a></div>
    </div>

  <?php else: ?>
    <?php if ($isPaid): ?>
      <div class="am-rc-head">
        <div class="am-rc-icon"><i class="fa-solid fa-circle-check"></i></div>
        <h1>JazakAllahu Khairan!</h1>
        <p>Aapka donation safaltapoorvak mil gaya hai.</p>
        <div class="am-rc-amount">₹<?= number_format((float)$don['amount'], 2) ?></div>
      </div>
    <?php elseif ($isRefunded): ?>
      <div class="am-rc-head warn">
        <div class="am-rc-icon"><i class="fa-solid fa-rotate-left"></i></div>
        <h1>Payment Refunded</h1>
        <p>Yeh amount aapke account mein wapas bhej diya gaya hai.</p>
        <div class="am-rc-amount">₹<?= number_format((float)$don['amount'], 2) ?></div>
      </div>
    <?php elseif ($isFailed): ?>
      <div class="am-rc-head bad">
        <div class="am-rc-icon"><i class="fa-solid fa-circle-xmark"></i></div>
        <h1>Payment poora nahi hua</h1>
        <p>Koi paisa nahi kata. Agar kata hai to 5–7 din mein apne aap wapas aa jayega.</p>
      </div>
    <?php elseif ($isUnpaid): ?>
      <div class="am-rc-head warn">
        <div class="am-rc-icon"><i class="fa-solid fa-hourglass-half"></i></div>
        <h1>Payment abhi baaki hai</h1>
        <p>Is donation ka payment complete nahi hua.</p>
      </div>
    <?php else: ?>
      <div class="am-rc-head warn" id="rcPendingHead">
        <div class="am-rc-icon"><i class="fa-solid fa-spinner fa-spin"></i></div>
        <h1>Payment confirm ho raha hai…</h1>
        <p>Bank se confirmation aate hi yeh page apne aap update ho jayega.</p>
        <div class="am-rc-amount">₹<?= number_format((float)$don['amount'], 2) ?></div>
      </div>
    <?php endif; ?>

    <div class="am-rc-body">
      <div class="am-rc-row"><span>Receipt No.</span><span>AM-<?= htmlspecialchars(strtoupper(substr($don['receipt_token'], 0, 10))) ?></span></div>
      <div class="am-rc-row"><span>Donor</span><span><?= htmlspecialchars($don['donor_name'] ?: 'Online Donor') ?></span></div>
      <?php if (rc_mask_mobile($don['donor_mobile'])): ?>
      <div class="am-rc-row"><span>Mobile</span><span><?= htmlspecialchars(rc_mask_mobile($don['donor_mobile'])) ?></span></div>
      <?php endif; ?>
      <div class="am-rc-row"><span>Purpose</span><span><?= htmlspecialchars($don['cause_title'] ?: 'General Fund / Sadaqah') ?></span></div>
      <div class="am-rc-row"><span>Amount</span><span>₹<?= number_format((float)$don['amount'], 2) ?></span></div>
      <?php if (!empty($don['gateway_payment_id'])): ?>
      <div class="am-rc-row"><span>Payment ID</span><span style="font-family:monospace;"><?= htmlspecialchars($don['gateway_payment_id']) ?></span></div>
      <?php endif; ?>
      <?php if (!empty($don['payment_mode'])): ?>
      <div class="am-rc-row"><span>Paid via</span><span><?= htmlspecialchars(strtoupper($don['payment_mode'])) ?></span></div>
      <?php endif; ?>
      <div class="am-rc-row"><span>Date</span><span><?= date('d M Y, h:i A', strtotime($don['paid_at'] ?: $don['created_at'])) ?></span></div>

      <div class="am-rc-note">
        <i class="fa-solid fa-circle-info" style="color:#c8963e;"></i>
        Al-Miftah Educational and Social Charitable Trust. Kisi bhi sawal ke liye
        <a href="contact-us.php" style="color:#1b6b3a; font-weight:700;">humse contact karein</a>
        aur upar wala Receipt No. batayein.
      </div>

      <div class="am-rc-actions">
        <?php if ($isPaid): ?>
          <button type="button" class="am-rc-btn" onclick="window.print()"><i class="fa-solid fa-print"></i> Print / Save PDF</button>
        <?php endif; ?>
        <?php if ($isFailed || $isUnpaid): ?>
          <a class="am-rc-btn primary" href="donate.php#am-donate-box"><i class="fa-solid fa-rotate-right"></i> Dobara Try Karein</a>
        <?php else: ?>
          <a class="am-rc-btn primary" href="index.php"><i class="fa-solid fa-house"></i> Home</a>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($isPending): ?>
    <script>
    (function () {
      var tries = 0;
      var timer = setInterval(function () {
        tries++;
        fetch('donation-receipt.php?r=<?= $don['receipt_token'] ?>&format=json', { cache: 'no-store' })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (d.status && d.status !== '<?= $status ?>') { clearInterval(timer); location.reload(); }
          }).catch(function () {});
        if (tries >= 24) clearInterval(timer);
      }, 5000);
    })();
    </script>
    <?php endif; ?>
  <?php endif; ?>
  </div>
</div>

<?php require_once 'footer.php'; ?>
