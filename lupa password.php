<?php
require 'config.php'; csrf_check();

if (!empty($_SESSION['user'])) {
    header('Location: ' . (current_role() === 'pemustaka' ? 'opac.php' : 'bibliografi.php'));
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim(isset($_POST['username']) ? $_POST['username'] : '');
    $nama     = trim(isset($_POST['nama']) ? $_POST['nama'] : '');
    $baru     = isset($_POST['baru']) ? $_POST['baru'] : '';
    $ulang    = isset($_POST['ulang']) ? $_POST['ulang'] : '';

    if ($username === '' || $nama === '') {
        $error = 'Username dan nama lengkap wajib diisi.';
    } elseif (strlen($baru) < 6) {
        $error = 'Password baru minimal 6 karakter.';
    } elseif ($baru !== $ulang) {
        $error = 'Konfirmasi password baru tidak sama.';
    } else {
        $st = $pdo->prepare('SELECT id, role FROM users WHERE username = ? AND nama = ? LIMIT 1');
        $st->execute([$username, $nama]);
        $u = $st->fetch();

        $role_akun = isset($u['role']) ? $u['role'] : '';

        if (!$u) {
            $error = 'Data tidak ditemukan. Pastikan username dan nama lengkap sesuai.';
        } elseif ($role_akun !== 'pemustaka') {
            $error = 'Reset password mandiri hanya berlaku untuk akun pemustaka.';
        } else {
            $upd = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
            $upd->execute([password_hash($baru, PASSWORD_DEFAULT), (int)$u['id']]);
            flash('Password pemustaka berhasil direset! Silakan login dengan password baru.');
            header('Location: login.php');
            exit;
        }
    }
}

include 'header.php'; ?>
<style>
.pw-box {
  position: relative;
  display: block;
  width: 100%;
  margin: 5px 0 14px;
}
.pw-box input {
  width: 100% !important;
  margin: 0 !important;
  padding-right: 44px !important;
  box-sizing: border-box !important;
}
.pw-eye-btn {
  position: absolute;
  top: 50%;
  right: 10px;
  transform: translateY(-50%);
  width: auto !important;
  min-width: 0 !important;
  padding: 2px 6px !important;
  margin: 0 !important;
  background: transparent !important;
  background-image: none !important;
  border: 0 !important;
  box-shadow: none !important;
  color: #6b7280 !important;
  font-size: 15px !important;
  line-height: 1 !important;
  opacity: 0.55;
  cursor: pointer;
  z-index: 2;
}
.pw-eye-btn:hover {
  opacity: 0.9;
}
.pw-eye-btn.aktif {
  opacity: 1;
  filter: drop-shadow(0 0 4px rgba(124, 92, 255, 0.55));
}
</style>

<div class="card login">
  <h2>Lupa Password Pemustaka</h2>
  <?php if ($error): ?><div class="flash err"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label>Username</label>
    <input name="username" required autofocus value="<?= e(isset($_POST['username']) ? $_POST['username'] : '') ?>" placeholder="Username akun pemustaka">

    <label>Nama Lengkap</label>
    <input name="nama" required value="<?= e(isset($_POST['nama']) ? $_POST['nama'] : '') ?>" placeholder="Nama lengkap saat daftar">

    <label>Password Baru (minimal 6 karakter)</label>
    <div class="pw-box">
      <input type="password" name="baru" required>
      <button type="button" class="pw-eye-btn" onclick="togglePw(this)" title="Lihat / sembunyikan password">👁️</button>
    </div>

    <label>Ulangi Password Baru</label>
    <div class="pw-box">
      <input type="password" name="ulang" required>
      <button type="button" class="pw-eye-btn" onclick="togglePw(this)" title="Lihat / sembunyikan password">👁️</button>
    </div>

    <button>Reset Password</button>
  </form>
  <p style="text-align:center;margin-top:14px;margin-bottom:0">
    Ingat passwordnya? <a href="login.php" style="color:var(--primary);font-weight:600;text-decoration:none">Kembali ke Login</a>
  </p>
</div>

<script>
function togglePw(btn) {
  var box = btn.parentNode;
  var inp = box.querySelector('input');
  if (!inp) return;
  if (inp.type === 'password') {
    inp.type = 'text';
    btn.classList.add('aktif');
  } else {
    inp.type = 'password';
    btn.classList.remove('aktif');
  }
}
</script>
<?php include 'footer.php'; ?>
