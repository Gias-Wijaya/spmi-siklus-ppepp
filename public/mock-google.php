<?php
declare(strict_types=1);

/**
 * Ping mock Login Google — HANYA untuk suite uji (iterasi 7).
 *
 * Aktif hanya bila variabel lingkungan SPMI_MOCK_GOOGLE diset (server uji):
 *   $env:SPMI_MOCK_GOOGLE='1'; php -S 127.0.0.1:8080 -t public public/router.php
 *
 * Produksi (Apache) tidak pernah mengeset variabel ini → berkas ini selalu
 * menjawab 404. Kode skenario uji (kampus-waket1, gmail-asing, …) kini
 * dilayani langsung oleh GoogleOAuth (mode 'mock:') tanpa HTTP — lihat
 * app/core/GoogleOAuth.php bagian "Mock mode uji". Berkas ini dipakai
 * suite sebagai prasyarat: memastikan server uji benar-benar berjalan
 * dengan mock aktif sebelum pengujian alur dimulai.
 */

if (!getenv('SPMI_MOCK_GOOGLE')) {
    http_response_code(404);
    exit('Not Found');
}

if (($_GET['action'] ?? '') === 'ping') {
    header('Content-Type: text/plain; charset=utf-8');
    echo 'ok';
    exit;
}

http_response_code(404);
exit('Not Found');
