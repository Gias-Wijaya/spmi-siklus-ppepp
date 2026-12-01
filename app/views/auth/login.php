<?php /** @var string|null $email */ ?>
<form method="post" action="<?= e(url('/login')) ?>">
    <?= csrf_field() ?>

    <div class="mb-3">
        <label class="form-label" for="email">Email</label>
        <div class="input-group">
            <span class="input-group-text"><i class="bi bi-envelope"></i></span>
            <input class="form-control" type="email" id="email" name="email"
                   value="<?= e($email ?? '') ?>" placeholder="nama@stikomelrahma.ac.id" required autofocus>
        </div>
    </div>

    <div class="mb-3">
        <label class="form-label" for="password">Kata sandi</label>
        <div class="password-wrap">
            <input class="form-control" type="password" id="password" name="password"
                   placeholder="Masukkan kata sandi" required>
            <button class="password-toggle" type="button" id="passwordToggle"
                    aria-label="Tampilkan kata sandi" title="Tampilkan kata sandi">
                <i class="bi bi-eye"></i>
            </button>
        </div>
    </div>

    <button class="btn btn-primary w-100 py-2" type="submit">
        <i class="bi bi-box-arrow-in-right me-1"></i>Masuk
    </button>
</form>

<!-- Login Google: hanya akun kampus (keputusan peneliti — akun lain ditolak). -->
<div class="text-center text-muted small my-3">atau</div>

<button type="button" class="btn btn-outline-secondary w-100 py-2 d-flex align-items-center justify-content-center gap-2"
        id="googleLogin" onclick="window.location.href='<?= e(url('/auth/google')) ?>'">
    <svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true">
        <path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>
        <path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>
        <path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>
        <path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>
    </svg>
    Masuk dengan Google
</button>

<div class="text-center text-muted small mt-3 mb-1">
    <i class="bi bi-info-circle me-1"></i>Gunakan email kampus @stikomelrahma.ac.id dan kata sandi Anda,
    atau klik "Masuk dengan Google".<br>
    Belum punya akses? Hubungi LPM.
</div>

<script>
(function () {
    var btn = document.getElementById('passwordToggle');
    var input = document.getElementById('password');
    if (!btn || !input) return;
    btn.addEventListener('click', function () {
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.innerHTML = show ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
        btn.setAttribute('aria-label', show ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi');
    });
})();
</script>
