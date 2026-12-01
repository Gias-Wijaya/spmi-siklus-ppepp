<?php
declare(strict_types=1);

final class AuthController extends Controller
{
    public function showLogin(): void
    {
        if (Auth::check()) {
            $this->redirect('/');
        }
        $this->view('auth/login', [
            'title'  => 'Masuk',
            'layout' => 'layouts/auth',
        ]);
    }

    public function login(): void
    {
        $email    = trim((string)($_POST['email'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        if ($email === '' || $password === '') {
            flash('danger', 'Email dan kata sandi wajib diisi.');
            $this->view('auth/login', [
                'title'  => 'Masuk',
                'layout' => 'layouts/auth',
                'email'  => $email,
            ]);
        }

        if (Auth::attempt($email, $password)) {
            audit('login', 'users', Auth::id());
            old_clear();
            $this->redirect('/');
        }

        flash('danger', 'Email atau kata sandi salah, atau akun tidak aktif.');
        $this->view('auth/login', [
            'title'  => 'Masuk',
            'layout' => 'layouts/auth',
            'email'  => $email,
        ]);
    }

    public function logout(): void
    {
        audit('logout', 'users', Auth::id());
        Auth::logout();
        $this->redirect('/login');
    }

    /* ------------------------------------------- Login Google (akun kampus) */

    /**
     * Mulai alur OAuth: arahkan pengguna ke pemilihan akun Google kampus.
     * state dibangkitkan acak dan disimpan pada sesi (anti CSRF).
     */
    public function googleStart(): void
    {
        if (!GoogleOAuth::isConfigured()) {
            flash('warning', 'Login Google belum dikonfigurasi. Isi app/config/google.local.php (lihat google.local.php.example).');
            $this->redirect('/login');
        }

        $state = bin2hex(random_bytes(32));

        $_SESSION['oauth_state']    = $state;
        $_SESSION['oauth_state_at'] = time();

        $this->redirect(GoogleOAuth::authorizeUrl($state));
    }

    /**
     * Kembali dari Google: verifikasi state → tukar kode (server-to-server) →
     * terapkan kebijakan akun (domain kampus, terverifikasi, terdaftar, aktif).
     */
    public function googleCallback(): void
    {
        $state    = (string)($_GET['state'] ?? '');
        $code     = (string)($_GET['code'] ?? '');
        $expected = (string)($_SESSION['oauth_state'] ?? '');

        // state harus ada, cocok, dan sekali pakai (laku untuk CSRF & pengulangan).
        unset($_SESSION['oauth_state'], $_SESSION['oauth_state_at']);

        if ($expected === '' || $state === '' || !hash_equals($expected, $state)) {
            audit('login_google', null, null, ['hasil' => 'ditolak', 'alasan' => 'state tidak cocok']);
            flash('danger', 'Sesi login Google kedaluwarsa atau tidak valid. Silakan mulai ulang.');
            $this->redirect('/login');
        }

        if ($code === '') {
            audit('login_google', null, null, ['hasil' => 'ditolak', 'alasan' => 'kode otorisasi kosong']);
            flash('danger', 'Login Google dibatalkan atau gagal. Silakan coba lagi.');
            $this->redirect('/login');
        }

        $token = GoogleOAuth::exchange($code);
        if (isset($token['error'])) {
            audit('login_google', null, null, ['hasil' => 'ditolak', 'alasan' => 'pertukaran token gagal']);
            flash('danger', 'Gagal memverifikasi akun Google. Silakan coba lagi.');
            $this->redirect('/login');
        }

        $info = GoogleOAuth::userinfo($token['access_token']);
        if (isset($info['error'])) {
            audit('login_google', null, null, ['hasil' => 'ditolak', 'alasan' => 'identitas akun gagal']);
            flash('danger', 'Gagal memperoleh identitas akun Google. Silakan coba lagi.');
            $this->redirect('/login');
        }

        $email = (string)$info['email'];

        // Kebijakan 1: email wajib terverifikasi oleh Google.
        if (!$info['email_verified']) {
            audit('login_google', null, null, ['hasil' => 'ditolak', 'alasan' => 'email belum terverifikasi', 'email' => $email]);
            flash('danger', 'Email Google belum terverifikasi.');
            $this->redirect('/login');
        }

        // Kebijakan 2: hanya domain kampus yang diizinkan.
        if (!GoogleOAuth::isAllowedDomain($email)) {
            audit('login_google', null, null, ['hasil' => 'ditolak', 'alasan' => 'domain bukan kampus', 'email' => $email]);
            $domains = implode(', ', array_map(
                static fn (string $d): string => '@' . $d,
                GoogleOAuth::allowedDomains()
            ));
            flash('danger', 'Hanya akun kampus (' . $domains . ') yang diizinkan. Akun ' . $email . ' ditolak.');
            $this->redirect('/login');
        }

        // Kebijakan 3: email harus terdaftar & aktif (dibuat Super Admin).
        $user = Database::fetch(
            'SELECT u.*, un.name AS unit_name
               FROM users u
               LEFT JOIN units un ON un.id = u.unit_id
              WHERE u.email = ?
              LIMIT 1',
            [$email]
        );

        if ($user === null) {
            audit('login_google', null, null, ['hasil' => 'ditolak', 'alasan' => 'belum terdaftar', 'email' => $email]);
            flash('danger', 'Akun Google ' . $email . ' belum terdaftar di sistem. Hubungi LPM untuk pendaftaran.');
            $this->redirect('/login');
        }

        if ((int)$user['is_active'] !== 1) {
            audit('login_google', null, null, ['hasil' => 'ditolak', 'alasan' => 'akun tidak aktif', 'email' => $email]);
            flash('danger', 'Akun Google ' . $email . ' tidak aktif. Hubungi LPM.');
            $this->redirect('/login');
        }

        Auth::loginUser($user);
        audit('login_google', 'users', (int)$user['id'], ['hasil' => 'masuk', 'email' => $email]);
        old_clear();
        $this->redirect('/');
    }
}
