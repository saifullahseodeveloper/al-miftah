<?php
// Step 1 of online donation: create a Razorpay order (or monthly subscription) on the server,
// store it in custom_donations with the member's user_id, and return checkout details to the browser.
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/admin-panel/db.php';
require_once __DIR__ . '/admin-panel/payments_lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    alm_json(['ok' => false, 'error' => 'Method not allowed'], 405);
}
if (!alm_csrf_ok($_POST['csrf'] ?? null)) {
    alm_json(['ok' => false, 'error' => 'Session expire ho gaya. Page refresh karke dobara try karein.'], 403);
}
if (!rzp_ready()) {
    alm_json(['ok' => false, 'error' => 'Online payment abhi setup nahi hai. UPI / Bank transfer use karein.'], 503);
}

// Simple abuse limit: max 15 checkout attempts per browser session per hour
$now = time();
$_SESSION['pay_attempts'] = array_values(array_filter($_SESSION['pay_attempts'] ?? [], fn($t) => $t > $now - 3600));
if (count($_SESSION['pay_attempts']) >= 15) {
    alm_json(['ok' => false, 'error' => 'Bahut zyada attempts. Thodi der baad try karein.'], 429);
}
$_SESSION['pay_attempts'][] = $now;

$plan = ($_POST['plan'] ?? 'one_time') === 'monthly' ? 'monthly' : 'one_time';
if ($plan === 'monthly' && !rzp_monthly_enabled()) {
    $plan = 'one_time';
}

$amount = (int)round((float)($_POST['amount'] ?? 0));
$cause_id = !empty($_POST['cause_id']) ? (int)$_POST['cause_id'] : null;
if ($cause_id) {
    $chk = $pdo->prepare("SELECT id FROM custom_causes WHERE id = ?");
    $chk->execute([$cause_id]);
    if (!$chk->fetchColumn()) $cause_id = null;
}

// Who is paying? Logged-in member => linked to their account (this is what makes the tree work).
$user_id = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$name = trim((string)($_POST['name'] ?? ''));
$email = trim((string)($_POST['email'] ?? ''));
$mobile = preg_replace('/\D+/', '', (string)($_POST['mobile'] ?? ''));

if ($user_id) {
    $st = $pdo->prepare("SELECT u.email, p.full_name, p.mobile FROM custom_users u LEFT JOIN custom_user_profiles p ON p.user_id = u.id WHERE u.id = ?");
    $st->execute([$user_id]);
    if ($me = $st->fetch()) {
        $name = $me['full_name'] ?: $name;
        $email = $me['email'] ?: $email;
        $mobile = preg_replace('/\D+/', '', (string)($me['mobile'] ?: $mobile));
    }
} else {
    if ($name === '' || mb_strlen($name) > 150) {
        alm_json(['ok' => false, 'error' => 'Apna naam likhein.'], 422);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($mobile) < 10) {
        alm_json(['ok' => false, 'error' => 'Sahi email ya 10-digit mobile number likhein (receipt ke liye).'], 422);
    }
}
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
$mobile = substr($mobile, -12);

if ($plan === 'one_time' && ($amount < ALM_MIN_AMOUNT || $amount > ALM_MAX_AMOUNT)) {
    alm_json(['ok' => false, 'error' => 'Amount ₹' . ALM_MIN_AMOUNT . ' se ₹' . number_format(ALM_MAX_AMOUNT) . ' ke beech hona chahiye.'], 422);
}

// 1. Save the attempt first (status 'created')
$ins = $pdo->prepare("INSERT INTO custom_donations
    (user_id, donor_name, donor_email, donor_mobile, cause_id, amount, status, source, plan_type, created_at)
    VALUES (?, ?, ?, ?, ?, ?, 'created', 'razorpay', ?, ?)");
$ins->execute([$user_id, $name, $email, $mobile, $cause_id, max($amount, 0), $plan, alm_now()]);
$donation_id = (int)$pdo->lastInsertId();
$notes = ['donation_id' => (string)$donation_id, 'user_id' => (string)($user_id ?? ''), 'site' => 'al-miftah'];

$resp = [
    'ok'          => true,
    'mock'        => rzp_is_mock(),
    'key'         => rzp_public_key(),
    'donation_id' => $donation_id,
    'name'        => 'Al-Miftah Educational Trust',
    'description' => $plan === 'monthly' ? 'Monthly Donation' : 'Donation',
    'prefill'     => ['name' => $name, 'email' => $email, 'contact' => $mobile],
    'plan'        => $plan,
];

try {
    if ($plan === 'monthly') {
        if (rzp_is_mock()) {
            $sub = ['id' => 'sub_mock_' . bin2hex(random_bytes(6))];
            $amount = 30;
        } else {
            $plan_id = rzp_cfg()['monthly_plan_id'];
            $plan_info = rzp_api('GET', 'plans/' . rawurlencode($plan_id));
            $amount = (int)round(($plan_info['item']['amount'] ?? 0) / 100);
            $sub = rzp_api('POST', 'subscriptions', [
                'plan_id' => $plan_id, 'total_count' => 120, 'customer_notify' => 1, 'notes' => $notes,
            ]);
        }
        $pdo->prepare("UPDATE custom_donations SET razorpay_subscription_id = ?, amount = ? WHERE id = ?")
            ->execute([$sub['id'], $amount, $donation_id]);
        $resp['subscription_id'] = $sub['id'];
        $resp['amount'] = $amount * 100;
    } else {
        if (rzp_is_mock()) {
            $order = ['id' => 'order_mock_' . bin2hex(random_bytes(6))];
        } else {
            $order = rzp_api('POST', 'orders', [
                'amount' => $amount * 100, 'currency' => 'INR', 'receipt' => 'don_' . $donation_id, 'notes' => $notes,
            ]);
        }
        $pdo->prepare("UPDATE custom_donations SET razorpay_order_id = ? WHERE id = ?")->execute([$order['id'], $donation_id]);
        $resp['order_id'] = $order['id'];
        $resp['amount'] = $amount * 100;
    }
} catch (Throwable $e) {
    error_log('payment-create: ' . $e->getMessage());
    alm_mark_donation_failed($pdo, $donation_id);
    alm_json(['ok' => false, 'error' => 'Payment shuru nahi ho saka. Thodi der baad try karein ya UPI use karein.'], 502);
}

$resp['currency'] = 'INR';
if (rzp_is_mock()) {
    // Local testing only: give the fake checkout a payment id + valid signature
    $mock_pay = 'pay_mock_' . bin2hex(random_bytes(6));
    $resp['mock_payment_id'] = $mock_pay;
    $resp['mock_signature'] = isset($resp['order_id'])
        ? hash_hmac('sha256', $resp['order_id'] . '|' . $mock_pay, rzp_secret())
        : hash_hmac('sha256', $mock_pay . '|' . $resp['subscription_id'], rzp_secret());
}
alm_json($resp);
