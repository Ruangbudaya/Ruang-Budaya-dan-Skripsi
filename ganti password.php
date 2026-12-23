<?php
require 'config.php'; require_login(); csrf_check();

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lama  = isset($_POST['lama']) ? $_POST['lama'] : '';
    $baru  = isset($_POST['baru']) ? $_POST['baru'] : '';
    $ulang = isset($_POST['ulang']) ? $_POST['ulang'] : '';

    $st = $pdo->prepare('SELECT password FROM users WHERE id = ? LIMIT 1');
    $st->execute([(int)$_SESSION['user']['id']]);
    $hash = $st->fetchColumn();

    if (!$hash || !password_verify($lama, $hash)) {
        $error = 'Password lama salah.';
    } elseif (strlen($baru) < 6) {
        $error = 'Password baru minimal 6 karakter.';
    } elseif ($baru !== $ulang) {
        $error = 'Konfirmasi password baru tidak sama.';
    } else {
        $upd = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
        $upd->execute([password_hash($baru, PASSWORD_DEFAULT), (int)$_SESSION['user']['id']]);
        flash('Password berhasil diganti!');
        header('Location: ' . (current_role() === 'pemustaka' ? 'opac.php' : 'akun.php'));
        exit;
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
  <h2>Ganti Password</h2>
  <?php if ($error): ?><div class="flash err"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?>
    <label>Password Lama</label>
    <div class="pw-box">
      <input type="password" name="lama" required autofocus>
      <button type="button" class="pw-eye-btn" onclick="togglePw(this)" title="Lihat / sembunyikan password">👁️</button>
    </div>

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

    <button>Simpan Password Baru</button>
  </form>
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
