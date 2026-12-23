<?php
require_once 'config.php'; require_login();

function pastikan_tabel_ulasan_ps(PDO $pdo) {
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS ulasan_buku (
            id INT AUTO_INCREMENT PRIMARY KEY,
            biblio_id INT NOT NULL,
            username VARCHAR(100) NOT NULL,
            nama_pengulas VARCHAR(150) NOT NULL,
            rating TINYINT NOT NULL DEFAULT 5,
            komentar TEXT NULL,
            tgl_ulasan DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_biblio_user (biblio_id, username),
            INDEX idx_biblio (biblio_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        return true;
    } catch (Exception $e) {
        return false;
    }
}

$ada_tabel_ulasan = pastikan_tabel_ulasan_ps($pdo);

function pastikan_kolom_pembayaran_ps(PDO $pdo) {
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM sirkulasi')->fetchAll() as $c) {
        if (!empty($c['Field'])) $cols[] = $c['Field'];
    }
    $alter = [];
    if (!in_array('status_denda', $cols, true)) {
        $alter[] = "ADD COLUMN status_denda VARCHAR(25) NOT NULL DEFAULT 'belum'";
    }
    if (!in_array('metode_bayar', $cols, true)) {
        $alter[] = "ADD COLUMN metode_bayar VARCHAR(20) NULL DEFAULT NULL";
    }
    if (!in_array('kanal_bayar', $cols, true)) {
        $alter[] = "ADD COLUMN kanal_bayar VARCHAR(60) NULL DEFAULT NULL";
    }
    if (!in_array('bukti_bayar', $cols, true)) {
        $alter[] = "ADD COLUMN bukti_bayar VARCHAR(255) NULL DEFAULT NULL";
    }
    if (!in_array('tgl_bayar', $cols, true)) {
        $alter[] = "ADD COLUMN tgl_bayar DATETIME NULL DEFAULT NULL";
    }
    if ($alter) {
        try {
            $pdo->exec('ALTER TABLE sirkulasi ' . implode(', ', $alter));
        } catch (Exception $e) {
            return false;
        }
    }
    return true;
}

$ada_kolom_bayar = pastikan_kolom_pembayaran_ps($pdo);

function url_bukti_bayar_ps($nama_file = '') {
    $dir = __DIR__ . '/bukti_bayar';
    if ($nama_file !== '' && is_file($dir . '/' . basename($nama_file))) {
        return 'bukti_bayar/' . rawurlencode(basename($nama_file));
    }
    return '';
}

function cari_file_buku_pinjaman($kode, $judul, $file_db = '') {
    $dir = __DIR__ . '/ebook';
    if (!is_dir($dir)) return null;

    if ($file_db !== '') {
        $bersih = basename($file_db);
        if (is_file($dir . '/' . $bersih)) {
            return 'ebook/' . rawurlencode($bersih);
        }
    }

    $files = scandir($dir);
    $norm_judul = preg_replace('/[^a-z0-9]/', '', strtolower((string)$judul));
    $norm_kode  = preg_replace('/[^a-z0-9]/', '', strtolower((string)$kode));

    foreach ($files as $f) {
        if ($f === '.' || $f === '..') continue;
        if (!preg_match('/\.pdf$/i', $f)) continue;

        $nama_saja = pathinfo($f, PATHINFO_FILENAME);
        $norm_file = preg_replace('/[^a-z0-9]/', '', strtolower($nama_saja));
        if ($norm_file === '') continue;

        if (($norm_judul !== '' && (strpos($norm_file, $norm_judul) !== false || strpos($norm_judul, $norm_file) !== false)) ||
            ($norm_kode !== '' && strpos($norm_file, $norm_kode) !== false)) {
            return 'ebook/' . rawurlencode($f);
        }
    }
    return null;
}

function cari_id_anggota_akun(PDO $pdo, array $session_user) {
    $nama_akun = trim(isset($session_user['nama']) && $session_user['nama'] !== ''
        ? $session_user['nama']
        : (isset($session_user['username']) ? $session_user['username'] : ''));
    $username_akun = trim(isset($session_user['username']) ? $session_user['username'] : '');

    $anggota_cocok = [];
    if ($nama_akun !== '' || $username_akun !== '') {
        $st = $pdo->prepare('SELECT id, no_anggota, nama FROM anggota WHERE nama = ? OR nama = ? ORDER BY id ASC');
        $st->execute([$nama_akun, $username_akun]);
        $anggota_cocok = $st->fetchAll();
    }

    if (!$anggota_cocok && $nama_akun !== '') {
        $st_like = $pdo->prepare('SELECT id, no_anggota, nama FROM anggota WHERE nama LIKE ? ORDER BY id ASC');
        $st_like->execute(['%' . $nama_akun . '%']);
        $anggota_cocok = $st_like->fetchAll();
    }

    return $anggota_cocok;
}

function selisih_hari_jatuh_tempo($tgl_jatuh_tempo) {
    $jt = DateTime::createFromFormat('Y-m-d', substr((string)$tgl_jatuh_tempo, 0, 10));
    $hr = new DateTime(date('Y-m-d'));
    if (!$jt || !$hr) return 0;
    $jt->setTime(0, 0, 0);
    $hr->setTime(0, 0, 0);
    return (int)$hr->diff($jt)->format('%r%a');
}

$anggota_cocok = cari_id_anggota_akun($pdo, $_SESSION['user']);
$ids_milik_akun = array_map(function($a) { return (int)$a['id']; }, $anggota_cocok);
$user_login = isset($_SESSION['user']['username']) ? (string)$_SESSION['user']['username'] : '';
$nama_login = (isset($_SESSION['user']['nama']) && $_SESSION['user']['nama'] !== '')
    ? (string)$_SESSION['user']['nama']
    : $user_login;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $aksi = isset($_POST['aksi']) ? $_POST['aksi'] : '';

    if ($aksi === 'simpan_ulasan' && $ada_tabel_ulasan && $user_login !== '') {
        $biblio_id = (int)(isset($_POST['biblio_id']) ? $_POST['biblio_id'] : 0);
        $rating    = (int)(isset($_POST['rating']) ? $_POST['rating'] : 0);
        $komentar  = trim(isset($_POST['komentar']) ? $_POST['komentar'] : '');

        if ($biblio_id <= 0 || $rating < 1 || $rating > 5) {
            flash('Pilih rating bintang 1 sampai 5 terlebih dahulu.');
            header('Location: pinjaman_saya.php');
            exit;
        }

        $pernah_pinjam = false;
        if ($ids_milik_akun) {
            $ph = implode(',', array_fill(0, count($ids_milik_akun), '?'));
            $cek = $pdo->prepare("SELECT COUNT(*) FROM sirkulasi WHERE biblio_id = ? AND anggota_id IN ($ph)");
            $cek->execute(array_merge([$biblio_id], $ids_milik_akun));
            $pernah_pinjam = ((int)$cek->fetchColumn() > 0);
        }

        if (!$pernah_pinjam) {
            flash('Ulasan hanya bisa diberikan untuk buku yang pernah kamu pinjam/baca.');
            header('Location: pinjaman_saya.php');
            exit;
        }

        $sql_ul = "INSERT INTO ulasan_buku (biblio_id, username, nama_pengulas, rating, komentar, tgl_ulasan)
                   VALUES (?, ?, ?, ?, ?, NOW())
                   ON DUPLICATE KEY UPDATE
                     nama_pengulas = VALUES(nama_pengulas),
                     rating = VALUES(rating),
                     komentar = VALUES(komentar),
                     tgl_ulasan = NOW()";
        $pdo->prepare($sql_ul)->execute([
            $biblio_id,
            $user_login,
            $nama_login !== '' ? $nama_login : $user_login,
            $rating,
            $komentar !== '' ? $komentar : null
        ]);

        flash('Rating dan komentar kamu berhasil disimpan dan akan tampil di detail katalog OPAC.');
        header('Location: pinjaman_saya.php');
        exit;
    }

    if ($aksi === 'kembalikan_mandiri') {
        $sirkulasi_id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        if ($sirkulasi_id <= 0 || !$ids_milik_akun) {
            flash('Data peminjaman tidak valid.');
            header('Location: pinjaman_saya.php');
            exit;
        }

        try {
            $pdo->beginTransaction();

            $placeholders = implode(',', array_fill(0, count($ids_milik_akun), '?'));
            $params = array_merge([$sirkulasi_id], $ids_milik_akun);

            $st = $pdo->prepare("SELECT * FROM sirkulasi WHERE id = ? AND anggota_id IN ($placeholders) AND tgl_kembali IS NULL FOR UPDATE");
            $st->execute($params);
            $trx = $st->fetch();

            if (!$trx) {
                $pdo->rollBack();
                flash('Pinjaman tidak ditemukan atau sudah dikembalikan.');
                header('Location: pinjaman_saya.php');
                exit;
            }

            $telat = hitung_telat($trx['tgl_jatuh_tempo']);
            $denda = $telat * DENDA_PER_HARI;

            if ($ada_kolom_bayar) {
                $status_awal = ($denda > 0) ? 'belum' : 'lunas';
                $upd_sirk = $pdo->prepare('UPDATE sirkulasi SET tgl_kembali = CURDATE(), hari_telat = ?, denda = ?, status_denda = ? WHERE id = ?');
                $upd_sirk->execute([$telat, $denda, $status_awal, (int)$trx['id']]);
            } else {
                $upd_sirk = $pdo->prepare('UPDATE sirkulasi SET tgl_kembali = CURDATE(), hari_telat = ?, denda = ? WHERE id = ?');
                $upd_sirk->execute([$telat, $denda, (int)$trx['id']]);
            }

            $upd_stok = $pdo->prepare('UPDATE bibliografi SET stok = stok + 1 WHERE id = ?');
            $upd_stok->execute([(int)$trx['biblio_id']]);

            $pdo->commit();

            flash($telat > 0
                ? "Buku dikembalikan (terlambat $telat hari). Denda tercatat: Rp " . number_format($denda, 0, ',', '.') . " — silakan bayar secara Online atau Offline."
                : 'Buku berhasil dikembalikan tepat waktu! Terima kasih.');
            header('Location: pinjaman_saya.php');
            exit;
        } catch (Exception $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            flash('Gagal mengembalikan buku: ' . $ex->getMessage());
            header('Location: pinjaman_saya.php');
            exit;
        }
    } elseif ($aksi === 'bayar_denda_pemustaka' && $ada_kolom_bayar) {
        $sirkulasi_id = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $metode       = (isset($_POST['metode_bayar']) && $_POST['metode_bayar'] === 'online') ? 'online' : 'offline';
        $kanal        = trim(isset($_POST['kanal_bayar']) ? $_POST['kanal_bayar'] : '');

        if ($sirkulasi_id <= 0 || !$ids_milik_akun) {
            flash('Data tagihan denda tidak valid.');
            header('Location: pinjaman_saya.php');
            exit;
        }

        $placeholders = implode(',', array_fill(0, count($ids_milik_akun), '?'));
        $params = array_merge([$sirkulasi_id], $ids_milik_akun);
        $st = $pdo->prepare("SELECT * FROM sirkulasi WHERE id = ? AND anggota_id IN ($placeholders) AND tgl_kembali IS NOT NULL AND denda > 0");
        $st->execute($params);
        $trx = $st->fetch();

        if (!$trx || (isset($trx['status_denda']) && $trx['status_denda'] === 'lunas')) {
            flash('Tagihan tidak ditemukan atau sudah lunas.');
            header('Location: pinjaman_saya.php');
            exit;
        }

        if ($metode === 'offline') {
            $upd = $pdo->prepare("UPDATE sirkulasi SET metode_bayar = 'offline', kanal_bayar = 'Tunai di Meja Sirkulasi', status_denda = 'belum' WHERE id = ?");
            $upd->execute([$sirkulasi_id]);
            flash('Metode bayar Offline dipilih. Silakan bayar tunai ke petugas perpustakaan agar status diubah menjadi Lunas.');
            header('Location: pinjaman_saya.php');
            exit;
        }

        if ($kanal === '') $kanal = 'Transfer / QRIS';
        if (empty($_FILES['bukti']['name']) || $_FILES['bukti']['error'] !== UPLOAD_ERR_OK) {
            flash('Untuk pembayaran Online, silakan unggah foto/file bukti pembayaran terlebih dahulu.');
            header('Location: pinjaman_saya.php');
            exit;
        }

        $ext = strtolower(pathinfo($_FILES['bukti']['name'], PATHINFO_EXTENSION));
        $izinkan = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];
        if (!in_array($ext, $izinkan, true)) {
            flash('Format bukti bayar harus JPG, PNG, WEBP, atau PDF.');
            header('Location: pinjaman_saya.php');
            exit;
        }
        if ($_FILES['bukti']['size'] > 4 * 1024 * 1024) {
            flash('Ukuran file bukti bayar maksimal 4 MB.');
            header('Location: pinjaman_saya.php');
            exit;
        }

        $dir_bukti = __DIR__ . '/bukti_bayar';
        if (!is_dir($dir_bukti)) {
            @mkdir($dir_bukti, 0775, true);
        }

        $nama_file_baru = 'bukti_' . $sirkulasi_id . '_' . time() . '_' . rand(100, 999) . '.' . $ext;
        if (!move_uploaded_file($_FILES['bukti']['tmp_name'], $dir_bukti . '/' . $nama_file_baru)) {
            flash('Gagal menyimpan file bukti bayar. Cek izin folder bukti_bayar.');
            header('Location: pinjaman_saya.php');
            exit;
        }

        if (!empty($trx['bukti_bayar']) && is_file($dir_bukti . '/' . basename($trx['bukti_bayar']))) {
            @unlink($dir_bukti . '/' . basename($trx['bukti_bayar']));
        }

        $upd = $pdo->prepare("UPDATE sirkulasi SET metode_bayar = 'online', kanal_bayar = ?, bukti_bayar = ?, tgl_bayar = NOW(), status_denda = 'menunggu_verifikasi' WHERE id = ?");
        $upd->execute([$kanal, $nama_file_baru, $sirkulasi_id]);

        flash('Bukti pembayaran Online berhasil dikirim! Menunggu verifikasi pustakawan.');
        header('Location: pinjaman_saya.php');
        exit;
    }
}

$aktif = [];
$riwayat = [];
$buku_bisa_diulas = [];
$ulasan_saya_map = [];
$denda_pinjaman_aktif = 0;
$denda_belum_lunas = 0;

if ($ids_milik_akun) {
    $placeholders = implode(',', array_fill(0, count($ids_milik_akun), '?'));

    $sql_aktif = "SELECT s.*, a.nama AS nama_anggota, a.no_anggota, b.kode, b.judul, b.pengarang, b.file_pdf
                  FROM sirkulasi s
                  JOIN anggota a ON a.id = s.anggota_id
                  JOIN bibliografi b ON b.id = s.biblio_id
                  WHERE s.anggota_id IN ($placeholders) AND s.tgl_kembali IS NULL
                  ORDER BY s.tgl_jatuh_tempo ASC";
    $st_aktif = $pdo->prepare($sql_aktif);
    $st_aktif->execute($ids_milik_akun);
    $aktif = $st_aktif->fetchAll();

    foreach ($aktif as $item) {
        $telat_item = hitung_telat($item['tgl_jatuh_tempo']);
        $denda_pinjaman_aktif += ($telat_item * DENDA_PER_HARI);
        $bid = (int)$item['biblio_id'];
        if (!isset($buku_bisa_diulas[$bid])) {
            $buku_bisa_diulas[$bid] = ['id' => $bid, 'kode' => $item['kode'], 'judul' => $item['judul']];
        }
    }

    $sql_riwayat = "SELECT s.*, a.nama AS nama_anggota, a.no_anggota, b.kode, b.judul, b.pengarang, b.file_pdf
                    FROM sirkulasi s
                    JOIN anggota a ON a.id = s.anggota_id
                    JOIN bibliografi b ON b.id = s.biblio_id
                    WHERE s.anggota_id IN ($placeholders) AND s.tgl_kembali IS NOT NULL
                    ORDER BY s.tgl_kembali DESC, s.id DESC";
    $st_riwayat = $pdo->prepare($sql_riwayat);
    $st_riwayat->execute($ids_milik_akun);
    $riwayat = $st_riwayat->fetchAll();

    foreach ($riwayat as $r_item) {
        $nom = (int)$r_item['denda'];
        $st_b = isset($r_item['status_denda']) ? (string)$r_item['status_denda'] : 'belum';
        if ($nom > 0 && $st_b !== 'lunas') {
            $denda_belum_lunas += $nom;
        }
        $bid = (int)$r_item['biblio_id'];
        if (!isset($buku_bisa_diulas[$bid])) {
            $buku_bisa_diulas[$bid] = ['id' => $bid, 'kode' => $r_item['kode'], 'judul' => $r_item['judul']];
        }
    }
}

if ($ada_tabel_ulasan && $user_login !== '') {
    $st_u = $pdo->prepare('SELECT * FROM ulasan_buku WHERE username = ?');
    $st_u->execute([$user_login]);
    foreach ($st_u->fetchAll() as $u_row) {
        $ulasan_saya_map[(int)$u_row['biblio_id']] = $u_row;
    }
}

include 'header.php';
?>

<style>
.ringkasan-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 14px;
  margin-bottom: 20px;
}
.ringkasan-box {
  padding: 16px;
  border-radius: 16px;
  background: rgba(124, 92, 255, 0.08);
  border: 1px solid rgba(124, 92, 255, 0.18);
}
.ringkasan-label {
  font-size: 12px;
  color: var(--muted, #94a3b8);
  margin-bottom: 4px;
}
.ringkasan-nilai {
  font-size: 20px;
  font-weight: 700;
}
.ringkasan-note {
  font-size: 11px;
  color: var(--muted, #94a3b8);
  margin-top: 4px;
}
.aksi-pinjam {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  align-items: center;
}
.btn-kembali-jelas {
  background: #0ea5e9 !important;
  color: #ffffff !important;
  border: 0 !important;
  padding: 7px 12px !important;
  border-radius: 10px !important;
  font-size: 12px !important;
  font-weight: 600 !important;
  cursor: pointer;
}
.btn-bayar-denda {
  background: #16a34a !important;
  background-image: none !important;
  color: #ffffff !important;
  box-shadow: none !important;
}
.badge-lunas {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(22, 152, 115, 0.14);
  color: #169873;
}
.badge-verif {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(245, 158, 11, 0.16);
  color: #d97706;
}
.badge-belum {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(220, 76, 100, 0.14);
  color: #dc4c64;
}
.badge-bebas {
  display: inline-block;
  padding: 3px 10px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  background: rgba(100, 116, 139, 0.12);
  color: var(--muted, #64748b);
}
.modal-bayar-bg {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.65);
  z-index: 130;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.modal-bayar-bg.buka {
  display: flex;
}
.modal-bayar-box {
  background: var(--card, #ffffff);
  color: inherit;
  border-radius: 20px;
  max-width: 470px;
  width: 100%;
  padding: 22px;
  box-shadow: 0 20px 50px rgba(0, 0, 0, 0.35);
  max-height: 92vh;
  overflow-y: auto;
}
.tab-metode {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
  margin: 12px 0;
}
.tab-metode button {
  border-radius: 12px !important;
  box-shadow: none !important;
}
.info-rekening {
  padding: 12px 14px;
  border-radius: 12px;
  background: rgba(43, 125, 233, 0.08);
  border: 1px dashed rgba(43, 125, 233, 0.35);
  font-size: 13px;
  margin-bottom: 12px;
  line-height: 1.5;
}
.ulasan-list-item {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: 10px;
  padding: 10px 14px;
  border-radius: 12px;
  border: 1px solid var(--line, #dce9f9);
  background: rgba(124, 92, 255, 0.04);
  margin-bottom: 8px;
  font-size: 13px;
}
@media (max-width: 768px) {
  .ringkasan-grid {
    grid-template-columns: 1fr;
    gap: 10px;
  }
}
</style>

<div class="card">
  <h2 style="margin-top:0">Pinjaman &amp; Denda Saya</h2>
  <p style="margin:0 0 6px;font-size:13px">
    Masa pinjam <strong><?= LAMA_PINJAM ?> hari</strong> sejak tanggal pinjam. Denda keterlambatan sebesar <strong>Rp <?= number_format(DENDA_PER_HARI, 0, ',', '.') ?> per hari</strong> (dapat dibayar secara <strong>Online</strong> maupun <strong>Offline</strong>).
  </p>
  <?php if ($anggota_cocok): ?>
    <p style="margin:0;font-size:12px;color:var(--muted)">
      Nomor Anggota:
      <?php foreach ($anggota_cocok as $idx => $ac): ?>
        <strong><?= e($ac['no_anggota']) ?></strong> (<?= e($ac['nama']) ?>)<?= $idx < count($anggota_cocok) - 1 ? ', ' : '' ?>
      <?php endforeach; ?>
    </p>
  <?php else: ?>
    <div class="flash err" style="margin-top:10px;margin-bottom:0">
      Nomor anggota belum tercatat otomatis untuk akun <strong><?= e(isset($_SESSION['user']['nama']) ? $_SESSION['user']['nama'] : $_SESSION['user']['username']) ?></strong>. Hubungi petugas perpustakaan bila perlu bantuan.
    </div>
  <?php endif; ?>
</div>

<div class="ringkasan-grid">
  <div class="ringkasan-box">
    <div class="ringkasan-label">Sedang Dipinjam</div>
    <div class="ringkasan-nilai"><?= count($aktif) ?> Buku</div>
    <div class="ringkasan-note">Buku aktif yang belum dikembalikan</div>
  </div>
  <div class="ringkasan-box">
    <div class="ringkasan-label">Denda Pinjaman Aktif</div>
    <div class="ringkasan-nilai <?= $denda_pinjaman_aktif > 0 ? 'stok-0' : 'stok-ok' ?>">
      Rp <?= number_format($denda_pinjaman_aktif, 0, ',', '.') ?>
    </div>
    <div class="ringkasan-note"><?= $denda_pinjaman_aktif > 0 ? 'Kembalikan buku untuk menyelesaikan tagihan' : 'Tidak ada keterlambatan aktif' ?></div>
  </div>
  <div class="ringkasan-box">
    <div class="ringkasan-label">Tagihan Denda Belum Lunas</div>
    <div class="ringkasan-nilai <?= $denda_belum_lunas > 0 ? 'stok-0' : 'stok-ok' ?>">
      Rp <?= number_format($denda_belum_lunas, 0, ',', '.') ?>
    </div>
    <div class="ringkasan-note"><?= $denda_belum_lunas > 0 ? 'Klik tombol Bayar Denda di tabel riwayat' : 'Semua denda sudah lunas' ?></div>
  </div>
</div>

<h2>Buku yang Sedang Dipinjam</h2>
<table>
  <tr>
    <th>Kode</th>
    <th>Judul &amp; Pengarang</th>
    <th>Tgl Pinjam</th>
    <th>Jatuh Tempo</th>
    <th>Status &amp; Denda</th>
    <th>Aksi</th>
  </tr>
  <?php foreach ($aktif as $t):
    $sisa_hari = selisih_hari_jatuh_tempo($t['tgl_jatuh_tempo']);
    $telat = hitung_telat($t['tgl_jatuh_tempo']);
    $denda_saat_ini = $telat * DENDA_PER_HARI;
    $url_pdf = cari_file_buku_pinjaman($t['kode'], $t['judul'], isset($t['file_pdf']) ? (string)$t['file_pdf'] : '');
  ?>
  <tr>
    <td><?= e($t['kode']) ?></td>
    <td>
      <strong><?= e($t['judul']) ?></strong><br>
      <small style="color:var(--muted)"><?= e($t['pengarang']) ?></small>
    </td>
    <td><?= e($t['tgl_pinjam']) ?></td>
    <td>
      <?= e($t['tgl_jatuh_tempo']) ?><br>
      <?php if ($sisa_hari > 0): ?>
        <small class="stok-ok">Sisa <?= $sisa_hari ?> hari lagi</small>
      <?php elseif ($sisa_hari === 0): ?>
        <small style="color:#f59e0b;font-weight:600">Jatuh tempo hari ini</small>
      <?php else: ?>
        <small class="stok-0">Lewat <?= abs($sisa_hari) ?> hari</small>
      <?php endif; ?>
    </td>
    <td>
      <?php if ($denda_saat_ini > 0): ?>
        <span class="stok-0">Terlambat <?= $telat ?> hari</span><br>
        <strong class="stok-0">Denda: Rp <?= number_format($denda_saat_ini, 0, ',', '.') ?></strong>
      <?php else: ?>
        <span class="stok-ok">Tepat waktu (Rp 0)</span>
      <?php endif; ?>
    </td>
    <td>
      <div class="aksi-pinjam">
        <?php if ($url_pdf): ?>
          <a class="btn" href="<?= e($url_pdf) ?>" target="_blank" rel="noopener">📖 Baca PDF</a>
        <?php endif; ?>
        <form method="post" style="display:inline;margin:0" onsubmit="return confirm('Yakin ingin mengembalikan buku \"<?= e(addslashes($t['judul'])) ?>\" sekarang?')">
          <?= csrf_field() ?>
          <input type="hidden" name="aksi" value="kembalikan_mandiri">
          <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
          <button type="submit" class="btn-kembali-jelas">↩️ Kembalikan</button>
        </form>
      </div>
    </td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$aktif): ?>
    <tr><td colspan="6">Kamu belum meminjam buku apa pun. Silakan cari koleksi di menu <strong>OPAC</strong>.</td></tr>
  <?php endif; ?>
</table>

<!-- Rating & Komentar Buku yang Pernah Dipinjam / Dibaca -->
<?php if ($buku_bisa_diulas && $ada_tabel_ulasan): ?>
<div class="card" style="margin-top:24px">
  <h2 style="margin-top:0">⭐ Rating &amp; Komentar Buku yang Pernah Dipinjam</h2>
  <p style="margin:0 0 12px;font-size:13px">Bagikan penilaian dan komentar agar pemustaka lain bisa membacanya saat memilih buku di OPAC.</p>

  <?php foreach ($buku_bisa_diulas as $b_ul):
    $bid = (int)$b_ul['id'];
    $u_ada = isset($ulasan_saya_map[$bid]) ? $ulasan_saya_map[$bid] : null;
    $r_val = $u_ada ? (int)$u_ada['rating'] : 0;
    $k_val = $u_ada ? (string)$u_ada['komentar'] : '';
  ?>
  <div class="ulasan-list-item">
    <div>
      <strong><?= e($b_ul['kode'] . ' — ' . $b_ul['judul']) ?></strong>
      <?php if ($r_val > 0): ?>
        <div style="font-size:12px;color:#d97706;margin-top:2px">
          <?= str_repeat('★', $r_val) . str_repeat('☆', 5 - $r_val) ?> (<?= $r_val ?>/5)
          <?php if ($k_val !== ''): ?>
            <span style="color:var(--muted)"> — "<?= e($k_val) ?>"</span>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div style="font-size:12px;color:var(--muted);margin-top:2px">Belum diberi rating/komentar</div>
      <?php endif; ?>
    </div>
    <button type="button" class="btn grey" onclick='bukaModalUlasan(<?= $bid ?>, <?= json_encode($b_ul['judul']) ?>, <?= $r_val ?>, <?= json_encode($k_val) ?>)'>
      <?= $r_val > 0 ? '✏️ Edit Rating & Komentar' : '⭐ Beri Rating & Komentar' ?>
    </button>
  </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<h2 style="margin-top:28px">Riwayat Pengembalian &amp; Pembayaran Denda</h2>
<table>
  <tr>
    <th>Kode</th>
    <th>Judul Buku</th>
    <th>Tgl Kembali</th>
    <th>Telat</th>
    <th>Denda</th>
    <th>Metode</th>
    <th>Status Pembayaran</th>
    <th>Aksi</th>
  </tr>
  <?php foreach ($riwayat as $r):
    $hari_t = (int)$r['hari_telat'];
    $nominal_d = (int)$r['denda'];
    $st_b = isset($r['status_denda']) ? (string)$r['status_denda'] : 'belum';
    $metode_t = isset($r['metode_bayar']) ? (string)$r['metode_bayar'] : '';
    $kanal_t = isset($r['kanal_bayar']) ? (string)$r['kanal_bayar'] : '';
    $url_bukti = url_bukti_bayar_ps(isset($r['bukti_bayar']) ? (string)$r['bukti_bayar'] : '');
  ?>
  <tr>
    <td><?= e($r['kode']) ?></td>
    <td><?= e($r['judul']) ?></td>
    <td><?= e($r['tgl_kembali']) ?></td>
    <td><?= $hari_t > 0 ? '<span class="stok-0">' . $hari_t . ' hari</span>' : '<span class="stok-ok">Tepat waktu</span>' ?></td>
    <td>Rp <?= number_format($nominal_d, 0, ',', '.') ?></td>
    <td>
      <?php if ($nominal_d === 0): ?>
        -
      <?php elseif ($metode_t === 'online'): ?>
        <strong>Online</strong><?= $kanal_t !== '' ? '<br><small style="color:var(--muted)">' . e($kanal_t) . '</small>' : '' ?>
      <?php elseif ($metode_t === 'offline'): ?>
        <strong>Offline</strong><br><small style="color:var(--muted)">Meja Sirkulasi</small>
      <?php else: ?>
        <small style="color:var(--muted)">Belum dipilih</small>
      <?php endif; ?>
    </td>
    <td>
      <?php if ($nominal_d === 0): ?>
        <span class="badge-bebas">Tidak Ada Denda</span>
      <?php elseif ($st_b === 'lunas'): ?>
        <span class="badge-lunas">✓ Lunas</span>
      <?php elseif ($st_b === 'menunggu_verifikasi'): ?>
        <span class="badge-verif">⏳ Menunggu Verifikasi</span>
      <?php else: ?>
        <span class="badge-belum">❌ Belum Lunas</span>
      <?php endif; ?>
    </td>
    <td>
      <div class="aksi-pinjam">
        <?php if ($url_bukti !== ''): ?>
          <a class="btn grey" href="<?= e($url_bukti) ?>" target="_blank" rel="noopener">🧾 Bukti</a>
        <?php endif; ?>
        <?php if ($nominal_d > 0 && $st_b !== 'lunas' && $ada_kolom_bayar): ?>
          <button type="button" class="btn-bayar-denda" onclick='bukaModalBayar(<?= (int)$r['id'] ?>, <?= json_encode($r['judul']) ?>, <?= $nominal_d ?>)'>
            💳 <?= $st_b === 'menunggu_verifikasi' ? 'Kirim Ulang Bukti' : 'Bayar Denda' ?>
          </button>
        <?php elseif ($nominal_d === 0 || $st_b === 'lunas'): ?>
          <span style="color:var(--muted);font-size:12px">-</span>
        <?php endif; ?>
      </div>
    </td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$riwayat): ?>
    <tr><td colspan="8">Belum ada riwayat pengembalian buku.</td></tr>
  <?php endif; ?>
</table>

<!-- Modal Rating & Komentar -->
<div class="modal-bayar-bg" id="modalUlasanBuku" onclick="if(event.target===this)tutupModalUlasan()">
  <div class="modal-bayar-box">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
      <h3 style="margin:0;color:var(--primary)">⭐ Rating &amp; Komentar Buku</h3>
      <button type="button" class="btn grey" onclick="tutupModalUlasan()" style="padding:5px 12px">✕</button>
    </div>
    <div style="font-size:14px;font-weight:600;margin-bottom:10px" id="muJudul"></div>

    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="aksi" value="simpan_ulasan">
      <input type="hidden" name="biblio_id" id="muBiblioId" value="">

      <label>Rating (1 - 5 Bintang)</label>
      <select name="rating" id="muRating" required>
        <option value="5">★★★★★ (5 - Sangat Bagus)</option>
        <option value="4">★★★★☆ (4 - Bagus)</option>
        <option value="3">★★★☆☆ (3 - Cukup)</option>
        <option value="2">★★☆☆☆ (2 - Kurang)</option>
        <option value="1">★☆☆☆☆ (1 - Sangat Kurang)</option>
      </select>

      <label>Komentar / Ulasan Pembaca</label>
      <textarea name="komentar" id="muKomentar" rows="3" placeholder="Tulis pendapatmu tentang isi buku ini..."></textarea>

      <button type="submit" style="width:100%">Simpan Rating &amp; Komentar</button>
    </form>
  </div>
</div>

<!-- Modal Pembayaran Denda Online / Offline -->
<div class="modal-bayar-bg" id="modalBayarDenda" onclick="if(event.target===this)tutupModalBayar()">
  <div class="modal-bayar-box">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
      <h3 style="margin:0;color:var(--primary)">Pembayaran Denda</h3>
      <button type="button" class="btn grey" onclick="tutupModalBayar()" style="padding:5px 12px">✕</button>
    </div>

    <div style="font-size:13px;margin-bottom:4px">Koleksi: <strong id="mbJudul"></strong></div>
    <div style="font-size:15px;margin-bottom:10px">Total Tagihan: <strong class="stok-0" id="mbNominal"></strong></div>

    <div class="tab-metode">
      <button type="button" id="btnTabOnline" onclick="pilihMetodeBayar('online')">📱 Bayar Online</button>
      <button type="button" id="btnTabOffline" class="btn grey" onclick="pilihMetodeBayar('offline')">🏢 Bayar Offline</button>
    </div>

    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="aksi" value="bayar_denda_pemustaka">
      <input type="hidden" name="id" id="mbIdTrx" value="">
      <input type="hidden" name="metode_bayar" id="mbMetode" value="online">

      <div id="panelOnline">
        <div class="info-rekening">
          <strong>Tujuan Pembayaran Online Perpustakaan:</strong><br>
          • <strong>BRI / BNI:</strong> 1234-01-009876-53-1 (a.n. Perpustakaan)<br>
          • <strong>QRIS / E-Wallet (DANA/GoPay/OVO):</strong> 0812-3456-7890<br>
          <small>Setelah transfer, unggah bukti pembayaran di bawah ini untuk diverifikasi petugas.</small>
        </div>

        <label>Kanal Pembayaran</label>
        <select name="kanal_bayar">
          <option value="QRIS">QRIS</option>
          <option value="Transfer Bank (BRI/BNI/Mandiri/BCA)">Transfer Bank (BRI / BNI / Mandiri / BCA)</option>
          <option value="E-Wallet (DANA / GoPay / OVO / ShopeePay)">E-Wallet (DANA / GoPay / OVO / ShopeePay)</option>
        </select>

        <label>Upload Bukti Pembayaran (JPG / PNG / PDF, maks. 4 MB)</label>
        <input type="file" name="bukti" id="mbInputBukti" accept=".jpg,.jpeg,.png,.webp,.pdf">

        <button type="submit" class="btn-bayar-denda" style="width:100%">📤 Kirim Bukti Pembayaran Online</button>
      </div>

      <div id="panelOffline" style="display:none">
        <div class="info-rekening">
          <strong>Instruksi Pembayaran Offline (Tunai):</strong><br>
          1. Datang langsung ke <strong>Meja Sirkulasi Perpustakaan</strong>.<br>
          2. Sebutkan nama / nomor anggota dan judul buku yang didenda.<br>
          3. Serahkan uang tunai sesuai nominal tagihan kepada pustakawan agar status langsung diubah menjadi <strong>Lunas</strong>.
        </div>

        <button type="submit" style="width:100%">✅ Konfirmasi Bayar Offline di Perpustakaan</button>
      </div>
    </form>
  </div>
</div>

<script>
function bukaModalUlasan(biblioId, judul, rating, komentar) {
  document.getElementById('muBiblioId').value = biblioId;
  document.getElementById('muJudul').textContent = judul;
  document.getElementById('muRating').value = (rating >= 1 && rating <= 5) ? String(rating) : '5';
  document.getElementById('muKomentar').value = komentar || '';
  document.getElementById('modalUlasanBuku').classList.add('buka');
}
function tutupModalUlasan() {
  document.getElementById('modalUlasanBuku').classList.remove('buka');
}

function bukaModalBayar(id, judul, nominal) {
  document.getElementById('mbIdTrx').value = id;
  document.getElementById('mbJudul').textContent = judul;
  document.getElementById('mbNominal').textContent = 'Rp ' + Number(nominal).toLocaleString('id-ID');
  pilihMetodeBayar('online');
  document.getElementById('modalBayarDenda').classList.add('buka');
}

function tutupModalBayar() {
  document.getElementById('modalBayarDenda').classList.remove('buka');
}

function pilihMetodeBayar(mode) {
  document.getElementById('mbMetode').value = mode;
  var pOn  = document.getElementById('panelOnline');
  var pOff = document.getElementById('panelOffline');
  var bOn  = document.getElementById('btnTabOnline');
  var bOff = document.getElementById('btnTabOffline');
  var inpBukti = document.getElementById('mbInputBukti');

  if (mode === 'online') {
    pOn.style.display = '';
    pOff.style.display = 'none';
    bOn.className = '';
    bOff.className = 'btn grey';
    inpBukti.required = true;
  } else {
    pOn.style.display = 'none';
    pOff.style.display = '';
    bOn.className = 'btn grey';
    bOff.className = '';
    inpBukti.required = false;
  }
}
</script>

<?php include 'footer.php'; ?>
