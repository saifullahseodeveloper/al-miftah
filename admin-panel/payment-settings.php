<?php
session_start();
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: login.php");
    exit();
}
require_once 'payments.php';

$flash = '';
$flash_err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_payment_settings'])) {
    if (!pay_csrf_check($_POST['csrf'] ?? null)) {
        $flash_err = 'Session expire ho gaya. Dobara save karein.';
    } else {
        $cur = rzp_settings($pdo);
        $keyId  = trim($_POST['rzp_key_id'] ?? '');
        $secret = trim($_POST['rzp_key_secret'] ?? '');
        $whsec  = trim($_POST['rzp_webhook_secret'] ?? '');
        $min    = max(1, (int)($_POST['rzp_min_amount'] ?? 10));
        $max    = max($min, (int)($_POST['rzp_max_amount'] ?? 500000));
        $enable = isset($_POST['rzp_enabled']) ? '1' : '0';

        if ($keyId !== '' && !preg_match('/^rzp_(test|live)_[A-Za-z0-9]+$/', $keyId)) {
            $flash_err = 'Key ID "rzp_test_..." ya "rzp_live_..." se shuru hona chahiye.';
        } elseif ($secret !== '' && !preg_match('/^[A-Za-z0-9]{10,64}$/', $secret)) {
            $flash_err = 'Key Secret ka format sahi nahi lag raha.';
        } else {
            $save = [
                'rzp_key_id'     => $keyId,
                'rzp_min_amount' => $min,
                'rzp_max_amount' => $max,
            ];
            // Secrets are never shown back; empty field = keep the saved one
            if ($secret !== '') $save['rzp_key_secret'] = $secret;
            if ($whsec !== '')  $save['rzp_webhook_secret'] = $whsec;
            if (isset($_POST['clear_secrets'])) {
                $save['rzp_key_secret'] = '';
                $save['rzp_webhook_secret'] = '';
            }

            $finalSecret = $save['rzp_key_secret'] ?? $cur['rzp_key_secret'];
            if ($enable === '1' && ($keyId === '' || $finalSecret === '')) {
                $enable = '0';
                $flash_err = 'Online payment ON karne ke liye Key ID aur Key Secret dono zaroori hain.';
            }
            $save['rzp_enabled'] = $enable;
            rzp_save_settings($pdo, $save);
            if ($flash_err === '') $flash = 'Payment settings save ho gayi hain.';
        }
    }
}

$cfg = rzp_settings($pdo);
$csrf = pay_csrf_token();
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'al-miftah.org');
$webhook_url = $base . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/\\') . '/payment/webhook.php';

$last_event = null;
try {
    $last_event = $pdo->query("SELECT event_type, received_at FROM custom_payment_events ORDER BY id DESC LIMIT 1")->fetch();
} catch (Throwable $e) {}

function mask_secret($s) {
    return $s === '' ? 'Not set' : str_repeat('•', 8) . substr($s, -4);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Settings - Admin CMS</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --primary: #1B6B3A; --sidebar-bg: #111827; --sidebar-hover: #1f2937; --text-main: #f9fafb; --text-muted: #9ca3af; --bg-body: #f0faf4; }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', sans-serif; }
        body { display: flex; min-height: 100vh; background-color: var(--bg-body); }
        .sidebar { width: 260px; background-color: var(--sidebar-bg); color: var(--text-main); display: flex; flex-direction: column; flex-shrink: 0; }
        .sidebar-header { padding: 20px; font-size: 20px; font-weight: 700; text-align: center; border-bottom: 1px solid var(--sidebar-hover); display: flex; align-items: center; justify-content: center; gap: 10px; }
        .sidebar-header i { color: #52b788; }
        .nav-links { flex-grow: 1; padding: 20px 0; list-style: none; }
        .nav-links li { padding: 4px 15px; }
        .nav-links a { display: flex; align-items: center; gap: 12px; color: var(--text-muted); text-decoration: none; padding: 10px 16px; border-radius: 8px; font-size: 14.5px; transition: all 0.2s; }
        .nav-links a:hover, .nav-links a.active { background-color: var(--sidebar-hover); color: var(--text-main); }
        .nav-links a.active i { color: #52b788; }
        .logout-btn { margin: 20px; padding: 12px; background-color: rgba(239, 68, 68, 0.1); color: #ef4444; text-align: center; border-radius: 8px; text-decoration: none; font-weight: 600; display: block; }
        .main-content { flex-grow: 1; display: flex; flex-direction: column; }
        .header { background: #fff; padding: 20px 40px; box-shadow: 0 1px 3px rgba(0,0,0,0.06); display: flex; justify-content: space-between; align-items: center; }
        .container { padding: 30px 40px; max-width: 860px; }
        .card { background: #fff; border-radius: 14px; padding: 28px 30px; box-shadow: 0 4px 15px rgba(0,0,0,0.04); border: 1.5px solid #d8f3dc; margin-bottom: 22px; }
        .card h3 { font-size: 16px; color: #122f2a; margin-bottom: 16px; display: flex; align-items: center; gap: 8px; }
        .lbl { display: block; font-size: 13px; font-weight: 700; color: #122f2a; margin-bottom: 6px; }
        .hint { font-size: 12px; color: #6b7280; margin: -12px 0 16px; }
        .ctrl { width: 100%; padding: 12px 14px; border: 1.5px solid #dcdcdc; border-radius: 8px; font-size: 14px; outline: none; margin-bottom: 18px; }
        .ctrl:focus { border-color: #1B6B3A; }
        .row2 { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
        .btn { background: #1B6B3A; color: #fff; border: none; padding: 12px 26px; border-radius: 8px; font-weight: 700; font-size: 14px; cursor: pointer; }
        .pill { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; border-radius: 20px; font-size: 12px; font-weight: 800; }
        .pill.on { background: #dcfce7; color: #15803d; } .pill.off { background: #fee2e2; color: #b91c1c; } .pill.test { background: #fef3c7; color: #b45309; }
        .copy { display: flex; gap: 8px; }
        .copy input { flex: 1; margin: 0; font-family: monospace; background: #f9fafb; }
        .copy button { background: #111827; color: #fff; border: none; border-radius: 8px; padding: 0 16px; font-weight: 700; cursor: pointer; }
        ol.steps { padding-left: 20px; font-size: 13.5px; color: #374151; line-height: 1.9; }
        ol.steps code { background: #f3f4f6; padding: 1px 6px; border-radius: 4px; font-size: 12.5px; }
        .flash { padding: 12px 18px; border-radius: 8px; margin-bottom: 20px; font-weight: 700; }
        .flash.ok { background: #dcfce7; color: #166534; } .flash.err { background: #fee2e2; color: #991b1b; }
    </style>
</head>
<body>
    <?php include 'sidebar.php'; ?>

    <div class="main-content">
        <div class="header">
            <h2 style="font-size:22px; color:#122f2a;">💳 Online Payment (Razorpay) Settings</h2>
            <div style="font-size:14px; font-weight:600; color:#1B6B3A;"><i class="fa-solid fa-user-shield"></i> Admin Panel</div>
        </div>

        <div class="container">
            <?php if ($flash): ?><div class="flash ok"><?= htmlspecialchars($flash) ?></div><?php endif; ?>
            <?php if ($flash_err): ?><div class="flash err"><?= htmlspecialchars($flash_err) ?></div><?php endif; ?>

            <div class="card">
                <h3><i class="fa-solid fa-signal"></i> Status</h3>
                <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                    <?php if (rzp_is_ready($cfg)): ?>
                        <span class="pill on"><i class="fa-solid fa-circle-check"></i> Online payment ON</span>
                        <?php if (rzp_is_test_mode($cfg)): ?>
                            <span class="pill test"><i class="fa-solid fa-flask"></i> TEST MODE</span>
                        <?php else: ?>
                            <span class="pill on"><i class="fa-solid fa-bolt"></i> LIVE MODE</span>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="pill off"><i class="fa-solid fa-circle-xmark"></i> Online payment OFF</span>
                    <?php endif; ?>
                    <span class="pill <?= $cfg['rzp_webhook_secret'] !== '' ? 'on' : 'off' ?>">
                        <i class="fa-solid fa-satellite-dish"></i> Webhook <?= $cfg['rzp_webhook_secret'] !== '' ? 'secret set' : 'secret missing' ?>
                    </span>
                    <?php if ($last_event): ?>
                        <span style="font-size:12.5px; color:#6b7280;">Last webhook: <?= htmlspecialchars($last_event['event_type']) ?> — <?= htmlspecialchars($last_event['received_at']) ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <form method="POST" class="card" autocomplete="off">
                <h3><i class="fa-solid fa-key"></i> API Keys</h3>
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">

                <label class="lbl">Key ID</label>
                <input type="text" name="rzp_key_id" class="ctrl" value="<?= htmlspecialchars($cfg['rzp_key_id']) ?>" placeholder="rzp_live_XXXXXXXXXXXX">
                <p class="hint">Razorpay Dashboard → Account &amp; Settings → API Keys. Pehle <b>rzp_test_</b> key se check karein, phir <b>rzp_live_</b> lagayein.</p>

                <label class="lbl">Key Secret <span style="font-weight:500; color:#6b7280;">(saved: <?= htmlspecialchars(mask_secret($cfg['rzp_key_secret'])) ?>)</span></label>
                <input type="password" name="rzp_key_secret" class="ctrl" value="" placeholder="Naya secret daalein — khaali chhodein to purana rahega">

                <label class="lbl">Webhook Secret <span style="font-weight:500; color:#6b7280;">(saved: <?= htmlspecialchars(mask_secret($cfg['rzp_webhook_secret'])) ?>)</span></label>
                <input type="password" name="rzp_webhook_secret" class="ctrl" value="" placeholder="Wahi secret jo Razorpay webhook mein daala">

                <div class="row2">
                    <div>
                        <label class="lbl">Minimum Amount (₹)</label>
                        <input type="number" name="rzp_min_amount" min="1" class="ctrl" value="<?= (int)$cfg['rzp_min_amount'] ?>">
                    </div>
                    <div>
                        <label class="lbl">Maximum Amount (₹)</label>
                        <input type="number" name="rzp_max_amount" min="1" class="ctrl" value="<?= (int)$cfg['rzp_max_amount'] ?>">
                    </div>
                </div>

                <label style="display:flex; align-items:center; gap:10px; font-weight:700; color:#1b4332; cursor:pointer; margin-bottom:10px;">
                    <input type="checkbox" name="rzp_enabled" value="1" <?= $cfg['rzp_enabled'] === '1' ? 'checked' : '' ?> style="width:18px; height:18px;">
                    Donate page par online payment ON karein
                </label>
                <label style="display:flex; align-items:center; gap:10px; font-size:13px; color:#991b1b; cursor:pointer; margin-bottom:20px;">
                    <input type="checkbox" name="clear_secrets" value="1" style="width:16px; height:16px;">
                    Saved secrets hata dein
                </label>

                <button type="submit" name="save_payment_settings" value="1" class="btn"><i class="fa-solid fa-floppy-disk"></i> Save Settings</button>
            </form>

            <div class="card">
                <h3><i class="fa-solid fa-satellite-dish"></i> Webhook Setup (zaroori)</h3>
                <p style="font-size:13.5px; color:#374151; margin-bottom:14px;">Webhook se har payment Razorpay ki taraf se confirm hoti hai — chahe donor payment ke baad browser band kar de.</p>
                <label class="lbl">Webhook URL</label>
                <div class="copy" style="margin-bottom:16px;">
                    <input type="text" readonly value="<?= htmlspecialchars($webhook_url) ?>" id="whUrl" class="ctrl">
                    <button type="button" onclick="navigator.clipboard.writeText(document.getElementById('whUrl').value); this.textContent='Copied';">Copy</button>
                </div>
                <ol class="steps">
                    <li>Razorpay Dashboard → <b>Account &amp; Settings → Webhooks → Add New Webhook</b></li>
                    <li>Webhook URL: upar wala URL paste karein</li>
                    <li>Secret: koi bhi mazboot password banayein, wahi upar "Webhook Secret" mein save karein</li>
                    <li>Active Events: <code>payment.captured</code> <code>payment.failed</code> <code>order.paid</code> <code>refund.processed</code></li>
                    <li>Save karein. Test mode aur Live mode ke webhooks alag-alag banane padte hain.</li>
                </ol>
            </div>
        </div>
    </div>
</body>
</html>
