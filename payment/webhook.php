<?php
/**
 * POST /payment/webhook.php  — Razorpay webhook endpoint
 *
 * In Razorpay Dashboard → Settings → Webhooks, add:
 *   URL:    https://al-miftah.org/payment/webhook.php
 *   Secret: same value as "Webhook Secret" in Admin → Payment Settings
 *   Events: payment.captured, payment.failed, order.paid, refund.processed
 */
require_once __DIR__ . '/../admin-panel/payments.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    pay_json(405, ['ok' => false]);
}

$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 1024 * 512) {
    pay_json(400, ['ok' => false]);
}

$cfg = rzp_settings($pdo);
$sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';

if (!rzp_verify_webhook_signature($raw, $sig, $cfg['rzp_webhook_secret'])) {
    error_log('Razorpay webhook: bad signature');
    pay_json(401, ['ok' => false]);
}

$event = json_decode($raw, true);
if (!is_array($event)) {
    pay_json(400, ['ok' => false]);
}

$type    = (string)($event['event'] ?? '');
$payment = $event['payload']['payment']['entity'] ?? null;
$eventId = (string)($_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? '');
if ($eventId === '') {
    $eventId = 'sha_' . hash('sha256', $raw);
}

// Ignore events we have already processed (Razorpay retries deliveries)
try {
    $log = $pdo->prepare("INSERT INTO custom_payment_events (event_id, event_type, payment_id, payload, received_at) VALUES (?, ?, ?, ?, ?)");
    $log->execute([mb_substr($eventId, 0, 80), mb_substr($type, 0, 60), (string)($payment['id'] ?? ''), $raw, date('Y-m-d H:i:s')]);
} catch (PDOException $e) {
    pay_json(200, ['ok' => true, 'duplicate' => true]);
}

if (is_array($payment)) {
    if (strpos($type, 'refund.') === 0 && isset($event['payload']['refund']['entity'])) {
        // Refund events carry the payment as it was; mark refunded only when fully refunded.
        $refund = $event['payload']['refund']['entity'];
        $payment['amount_refunded'] = max((int)($payment['amount_refunded'] ?? 0), (int)($refund['amount'] ?? 0));
        if ($payment['amount_refunded'] >= (int)$payment['amount']) {
            $payment['status'] = 'refunded';
        } else {
            pay_json(200, ['ok' => true, 'note' => 'partial refund ignored']);
        }
    }
    rzp_record_payment($pdo, $payment);
}

pay_json(200, ['ok' => true]);
