<?php
declare(strict_types=1);

/**
 * Konfigurasi aplikasi — sesuaikan kredensial basis data dengan XAMPP Anda.
 */

$root = dirname(__DIR__, 2); // app/config -> app -> root proyek
$base = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');

// --- Login Google (OAuth 2.0/OpenID Connect) — hanya akun kampus ---
// Kredensial diisi pada google.local.php (diabaikan git) — lihat
// google.local.php.example untuk langkah Google Cloud Console.
$google = [
    'client_id'       => '',
    'client_secret'   => '',
    'redirect_uri'    => '', // kosong → absolute_url('/auth/google/callback')
    'authorize_url'   => 'https://accounts.google.com/o/oauth2/v2/auth',
    'token_url'       => 'https://oauth2.googleapis.com/token',
    'userinfo_url'    => 'https://openidconnect.googleapis.com/v1/userinfo',
    'allowed_domains' => ['stikomelrahma.ac.id'],
];
$googleLocal = __DIR__ . '/google.local.php';
if (is_file($googleLocal)) {
    $localGoogle = require $googleLocal;
    if (is_array($localGoogle)) {
        $google = array_merge($google, $localGoogle);
    }
}

// Mode uji (SPMI_MOCK_GOOGLE=1): alihkan endpoint OAuth ke mock internal
// (awalan 'mock:' → GoogleOAuth membalas tanpa HTTP — server bawaan PHP
// melayani satu permintaan sekaligus sehingga panggilan diri sendiri akan
// menggantung). Apache produksi tidak pernah mengeset variabel ini.
if (getenv('SPMI_MOCK_GOOGLE')) {
    $google['token_url']    = 'mock:token';
    $google['userinfo_url'] = 'mock:userinfo';
    if ($google['client_id'] === '') {
        $google['client_id'] = 'mock-client.apps.googleusercontent.com';
    }
    if ($google['client_secret'] === '') {
        $google['client_secret'] = 'mock-secret';
    }
}

return [
    'app_name'    => 'Sistem Informasi Penjaminan Mutu Internal',
    'app_tagline' => 'STIKOM El Rahma',

    // URL dasar otomatis: '/lpm/public' saat diakses via localhost/lpm/public
    'base_url' => $base,

    // --- Basis data (impor sistem/desain/03-database.sql terlebih dahulu) ---
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'spmi_stikom',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],

    // --- Unggahan ---
    'upload_dir'    => $root . '/public/uploads',
    'upload_url'    => '/uploads',
    'upload_max_kb' => 5120, // 5 MB
    'upload_ext'    => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'png', 'jpg', 'jpeg'],

    // --- Login Google (OAuth 2.0/OpenID Connect) — hanya akun kampus ---
    'google' => $google,

    // --- Aturan bisnis M1 ---
    'validity_warning_days' => 30, // ≤ 30 hari sebelum kedaluwarsa → status kuning
    'per_page'              => 10,
];
