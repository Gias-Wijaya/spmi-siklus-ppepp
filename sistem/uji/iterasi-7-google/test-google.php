<?php
declare(strict_types=1);

/**
 * Uji iterasi 7 — Login Google (OAuth 2.0 / OpenID Connect) akun kampus.
 * Jalankan: php test-google.php  (server :8080 + MySQL harus hidup)
 *
 * PENTING — server uji harus berjalan dengan mock Google aktif:
 *   $env:SPMI_MOCK_GOOGLE='1'; php -S 127.0.0.1:8080 -t public public/router.php
 * Tanpa env ini skrip BERHENTI (mock-google.php menjawab 404). Mode mock
 * membalas pertukaran token & userinfo secara internal (GoogleOAuth bagian
 * "Mock mode uji") sehingga alur OAuth teruji penuh tanpa Google sungguhan —
 * server bawaan PHP melayani satu permintaan sekaligus sehingga panggilan
 * HTTP keluar ke diri sendiri akan menggantung. Apache produksi tidak pernah
 * mengeset env tersebut sehingga jalur mock mati total di live.
 *
 * Cakupan:
 *  A. Prasyarat mock + halaman masuk (tombol Google & formulir kata sandi)
 *  B. Mulai alur — redirect otorisasi Google (state, scope, redirect_uri, hd)
 *  C. state — wajib, cocok, sekali pakai (anti CSRF); penolakan teraudit
 *  D. Alur sukses — akun kampus terdaftar masuk ke dasbor + jejak audit
 *  E. Kebijakan penolakan — domain non-kampus, belum terdaftar, email belum
 *     terverifikasi, akun nonaktif, kegagalan pertukaran token
 *  F. Jalur lama — login kata sandi tetap berfungsi
 *  G. Pembersihan data uji & pembanding baseline
 *
 * Kebijakan yang diuji (keputusan peneliti, 1 Des 2026): hanya akun Google
 * kampus yang diizinkan; akun kampus wajib terdaftar & aktif (dibuat Super
 * Admin); login kata sandi tetap tersedia.
 */

$base = 'http://127.0.0.1:8080';
$tmp  = __DIR__ . '/google-test';
@mkdir($tmp, 0777, true);

$cookieG = $tmp . '/google.txt';     // klien alur Google utama
$cookieR = $tmp . '/rejection.txt';  // klien uji penolakan (tak pernah masuk)
$cookieP = $tmp . '/password.txt';   // klien uji jalur kata sandi
$cookieW = $tmp . '/warm.txt';       // klien prasyarat
foreach ([$cookieG, $cookieR, $cookieP, $cookieW] as $f) {
    @unlink($f);
}

$pass = 0;
$fail = 0;

function ok(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[OK]   $label\n";
    } else {
        $fail++;
        echo "[FAIL] $label\n";
    }
}

final class Client
{
    private $ch;
    private string $base;

    public function __construct(string $base, string $cookieFile)
    {
        $this->base = $base;
        $this->ch   = curl_init();
        curl_setopt_array($this->ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_HEADER         => false,
        ]);
    }

    public function get(string $path): array
    {
        curl_setopt($this->ch, CURLOPT_URL, $this->base . $path);
        curl_setopt($this->ch, CURLOPT_POSTFIELDS, null);
        curl_setopt($this->ch, CURLOPT_HTTPGET, true);
        $body = curl_exec($this->ch);
        return [
            'code' => (int)curl_getinfo($this->ch, CURLINFO_RESPONSE_CODE),
            'body' => (string)$body,
            'url'  => (string)curl_getinfo($this->ch, CURLINFO_EFFECTIVE_URL),
        ];
    }

    /** GET tanpa mengikuti redirect — untuk membaca header Location. */
    public function getNoFollow(string $path): array
    {
        curl_setopt($this->ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($this->ch, CURLOPT_URL, $this->base . $path);
        curl_setopt($this->ch, CURLOPT_POSTFIELDS, null);
        curl_setopt($this->ch, CURLOPT_HTTPGET, true);
        curl_setopt($this->ch, CURLOPT_HEADER, true);
        $raw  = curl_exec($this->ch);
        $code = (int)curl_getinfo($this->ch, CURLINFO_RESPONSE_CODE);
        $size = (int)curl_getinfo($this->ch, CURLINFO_HEADER_SIZE);
        curl_setopt($this->ch, CURLOPT_HEADER, false);
        curl_setopt($this->ch, CURLOPT_FOLLOWLOCATION, true);

        return [
            'code'    => $code,
            'headers' => substr((string)$raw, 0, $size),
            'body'    => substr((string)$raw, $size),
            'url'     => (string)curl_getinfo($this->ch, CURLINFO_EFFECTIVE_URL),
        ];
    }

    public function post(string $path, array $fields = []): array
    {
        curl_setopt($this->ch, CURLOPT_URL, $this->base . $path);
        curl_setopt($this->ch, CURLOPT_POST, true);
        curl_setopt($this->ch, CURLOPT_POSTFIELDS, $fields);
        $body = curl_exec($this->ch);
        return [
            'code' => (int)curl_getinfo($this->ch, CURLINFO_RESPONSE_CODE),
            'body' => (string)$body,
            'url'  => (string)curl_getinfo($this->ch, CURLINFO_EFFECTIVE_URL),
        ];
    }

    public function token(): string
    {
        foreach (['/', '/login'] as $path) {
            $r = $this->get($path);
            if (preg_match('/name="_token" value="([^"]+)"/', $r['body'], $m)) {
                return $m[1];
            }
        }
        return '';
    }

    public function __destruct()
    {
        curl_close($this->ch);
    }
}

$pdo = new PDO(
    'mysql:host=127.0.0.1;dbname=spmi_stikom;charset=utf8mb4',
    'root',
    '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

function val(PDO $pdo, string $sql, array $p = []): mixed
{
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
}

/** GET /auth/google tanpa mengikuti redirect, kembalikan state dari Location. */
function freshState(Client $c): string
{
    $r = $c->getNoFollow('/auth/google');
    if (preg_match('/[?&]state=([0-9a-f]{64})/', (string)$r['headers'], $m)) {
        return $m[1];
    }
    return '';
}

/** Lengkapi alur callback dengan kode skenario mock tertentu (mengikuti redirect). */
function googleCallback(Client $c, string $kode): array
{
    global $base;
    $state = freshState($c);
    if ($state === '') {
        return ['code' => 0, 'body' => '', 'url' => $base . '/STATE-TIDAK-TERBACA'];
    }
    return $c->get('/auth/google/callback?code=' . urlencode($kode) . '&state=' . $state);
}

/* --------------------------------------------------- Prasyarat & baseline */

$warm = new Client($base, $cookieW);
$ping = $warm->get('/mock-google.php?action=ping');
$mockOk = $ping['code'] === 200 && trim($ping['body']) === 'ok';
ok($mockOk, 'mock Google aktif (server uji berjalan dengan SPMI_MOCK_GOOGLE=1)');
if (!$mockOk) {
    echo "\nABORT — jalankan server uji dengan mock aktif:\n";
    echo "  \$env:SPMI_MOCK_GOOGLE='1'; php -S 127.0.0.1:8080 -t public public/router.php\n";
    exit(1);
}

// Sisaan run sebelumnya yang terputus — bersihkan lebih dulu agar baseline stabil.
$pdo->prepare('DELETE FROM users WHERE email = ?')
    ->execute(['nonaktif.uji@stikomelrahma.ac.id']);
$pdo->exec("DELETE FROM audit_logs WHERE action LIKE 'login_google%'");

$usersBefore       = (int)val($pdo, 'SELECT COUNT(*) FROM users');
$notifBefore       = (int)val($pdo, 'SELECT COUNT(*) FROM notifications');
$auditMax          = (int)val($pdo, 'SELECT COALESCE(MAX(id), 0) FROM audit_logs');
$auditGoogleBefore = (int)val($pdo, "SELECT COUNT(*) FROM audit_logs WHERE action = 'login_google'");

$client = new Client($base, $cookieG);
$rej    = new Client($base, $cookieR);
$sandi  = new Client($base, $cookieP);

/* ====================================== A. Prasyarat & halaman masuk ====== */

echo "\n=== A. Prasyarat & halaman masuk ===\n";

$r = $client->get('/login');
ok($r['code'] === 200, 'halaman masuk terbuka');
ok(str_contains($r['body'], 'Masuk dengan Google')
    && strpos($r['body'], 'name="password"') !== false
    && strpos($r['body'], 'name="password"') < strpos($r['body'], 'id="googleLogin"'),
    'tombol "Masuk dengan Google" tampil setelah formulir kata sandi');
ok(str_contains($r['body'], '/auth/google'), 'tombol menautkan ke alur /auth/google');
ok(str_contains($r['body'], 'name="password"'), 'formulir kata sandi tetap tersedia (jalur lama utuh)');

/* ====================================== B. Mulai alur OAuth =============== */

echo "\n=== B. Mulai alur OAuth ===\n";

$r = $client->getNoFollow('/auth/google');
ok($r['code'] === 302, 'permintaan /auth/google dijawab pengalihan 302');

$loc = '';
if (preg_match('/^Location:\s*(\S+)\s*$/mi', (string)$r['headers'], $m)) {
    $loc = trim($m[1]);
}
ok(str_contains($loc, 'accounts.google.com/o/oauth2/v2/auth'), 'dialihkan ke endpoint otorisasi Google');

parse_str((string)parse_url($loc, PHP_URL_QUERY), $q);
ok(strlen((string)($q['state'] ?? '')) === 64, 'state acak 64 karakter hex dibangkitkan');
ok(($q['response_type'] ?? '') === 'code' && str_contains((string)($q['scope'] ?? ''), 'openid'),
    'response_type=code dan scope OpenID (email profile)');
ok(str_ends_with((string)($q['redirect_uri'] ?? ''), '/auth/google/callback'),
    'redirect_uri menunjuk callback aplikasi');
ok((string)($q['client_id'] ?? '') !== '', 'client_id ikut terkirim ke Google');
ok(($q['hd'] ?? '') === 'stikomelrahma.ac.id' && ($q['prompt'] ?? '') === 'select_account',
    'petunjuk domain kampus (hd) dan pemilihan akun aktif');

/* ====================================== C. Perlindungan state ============= */

echo "\n=== C. Perlindungan state (anti CSRF) ===\n";

$r = $rej->get('/auth/google/callback');
ok(str_ends_with($r['url'], '/login'), 'callback tanpa state ditolak ke halaman masuk');
ok(str_contains($r['body'], 'kedaluwarsa atau tidak valid'), 'pesan sesi kedaluwarsa tampil');

$r = $rej->get('/auth/google/callback?code=kampus-waket1&state=salah');
ok(str_ends_with($r['url'], '/login'), 'state yang tidak cocok tetap ditolak');

$auditState = (int)val($pdo,
    "SELECT COUNT(*) FROM audit_logs WHERE action = 'login_google' AND detail LIKE '%state tidak cocok%'");
ok($auditState >= 1, 'penolakan state tercatat pada jejak audit');

// Sekali pakai: state habis dipakai penolakan pertama — tidak berlaku lagi,
// meski kali itu kode yang dibawa sah (akun kampus terdaftar).
$stateX = freshState($rej);
ok($stateX !== '', 'state segar diperoleh untuk uji sekali pakai');
$r = $rej->get('/auth/google/callback?code=gmail-asing&state=' . $stateX);
ok(str_ends_with($r['url'], '/login'), 'pemakaian pertama state diterima lalu domain ditolak');
$r = $rej->get('/auth/google/callback?code=kampus-waket1&state=' . $stateX);
ok(str_ends_with($r['url'], '/login'), 'state bekas pakai ditolak walau kode sah (sekali pakai)');

/* ====================================== D. Alur sukses ==================== */

echo "\n=== D. Alur sukses: akun kampus terdaftar ===\n";

$stateD = freshState($client);
ok($stateD !== '', 'state segar diperoleh untuk alur sukses');
$r = $client->get('/auth/google/callback?code=kampus-waket1&state=' . $stateD);
ok($r['url'] === $base . '/', 'Login Google sukses — dialihkan ke dasbor');

$page = $client->get('/');
ok($page['code'] === 200 && str_contains($page['body'], 'Dasbor')
    && !str_contains($page['body'], 'name="password"'),
    'halaman dasbor terbuka dengan sesi Google (bukan halaman masuk)');

$waketId   = (int)val($pdo, "SELECT id FROM users WHERE email = 'waket1@stikomelrahma.ac.id'");
$auditMasuk = (int)val($pdo,
    "SELECT COUNT(*) FROM audit_logs WHERE action = 'login_google' AND row_id = ? AND detail LIKE '%masuk%'",
    [$waketId]);
ok($auditMasuk >= 1, 'keberhasilan Login Google tercatat pada jejak audit (baris waket1)');

/* ====================================== E. Kebijakan penolakan ============ */

echo "\n=== E. Kebijakan penolakan ===\n";

$r = googleCallback($rej, 'gmail-asing');
ok(str_ends_with($r['url'], '/login'), 'akun Google non-kampus (gmail) ditolak');
ok(str_contains($r['body'], 'Hanya akun kampus (@stikomelrahma.ac.id)'), 'pesan penolakan domain tampil');

$r = googleCallback($rej, 'kampus-takdaftar');
ok(str_ends_with($r['url'], '/login') && str_contains($r['body'], 'belum terdaftar di sistem'),
    'akun kampus belum terdaftar ditolak + pesan pendaftaran via LPM');

$r = googleCallback($rej, 'kampus-nonverifikasi');
ok(str_ends_with($r['url'], '/login') && str_contains($r['body'], 'Email Google belum terverifikasi'),
    'email belum terverifikasi Google ditolak');

// Akun uji nonaktif — dibuat sekarang, dihapus pada bagian G.
$pdo->prepare("INSERT INTO users (name, email, password, role, unit_id, is_active)
               VALUES (?, ?, ?, 'anggota', NULL, 0)")
    ->execute(['Nonaktif Uji', 'nonaktif.uji@stikomelrahma.ac.id',
               password_hash('uji-saja', PASSWORD_DEFAULT)]);
$r = googleCallback($rej, 'kampus-nonaktif');
ok(str_ends_with($r['url'], '/login') && str_contains($r['body'], 'tidak aktif'),
    'akun kampus nonaktif ditolak');

$r = googleCallback($rej, 'kode-rusak');
ok(str_ends_with($r['url'], '/login') && str_contains($r['body'], 'Gagal memverifikasi akun Google'),
    'kegagalan pertukaran token ditolak dengan pesan ramah');

$home = $rej->get('/');
ok(str_ends_with($home['url'], '/login'), 'setelah seluruh penolakan, klien tetap belum masuk');

/* ====================================== F. Jalur kata sandi =============== */

echo "\n=== F. Jalur kata sandi tetap berfungsi ===\n";

$r = $sandi->post('/login', [
    '_token'    => $sandi->token(),
    'email'     => 'admin@stikomelrahma.ac.id',
    'password'  => 'admin123',
]);
ok($r['url'] === $base . '/', 'login kata sandi Super Admin tetap berhasil (tanpa perubahan)');

/* ====================================== G. Pembersihan ==================== */

echo "\n=== G. Pembersihan data uji ===\n";

$pdo->prepare('DELETE FROM users WHERE email = ?')
    ->execute(['nonaktif.uji@stikomelrahma.ac.id']);
$pdo->prepare("DELETE FROM audit_logs WHERE id > ? AND action IN ('login', 'login_google')")
    ->execute([$auditMax]);

$usersNow = (int)val($pdo, 'SELECT COUNT(*) FROM users');
ok($usersNow === $usersBefore, "jumlah pengguna kembali ke baseline ({$usersBefore})");

$auditGoogleNow = (int)val($pdo, "SELECT COUNT(*) FROM audit_logs WHERE action = 'login_google'");
ok($auditGoogleNow === $auditGoogleBefore, 'jejak audit Login Google kembali ke baseline');

$notifNow = (int)val($pdo, 'SELECT COUNT(*) FROM notifications');
ok($notifNow === $notifBefore, 'jumlah notifikasi tidak berubah (tanpa efek samping)');

echo "\n========================================\n";
echo "LULUS: $pass | GAGAL: $fail\n";
exit($fail > 0 ? 1 : 0);
