<?php
require_once 'config.php';
require_login();
csrf_check();

if (!function_exists('e')) {
    function e($str) {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
    }
}

$ses_user = isset($_SESSION['user']) && is_array($_SESSION['user']) ? $_SESSION['user'] : [];
$ses_user_id = isset($ses_user['id']) ? (int)$ses_user['id'] : 0;
$ses_username = isset($ses_user['username']) ? (string)$ses_user['username'] : '';
$is_pustakawan = function_exists('is_pustakawan')
    ? (bool)is_pustakawan()
    : (in_array(strtolower((string)(isset($ses_user['role']) ? $ses_user['role'] : '')), ['pustakawan', 'admin'], true)
        || strtolower($ses_username) === 'admin');

$nama_kolom_users = [];
try {
    foreach ($pdo->query('SHOW COLUMNS FROM users')->fetchAll() as $col) {
        if (!empty($col['Field'])) {
            $nama_kolom_users[] = $col['Field'];
        }
    }
} catch (Exception $e) {
    $nama_kolom_users = ['id', 'username', 'password', 'nama', 'role'];
}

$kol_nama_user = in_array('nama', $nama_kolom_users, true)
    ? 'nama'
    : (in_array('nama_lengkap', $nama_kolom_users, true) ? 'nama_lengkap' : '');
$kol_role_user = in_array('role', $nama_kolom_users, true)
    ? 'role'
    : (in_array('peran', $nama_kolom_users, true) ? 'peran' : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = isset($_POST['aksi']) ? trim((string)$_POST['aksi']) : '';

    // 1. Ganti password akun sendiri
    if ($aksi === 'ganti_password') {
        $pass_lama = (string)(isset($_POST['password_lama']) ? $_POST['password_lama'] : '');
        $pass_baru = (string)(isset($_POST['password_baru']) ? $_POST['password_baru'] : '');
        $pass_konf = (string)(isset($_POST['konfirmasi_password']) ? $_POST['konfirmasi_password'] : '');

        if ($pass_lama === '' || $pass_baru === '' || $pass_konf === '') {
            flash('Semua kolom password wajib diisi.');
            header('Location: akun.php');
            exit;
        }
        if (strlen($pass_baru) < 6) {
            flash('Password baru minimal 6 karakter.');
            header('Location: akun.php');
            exit;
        }
        if ($pass_baru !== $pass_konf) {
            flash('Konfirmasi password baru tidak cocok.');
            header('Location: akun.php');
            exit;
        }

        $st_u = $ses_user_id > 0
            ? $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1')
            : $pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
        $st_u->execute([$ses_user_id > 0 ? $ses_user_id : $ses_username]);
        $row_u = $st_u->fetch();

        $cocok = false;
        if ($row_u && isset($row_u['password'])) {
            $hash_db = (string)$row_u['password'];
            $cocok = password_verify($pass_lama, $hash_db) || hash_equals($hash_db, $pass_lama);
        }

        if (!$cocok) {
            flash('Password lama tidak sesuai.');
            header('Location: akun.php');
            exit;
        }

        $hash_baru = password_hash($pass_baru, PASSWORD_DEFAULT);
        if ($row_u && isset($row_u['id'])) {
            $pdo->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([$hash_baru, (int)$row_u['id']]);
        } else {
            $pdo->prepare('UPDATE users SET password = ? WHERE username = ?')->execute([$hash_baru, $ses_username]);
        }

        flash('Password akun berhasil diperbarui.');
        header('Location: akun.php');
        exit;
    }

    // 2. Aksi khusus pustakawan / admin
    if ($is_pustakawan) {
        if ($aksi === 'tambah_pustakawan') {
            $nama_p = trim((string)(isset($_POST['nama_pustakawan']) ? $_POST['nama_pustakawan'] : ''));
            $user_p = trim((string)(isset($_POST['username_pustakawan']) ? $_POST['username_pustakawan'] : ''));
            $pass_p = (string)(isset($_POST['password_pustakawan']) ? $_POST['password_pustakawan'] : '');

            if ($nama_p === '' || $user_p === '' || strlen($pass_p) < 6) {
                flash('Nama lengkap, username login, dan password minimal 6 karakter wajib diisi.');
                header('Location: akun.php');
                exit;
            }

            $cek_u = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(TRIM(username)) = LOWER(?)');
            $cek_u->execute([$user_p]);
            if ((int)$cek_u->fetchColumn() > 0) {
                flash('Username "' . $user_p . '" sudah digunakan.');
                header('Location: akun.php');
                exit;
            }

            $hash_p = password_hash($pass_p, PASSWORD_DEFAULT);
            $cols = ['username', 'password'];
            $vals = [$user_p, $hash_p];

            if ($kol_nama_user !== '') {
                $cols[] = $kol_nama_user;
                $vals[] = $nama_p;
            }
            if ($kol_role_user !== '') {
                $cols[] = $kol_role_user;
                $vals[] = 'pustakawan';
            }

            $ph = implode(', ', array_fill(0, count($cols), '?'));
            $pdo->prepare('INSERT INTO users (' . implode(', ', $cols) . ") VALUES ($ph)")->execute($vals);

            flash('Akun pustakawan "' . $user_p . '" berhasil ditambahkan.');
            header('Location: akun.php');
            exit;
        }

        if ($aksi === 'edit_pustakawan') {
            $id_p   = (int)(isset($_POST['id_pustakawan']) ? $_POST['id_pustakawan'] : 0);
            $nama_p = trim((string)(isset($_POST['nama_pustakawan']) ? $_POST['nama_pustakawan'] : ''));
            $user_p = trim((string)(isset($_POST['username_pustakawan']) ? $_POST['username_pustakawan'] : ''));
            $pass_p = (string)(isset($_POST['password_pustakawan']) ? $_POST['password_pustakawan'] : '');

            if ($id_p <= 0 || $user_p === '') {
                flash('Data akun pustakawan atau username tidak valid.');
                header('Location: akun.php');
                exit;
            }

            if ($pass_p !== '' && strlen($pass_p) < 6) {
                flash('Password baru minimal 6 karakter (atau kosongkan jika tidak ingin mengubah password).');
                header('Location: akun.php');
                exit;
            }

            $cek_dup = $pdo->prepare('SELECT COUNT(*) FROM users WHERE LOWER(TRIM(username)) = LOWER(?) AND id <> ?');
            $cek_dup->execute([$user_p, $id_p]);
            if ((int)$cek_dup->fetchColumn() > 0) {
                flash('Username "' . $user_p . '" sudah dipakai akun lain.');
                header('Location: akun.php');
                exit;
            }

            $sets = ['username = ?'];
            $pars = [$user_p];

            if ($kol_nama_user !== '') {
                $sets[] = $kol_nama_user . ' = ?';
                $pars[] = $nama_p;
            }
            if ($pass_p !== '') {
                $sets[] = 'password = ?';
                $pars[] = password_hash($pass_p, PASSWORD_DEFAULT);
            }

            $pars[] = $id_p;
            $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($pars);

            if ($id_p === $ses_user_id) {
                $_SESSION['user']['username'] = $user_p;
                if ($kol_nama_user !== '') {
                    $_SESSION['user'][$kol_nama_user] = $nama_p;
                }
            }

            flash('Data akun pustakawan "' . $user_p . '" berhasil diperbarui.');
            header('Location: akun.php');
            exit;
        }

        if ($aksi === 'hapus_pustakawan') {
            $id_p = (int)(isset($_POST['id_pustakawan']) ? $_POST['id_pustakawan'] : 0);
            if ($id_p > 0) {
                if ($id_p === $ses_user_id) {
                    flash('Akun pustakawan yang sedang aktif login tidak dapat dihapus.');
                } else {
                    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id_p]);
                    flash('Akun pustakawan berhasil dihapus.');
                }
            }
            header('Location: akun.php');
            exit;
        }
    }
}

$daftar_pustakawan = [];
if ($is_pustakawan) {
    $sql_p = 'SELECT * FROM users';
    if ($kol_role_user !== '') {
        $sql_p .= " WHERE LOWER(TRIM($kol_role_user)) IN ('pustakawan', 'admin')";
    }
    $sql_p .= ' ORDER BY id ASC';
    $daftar_pustakawan = $pdo->query($sql_p)->fetchAll();
}

include 'header.php';
?>

<style>
.akun-card {
  border-radius: 22px;
  padding: 24px;
  margin-bottom: 20px;
}
.akun-grid-3 {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 14px;
}
.pass-input-wrap {
  position: relative;
  display: flex;
  align-items: center;
}
.pass-input-wrap input {
  width: 100%;
  padding-right: 40px;
  box-sizing: border-box;
}
.pass-eye-toggle {
  position: absolute;
  right: 8px;
  background: transparent !important;
  border: 0 !important;
  box-shadow: none !important;
  padding: 4px 6px !important;
  margin: 0 !important;
  cursor: pointer;
  color: #64748b;
  font-size: 14px;
}
.btn-edit-pustakawan {
  padding: 6px 13px !important;
  font-size: 12px !important;
  font-weight: 700 !important;
  border-radius: 999px !important;
  background: #e0e7ff !important;
  color: #1d4ed8 !important;
  border: 1px solid #bfdbfe !important;
  box-shadow: none !important;
  cursor: pointer;
}
.btn-edit-pustakawan:hover {
  background: #c7d2fe !important;
}
.edit-p-modal-bg {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.58);
  z-index: 160;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.edit-p-modal-bg.buka {
  display: flex;
}
.edit-p-modal-box {
  width: 100%;
  max-width: 440px;
  background: var(--card, #ffffff);
  color: var(--ink, #0f172a);
  border-radius: 20px;
  padding: 22px 24px;
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.3);
}
@media (max-width: 768px) {
  .akun-grid-3 {
    grid-template-columns: 1fr;
  }
}
</style>

<div class="card akun-card">
  <h2 style="margin-top:0">Ubah Password Akun</h2>
  <p style="color:var(--muted);margin-top:-6px;margin-bottom:16px">
    Akun aktif: <strong><?= e($ses_username !== '' ? $ses_username : 'Pengguna') ?></strong>
  </p>

  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="aksi" value="ganti_password">

    <div class="akun-grid-3">
      <div>
        <label>Password Lama</label>
        <div class="pass-input-wrap">
          <input type="password" name="password_lama" id="passLama" required>
          <button type="button" class="pass-eye-toggle" onclick="togglePassField('passLama', this)" title="Tampilkan / Sembunyikan Password">👁</button>
        </div>
      </div>
      <div>
        <label>Password Baru (min. 6 karakter)</label>
        <div class="pass-input-wrap">
          <input type="password" name="password_baru" id="passBaru" minlength="6" required>
          <button type="button" class="pass-eye-toggle" onclick="togglePassField('passBaru', this)" title="Tampilkan / Sembunyikan Password">👁</button>
        </div>
      </div>
      <div>
        <label>Konfirmasi Password Baru</label>
        <div class="pass-input-wrap">
          <input type="password" name="konfirmasi_password" id="passKonf" minlength="6" required>
          <button type="button" class="pass-eye-toggle" onclick="togglePassField('passKonf', this)" title="Tampilkan / Sembunyikan Password">👁</button>
        </div>
      </div>
    </div>

    <button type="submit" style="margin-top:14px">Simpan</button>
  </form>
</div>

<?php if ($is_pustakawan): ?>
<div class="card akun-card">
  <h2 style="margin-top:0">Tambah Akun Pustakawan</h2>
  <p style="color:var(--muted);margin-top:-6px;margin-bottom:16px">Buat akun petugas perpustakaan baru untuk mengelola koleksi, keanggotaan, dan sirkulasi.</p>

  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="aksi" value="tambah_pustakawan">

    <div class="akun-grid-3">
      <div>
        <label>Nama Lengkap Pustakawan</label>
        <input type="text" name="nama_pustakawan" placeholder="Contoh: Budi Santoso, S.IIP" required>
      </div>
      <div>
        <label>Username Login</label>
        <input type="text" name="username_pustakawan" placeholder="Contoh: pustakawan2" required>
      </div>
      <div>
        <label>Password (min. 6 karakter)</label>
        <div class="pass-input-wrap">
          <input type="password" name="password_pustakawan" id="passTambahPustakawan" minlength="6" placeholder="Password akun pustakawan" required>
          <button type="button" class="pass-eye-toggle" onclick="togglePassField('passTambahPustakawan', this)" title="Tampilkan / Sembunyikan Password">👁</button>
        </div>
      </div>
    </div>

    <button type="submit" style="margin-top:14px">Tambah Pustakawan</button>
  </form>

  <h3 style="margin-top:24px;margin-bottom:12px">Daftar Akun Pustakawan (<?= count($daftar_pustakawan) ?>)</h3>

  <table>
    <tr>
      <th>USERNAME</th>
      <th>NAMA LENGKAP</th>
      <th>PERAN</th>
      <th>AKSI</th>
    </tr>
    <?php foreach ($daftar_pustakawan as $dp):
      $id_dp   = (int)$dp['id'];
      $user_dp = (string)$dp['username'];
      $nama_dp = ($kol_nama_user !== '' && !empty($dp[$kol_nama_user])) ? (string)$dp[$kol_nama_user] : $user_dp;
      $role_dp = ($kol_role_user !== '' && !empty($dp[$kol_role_user])) ? (string)$dp[$kol_role_user] : 'pustakawan';
      $is_self = ($id_dp === $ses_user_id) || ($ses_user_id === 0 && $ses_username !== '' && strcasecmp($user_dp, $ses_username) === 0);

      $json_dp = htmlspecialchars(json_encode([
          'id' => $id_dp,
          'username' => $user_dp,
          'nama' => $nama_dp
      ]), ENT_QUOTES, 'UTF-8');
    ?>
    <tr>
      <td><strong><?= e($user_dp) ?></strong></td>
      <td><?= e($nama_dp) ?></td>
      <td><?= e($role_dp) ?></td>
      <td style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
        <button type="button" class="btn-edit-pustakawan" onclick='bukaModalEditPustakawan(<?= $json_dp ?>)'>✏️ Edit</button>
        <?php if ($is_self): ?>
          <span style="color:var(--muted);font-size:12px">Akun Aktif</span>
        <?php else: ?>
          <form method="post" style="display:inline;margin:0" onsubmit="return confirm('Hapus akun pustakawan ini?')">
            <?= csrf_field() ?>
            <input type="hidden" name="aksi" value="hapus_pustakawan">
            <input type="hidden" name="id_pustakawan" value="<?= $id_dp ?>">
            <button type="submit" class="btn red" style="padding:5px 12px;font-size:12px;border-radius:999px">Hapus</button>
          </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
</div>

<div class="edit-p-modal-bg" id="modalEditPustakawan" onclick="if(event.target===this)tutupModalEditPustakawan()">
  <div class="edit-p-modal-box">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:14px">
      <h3 style="margin:0;font-size:17px">✏️ Edit Akun Pustakawan</h3>
      <button type="button" class="btn grey" style="padding:4px 10px" onclick="tutupModalEditPustakawan()">✕</button>
    </div>

    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="aksi" value="edit_pustakawan">
      <input type="hidden" name="id_pustakawan" id="editIdPustakawan">

      <div style="margin-bottom:12px">
        <label>Nama Lengkap Pustakawan</label>
        <input type="text" name="nama_pustakawan" id="editNamaPustakawan" required>
      </div>

      <div style="margin-bottom:12px">
        <label>Username Login</label>
        <input type="text" name="username_pustakawan" id="editUsernamePustakawan" required>
      </div>

      <div style="margin-bottom:16px">
        <label>Password Baru (kosongkan jika tidak diubah, min. 6 karakter)</label>
        <div class="pass-input-wrap">
          <input type="password" name="password_pustakawan" id="editPassPustakawan" minlength="6" placeholder="Biarkan kosong jika tidak diganti">
          <button type="button" class="pass-eye-toggle" onclick="togglePassField('editPassPustakawan', this)" title="Tampilkan / Sembunyikan Password">👁</button>
        </div>
      </div>

      <div style="display:flex;justify-content:flex-end;gap:8px">
        <button type="button" class="btn grey" onclick="tutupModalEditPustakawan()">Batal</button>
        <button type="submit">Simpan Perubahan</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
function togglePassField(inputId, btn) {
  var inp = document.getElementById(inputId);
  if (!inp) return;
  if (inp.type === 'password') {
    inp.type = 'text';
    if (btn) btn.textContent = '🙈';
  } else {
    inp.type = 'password';
    if (btn) btn.textContent = '👁';
  }
}

function bukaModalEditPustakawan(data) {
  if (!data) return;
  document.getElementById('editIdPustakawan').value = data.id || '';
  document.getElementById('editNamaPustakawan').value = data.nama || '';
  document.getElementById('editUsernamePustakawan').value = data.username || '';
  var passInp = document.getElementById('editPassPustakawan');
  if (passInp) {
    passInp.value = '';
    passInp.type = 'password';
  }
  document.getElementById('modalEditPustakawan').classList.add('buka');
}

function tutupModalEditPustakawan() {
  document.getElementById('modalEditPustakawan').classList.remove('buka');
}
</script>

<?php include 'footer.php'; ?>
