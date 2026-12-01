<?php
declare(strict_types=1);

/**
 * Klien OAuth 2.0 / OpenID Connect untuk "Masuk dengan Google".
 *
 * Kebijakan akses (keputusan peneliti, 1 Des 2026):
 *  - Hanya akun pada domain kampus (google.allowed_domains, mis. stikomelrahma.ac.id);
 *  - Email wajib terverifikasi oleh Google (email_verified = true);
 *  - Email harus terdaftar sebagai pengguna AKTIF di sistem
 *    (dibuat Super Admin pada menu Pengguna) — tidak ada pendaftaran mandiri;
 *  - Login kata sandi tetap tersedia sebagai jalur alternatif.
 */
final class GoogleOAuth
{
    /**
     * Ambil satu kunci dari blok konfigurasi 'google'
     * (catatan: config() hanya memetakan kunci datar — tanpa dot-notation).
     */
    private static function setting(string $key, mixed $default = null): mixed
    {
        $google = config('google');
        if (!is_array($google)) {
            return $default;
        }
        return $google[$key] ?? $default;
    }

    /** Kredensial sudah diisi (google.local.php) — alur Google siap dipakai. */
    public static function isConfigured(): bool
    {
        return (string)self::setting('client_id', '') !== ''
            && (string)self::setting('client_secret', '') !== '';
    }

    /** redirect_uri — harus persis terdaftar di Google Cloud Console. */
    public static function redirectUri(): string
    {
        $custom = trim((string)self::setting('redirect_uri', ''));
        return $custom !== '' ? $custom : absolute_url('/auth/google/callback');
    }

    /** URL otorisasi Google (pengguna memilih akun kampus pada layar Google). */
    public static function authorizeUrl(string $state): string
    {
        $params = [
            'client_id'     => (string)self::setting('client_id', ''),
            'redirect_uri'  => self::redirectUri(),
            'response_type' => 'code',
            'scope'         => 'openid email profile',
            'state'         => $state,
            'prompt'        => 'select_account',
        ];

        $domains = self::allowedDomains();
        if ($domains !== []) {
            // hd hanya petunjuk penyaringan pemilih akun — pengaman sebenarnya
            // adalah pemeriksaan domain di googleCallback().
            $params['hd'] = $domains[0];
        }

        return rtrim((string)self::setting('authorize_url', ''), '?') . '?' . http_build_query($params);
    }

    /**
     * Tukar kode otorisasi dengan access_token (server-to-server, bukan lewat
     * peramban — client_secret tidak pernah tampil di sisi klien).
     *
     * @return array{error?:string, access_token?:string}
     */
    public static function exchange(string $code): array
    {
        $url = (string)self::setting('token_url', '');

        // Mode uji (SPMI_MOCK_GOOGLE): balasan langsung tanpa HTTP.
        if (str_starts_with($url, 'mock:')) {
            return self::mockExchange($code);
        }

        $raw = self::postForm($url, [
            'code'          => $code,
            'client_id'     => (string)self::setting('client_id', ''),
            'client_secret' => (string)self::setting('client_secret', ''),
            'redirect_uri'  => self::redirectUri(),
            'grant_type'    => 'authorization_code',
        ]);

        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['access_token'])) {
            return ['error' => 'token tidak diterima'];
        }
        return ['access_token' => (string)$data['access_token']];
    }

    /**
     * Ambil identitas akun dari endpoint userinfo.
     *
     * @return array{error?:string, sub?:string, email?:string, email_verified?:bool, name?:string}
     */
    public static function userinfo(string $accessToken): array
    {
        $url = (string)self::setting('userinfo_url', '');

        // Mode uji (SPMI_MOCK_GOOGLE): balasan langsung tanpa HTTP.
        if (str_starts_with($url, 'mock:')) {
            return self::mockUserinfo($accessToken);
        }

        $raw = self::getJson($url, 'Authorization: Bearer ' . $accessToken);

        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['email'])) {
            return ['error' => 'identitas tidak diterima'];
        }

        return [
            'sub'            => (string)($data['sub'] ?? ''),
            'email'          => strtolower(trim((string)$data['email'])),
            'email_verified' => (bool)($data['email_verified'] ?? false),
            'name'           => (string)($data['name'] ?? ''),
        ];
    }

    /** @return string[] daftar domain kampus yang diizinkan (huruf kecil, tanpa @). */
    public static function allowedDomains(): array
    {
        $out = [];
        foreach ((array)self::setting('allowed_domains', []) as $domain) {
            $domain = strtolower(ltrim(trim((string)$domain), '@'));
            if ($domain !== '') {
                $out[] = $domain;
            }
        }
        return $out;
    }

    /** Email termasuk domain kampus? (pencocokan tepat, huruf kecil) */
    public static function isAllowedDomain(string $email): bool
    {
        $pos = strrpos($email, '@');
        if ($pos === false) {
            return false;
        }
        return in_array(substr($email, $pos + 1), self::allowedDomains(), true);
    }

    /* --------------------------------- Mock mode uji (hanya SPMI_MOCK_GOOGLE) */

    /**
     * Tukar kode → token tanpa HTTP (server bawaan PHP melayani satu
     * permintaan sekaligus — panggilan keluar ke diri sendiri akan menggantung).
     *
     * @return array{error?:string, access_token?:string}
     */
    private static function mockExchange(string $code): array
    {
        if ($code === '' || $code === 'kode-rusak') {
            return ['error' => 'token ditolak mock'];
        }
        return ['access_token' => 'mock-' . $code];
    }

    /**
     * Identitas akun untuk skenario uji — kunci = kode setelah awalan 'mock-'.
     *
     * @return array{error?:string, sub?:string, email?:string, email_verified?:bool, name?:string}
     */
    private static function mockUserinfo(string $accessToken): array
    {
        if (!str_starts_with($accessToken, 'mock-')) {
            return ['error' => 'token mock tidak dikenal'];
        }

        $map = [
            'kampus-waket1' => [
                'sub'            => 'g-waket1',
                'email'          => 'waket1@stikomelrahma.ac.id',
                'email_verified' => true,
                'name'           => 'Waket I Akademik',
            ],
            'gmail-asing' => [
                'sub'            => 'g-gmail',
                'email'          => 'pribadi@gmail.com',
                'email_verified' => true,
                'name'           => 'Akun Pribadi',
            ],
            'kampus-takdaftar' => [
                'sub'            => 'g-baru',
                'email'          => 'peserta.baru@stikomelrahma.ac.id',
                'email_verified' => true,
                'name'           => 'Peserta Baru',
            ],
            'kampus-nonverifikasi' => [
                'sub'            => 'g-nonverif',
                'email'          => 'waket1@stikomelrahma.ac.id',
                'email_verified' => false,
                'name'           => 'Waket I Akademik',
            ],
            'kampus-nonaktif' => [
                'sub'            => 'g-nonaktif',
                'email'          => 'nonaktif.uji@stikomelrahma.ac.id',
                'email_verified' => true,
                'name'           => 'Nonaktif Uji',
            ],
        ];

        $key = substr($accessToken, strlen('mock-'));
        if (!isset($map[$key])) {
            return ['error' => 'identitas mock tidak dikenal'];
        }
        return $map[$key];
    }

    /* ------------------------------------------------------- HTTP internal */

    private static function postForm(string $url, array $fields): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($fields),
                CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
            ]);
            $body = curl_exec($ch);
            curl_close($ch);
            return $body === false ? '' : (string)$body;
        }

        return self::streamRequest($url, 'POST', http_build_query($fields), [
            'Content-Type: application/x-www-form-urlencoded',
        ]);
    }

    private static function getJson(string $url, string $authorizationHeader): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_HTTPHEADER     => [$authorizationHeader],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
            ]);
            $body = curl_exec($ch);
            curl_close($ch);
            return $body === false ? '' : (string)$body;
        }

        return self::streamRequest($url, 'GET', null, [$authorizationHeader]);
    }

    private static function streamRequest(string $url, string $method, ?string $body, array $headers): string
    {
        $http = [
            'method'        => $method,
            'header'        => implode("\r\n", $headers),
            'timeout'       => 15,
            'ignore_errors' => true,
        ];
        if ($body !== null) {
            $http['content'] = $body;
        }

        $raw = @file_get_contents($url, false, stream_context_create(['http' => $http]));
        return $raw === false ? '' : $raw;
    }
}
