<?php
// Admin-only guard: include at the top of every admin-panel page.
// A logged-in member (role = 'user') must NOT reach the admin panel.
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header("Location: login.php" . (!empty($_SESSION['user_id']) ? "?err=notadmin" : ""));
    exit();
}
