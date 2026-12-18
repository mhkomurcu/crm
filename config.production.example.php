<?php

declare(strict_types=1);

/**
 * Canlı sunucuda (crm.weticaret.com.tr) bu dosyayı `config.local.php` olarak kopyalayıp
 * veritabanı bilgilerini girin. `config.local.php` .gitignore içindedir.
 */
return [
    'app_name' => 'WeTicaret CRM',
    // Opsiyonel: /yeni tarafında app.license_signing_secret ile aynı değer verilirse lisans yanıtları HMAC-SHA256 ile imzalanır.
    'license_signing_secret' => '',
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'CHANGE_ME_CRM_DB',
        'username' => 'CHANGE_ME_CRM_USER',
        'password' => 'CHANGE_ME_CRM_PASSWORD',
        'charset' => 'utf8mb4',
    ],
];
