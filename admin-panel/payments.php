<?php
/**
 * Al-Miftah — Razorpay payment helpers
 *
 * Flow:
 *  1. payment/create-order.php  -> creates a Razorpay Order (server side) + a 'created' donation row
 *  2. Razorpay Checkout (browser) -> donor pays
 *  3. payment/verify.php        -> verifies the checkout signature + fetches the payment from Razorpay
 *  4. payment/webhook.php       -> Razorpay confirms the payment server-to-server (source of truth)
 *
 * Both 3 and 4 call rzp_record_payment(), which is idempotent: a donation is counted only once.
 */

require_once __DIR__ . '/db.php';

// Store and show payment times in Indian time
date_default_timezone_set('Asia/Kolkata');

const RZP_SETTING_KEYS = ['rzp_enabled', 'rzp_key_id', 'rzp_key_secret', 'rzp_webhook_secret', 'rzp_min_amount', 'rzp_max_amount'];

/* ------------------------------------------------------------------ */
/* Settings                                                           */
/* ------------------------------------------------------------------ */

function rzp_settings(PDO $pdo): array
{
    $cfg = [
        'rzp_enabled'        => '0',
        'rzp_key_id'         => '',
        'rzp_key_secret'     => '',
        'rzp_webhook_secret' => '',
        'rzp_min_amount'     => '10',
        'rzp_max_amount'     => '500000',
    ];
    try {
        $rows = $pdo->query("SELECT setting_key, setting_value FROM custom_settings WHERE setting_key LIKE 'rzp_%'")->fetchAll();
        foreach ($rows as $r) {
            $cfg[$r['setting_key']] = (string)$r['setting_value'];
        }
    } catch (Throwable $e) {
        error_log('rzp_settings: ' . $e->getMessage());
    }
    return $cfg;
}

function rzp_save_settings(PDO $pdo, array $kv): void
{
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $stmt = $sqlite
        ? $pdo->prepare("INSERT OR REPLACE INTO custom_settings (setting_key, setting_value) VALUES (?, ?)")
        : $pdo->prepare("INSERT INTO custom_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    foreach ($kv as $k => $v) {
        if (in_array($k, RZP_SETTING_KEYS, true)) {
            $stmt->execute([$k, (string)$v]);
        }
    }
}

/** Online payments are usable only when switched on and both keys are present. */
function rzp_is_ready(array $cfg): bool
{
    return $cfg['rzp_enabled'] === '1' && $cfg['rzp_key_id'] !== '' && $cfg['rzp_key_secret'] !== '';
}

function rzp_is_test_mode(array $cfg): bool
{
    return strpos($cfg['rzp_key_id'], 'rzp_test_') === 0;
}

/* ------------------------------------------------------------------ */
/* Razorpay REST API                                                  */
/* ------------------------------------------------------------------ */

function rzp_api_base(): string
{
    // RAZORPAY_API_BASE is only used for local testing against a mock server.
    $base = getenv('RAZORPAY_API_BASE');
    return $base ? rtrim($base, '/') : 'https://api.razorpay.com/v1';
}

/** @return array [int httpStatus, array|null json] */
function rzp_request(array $cfg, string $method, string $path, ?array $body = null): array
{
    $ch = curl_init(rzp_api_base() . $path);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => $cfg['rzp_key_id'] . ':' . $cfg['rzp_key_secret'],
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_CUSTOMREQUEST  => $method,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        error_log("Razorpay API error ($path): $err");
        return [0, null];
    }
    $json = json_decode($raw, true);
    if ($status >= 400) {
        error_log("Razorpay API $status ($path): " . substr($raw, 0, 500));
    }
    return [$status, is_array($json) ? $json : null];
}

function rzp_create_order(array $cfg, int $amountPaise, string $receipt, array $notes): ?array
{
    [$status, $json] = rzp_request($cfg, 'POST', '/orders', [
        'amount'   => $amountPaise,
        'currency' => 'INR',
        'receipt'  => $receipt,
        'notes'    => $notes,
    ]);
    return ($status === 200 && !empty($json['id'])) ? $json : null;
}

function rzp_fetch_payment(array $cfg, string $paymentId): ?array
{
    if (!preg_match('/^pay_[A-Za-z0-9]+$/', $paymentId)) {
        return null;
    }
    [$status, $json] = rzp_request($cfg, 'GET', '/payments/' . $paymentId);
    return ($status === 200 && !empty($json['id'])) ? $json : null;
}

/* ------------------------------------------------------------------ */
/* Signatures                                                         */
/* ------------------------------------------------------------------ */

function rzp_verify_checkout_signature(string $orderId, string $paymentId, string $signature, string $secret): bool
{
    if ($secret === '' || $signature === '') return false;
    $expected = hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);
    return hash_equals($expected, $signature);
}

function rzp_verify_webhook_signature(string $rawBody, string $signature, string $secret): bool
{
    if ($secret === '' || $signature === '') return false;
    return hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature);
}

/* ------------------------------------------------------------------ */
/* Donation status + totals (shared by manual approval and Razorpay)  */
/* ------------------------------------------------------------------ */

/**
 * Move a donation to a new status and keep the member / cause totals in sync.
 * The UPDATE is conditional on the old status, so two requests racing for the
 * same donation (e.g. verify + webhook) can never count it twice.
 */
function donation_set_status(PDO $pdo, int $id, string $newStatus, array $extra = []): bool
{
    $allowed = ['created', 'pending', 'approved', 'rejected', 'failed', 'refunded', 'review'];
    if (!in_array($newStatus, $allowed, true)) return false;

    $pdo->beginTransaction();
    try {
        $sel = $pdo->prepare("SELECT * FROM custom_donations WHERE id = ?");
        $sel->execute([$id]);
        $don = $sel->fetch();
        if (!$don || $don['status'] === $newStatus) {
            $pdo->rollBack();
            return false;
        }
        $old = $don['status'];

        $sets = ['status = ?', 'updated_at = ?'];
        $vals = [$newStatus, date('Y-m-d H:i:s')];
        foreach ($extra as $col => $val) {
            if (in_array($col, ['gateway_payment_id', 'payment_mode', 'transaction_id', 'failure_reason', 'paid_at', 'donor_email', 'donor_mobile'], true)) {
                $sets[] = "$col = ?";
                $vals[] = $val;
            }
        }
        $vals[] = $id;
        $vals[] = $old;
        $upd = $pdo->prepare("UPDATE custom_donations SET " . implode(', ', $sets) . " WHERE id = ? AND status = ?");
        $upd->execute($vals);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            return false;
        }

        $delta = 0.0;
        if ($old !== 'approved' && $newStatus === 'approved') $delta = (float)$don['amount'];
        if ($old === 'approved' && $newStatus !== 'approved') $delta = -(float)$don['amount'];

        if ($delta != 0.0) {
            if (!empty($don['user_id'])) {
                $pdo->prepare("UPDATE custom_user_profiles SET total_donated = COALESCE(total_donated, 0) + ? WHERE user_id = ?")
                    ->execute([$delta, (int)$don['user_id']]);
                if ($delta > 0) {
                    $pdo->prepare("UPDATE custom_user_profiles SET status = 'fully_verified' WHERE user_id = ?")
                        ->execute([(int)$don['user_id']]);
                }
            }
            if (!empty($don['cause_id'])) {
                $pdo->prepare("UPDATE custom_causes SET raised_amount = COALESCE(raised_amount, 0) + ? WHERE id = ?")
                    ->execute([$delta, (int)$don['cause_id']]);
            }
        }

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('donation_set_status: ' . $e->getMessage());
        return false;
    }
}

/**
 * Record a Razorpay payment entity (from verify.php or the webhook).
 * Returns the donation row (after update) or null.
 */
function rzp_record_payment(PDO $pdo, array $payment): ?array
{
    $paymentId = (string)($payment['id'] ?? '');
    $orderId   = (string)($payment['order_id'] ?? '');
    $status    = (string)($payment['status'] ?? '');
    $paise     = (int)($payment['amount'] ?? 0);
    if ($paymentId === '') return null;

    $find = $pdo->prepare("SELECT * FROM custom_donations WHERE gateway_order_id = ? AND gateway_order_id <> '' LIMIT 1");
    $find->execute([$orderId]);
    $don = $orderId !== '' ? $find->fetch() : false;

    if (!$don) {
        $byPay = $pdo->prepare("SELECT * FROM custom_donations WHERE gateway_payment_id = ? LIMIT 1");
        $byPay->execute([$paymentId]);
        $don = $byPay->fetch();
    }

    // Payment that did not start on our donate form (e.g. Razorpay subscription
    // button or payment link): create a donation record for it.
    if (!$don) {
        if ($status !== 'captured') return null;
        $notes = is_array($payment['notes'] ?? null) ? $payment['notes'] : [];
        try {
            $ins = $pdo->prepare("INSERT INTO custom_donations
                (donor_name, donor_email, donor_mobile, amount, transaction_id, status, payment_method,
                 gateway_order_id, gateway_payment_id, receipt_token, created_at)
                VALUES (?, ?, ?, ?, ?, 'created', 'razorpay', ?, ?, ?, ?)");
            $ins->execute([
                mb_substr((string)($notes['name'] ?? $notes['donor_name'] ?? 'Online Donor'), 0, 150),
                mb_substr((string)($payment['email'] ?? ''), 0, 150),
                mb_substr((string)($payment['contact'] ?? ''), 0, 30),
                $paise / 100,
                $paymentId,
                $orderId !== '' ? $orderId : null,
                $paymentId,
                bin2hex(random_bytes(16)),
                date('Y-m-d H:i:s'),
            ]);
        } catch (PDOException $e) {
            // Unique index on gateway_payment_id: another request inserted it first.
        }
        $byPay = $pdo->prepare("SELECT * FROM custom_donations WHERE gateway_payment_id = ? LIMIT 1");
        $byPay->execute([$paymentId]);
        $don = $byPay->fetch();
        if (!$don) return null;
    }

    $id = (int)$don['id'];
    $mode = mb_substr((string)($payment['method'] ?? ''), 0, 30);

    if ($status === 'captured') {
        $expected = (int)round(((float)$don['amount']) * 100);
        if ($paise !== $expected || strtoupper((string)($payment['currency'] ?? 'INR')) !== 'INR') {
            donation_set_status($pdo, $id, 'review', [
                'gateway_payment_id' => $paymentId,
                'transaction_id'     => $paymentId,
                'failure_reason'     => "Amount mismatch: paid ₹" . ($paise / 100) . ", expected ₹" . ($expected / 100),
            ]);
        } else {
            donation_set_status($pdo, $id, 'approved', [
                'gateway_payment_id' => $paymentId,
                'transaction_id'     => $paymentId,
                'payment_mode'       => $mode,
                'paid_at'            => date('Y-m-d H:i:s'),
                'failure_reason'     => '',
            ]);
        }
    } elseif ($status === 'refunded' || ((int)($payment['amount_refunded'] ?? 0) >= $paise && $paise > 0)) {
        donation_set_status($pdo, $id, 'refunded', ['failure_reason' => 'Refunded on Razorpay']);
    } elseif ($status === 'failed') {
        // A failed attempt must not override a payment that already succeeded.
        if ($don['status'] === 'created') {
            donation_set_status($pdo, $id, 'failed', [
                'gateway_payment_id' => $paymentId,
                'failure_reason'     => mb_substr((string)($payment['error_description'] ?? 'Payment failed'), 0, 250),
            ]);
        }
    } elseif ($status === 'authorized') {
        // Waiting for capture (auto-capture usually takes seconds); webhook will finish it.
        if ($don['status'] === 'created' && empty($don['gateway_payment_id'])) {
            $pdo->prepare("UPDATE custom_donations SET gateway_payment_id = ?, payment_mode = ?, updated_at = ? WHERE id = ? AND status = 'created'")
                ->execute([$paymentId, $mode, date('Y-m-d H:i:s'), $id]);
        }
    }

    $sel = $pdo->prepare("SELECT * FROM custom_donations WHERE id = ?");
    $sel->execute([$id]);
    return $sel->fetch() ?: null;
}

/* ------------------------------------------------------------------ */
/* Small request helpers                                              */
/* ------------------------------------------------------------------ */

function pay_csrf_token(): string
{
    if (session_status() === PHP_SESSION_NONE) @session_start();
    if (empty($_SESSION['pay_csrf'])) {
        $_SESSION['pay_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['pay_csrf'];
}

function pay_csrf_check(?string $token): bool
{
    if (session_status() === PHP_SESSION_NONE) @session_start();
    return !empty($_SESSION['pay_csrf']) && is_string($token) && hash_equals($_SESSION['pay_csrf'], $token);
}

function pay_json(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data);
    exit;
}
