<?php
/**
 * POST /payment/verify.php
 * Called by the donate page after Razorpay Checkout succeeds.
 * Verifies the signature, then confirms the payment with Razorpay's API
 * before marking the donation as paid.
 */
require_once __DIR__ . '/../admin-panel/payments.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    pay_json(405, ['ok' => false, 'error' => 'Method not allowed']);
}

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) $in = $_POST;

if (!pay_csrf_check($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($in['csrf'] ?? null))) {
    pay_json(403, ['ok' => false, 'error' => 'Invalid session']);
}

$orderId   = (string)($in['razorpay_order_id'] ?? '');
$paymentId = (string)($in['razorpay_payment_id'] ?? '');
$signature = (string)($in['razorpay_signature'] ?? '');

if (!preg_match('/^order_[A-Za-z0-9]+$/', $orderId) || !preg_match('/^pay_[A-Za-z0-9]+$/', $paymentId)) {
    pay_json(400, ['ok' => false, 'error' => 'Invalid payment data']);
}

$cfg = rzp_settings($pdo);

$find = $pdo->prepare("SELECT * FROM custom_donations WHERE gateway_order_id = ? LIMIT 1");
$find->execute([$orderId]);
$don = $find->fetch();
if (!$don) {
    pay_json(404, ['ok' => false, 'error' => 'Donation record nahi mila']);
}

if (!rzp_verify_checkout_signature($orderId, $paymentId, $signature, $cfg['rzp_key_secret'])) {
    error_log("Razorpay signature mismatch for order $orderId / $paymentId");
    pay_json(400, ['ok' => false, 'error' => 'Payment verify nahi ho paya. Agar paise kat gaye hain to hum 24 ghante mein check karke update karenge.']);
}

// Signature is valid. Fetch the payment to get its real status/amount.
$payment = rzp_fetch_payment($cfg, $paymentId);
if (!$payment || ($payment['order_id'] ?? '') !== $orderId) {
    // Could not reach Razorpay right now — the webhook will settle it.
    $pdo->prepare("UPDATE custom_donations SET gateway_payment_id = ?, updated_at = ? WHERE id = ? AND status = 'created' AND gateway_payment_id IS NULL")
        ->execute([$paymentId, date('Y-m-d H:i:s'), (int)$don['id']]);
    pay_json(200, ['ok' => true, 'status' => 'processing', 'receipt' => $don['receipt_token']]);
}

$updated = rzp_record_payment($pdo, $payment);
$status = $updated['status'] ?? 'created';

pay_json(200, [
    'ok'      => true,
    'status'  => $status === 'approved' ? 'paid' : ($status === 'failed' ? 'failed' : 'processing'),
    'receipt' => $don['receipt_token'],
]);
