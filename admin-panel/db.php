<?php
// Custom CMS Database Connection (Supports MySQL and automatic local SQLite fallback)
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    @session_start();
}

require_once __DIR__ . '/config_loader.php';
$cfg_db = almiftah_config()['db'] ?? [];

$pdo = null;
$is_local_request = almiftah_is_local();

if (!empty($cfg_db['name'])) {
    try {
        // 1. MySQL (Production / Hostinger) — credentials come from the private config file
        $pdo = new PDO("mysql:host=" . ($cfg_db['host'] ?: '127.0.0.1') . ";dbname={$cfg_db['name']};charset=utf8mb4", $cfg_db['user'], $cfg_db['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 2
        ]);
    } catch (PDOException $e) {
        error_log('MySQL connect failed: ' . $e->getMessage());
        $pdo = null;
    }
}

if ($pdo === null) {
    if (!$is_local_request) {
        // On the live site never silently fall back to an empty SQLite DB.
        http_response_code(503);
        exit('Site is temporarily unavailable (database configuration missing). Please try again shortly.');
    }
    // 2. Local development: SQLite fallback
    $sqlite_dir = __DIR__ . '/data';
    if (!is_dir($sqlite_dir)) {
        @mkdir($sqlite_dir, 0755, true);
    }
    $sqlite_file = $sqlite_dir . '/almiftah_local.sqlite';
    $pdo = new PDO("sqlite:" . $sqlite_file, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
}

// Auto-initialize tables and default data
require_once __DIR__ . '/init_schema.php';
ensure_database_schema($pdo);
