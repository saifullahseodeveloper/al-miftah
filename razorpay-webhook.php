<?php
// Razorpay -> our server notification. Records the payment even if the donor closed the browser,
// and records every monthly subscription charge. URL to add in Razorpay Dashboard -> Webhooks:
//   https://al-miftah.org/razorpay-webhook.php   (events: payment.captured, payment.failed, order.paid, subscription.charged)
require_once __DIR__ . '/admin-panel/db.php';
require_once __DIR__ . '/admin-panel/payments_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}

$raw = file_get_contents('php://input');
$sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';
$secret = rzp_is_mock() ? 'mock_webhook_secret' : (string)(rzp_cfg()['webhook_secret'] ?? '');

if ($secret === '' || $sig === '' || !hash_equals(hash_hmac('sha256', $raw, $secret), $sig)) {
    http_response_code(400);
    error_log('razorpay-webhook: invalid signature');
    exit('Invalid signature');
}

$event = json_decode($raw, true) ?: [];
$type = $event['event'] ?? '';
$payment = $event['payload']['payment']['entity'] ?? [];
$pay_id = (string)($payment['id'] ?? '');
$method = $payment['method'] ?? null;

try {
    switch ($type) {
        case 'payment.captured':
        case 'order.paid':
            $order_id = (string)($payment['order_id'] ?? ($event['payload']['order']['entity']['id'] ?? ''));
            if ($order_id && $pay_id && ($don = alm_find_by_order($pdo, $order_id))) {
                if ((int)$payment['amount'] === (int)round($don['amount'] * 100)) {
                    alm_mark_donation_paid($pdo, (int)$don['id'], $pay_id, $method);
                } else {
                    error_log("razorpay-webhook: amount mismatch order $order_id");
                }
            }
            break;

        case 'subscription.charged':
            $sub_id = (string)($event['payload']['subscription']['entity']['id'] ?? '');
            if ($sub_id && $pay_id) {
                alm_record_subscription_charge($pdo, $sub_id, $pay_id, ((int)$payment['amount']) / 100, $method);
            }
            break;

        case 'payment.failed':
            $order_id = (string)($payment['order_id'] ?? '');
            if ($order_id && ($don = alm_find_by_order($pdo, $order_id))) {
                alm_mark_donation_failed($pdo, (int)$don['id']);
            }
            break;
    }
} catch (Throwable $e) {
    error_log('razorpay-webhook error: ' . $e->getMessage());
    http_response_code(500); // Razorpay will retry
    exit('error');
}

http_response_code(200);
echo 'ok';
