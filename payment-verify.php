<?php
// Step 2: browser sends Razorpay's response here. We check the signature with our secret,
// confirm the payment with Razorpay, and mark the donation as PAID in the database.
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/admin-panel/db.php';
require_once __DIR__ . '/admin-panel/payments_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    alm_json(['ok' => false, 'error' => 'Method not allowed'], 405);
}
if (!alm_csrf_ok($_POST['csrf'] ?? null)) {
    alm_json(['ok' => false, 'error' => 'Session expire ho gaya. Payment ho gaya ho to thodi der me profile me dikh jayega.'], 403);
}

$donation_id = (int)($_POST['donation_id'] ?? 0);
$payment_id  = (string)($_POST['razorpay_payment_id'] ?? '');
$order_id    = (string)($_POST['razorpay_order_id'] ?? '');
$sub_id      = (string)($_POST['razorpay_subscription_id'] ?? '');
$signature   = (string)($_POST['razorpay_signature'] ?? '');

if (!$donation_id || !preg_match('/^pay_[A-Za-z0-9_]+$/', $payment_id) || $signature === '') {
    alm_json(['ok' => false, 'error' => 'Invalid payment response.'], 400);
}

$st = $pdo->prepare("SELECT * FROM custom_donations WHERE id = ? AND source = 'razorpay'");
$st->execute([$donation_id]);
$don = $st->fetch();
if (!$don) {
    alm_json(['ok' => false, 'error' => 'Donation record nahi mila.'], 404);
}

// The ids sent by the browser must be the ones WE created for this donation
if ($don['razorpay_order_id']) {
    if (!hash_equals((string)$don['razorpay_order_id'], $order_id)) alm_json(['ok' => false, 'error' => 'Order mismatch.'], 400);
    $expected = hash_hmac('sha256', $order_id . '|' . $payment_id, rzp_secret());
} elseif ($don['razorpay_subscription_id']) {
    if (!hash_equals((string)$don['razorpay_subscription_id'], $sub_id)) alm_json(['ok' => false, 'error' => 'Subscription mismatch.'], 400);
    $expected = hash_hmac('sha256', $payment_id . '|' . $sub_id, rzp_secret());
} else {
    alm_json(['ok' => false, 'error' => 'Invalid donation.'], 400);
}

if (!hash_equals($expected, $signature)) {
    error_log("payment-verify: bad signature for donation $donation_id");
    alm_json(['ok' => false, 'error' => 'Payment verify nahi hua. Agar paisa kata hai to Admin se sampark karein (Ref #' . $donation_id . ').'], 400);
}

$method = null;
if (!rzp_is_mock()) {
    // Double-check with Razorpay itself: status + amount
    try {
        $pay = rzp_api('GET', 'payments/' . rawurlencode($payment_id));
        if ($don['razorpay_order_id'] && (int)$pay['amount'] !== (int)round($don['amount'] * 100)) {
            error_log("payment-verify: amount mismatch donation $donation_id");
            alm_json(['ok' => false, 'error' => 'Amount mismatch. Admin se sampark karein (Ref #' . $donation_id . ').'], 400);
        }
        if (($pay['status'] ?? '') === 'authorized') {
            $pay = rzp_api('POST', 'payments/' . rawurlencode($payment_id) . '/capture', ['amount' => (int)$pay['amount'], 'currency' => 'INR']);
        }
        if (($pay['status'] ?? '') !== 'captured') {
            alm_json(['ok' => false, 'pending' => true, 'error' => 'Payment abhi process ho raha hai. Confirm hote hi profile me dikh jayega.'], 202);
        }
        $method = $pay['method'] ?? null;
        if ($don['razorpay_subscription_id']) {
            $pdo->prepare("UPDATE custom_donations SET amount = ? WHERE id = ?")->execute([$pay['amount'] / 100, $donation_id]);
        }
    } catch (Throwable $e) {
        error_log('payment-verify api: ' . $e->getMessage());
        // Signature is valid; the webhook will confirm. Tell the user it is processing.
        alm_json(['ok' => false, 'pending' => true, 'error' => 'Payment mil gaya hai, confirm ho raha hai. Thodi der me profile me dikh jayega.'], 202);
    }
} else {
    $method = 'mock';
}

alm_mark_donation_paid($pdo, $donation_id, $payment_id, $method);
$_SESSION['last_paid_donation'] = $donation_id;

alm_json(['ok' => true, 'redirect' => 'payment-status.php?id=' . $donation_id]);
