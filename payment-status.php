<?php
require_once 'header.php';
require_once 'admin-panel/db.php';

$id = (int)($_GET['id'] ?? 0);
$don = null;
// Show the receipt only to the person who paid (same login, or same browser session)
if ($id) {
    $st = $pdo->prepare("SELECT d.*, c.title AS cause_title FROM custom_donations d LEFT JOIN custom_causes c ON c.id = d.cause_id WHERE d.id = ?");
    $st->execute([$id]);
    $row = $st->fetch();
    $owner = $row && (
        (!empty($_SESSION['user_id']) && (int)$row['user_id'] === (int)$_SESSION['user_id']) ||
        ((int)($_SESSION['last_paid_donation'] ?? 0) === $id)
    );
    if ($owner) $don = $row;
}
$paid = $don && $don['status'] === 'paid';
?>
<section style="background:#f0faf4; padding:70px 20px; min-height:60vh; font-family:'Poppins',sans-serif;">
  <div style="max-width:560px; margin:0 auto; background:#fff; border-radius:20px; padding:40px 32px; text-align:center; border:1.5px solid #d8f3dc; box-shadow:0 10px 35px rgba(0,0,0,0.05);">
    <?php if ($paid): ?>
      <div style="font-size:56px; line-height:1;">✅</div>
      <h2 style="color:#1B6B3A; margin:14px 0 6px; font-weight:800;">JazakAllah Khair!</h2>
      <p style="color:#5f7064; margin:0 0 22px;">Aapka donation successfully mil gaya hai aur aapke account me record ho gaya hai.</p>
      <table style="width:100%; text-align:left; font-size:14px; border-collapse:collapse; margin-bottom:24px;">
        <tr><td style="padding:8px 0; color:#888;">Amount</td><td style="font-weight:800; color:#122f2a;">₹<?= number_format((float)$don['amount'], 2) ?><?= $don['plan_type'] === 'monthly' ? ' / month' : '' ?></td></tr>
        <tr><td style="padding:8px 0; color:#888;">Payment ID</td><td style="font-family:monospace;"><?= htmlspecialchars($don['razorpay_payment_id']) ?></td></tr>
        <tr><td style="padding:8px 0; color:#888;">Date</td><td><?= htmlspecialchars($don['paid_at']) ?></td></tr>
        <?php if (!empty($don['cause_title'])): ?><tr><td style="padding:8px 0; color:#888;">Cause</td><td><?= htmlspecialchars($don['cause_title']) ?></td></tr><?php endif; ?>
        <tr><td style="padding:8px 0; color:#888;">Reference</td><td>#<?= (int)$don['id'] ?></td></tr>
      </table>
    <?php elseif ($don): ?>
      <div style="font-size:56px; line-height:1;">⏳</div>
      <h2 style="color:#c8963e; margin:14px 0 6px; font-weight:800;">Payment confirm ho raha hai</h2>
      <p style="color:#5f7064;">Razorpay se confirmation aate hi ye aapke account me "Paid" dikhega. Reference #<?= (int)$don['id'] ?></p>
    <?php else: ?>
      <h2 style="color:#122f2a;">Payment details nahi mile</h2>
      <p style="color:#5f7064;">Agar paisa kata hai to login karke profile me Donations tab dekhein ya Admin se sampark karein.</p>
    <?php endif; ?>
    <div style="display:flex; gap:10px; justify-content:center; flex-wrap:wrap;">
      <?php if (!empty($_SESSION['user_id'])): ?>
        <a href="profile.php" style="background:#1B6B3A; color:#fff; padding:11px 22px; border-radius:24px; text-decoration:none; font-weight:700;">Mera Profile &amp; Tree</a>
      <?php endif; ?>
      <a href="index.php" style="background:#e8f5ed; color:#1B6B3A; padding:11px 22px; border-radius:24px; text-decoration:none; font-weight:700;">Home</a>
    </div>
  </div>
</section>
<?php require_once 'footer.php'; ?>
