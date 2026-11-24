<?php
/**
 * POST /payment/create-order.php
 * Creates a Razorpay order for a donation and returns what Checkout needs.
 */
require_once __DIR__ . '/../admin-panel/payments.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    pay_json(405, ['ok' => false, 'error' => 'Method not allowed']);
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) $in = $_POST;

if (!pay_csrf_check($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($in['csrf'] ?? null))) {
    pay_json(403, ['ok' => false, 'error' => 'Session expire ho gaya. Page refresh karke dobara koshish karein.']);
}

$cfg = rzp_settings($pdo);
if (!rzp_is_ready($cfg)) {
    pay_json(503, ['ok' => false, 'error' => 'Online payment abhi band hai. Kripya UPI / Bank transfer use karein.']);
}

// Basic per-session rate limit: max 10 orders per 10 minutes
$now = time();
$_SESSION['pay_orders'] = array_values(array_filter($_SESSION['pay_orders'] ?? [], fn($t) => $t > $now - 600));
if (count($_SESSION['pay_orders']) >= 10) {
    pay_json(429, ['ok' => false, 'error' => 'Bahut zyada koshishein. Thodi der baad try karein.']);
}

// ---- Validate input ----
$name    = trim((string)($in['name'] ?? ''));
$mobile  = preg_replace('/\D/', '', (string)($in['mobile'] ?? ''));
$email   = trim((string)($in['email'] ?? ''));
$amount  = (string)($in['amount'] ?? '');
$purpose = trim((string)($in['purpose'] ?? ''));
$causeId = (int)($in['cause_id'] ?? 0);

$errors = [];
if (mb_strlen($name) < 2 || mb_strlen($name) > 100 || preg_match('/[<>]/', $name)) {
    $errors[] = 'Apna poora naam likhein.';
}
if (strlen($mobile) === 12 && strpos($mobile, '91') === 0) $mobile = substr($mobile, 2);
if (!preg_match('/^[6-9]\d{9}$/', $mobile)) {
    $errors[] = 'Sahi 10-digit mobile number likhein.';
}
if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150)) {
    $errors[] = 'Email sahi nahi hai.';
}
$min = max(1, (int)$cfg['rzp_min_amount']);
$max = max($min, (int)$cfg['rzp_max_amount']);
if (!preg_match('/^\d{1,7}$/', $amount) || (int)$amount < $min || (int)$amount > $max) {
    $errors[] = "Amount ₹$min se ₹" . number_format($max) . " ke beech poore rupees mein hona chahiye.";
}
$purpose = mb_substr(strip_tags($purpose), 0, 120);

if ($causeId > 0) {
    $c = $pdo->prepare("SELECT id, title FROM custom_causes WHERE id = ?");
    $c->execute([$causeId]);
    $cause = $c->fetch();
    if (!$cause) {
        $causeId = 0;
    } elseif ($purpose === '') {
        $purpose = mb_substr($cause['title'], 0, 120);
    }
}

if ($errors) {
    pay_json(422, ['ok' => false, 'error' => implode(' ', $errors)]);
}

$amountInt = (int)$amount;
$token     = bin2hex(random_bytes(16));
$receipt   = 'AM-' . substr($token, 0, 20);

$order = rzp_create_order($cfg, $amountInt * 100, $receipt, [
    'donor_name' => mb_substr($name, 0, 100),
    'purpose'    => $purpose !== '' ? $purpose : 'General Donation',
    'cause_id'   => (string)$causeId,
    'source'     => 'al-miftah.org donate page',
]);

if (!$order) {
    pay_json(502, ['ok' => false, 'error' => 'Payment gateway se connect nahi ho paya. Thodi der baad try karein ya UPI use karein.']);
}

$userId = null;
if (!empty($_SESSION['user_id']) && ($_SESSION['role'] ?? '') !== 'admin') {
    $userId = (int)$_SESSION['user_id'];
}

$ins = $pdo->prepare("INSERT INTO custom_donations
    (user_id, donor_name, donor_email, donor_mobile, cause_id, amount, transaction_id, status,
     payment_method, gateway_order_id, receipt_token, created_at)
    VALUES (?, ?, ?, ?, ?, ?, '', 'created', 'razorpay', ?, ?, ?)");
$ins->execute([
    $userId, $name, $email, $mobile, $causeId ?: null, $amountInt,
    $order['id'], $token, date('Y-m-d H:i:s'),
]);

$_SESSION['pay_orders'][] = $now;

pay_json(200, [
    'ok'       => true,
    'key'      => $cfg['rzp_key_id'],
    'order_id' => $order['id'],
    'amount'   => $amountInt * 100,
    'currency' => 'INR',
    'receipt'  => $token,
    'purpose'  => $purpose !== '' ? $purpose : 'General Donation',
    'prefill'  => ['name' => $name, 'email' => $email, 'contact' => '+91' . $mobile],
]);
