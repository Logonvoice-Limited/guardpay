<?php
// Copy this file to config.php and fill in the real values.
// config.php is listed in .gitignore and must never be committed.

return [
    'db' => [
        'host'    => 'localhost',
        'name'    => 'tertrac2_guardpay',
        'user'    => 'tertrac2_guardpay_user',
        'pass'    => 'wYBN1E{Iq{ogdZt=',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'name'     => 'GuardPay',
        'timezone' => 'Africa/Accra',
        'currency' => 'GHS',
        'debug'    => false,
        'url'      => 'https://guardpay.logoninvoice.com',
    
        // The register page (register.php) is always open while there are no
        // users (first-run setup). After that it only works if this is true.
        'allow_registration' => false,
    
        // How many days back a supervisor may mark or correct attendance.
        // Admins are not limited by this (only by a locked month).
        'supervisor_edit_days' => 3,
    
        // Optional: used by the invitation pages.
        'phone_country_code' => '233',   // for WhatsApp links to local numbers
        'invite_ttl_hours'   => 72,      // how long an invitation link stays valid
    ],
];
