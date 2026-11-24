<?php
session_start();
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: login.php");
    exit();
}
require_once 'payments.php';

$csrf = pay_csrf_token();

// Handle Approve / Reject (POST + CSRF; totals updated exactly once)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['id'])) {
    if (!pay_csrf_check($_POST['csrf'] ?? null)) {
        header("Location: donations.php?msg=csrf");
        exit();
    }
    $id = (int)$_POST['id'];
    $map = ['approve' => 'approved', 'reject' => 'rejected'];
    if (isset($map[$_POST['action']])) {
        donation_set_status($pdo, $id, $map[$_POST['action']]);
    }
    $back = isset($_POST['show']) ? '&show=' . urlencode($_POST['show']) : '';
    header("Location: donations.php?msg=updated" . $back);
    exit();
}

$show = $_GET['show'] ?? 'all';
$filters = [
    'all'      => "d.status NOT IN ('created', 'failed')",
    'online'   => "d.payment_method = 'razorpay' AND d.status NOT IN ('created', 'failed')",
    'manual'   => "COALESCE(d.payment_method, 'manual') <> 'razorpay'",
    'pending'  => "d.status IN ('pending', 'review')",
    'unpaid'   => "d.status IN ('created', 'failed')",
];
if (!isset($filters[$show])) $show = 'all';

$stmt = $pdo->query("
    SELECT d.*, c.title as cause_title
    FROM custom_donations d
    LEFT JOIN custom_causes c ON c.id = d.cause_id
    WHERE {$filters[$show]}
    ORDER BY d.created_at DESC, d.id DESC
    LIMIT 500
");
$donations = $stmt->fetchAll();

$summary = $pdo->query("
    SELECT
      COALESCE(SUM(CASE WHEN status = 'approved' THEN amount END), 0) AS raised,
      COALESCE(SUM(CASE WHEN status = 'approved' AND payment_method = 'razorpay' THEN amount END), 0) AS online,
      SUM(CASE WHEN status IN ('pending','review') THEN 1 ELSE 0 END) AS pending_count
    FROM custom_donations
")->fetch();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Donation Requests & Proofs - Admin CMS</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --primary: #1B6B3A; --sidebar-bg: #111827; --sidebar-hover: #1f2937; --text-main: #f9fafb; --text-muted: #9ca3af; --bg-body: #f0faf4; --card-bg: #ffffff; --text-dark: #122f2a; }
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
        .container { padding: 30px 40px; }
        .card { background: #fff; border-radius: 14px; box-shadow: 0 4px 15px rgba(0,0,0,0.04); border: 1.5px solid #d8f3dc; overflow: hidden; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th, td { padding: 14px 18px; text-align: left; }
        th { background: #1b4332; color: #74c69d; font-weight: 700; text-transform: uppercase; font-size: 12px; }
        td { border-bottom: 1px solid #e9f5ee; color: #374151; }
        .btn-act { padding: 5px 12px; border-radius: 6px; font-weight: 700; font-size: 12px; text-decoration: none; display: inline-block; }
        .btn-ok { background: #dcfce7; color: #16a34a; }
        .btn-nok { background: #fee2e2; color: #dc2626; }
        button.btn-act { border: none; cursor: pointer; font-family: inherit; }
        .stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 16px; margin-bottom: 20px; }
        .stat { background: #fff; border: 1.5px solid #d8f3dc; border-radius: 12px; padding: 16px 20px; }
        .stat span { display: block; font-size: 12px; color: #6b7280; font-weight: 700; text-transform: uppercase; }
        .stat strong { font-size: 24px; color: #1B6B3A; }
        .tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 16px; }
        .tabs a { padding: 8px 14px; border-radius: 20px; background: #fff; border: 1.5px solid #d8f3dc; color: #374151; text-decoration: none; font-size: 13px; font-weight: 600; }
        .tabs a.on { background: #1B6B3A; border-color: #1B6B3A; color: #fff; }
        .tag { display: inline-flex; align-items: center; gap: 5px; font-size: 11.5px; font-weight: 700; padding: 2px 8px; border-radius: 6px; margin-bottom: 3px; }
        .tag-rzp { background: #e0f2fe; color: #0369a1; } .tag-man { background: #f3f4f6; color: #374151; }
    </style>
</head>
<body>

    <aside class="sidebar">
        <div class="sidebar-header"><i class="fa-solid fa-leaf"></i> Al Miftah CMS</div>
        <ul class="nav-links">
            <li><a href="index.php"><i class="fa-solid fa-house"></i> Dashboard</a></li>
            <li><a href="users.php"><i class="fa-solid fa-users"></i> Users List</a></li>
            <li><a href="tree.php"><i class="fa-solid fa-sitemap"></i> Referral Tree</a></li>
            <li><a href="kyc.php"><i class="fa-solid fa-id-card"></i> KYC Approvals</a></li>
            <li><a href="donations.php" class="active"><i class="fa-solid fa-hand-holding-dollar"></i> Donations</a></li>
            <li><a href="sms-settings.php"><i class="fa-solid fa-mobile-screen"></i> SMS / OTP</a></li>
            <li><a href="payment-settings.php"><i class="fa-solid fa-credit-card"></i> Payment Settings</a></li>
            <li><a href="causes.php"><i class="fa-solid fa-hand-holding-heart"></i> Causes</a></li>
            <li><a href="events.php"><i class="fa-solid fa-calendar-days"></i> Events</a></li>
            <li><a href="blogs.php"><i class="fa-solid fa-newspaper"></i> Blogs</a></li>
            <li><a href="gallery.php"><i class="fa-solid fa-images"></i> Gallery</a></li>
            <li><a href="contacts.php"><i class="fa-solid fa-envelope"></i> Inquiries</a></li>
        </ul>
        <a href="logout.php" class="logout-btn"><i class="fa-solid fa-arrow-right-from-bracket"></i> Logout</a>
    </aside>

    <div class="main-content">
        <div class="header">
            <h2 style="font-size:22px; color:#122f2a;">💸 Donation Submissions & Verification</h2>
            <div style="font-size:14px; font-weight:600; color:#1B6B3A;"><i class="fa-solid fa-user-shield"></i> Admin Panel</div>
        </div>

        <div class="container">
            <?php if (($_GET['msg'] ?? '') === 'updated'): ?>
            <div style="background:#dcfce7; color:#166534; padding:12px 18px; border-radius:8px; margin-bottom:20px; font-weight:700;">
                Donation record successfully updated!
            </div>
            <?php elseif (($_GET['msg'] ?? '') === 'csrf'): ?>
            <div style="background:#fee2e2; color:#991b1b; padding:12px 18px; border-radius:8px; margin-bottom:20px; font-weight:700;">
                Session expire ho gaya. Dobara try karein.
            </div>
            <?php endif; ?>

            <div class="stats">
                <div class="stat"><span>Total Raised (approved)</span><strong>₹<?= number_format((float)$summary['raised']) ?></strong></div>
                <div class="stat"><span>Online via Razorpay</span><strong>₹<?= number_format((float)$summary['online']) ?></strong></div>
                <div class="stat"><span>Waiting for review</span><strong><?= (int)$summary['pending_count'] ?></strong></div>
            </div>

            <div class="tabs">
                <?php foreach (['all' => 'All', 'online' => 'Online (Razorpay)', 'manual' => 'UPI / Bank proofs', 'pending' => 'Needs review', 'unpaid' => 'Unpaid / Failed attempts'] as $k => $label): ?>
                    <a href="donations.php?show=<?= $k ?>" class="<?= $show === $k ? 'on' : '' ?>"><?= $label ?></a>
                <?php endforeach; ?>
            </div>

            <div class="card">
                <?php if (empty($donations)): ?>
                    <p style="padding:40px; text-align:center; color:#888;">Is list mein abhi koi donation nahi hai.</p>
                <?php else: ?>
                    <table>
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Donor Details</th>
                                <th>Cause / Purpose</th>
                                <th>Amount</th>
                                <th>Method / Txn ID</th>
                                <th>Receipt</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($donations as $d):
                                $online = ($d['payment_method'] ?? '') === 'razorpay';
                                $st = $d['status'];
                            ?>
                            <tr>
                                <td style="color:#666; font-size:13px;"><?= date('d M Y, h:i A', strtotime($d['paid_at'] ?: $d['created_at'])) ?></td>
                                <td>
                                    <strong><?= htmlspecialchars($d['donor_name'] ?: 'Anonymous') ?></strong><br>
                                    <small style="color:#666;"><?= htmlspecialchars($d['donor_mobile']) ?><?= $d['donor_email'] ? ' | ' . htmlspecialchars($d['donor_email']) : '' ?></small>
                                    <?php if (!empty($d['user_id'])): ?><br><a href="user-detail.php?user_id=<?= (int)$d['user_id'] ?>" style="font-size:12px; color:#1B6B3A;">Member #<?= (int)$d['user_id'] ?></a><?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars($d['cause_title'] ?: 'General Fund / Sadaqah') ?></td>
                                <td style="font-weight:800; font-size:16px; color:#1B6B3A;">₹<?= number_format((float)$d['amount']) ?></td>
                                <td>
                                    <?php if ($online): ?>
                                        <span class="tag tag-rzp"><i class="fa-solid fa-credit-card"></i> Razorpay<?= $d['payment_mode'] ? ' · ' . htmlspecialchars(strtoupper($d['payment_mode'])) : '' ?></span><br>
                                        <span style="font-family:monospace; font-size:12px;"><?= htmlspecialchars($d['gateway_payment_id'] ?: ($d['gateway_order_id'] ?? '—')) ?></span>
                                    <?php else: ?>
                                        <span class="tag tag-man"><i class="fa-solid fa-building-columns"></i> UPI / Bank</span><br>
                                        <span style="font-family:monospace; font-weight:bold; font-size:12.5px;"><?= htmlspecialchars($d['transaction_id'] ?: '—') ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($d['failure_reason'])): ?><br><small style="color:#b91c1c;"><?= htmlspecialchars($d['failure_reason']) ?></small><?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($d['proof_image'])): ?>
                                        <a href="../<?= htmlspecialchars($d['proof_image']) ?>" target="_blank" rel="noopener" style="color:#C8963E; font-weight:700;"><i class="fa-solid fa-image"></i> Screenshot</a>
                                    <?php elseif (!empty($d['receipt_token'])): ?>
                                        <a href="../donation-receipt.php?r=<?= htmlspecialchars($d['receipt_token']) ?>" target="_blank" rel="noopener" style="color:#1B6B3A; font-weight:700;"><i class="fa-solid fa-receipt"></i> Receipt</a>
                                    <?php else: ?>
                                        <span style="color:#aaa;">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php
                                    $badges = [
                                        'approved' => ['#dcfce7', '#16a34a', $online ? 'Paid ✓' : 'Approved ✓'],
                                        'rejected' => ['#fee2e2', '#dc2626', 'Rejected ✕'],
                                        'failed'   => ['#fee2e2', '#dc2626', 'Failed ✕'],
                                        'refunded' => ['#e0e7ff', '#4338ca', 'Refunded ↺'],
                                        'review'   => ['#fef3c7', '#b45309', 'Check ⚠'],
                                        'created'  => ['#f3f4f6', '#6b7280', !empty($d['gateway_payment_id']) ? 'Processing…' : 'Unpaid'],
                                    ];
                                    $bd = $badges[$st] ?? ['#fef3c7', '#d97706', 'Pending'];
                                    ?>
                                    <span style="background:<?= $bd[0] ?>; color:<?= $bd[1] ?>; font-weight:800; padding:4px 10px; border-radius:12px; font-size:12px; white-space:nowrap;"><?= $bd[2] ?></span>
                                </td>
                                <td>
                                    <div style="display:flex; gap:8px;">
                                    <?php if (!$online || $st === 'review'): ?>
                                        <?php if ($st !== 'approved'): ?>
                                        <form method="POST" onsubmit="return confirm('Is donation ko approve karein? Amount totals mein jud jayega.');">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                                            <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                            <input type="hidden" name="show" value="<?= htmlspecialchars($show) ?>">
                                            <button name="action" value="approve" class="btn-act btn-ok">Approve</button>
                                        </form>
                                        <?php endif; ?>
                                        <?php if ($st !== 'rejected'): ?>
                                        <form method="POST" onsubmit="return confirm('Is donation ko reject karein?<?= $st === 'approved' ? ' Amount totals se ghat jayega.' : '' ?>');">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
                                            <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                            <input type="hidden" name="show" value="<?= htmlspecialchars($show) ?>">
                                            <button name="action" value="reject" class="btn-act btn-nok">Reject</button>
                                        </form>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="font-size:12px; color:#6b7280;">Auto (Razorpay)</span>
                                    <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>
