<?php
// All dates on the site (payments, receipts, tree) in Indian time
date_default_timezone_set('Asia/Kolkata');

// Loads the private config (DB + Razorpay secrets) from outside git.
function almiftah_config(): array {
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $candidates = [
        dirname(__DIR__, 2) . '/almiftah-config.php', // one level above web root (recommended on Hostinger)
        __DIR__ . '/config.local.php',                // fallback inside project (git-ignored)
    ];
    $cfg = [];
    foreach ($candidates as $f) {
        if (is_file($f)) {
            $loaded = include $f;
            if (is_array($loaded)) { $cfg = $loaded; break; }
        }
    }
    return $cfg;
}

// True for CLI and for requests to localhost — used to allow local-only features (SQLite, mock payments).
function almiftah_is_local(): bool {
    if (PHP_SAPI === 'cli') return true;
    $host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    return in_array($host, ['localhost', '127.0.0.1'], true) && in_array($remote, ['127.0.0.1', '::1'], true);
}
