<?php
/*
 * Razorpay payment helpers for Al-Miftah.
 * Every online payment is stored in custom_donations and linked to the member (user_id),
 * so the member's profile, the referral tree and the admin panel all read the same data.
 */
require_once __DIR__ . '/config_loader.php';

const ALM_PAID_STATUSES = ['paid', 'approved'];   // 'paid' = Razorpay verified, 'approved' = admin-approved manual proof
const ALM_MIN_AMOUNT = 1;
const ALM_MAX_AMOUNT = 500000;

function rzp_cfg(): array {
    return almiftah_config()['razorpay'] ?? [];
}

// Mock mode = fake checkout for local testing. Never active on the live domain.
function rzp_is_mock(): bool {
    return !empty(rzp_cfg()['mock']) && almiftah_is_local();
}

function rzp_ready(): bool {
    $c = rzp_cfg();
    return rzp_is_mock() || (!empty($c['key_id']) && !empty($c['key_secret']));
}

function rzp_monthly_enabled(): bool {
    return rzp_is_mock() || !empty(rzp_cfg()['monthly_plan_id']);
}

function rzp_secret(): string {
    return rzp_is_mock() ? 'mock_local_secret' : (string)(rzp_cfg()['key_secret'] ?? '');
}

function rzp_public_key(): string {
    return rzp_is_mock() ? 'rzp_mock_local' : (string)(rzp_cfg()['key_id'] ?? '');
}

/** Call the Razorpay REST API. Returns decoded array; throws RuntimeException on failure. */
function rzp_api(string $method, string $path, ?array $payload = null): array {
    $c = rzp_cfg();
    $ch = curl_init('https://api.razorpay.com/v1/' . ltrim($path, '/'));
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => $c['key_id'] . ':' . $c['key_secret'],
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    ];
    if ($payload !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload);
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($body === false) {
        throw new RuntimeException('Razorpay connection error: ' . $err);
    }
    $data = json_decode($body, true) ?: [];
    if ($code >= 400) {
        $msg = $data['error']['description'] ?? ('HTTP ' . $code);
        throw new RuntimeException('Razorpay: ' . $msg);
    }
    return $data;
}

/* ---------------- CSRF ---------------- */
function alm_csrf_token(): string {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function alm_csrf_ok(?string $token): bool {
    if (session_status() === PHP_SESSION_NONE) session_start();
    return !empty($_SESSION['csrf_token']) && is_string($token) && hash_equals($_SESSION['csrf_token'], $token);
}

function alm_json(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

function alm_now(): string {
    return date('Y-m-d H:i:s');
}

/* ---------------- Totals ---------------- */

/** Recalculate a member's total from the payments table (never "+=" so it cannot double count). */
function alm_recalc_user_total(PDO $pdo, $user_id): void {
    if (empty($user_id)) return;
    $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM custom_donations WHERE user_id = ? AND status IN ('paid','approved')");
    $st->execute([(int)$user_id]);
    $total = (float)$st->fetchColumn();
    $pdo->prepare("UPDATE custom_user_profiles SET total_donated = ? WHERE user_id = ?")->execute([$total, (int)$user_id]);
}

/**
 * Mark one donation row as paid. Idempotent: returns true only the first time.
 * Used by both the browser verify step and the webhook — whichever arrives first wins.
 */
function alm_mark_donation_paid(PDO $pdo, int $donation_id, string $payment_id, ?string $method = null): bool {
    $upd = $pdo->prepare("UPDATE custom_donations
        SET status = 'paid', razorpay_payment_id = ?, payment_method = ?, paid_at = ?
        WHERE id = ? AND status <> 'paid'");
    try {
        $upd->execute([$payment_id, $method, alm_now(), $donation_id]);
    } catch (PDOException $e) {
        // Unique index on razorpay_payment_id: this payment is already recorded on another row
        error_log('alm_mark_donation_paid duplicate: ' . $e->getMessage());
        return false;
    }
    if ($upd->rowCount() === 0) return false;

    $row = $pdo->prepare("SELECT user_id, cause_id, amount FROM custom_donations WHERE id = ?");
    $row->execute([$donation_id]);
    $d = $row->fetch();
    if ($d) {
        alm_recalc_user_total($pdo, $d['user_id']);
        if (!empty($d['cause_id'])) {
            $pdo->prepare("UPDATE custom_causes SET raised_amount = raised_amount + ? WHERE id = ?")
                ->execute([(float)$d['amount'], (int)$d['cause_id']]);
        }
    }
    alm_send_receipt($pdo, $donation_id);
    return true;
}

function alm_mark_donation_failed(PDO $pdo, int $donation_id): void {
    $pdo->prepare("UPDATE custom_donations SET status = 'failed' WHERE id = ? AND status = 'created'")->execute([$donation_id]);
}

function alm_find_by_order(PDO $pdo, string $order_id) {
    $st = $pdo->prepare("SELECT * FROM custom_donations WHERE razorpay_order_id = ? ORDER BY id ASC LIMIT 1");
    $st->execute([$order_id]);
    return $st->fetch();
}

function alm_payment_exists(PDO $pdo, string $payment_id): bool {
    $st = $pdo->prepare("SELECT 1 FROM custom_donations WHERE razorpay_payment_id = ?");
    $st->execute([$payment_id]);
    return (bool)$st->fetchColumn();
}

/**
 * Record one charge of a monthly subscription. The first charge fills the 'created' row made at checkout,
 * every later month adds a new row for the same member.
 */
function alm_record_subscription_charge(PDO $pdo, string $subscription_id, string $payment_id, float $amount, ?string $method): bool {
    if (alm_payment_exists($pdo, $payment_id)) return false;

    $st = $pdo->prepare("SELECT * FROM custom_donations WHERE razorpay_subscription_id = ? ORDER BY id ASC");
    $st->execute([$subscription_id]);
    $rows = $st->fetchAll();
    if (!$rows) return false; // unknown subscription (e.g. created by the old button) — not linked to a member

    foreach ($rows as $r) {
        if ($r['status'] === 'created' && empty($r['razorpay_payment_id'])) {
            return alm_mark_donation_paid($pdo, (int)$r['id'], $payment_id, $method);
        }
    }
    $first = $rows[0];
    try {
        $ins = $pdo->prepare("INSERT INTO custom_donations
            (user_id, donor_name, donor_email, donor_mobile, cause_id, amount, transaction_id, status, source,
             razorpay_subscription_id, razorpay_payment_id, payment_method, plan_type, paid_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'paid', 'razorpay', ?, ?, ?, 'monthly', ?)");
        $ins->execute([$first['user_id'], $first['donor_name'], $first['donor_email'], $first['donor_mobile'],
            $first['cause_id'], $amount, $payment_id, $subscription_id, $payment_id, $method, alm_now()]);
        $new_id = (int)$pdo->lastInsertId();
    } catch (PDOException $e) {
        return false; // already recorded by a parallel request
    }
    alm_recalc_user_total($pdo, $first['user_id']);
    alm_send_receipt($pdo, $new_id);
    return true;
}


/* ---------------- Donation receipt email ---------------- */

/**
 * Email a receipt to the donor after a successful payment. Never throws:
 * a mail problem must not undo or block a recorded payment.
 * On localhost the email is written to admin-panel/data/mail-outbox/ instead of being sent.
 */
function alm_send_receipt(PDO $pdo, int $donation_id): void {
    try {
        $st = $pdo->prepare("SELECT d.*, c.title AS cause_title, u.email AS user_email
            FROM custom_donations d
            LEFT JOIN custom_causes c ON c.id = d.cause_id
            LEFT JOIN custom_users u ON u.id = d.user_id
            WHERE d.id = ?");
        $st->execute([$donation_id]);
        $d = $st->fetch();
        if (!$d) return;
        $to = trim((string)($d['donor_email'] ?: $d['user_email']));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return;

        $mail_cfg = almiftah_config()['mail'] ?? [];
        if (isset($mail_cfg['enabled']) && !$mail_cfg['enabled']) return;
        $from = filter_var($mail_cfg['from'] ?? '', FILTER_VALIDATE_EMAIL) ?: 'noreply@al-miftah.org';
        $reply = filter_var($mail_cfg['reply_to'] ?? '', FILTER_VALIDATE_EMAIL) ?: 'info@al-miftah.org';

        $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $name = preg_replace('/[\r\n]+/', ' ', (string)($d['donor_name'] ?: 'Donor'));
        $amount = number_format((float)$d['amount'], 2);
        $monthly = ($d['plan_type'] ?? '') === 'monthly';
        $date = date('d M Y, h:i A', strtotime($d['paid_at'] ?: 'now'));
        $receipt_no = 'ALM-' . date('Y', strtotime($d['paid_at'] ?: 'now')) . '-' . str_pad((string)$d['id'], 6, '0', STR_PAD_LEFT);

        $rows = [
            'Receipt No.' => $receipt_no,
            'Donor'       => $name,
            'Amount'      => '₹' . $amount . ($monthly ? ' (Monthly)' : ''),
            'Payment ID'  => $d['razorpay_payment_id'],
            'Method'      => $d['payment_method'] ? strtoupper($d['payment_method']) : 'Online',
            'Date'        => $date,
        ];
        if (!empty($d['cause_title'])) $rows['Cause'] = $d['cause_title'];
        $tr = '';
        foreach ($rows as $k => $v) {
            $tr .= '<tr><td style="padding:9px 0;color:#6b7a70;font-size:14px;width:40%;">' . $e($k) . '</td>'
                 . '<td style="padding:9px 0;color:#122f2a;font-size:14px;font-weight:600;">' . $e($v) . '</td></tr>';
        }

        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;background:#f0faf4;font-family:Arial,Helvetica,sans-serif;">'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#f0faf4;padding:28px 12px;"><tr><td align="center">'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #d8f3dc;">'
            . '<tr><td style="background:#1B6B3A;padding:22px 26px;color:#ffffff;">'
            . '<div style="font-size:20px;font-weight:bold;">Al-Miftah Educational &amp; Social Charitable Trust</div>'
            . '<div style="font-size:13px;opacity:.85;margin-top:4px;">Donation Receipt</div></td></tr>'
            . '<tr><td style="padding:26px;">'
            . '<p style="margin:0 0 6px;font-size:16px;color:#122f2a;">Assalamu Alaikum ' . $e($name) . ',</p>'
            . '<p style="margin:0 0 18px;font-size:14px;color:#4a5a50;line-height:1.6;">JazakAllah Khair! Aapka donation successfully mil gaya hai. '
            . 'Aapka yeh taawun gareeb bachchon ki taleem me kaam aayega.</p>'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #e6efe9;border-bottom:1px solid #e6efe9;margin-bottom:18px;">' . $tr . '</table>'
            . ($monthly ? '<p style="margin:0 0 14px;font-size:13px;color:#4a5a50;">Yeh monthly auto-debit hai. Har mahine payment hone par aapko naya receipt milega. Band karne ke liye ' . $e($reply) . ' par likhein.</p>' : '')
            . '<p style="margin:0;font-size:12.5px;color:#8a9a90;line-height:1.6;">Yeh ek computer-generated receipt hai. Kisi bhi sawal ke liye is email ka reply karein ya ' . $e($reply) . ' par likhein.</p>'
            . '</td></tr>'
            . '<tr><td style="background:#f7fbf8;padding:16px 26px;font-size:12px;color:#8a9a90;">Ranipur, Haidergarh, Barabanki, Uttar Pradesh, India - 225124 &middot; al-miftah.org</td></tr>'
            . '</table></td></tr></table></body></html>';

        $subject = 'Donation Receipt ' . $receipt_no . ' - ₹' . $amount . ' | Al-Miftah';

        if (almiftah_is_local()) {
            $dir = __DIR__ . '/data/mail-outbox';
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            @file_put_contents($dir . '/' . $receipt_no . '.html', "<!-- To: $to | Subject: $subject -->\n" . $html);
            return;
        }

        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'From: Al-Miftah Educational Trust <' . $from . '>',
            'Reply-To: ' . $reply,
        ];
        $encoded_subject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        if (!@mail($to, $encoded_subject, $html, implode("\r\n", $headers), '-f' . $from)) {
            error_log("alm_send_receipt: mail() failed for donation $donation_id");
        }
    } catch (Throwable $ex) {
        error_log('alm_send_receipt: ' . $ex->getMessage());
    }
}

/* ---------------- Referral tree data ---------------- */

/**
 * Paid summary per member: [user_id => ['paid_total'=>, 'paid_count'=>, 'last_paid'=>]]
 */
function alm_paid_summary(PDO $pdo): array {
    $rows = $pdo->query("SELECT user_id, SUM(amount) AS paid_total, COUNT(*) AS paid_count,
            MAX(COALESCE(paid_at, created_at)) AS last_paid
        FROM custom_donations
        WHERE user_id IS NOT NULL AND status IN ('paid','approved')
        GROUP BY user_id")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['user_id']] = [
            'paid_total' => (float)$r['paid_total'],
            'paid_count' => (int)$r['paid_count'],
            'last_paid'  => $r['last_paid'],
        ];
    }
    return $out;
}

/**
 * Build the downline tree of $root_id (all levels) with paid info on every node,
 * plus team stats. Safe against bad data loops (A refers B refers A).
 */
function alm_build_referral_tree(PDO $pdo, int $root_id): array {
    $profiles = $pdo->query("SELECT p.user_id, p.full_name, p.referral_code, p.referred_by, p.joined_at, p.status, u.username
        FROM custom_user_profiles p LEFT JOIN custom_users u ON u.id = p.user_id")->fetchAll();
    $paid = alm_paid_summary($pdo);

    $nodes = [];
    $children_of = [];
    foreach ($profiles as $p) {
        $id = (int)$p['user_id'];
        $ps = $paid[$id] ?? null;
        $nodes[$id] = [
            'id'         => $id,
            'name'       => $p['full_name'] ?: ($p['username'] ?: 'Member #' . $id),
            'code'       => $p['referral_code'] ?? '',
            'joinDate'   => $p['joined_at'] ? substr($p['joined_at'], 0, 10) : '',
            'status'     => $p['status'] ?: 'registered',
            'paid'       => $ps !== null,
            'paidTotal'  => $ps['paid_total'] ?? 0,
            'paidCount'  => $ps['paid_count'] ?? 0,
            'lastPaid'   => $ps ? substr((string)$ps['last_paid'], 0, 10) : null,
        ];
        if (!empty($p['referred_by'])) {
            $children_of[(int)$p['referred_by']][] = $id;
        }
    }

    $stats = ['members' => 0, 'paid_members' => 0, 'team_total' => 0.0, 'direct' => 0, 'direct_paid' => 0, 'levels' => 0];
    $seen = [];
    $build = function (int $id, int $level) use (&$build, &$nodes, &$children_of, &$stats, &$seen) {
        $seen[$id] = true;
        $node = $nodes[$id] ?? ['id' => $id, 'name' => 'Member #' . $id, 'code' => '', 'joinDate' => '', 'status' => '', 'paid' => false, 'paidTotal' => 0, 'paidCount' => 0, 'lastPaid' => null];
        $node['level'] = $level;
        $node['children'] = [];
        $node['teamSize'] = 0;
        $node['teamPaid'] = 0;
        foreach ($children_of[$id] ?? [] as $cid) {
            if (isset($seen[$cid])) continue;
            $child = $build($cid, $level + 1);
            $stats['members']++;
            if ($child['paid']) { $stats['paid_members']++; $stats['team_total'] += $child['paidTotal']; }
            if ($level === 0) { $stats['direct']++; if ($child['paid']) $stats['direct_paid']++; }
            $stats['levels'] = max($stats['levels'], $level + 1);
            $node['teamSize'] += 1 + $child['teamSize'];
            $node['teamPaid'] += ($child['paid'] ? 1 : 0) + $child['teamPaid'];
            $node['children'][] = $child;
        }
        return $node;
    };
    $tree = $build($root_id, 0);
    return ['tree' => $tree, 'stats' => $stats];
}
