<?php
/*
 * Al-Miftah site configuration — SAMPLE.
 *
 * Copy this file to ONE of these places and fill in real values:
 *   1. /home/<hostinger-user>/almiftah-config.php   (one folder ABOVE public_html — safest)
 *   2. admin-panel/config.local.php                 (ignored by git, blocked by .htaccess)
 *
 * NEVER commit the real file to GitHub.
 */
return [
    // MySQL (Hostinger -> Databases). Leave 'name' empty to use the local SQLite file.
    'db' => [
        'host' => '127.0.0.1',
        'name' => '',
        'user' => '',
        'pass' => '',
    ],

    // Razorpay -> Dashboard -> Account & Settings -> API Keys
    'razorpay' => [
        'key_id'          => '',   // rzp_test_xxx (testing) or rzp_live_xxx (live)
        'key_secret'      => '',
        // Razorpay -> Webhooks -> secret you typed while creating the webhook
        'webhook_secret'  => '',
        // Optional: Razorpay -> Subscriptions -> Plans -> plan_xxx (monthly donation plan).
        // Leave empty to hide the "Monthly" option.
        'monthly_plan_id' => '',
        // LOCAL TESTING ONLY: fake checkout without contacting Razorpay.
        // Works only on localhost even if left true by mistake.
        'mock'            => false,
    ],

    // Donation receipt emails (sent with PHP mail() on Hostinger).
    // 'from' must be a real mailbox on this domain (hPanel -> Emails) so receipts don't land in spam.
    'mail' => [
        'enabled'  => true,
        'from'     => 'info@al-miftah.org',
        'reply_to' => 'info@al-miftah.org',
    ],

    // Password for the 'admin' account created on a brand-new empty database only.
    'admin_initial_password' => '',
];
