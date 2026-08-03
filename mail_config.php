<?php
return [
    'host' => getenv('SMTP_HOST') ?: 'smtp.gmail.com',
    'port' => intval(getenv('SMTP_PORT') ?: 587),
    'encryption' => getenv('SMTP_ENCRYPTION') ?: 'tls',
    'username' => getenv('SMTP_USERNAME') ?: 'ericwambua2023@gmail.com',
    'password' => getenv('SMTP_PASSWORD') ?: 'illj dngm uieb zyqu',
    'from_address' => getenv('MAIL_FROM_ADDRESS') ?: 'justinevans258@gmail.com',
    'from_name' => getenv('MAIL_FROM_NAME') ?: 'E-Campus Missing Marks System',
];
