<?php
// JSON feed for the logged-in member's referral tree (used by profile.php auto-refresh)
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/admin-panel/db.php';
require_once __DIR__ . '/admin-panel/payments_lib.php';

if (empty($_SESSION['user_id'])) {
    alm_json(['ok' => false, 'error' => 'Login required'], 401);
}
$data = alm_build_referral_tree($pdo, (int)$_SESSION['user_id']);
alm_json(['ok' => true, 'tree' => $data['tree'], 'stats' => $data['stats'], 'at' => date('c')]);
