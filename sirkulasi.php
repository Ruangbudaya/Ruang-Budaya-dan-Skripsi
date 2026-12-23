<?php
require_once 'config.php'; require_pustakawan(); csrf_check();

$lama_pinjam    = defined('LAMA_PINJAM') ? (int)LAMA_PINJAM : 7;
$max_pinjam     = defined('MAX_PINJAM') ? (int)MAX_PINJAM : 5;
$denda_per_hari = defined('DENDA_PER_HARI') ? (int)DENDA_PER_HARI : 1000;

function pastikan_kolom_pembayaran_sirk(PDO $pdo) {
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

$ada_kolom_bayar = pastikan_kolom_pembayaran_sirk($pdo);

function url_bukti_bayar_sirk($nama_file = '') {
    $nama_file = trim((string)$nama_file);
    if ($nama_file === '') return '';
    $bersih = basename(str_replace('\\', '/', $nama_file));
    $kandidat = [
        __DIR__ . '/bukti_bayar/' . $bersih,
        __DIR__ . '/' . ltrim(str_replace('\\', '/', $nama_file), '/')
    ];
    foreach ($kandidat as $path) {
        if (is_file($path)) {
            $rel = str_replace('\\', '/', substr($path, strlen(__DIR__) + 1));
            $parts = explode('/', $rel);
            return implode('/', array_map('rawurlencode', $parts));
        }
    }
    return '';
}

function url_sampul_sirkulasi($sampul_db = '') {
    $dir = __DIR__ . '/sampul';
    if ($sampul_db !== '' && is_file($dir . '/' . basename($sampul_db))) {
        return 'sampul/' . rawurlencode(basename($sampul_db));
    }
    return '';
}

$kolom_anggota_sirk = [];
foreach ($pdo->query('SHOW COLUMNS FROM anggota')->fetchAll() as $col) {
    if (!empty($col['Field'])) $kolom_anggota_sirk[] = $col['Field'];
}
$ada_prodi_anggota = in_array('prodi', $kolom_anggota_sirk, true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = isset($_POST['aksi']) ? $_POST['aksi'] : '';
    if ($aksi === 'pinjam') {
        $anggota_id = (int)(isset($_POST['anggota_id']) ? $_POST['anggota_id'] : 0);
        $biblio_id  = (int)(isset($_POST['biblio_id']) ? $_POST['biblio_id'] : 0);

        $pdo->beginTransaction();

        $st_aktif = $pdo->prepare('SELECT COUNT(*) FROM sirkulasi WHERE anggota_id = ? AND tgl_kembali IS NULL');
        $st_aktif->execute([$anggota_id]);
        if ((int)$st_aktif->fetchColumn() >= $max_pinjam) {
            $pdo->rollBack();
            flash('Gagal: anggota sudah mencapai batas maksimal ' . $max_pinjam . ' buku aktif yang dipinjam.');
        } else {
            $b = $pdo->prepare('SELECT stok FROM bibliografi WHERE id=? FOR UPDATE');
            $b->execute([$biblio_id]);
            $stok = $b->fetchColumn();
            if ($stok === false || $stok < 1) {
                $pdo->rollBack();
                flash('Stok koleksi habis.');
            } else {
                $pdo->prepare('INSERT INTO sirkulasi (anggota_id,biblio_id,tgl_pinjam,tgl_jatuh_tempo) VALUES (?,?,CURDATE(),DATE_ADD(CURDATE(), INTERVAL ? DAY))')
                    ->execute([$anggota_id, $biblio_id, $lama_pinjam]);
                $pdo->prepare('UPDATE bibliografi SET stok = stok - 1 WHERE id=?')
                    ->execute([$biblio_id]);
                $pdo->commit();
                flash('Peminjaman berhasil, stok berkurang.');
            }
        }
    } elseif ($aksi === 'perpanjang') {
        $pdo->beginTransaction();
        $s = $pdo->prepare('SELECT * FROM sirkulasi WHERE id=? AND tgl_kembali IS NULL FOR UPDATE');
        $s->execute([(int)$_POST['id']]);
        $t = $s->fetch();
        if (!$t) {
            $pdo->rollBack();
            flash('Transaksi tidak ditemukan / sudah dikembalikan.');
        } elseif (hitung_telat($t['tgl_jatuh_tempo']) > 0) {
            $pdo->rollBack();
            flash('Koleksi yang sudah terlambat tidak dapat diperpanjang; silakan kembalikan dan bayar denda.');
        } else {
            $pdo->prepare('UPDATE sirkulasi SET tgl_jatuh_tempo = DATE_ADD(tgl_jatuh_tempo, INTERVAL ? DAY) WHERE id=?')
                ->execute([$lama_pinjam, $t['id']]);
            $pdo->commit();
            flash('Masa pinjam berhasil diperpanjang ' . $lama_pinjam . ' hari.');
        }
    } elseif ($aksi === 'kembali') {
        $pdo->beginTransaction();
        $s = $pdo->prepare('SELECT * FROM sirkulasi WHERE id=? AND tgl_kembali IS NULL FOR UPDATE');
        $s->execute([(int)$_POST['id']]);
        $t = $s->fetch();
        if (!$t) {
            $pdo->rollBack();
            flash('Transaksi tidak ditemukan / sudah dikembalikan.');
        } else {
            $telat = hitung_telat($t['tgl_jatuh_tempo']);
            $denda = $telat * $denda_per_hari;
            if ($ada_kolom_bayar) {
                $status_awal = ($denda > 0) ? 'belum' : 'lunas';
                $pdo->prepare('UPDATE sirkulasi SET tgl_kembali=CURDATE(), hari_telat=?, denda=?, status_denda=? WHERE id=?')
                    ->execute([$telat, $denda, $status_awal, $t['id']]);
            } else {
                $pdo->prepare('UPDATE sirkulasi SET tgl_kembali=CURDATE(), hari_telat=?, denda=? WHERE id=?')
                    ->execute([$telat, $denda, $t['id']]);
            }
            $pdo->prepare('UPDATE bibliografi SET stok = stok + 1 WHERE id=?')
                ->execute([$t['biblio_id']]);
            $pdo->commit();
            flash($telat > 0
                ? "Dikembalikan, telat $telat hari. Denda Rp " . number_format($denda, 0, ',', '.') . " (Status: Belum Lunas)."
                : 'Dikembalikan tepat waktu, stok bertambah.');
        }
    } elseif ($aksi === 'lunas_offline' && $ada_kolom_bayar) {
        $id_trx = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $pdo->prepare("UPDATE sirkulasi SET status_denda = 'lunas', metode_bayar = 'offline', kanal_bayar = 'Tunai di Meja Sirkulasi', tgl_bayar = NOW() WHERE id = ? AND denda > 0")
            ->execute([$id_trx]);
        flash('Pembayaran denda Offline (Tunai) dicatat LUNAS.');
    } elseif ($aksi === 'verifikasi_online' && $ada_kolom_bayar) {
        $id_trx = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $pdo->prepare("UPDATE sirkulasi SET status_denda = 'lunas', tgl_bayar = COALESCE(tgl_bayar, NOW()) WHERE id = ? AND denda > 0")
            ->execute([$id_trx]);
        flash('Pembayaran denda Online berhasil diverifikasi LUNAS.');
    } elseif ($aksi === 'tolak_atau_batal' && $ada_kolom_bayar) {
        $id_trx = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        $pdo->prepare("UPDATE sirkulasi SET status_denda = 'belum' WHERE id = ? AND denda > 0")
            ->execute([$id_trx]);
        flash('Status denda dikembalikan menjadi BELUM LUNAS.');
    }
    header('Location: sirkulasi.php'); exit;
}

$q_aktif   = trim(isset($_GET['q_aktif']) ? $_GET['q_aktif'] : '');
$f_prodi   = trim(isset($_GET['prodi']) ? $_GET['prodi'] : '');
$q_riwayat = trim(isset($_GET['q']) ? $_GET['q'] : '');
$f_bayar   = trim(isset($_GET['bayar']) ? $_GET['bayar'] : '');

$prodi_opsi = [];
if ($ada_prodi_anggota) {
    $st_pr = $pdo->query("SELECT DISTINCT TRIM(prodi) AS prodi FROM anggota WHERE prodi IS NOT NULL AND TRIM(prodi) <> '' ORDER BY prodi ASC");
    foreach ($st_pr->fetchAll() as $pr_row) {
        $prodi_opsi[] = $pr_row['prodi'];
    }
}

$anggota = $pdo->query('SELECT id,no_anggota,nama FROM anggota ORDER BY nama')->fetchAll();
$koleksi = $pdo->query('SELECT id,kode,judul,stok FROM bibliografi WHERE stok>0 ORDER BY judul')->fetchAll();

$sel_prodi_sql = $ada_prodi_anggota ? ', a.prodi' : ', \'\' AS prodi';
$where_aktif = ['s.tgl_kembali IS NULL'];
$params_aktif = [];

if ($q_aktif !== '') {
    $like_a = '%' . $q_aktif . '%';
    $sub_a = ['a.nama LIKE ?', 'a.no_anggota LIKE ?', 'b.kode LIKE ?', 'b.judul LIKE ?'];
    $params_aktif[] = $like_a;
    $params_aktif[] = $like_a;
    $params_aktif[] = $like_a;
    $params_aktif[] = $like_a;
    if ($ada_prodi_anggota) {
        $sub_a[] = 'a.prodi LIKE ?';
        $params_aktif[] = $like_a;
    }
    $where_aktif[] = '(' . implode(' OR ', $sub_a) . ')';
}

if ($f_prodi !== '') {
    if ($f_prodi === '__UMUM__') {
        if ($ada_prodi_anggota) {
            $where_aktif[] = "(a.prodi IS NULL OR TRIM(a.prodi) = '' OR LOWER(TRIM(a.prodi)) = 'umum')";
        }
    } elseif ($ada_prodi_anggota) {
        $where_aktif[] = 'TRIM(a.prodi) = ?';
        $params_aktif[] = $f_prodi;
    }
}

$sql_aktif = 'SELECT s.*, a.nama, a.no_anggota' . $sel_prodi_sql . ', b.judul, b.kode, b.pengarang, b.sampul '
           . 'FROM sirkulasi s '
           . 'JOIN anggota a ON a.id=s.anggota_id '
           . 'JOIN bibliografi b ON b.id=s.biblio_id '
           . 'WHERE ' . implode(' AND ', $where_aktif)
           . ' ORDER BY s.tgl_jatuh_tempo';
$st_aktif = $pdo->prepare($sql_aktif);
$st_aktif->execute($params_aktif);
$aktif = $st_aktif->fetchAll();

$where_riw = ['s.tgl_kembali IS NOT NULL'];
$params_riw = [];
if ($q_riwayat !== '') {
    $where_riw[] = '(a.nama LIKE ? OR b.judul LIKE ?)';
    $params_riw[] = "%$q_riwayat%";
    $params_riw[] = "%$q_riwayat%";
}
if ($ada_kolom_bayar && $f_bayar !== '') {
    if ($f_bayar === 'verif') {
        $where_riw[] = "s.denda > 0 AND s.status_denda = 'menunggu_verifikasi'";
    } elseif ($f_bayar === 'belum') {
        $where_riw[] = "s.denda > 0 AND s.status_denda = 'belum'";
    } elseif ($f_bayar === 'lunas') {
        $where_riw[] = "s.denda > 0 AND s.status_denda = 'lunas'";
    }
}

$sql_riwayat = 'SELECT s.*, a.nama, b.judul FROM sirkulasi s JOIN anggota a ON a.id=s.anggota_id JOIN bibliografi b ON b.id=s.biblio_id WHERE '
             . implode(' AND ', $where_riw)
             . ' ORDER BY (s.status_denda = \'menunggu_verifikasi\') DESC, s.tgl_kembali DESC, s.id DESC LIMIT 30';
$st_riwayat = $pdo->prepare($sql_riwayat);
$st_riwayat->execute($params_riw);
$riwayat = $st_riwayat->fetchAll();

include 'header.php';
?>

<style>
.sirk-filter-aktif {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
  align-items: center;
  margin: 0;
}
.sirk-cari-riwayat-row {
  display: flex;
  gap: 10px;
  align-items: center;
  width: 100%;
}
.sirk-filter-riwayat-row {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
  align-items: center;
  width: 100%;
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
table form button.btn-perpanjang,
button.btn-perpanjang,
.btn-perpanjang {
  background: #f97316 !important;
  background-color: #f97316 !important;
  background-image: none !important;
  color: #ffffff !important;
  -webkit-text-fill-color: #ffffff !important;
  border: 0 !important;
  box-shadow: none !important;
}
table form button.btn-perpanjang:hover,
table form button.btn-perpanjang:focus,
table form button.btn-perpanjang:active,
button.btn-perpanjang:hover,
button.btn-perpanjang:focus,
button.btn-perpanjang:active,
.btn-perpanjang:hover {
  background: #ea580c !important;
  background-color: #ea580c !important;
  background-image: none !important;
  color: #ffffff !important;
  -webkit-text-fill-color: #ffffff !important;
}
.btn-lunas {
  background: #16a34a !important;
  background-image: none !important;
  color: #ffffff !important;
  box-shadow: none !important;
}
.btn-lunas:hover {
  background: #15803d !important;
}
.btn-lihat-bukti {
  background: #2563eb !important;
  background-image: none !important;
  color: #ffffff !important;
  box-shadow: none !important;
}
.sirk-modal-bg {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.65);
  z-index: 120;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.sirk-modal-bg.buka {
  display: flex;
}
.sirk-modal-box {
  background: var(--card, #ffffff);
  color: inherit;
  border-radius: 18px;
  max-width: 340px;
  width: 100%;
  padding: 18px;
  box-shadow: 0 20px 45px rgba(0, 0, 0, 0.35);
}
.sirk-modal-cover {
  width: 100%;
  aspect-ratio: 3/4;
  border-radius: 12px;
  overflow: hidden;
  background: rgba(124, 92, 255, 0.08);
  display: flex;
  align-items: center;
  justify-content: center;
  margin-bottom: 12px;
}
.sirk-modal-cover img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.sirk-sampul-kosong {
  font-size: 12px;
  text-align: center;
  color: var(--muted, #94a3b8);
  padding: 12px;
}
.bukti-modal-bg {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.68);
  z-index: 160;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.bukti-modal-bg.buka {
  display: flex;
}
.bukti-modal-box {
  background: var(--card, #ffffff);
  color: inherit;
  max-width: 540px;
  width: 100%;
  border-radius: 20px;
  padding: 22px;
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.38);
  max-height: 92vh;
  overflow-y: auto;
}
.bukti-preview-wrap {
  margin: 12px 0 16px;
  padding: 12px;
  border-radius: 14px;
  background: rgba(15, 23, 42, 0.04);
  border: 1px solid var(--line, #dce9f9);
  text-align: center;
}
.bukti-preview-wrap img {
  max-width: 100%;
  max-height: 350px;
  border-radius: 10px;
  display: inline-block;
}
</style>

<div class="card"><h2>Peminjaman</h2>
<p>Lama pinjam <?= $lama_pinjam ?> hari, maksimal <?= $max_pinjam ?> buku aktif per anggota, denda Rp <?= number_format($denda_per_hari,0,',','.') ?>/hari keterlambatan.</p>
<form method="post"><?= csrf_field() ?><input type="hidden" name="aksi" value="pinjam"><div class="row">
  <div><label>Anggota</label><select name="anggota_id" required>
    <?php foreach ($anggota as $a): ?><option value="<?= $a['id'] ?>"><?= e($a['no_anggota'].' — '.$a['nama']) ?></option><?php endforeach; ?></select></div>
  <div><label>Koleksi (stok tersedia)</label><select name="biblio_id" required>
    <?php foreach ($koleksi as $k): ?><option value="<?= $k['id'] ?>"><?= e($k['kode'].' — '.$k['judul'].' ('.$k['stok'].')') ?></option><?php endforeach; ?></select></div>
</div><button>Pinjam</button></form></div>

<h2>Sedang Dipinjam</h2>
<div class="card" style="padding:14px;margin-bottom:14px">
  <form method="get" class="sirk-filter-aktif">
    <?php if ($q_riwayat !== ''): ?><input type="hidden" name="q" value="<?= e($q_riwayat) ?>"><?php endif; ?>
    <?php if ($f_bayar !== ''): ?><input type="hidden" name="bayar" value="<?= e($f_bayar) ?>"><?php endif; ?>
    <input name="q_aktif" value="<?= e($q_aktif) ?>" placeholder="Cari nama anggota, no. anggota, kode, atau judul buku..." style="margin:0;flex:1;min-width:210px">
    <select name="prodi" style="margin:0;min-width:170px">
      <option value="">Semua (Prodi &amp; Umum)</option>
      <option value="__UMUM__" <?= $f_prodi === '__UMUM__' ? 'selected' : '' ?>>Umum / Belum Isi Prodi</option>
      <?php foreach ($prodi_opsi as $pr): ?>
        <option value="<?= e($pr) ?>" <?= $f_prodi === $pr ? 'selected' : '' ?>><?= e($pr) ?></option>
      <?php endforeach; ?>
    </select>
    <button>Cari</button>
    <?php if ($q_aktif !== '' || $f_prodi !== ''): ?>
      <a class="btn grey" href="sirkulasi.php<?= ($q_riwayat !== '' || $f_bayar !== '') ? ('?' . http_build_query(array_filter(['q' => $q_riwayat, 'bayar' => $f_bayar]))) : '' ?>">Reset</a>
    <?php endif; ?>
  </form>
</div>

<table><tr><th>Anggota</th><th>Koleksi</th><th>Tgl Pinjam</th><th>Jatuh Tempo</th><th>Status</th><th>Aksi</th></tr>
<?php foreach ($aktif as $t):
  $telat = hitung_telat($t['tgl_jatuh_tempo']);
  $url_smp = url_sampul_sirkulasi(isset($t['sampul']) ? (string)$t['sampul'] : '');
  $prodi_tampil = isset($t['prodi']) && trim((string)$t['prodi']) !== '' ? trim((string)$t['prodi']) : 'Umum';
  $info_json = htmlspecialchars(json_encode([
    'judul' => $t['judul'],
    'kode' => $t['kode'],
    'pengarang' => isset($t['pengarang']) ? $t['pengarang'] : '',
    'sampul' => $url_smp
  ]), ENT_QUOTES, 'UTF-8');
?>
<tr>
  <td>
    <?= e($t['no_anggota'].' — '.$t['nama']) ?>
    <div style="font-size:11px;color:var(--muted)"><?= e($prodi_tampil) ?></div>
  </td>
  <td><?= e($t['kode'].' — '.$t['judul']) ?></td>
  <td><?= e($t['tgl_pinjam']) ?></td>
  <td><?= e($t['tgl_jatuh_tempo']) ?></td>
  <td><?= $telat > 0 ? "<span class='stok-0'>Telat $telat hari (denda Rp ".number_format($telat*$denda_per_hari,0,',','.').")</span>" : '<span class="stok-ok">Dipinjam</span>' ?></td>
  <td>
    <button type="button" class="btn grey" onclick='bukaSampulPinjaman(<?= $info_json ?>)'>🖼️ Sampul</button>
    <?php if ($telat === 0): ?>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="aksi" value="perpanjang"><input type="hidden" name="id" value="<?= $t['id'] ?>"><button type="submit" class="btn-perpanjang" style="color:#ffffff">Perpanjang</button></form>
    <?php endif; ?>
    <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="aksi" value="kembali"><input type="hidden" name="id" value="<?= $t['id'] ?>"><button>Kembalikan</button></form>
  </td>
</tr>
<?php endforeach; if (!$aktif): ?><tr><td colspan="6">Tidak ada data peminjaman aktif yang cocok.</td></tr><?php endif; ?></table>

<div class="sirk-modal-bg" id="modalSampulSirkulasi" onclick="if(event.target===this)tutupSampulPinjaman()">
  <div class="sirk-modal-box">
    <div class="sirk-modal-cover" id="sirkModalCover"></div>
    <div id="sirkModalJudul" style="font-weight:700;font-size:15px;margin-bottom:4px"></div>
    <div id="sirkModalMeta" style="font-size:12px;color:var(--muted,#94a3b8);margin-bottom:14px"></div>
    <button type="button" class="btn grey" onclick="tutupSampulPinjaman()" style="width:100%">Tutup</button>
  </div>
</div>

<h2 style="margin-top:28px">Riwayat Pengembalian &amp; Pembayaran Denda (Online / Offline)</h2>
<div class="card" style="padding:16px;margin-bottom:14px">
  <form method="get" style="display:flex;flex-direction:column;gap:10px;margin:0">
    <?php if ($q_aktif !== ''): ?><input type="hidden" name="q_aktif" value="<?= e($q_aktif) ?>"><?php endif; ?>
    <?php if ($f_prodi !== ''): ?><input type="hidden" name="prodi" value="<?= e($f_prodi) ?>"><?php endif; ?>
    <div class="sirk-cari-riwayat-row">
      <input name="q" value="<?= e($q_riwayat) ?>" placeholder="Cari riwayat berdasarkan nama anggota atau judul koleksi..." style="margin:0;flex:1;min-width:220px">
      <button type="submit">Cari</button>
    </div>
    <div class="sirk-filter-riwayat-row">
      <?php if ($ada_kolom_bayar): ?>
        <select name="bayar" style="margin:0;flex:1;min-width:210px">
          <option value="">Semua Status Pembayaran</option>
          <option value="verif" <?= $f_bayar === 'verif' ? 'selected' : '' ?>>Menunggu Verifikasi Online</option>
          <option value="belum" <?= $f_bayar === 'belum' ? 'selected' : '' ?>>Belum Lunas</option>
          <option value="lunas" <?= $f_bayar === 'lunas' ? 'selected' : '' ?>>Sudah Lunas</option>
        </select>
      <?php endif; ?>
      <button type="submit" class="btn grey">Filter</button>
      <?php if ($q_riwayat !== '' || $f_bayar !== ''): ?>
        <a class="btn grey" href="sirkulasi.php<?= ($q_aktif !== '' || $f_prodi !== '') ? ('?' . http_build_query(array_filter(['q_aktif' => $q_aktif, 'prodi' => $f_prodi]))) : '' ?>">Reset</a>
      <?php endif; ?>
    </div>
  </form>
</div>
<table>
  <tr>
    <th>Anggota</th>
    <th>Koleksi</th>
    <th>Kembali</th>
    <th>Telat</th>
    <th>Denda</th>
    <th>Metode &amp; Bukti</th>
    <th>Status</th>
    <th>Aksi</th>
  </tr>
<?php foreach ($riwayat as $t):
  $nominal_denda = (int)$t['denda'];
  $st_bayar = isset($t['status_denda']) ? (string)$t['status_denda'] : 'belum';
  $metode_t = isset($t['metode_bayar']) ? (string)$t['metode_bayar'] : '';
  $kanal_t = isset($t['kanal_bayar']) ? (string)$t['kanal_bayar'] : '';
  $nama_file_b = isset($t['bukti_bayar']) ? (string)$t['bukti_bayar'] : '';
  $tgl_b = isset($t['tgl_bayar']) ? (string)$t['tgl_bayar'] : '';
  $url_bukti = url_bukti_bayar_sirk($nama_file_b);
  $punya_bukti = ($url_bukti !== '' || $nama_file_b !== '' || $metode_t === 'online');

  $bukti_payload = htmlspecialchars(json_encode([
    'id' => (int)$t['id'],
    'anggota' => (string)$t['nama'],
    'judul' => (string)$t['judul'],
    'nominal' => $nominal_denda,
    'metode' => $metode_t !== '' ? strtoupper($metode_t) : '-',
    'kanal' => $kanal_t !== '' ? $kanal_t : '-',
    'nama_file' => $nama_file_b,
    'tgl_bayar' => $tgl_b !== '' ? $tgl_b : '-',
    'status' => $st_bayar,
    'url_bukti' => $url_bukti
  ]), ENT_QUOTES, 'UTF-8');
?>
  <tr>
    <td><?= e($t['nama']) ?></td>
    <td><?= e($t['judul']) ?></td>
    <td><?= e($t['tgl_kembali']) ?></td>
    <td><?= (int)$t['hari_telat'] ?> hari</td>
    <td>Rp <?= number_format($nominal_denda,0,',','.') ?></td>
    <td>
      <?php if ($nominal_denda === 0): ?>
        -
      <?php elseif ($metode_t === 'online' || $punya_bukti): ?>
        <strong>Online</strong><?= $kanal_t !== '' ? ' (' . e($kanal_t) . ')' : '' ?>
        <?php if ($punya_bukti): ?>
          <br><button type="button" class="btn-lihat-bukti" style="padding:5px 10px;font-size:11px;margin-top:4px" onclick='bukaBuktiPembayaran(<?= $bukti_payload ?>)'>🧾 Lihat Bukti</button>
        <?php endif; ?>
      <?php elseif ($metode_t === 'offline'): ?>
        <strong>Offline</strong><br><small style="color:var(--muted)">Tunai di Meja Sirkulasi</small>
      <?php else: ?>
        <small style="color:var(--muted)">Belum bayar</small>
      <?php endif; ?>
    </td>
    <td>
      <?php if ($nominal_denda === 0): ?>
        <span class="badge-bebas">Tidak Ada Denda</span>
      <?php elseif ($st_bayar === 'lunas'): ?>
        <span class="badge-lunas">✓ Lunas</span>
      <?php elseif ($st_bayar === 'menunggu_verifikasi'): ?>
        <span class="badge-verif">⏳ Menunggu Verifikasi</span>
      <?php else: ?>
        <span class="badge-belum">❌ Belum Lunas</span>
      <?php endif; ?>
    </td>
    <td>
      <?php if ($nominal_denda > 0 && $ada_kolom_bayar): ?>
        <?php if ($st_bayar === 'menunggu_verifikasi'): ?>
          <form method="post" style="display:inline;margin:0">
            <?= csrf_field() ?>
            <input type="hidden" name="aksi" value="verifikasi_online">
            <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
            <button type="submit" class="btn-lunas">✓ Verifikasi Lunas</button>
          </form>
          <form method="post" style="display:inline;margin:0">
            <?= csrf_field() ?>
            <input type="hidden" name="aksi" value="tolak_atau_batal">
            <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
            <button type="submit" class="btn red">✕ Tolak</button>
          </form>
        <?php elseif ($st_bayar === 'lunas'): ?>
          <form method="post" style="display:inline;margin:0">
            <?= csrf_field() ?>
            <input type="hidden" name="aksi" value="tolak_atau_batal">
            <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
            <button type="submit" class="btn grey">Batalkan Lunas</button>
          </form>
        <?php else: ?>
          <form method="post" style="display:inline;margin:0">
            <?= csrf_field() ?>
            <input type="hidden" name="aksi" value="lunas_offline">
            <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
            <button type="submit" class="btn-lunas">💵 Lunas (Offline)</button>
          </form>
        <?php endif; ?>
      <?php else: ?>
        <span style="color:var(--muted);font-size:12px">-</span>
      <?php endif; ?>
    </td>
  </tr>
<?php endforeach; if (!$riwayat): ?><tr><td colspan="8">Belum ada riwayat.</td></tr><?php endif; ?>
</table>

<div class="bukti-modal-bg" id="modalBuktiPembayaran" onclick="if(event.target===this)tutupBuktiPembayaran()">
  <div class="bukti-modal-box">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
      <h3 style="margin:0;color:var(--primary)">🧾 Bukti Pembayaran Denda</h3>
      <button type="button" class="btn grey" onclick="tutupBuktiPembayaran()" style="padding:5px 12px">✕</button>
    </div>
    <div style="font-size:13px;line-height:1.6">
      <div>Anggota: <strong id="bpAnggota"></strong></div>
      <div>Koleksi: <strong id="bpJudul"></strong></div>
      <div>Denda: <strong class="stok-0" id="bpNominal"></strong></div>
      <div>Metode / Kanal: <strong id="bpKanal"></strong></div>
      <div>Waktu Bayar: <span id="bpWaktu"></span></div>
    </div>
    <div class="bukti-preview-wrap" id="bpPreview"></div>
    <div id="bpAksi" style="display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end"></div>
  </div>
</div>

<script>
var CSRF_VAL = <?= json_encode(csrf()) ?>;

function bukaSampulPinjaman(info) {
  var box = document.getElementById('sirkModalCover');
  box.innerHTML = '';
  if (info.sampul) {
    var img = document.createElement('img');
    img.src = info.sampul;
    img.alt = info.judul || 'Sampul Buku';
    box.appendChild(img);
  } else {
    var kosong = document.createElement('div');
    kosong.className = 'sirk-sampul-kosong';
    kosong.textContent = 'Sampul belum tersedia';
    box.appendChild(kosong);
  }
  document.getElementById('sirkModalJudul').textContent = (info.kode ? info.kode + ' — ' : '') + (info.judul || '');
  document.getElementById('sirkModalMeta').textContent = info.pengarang ? ('Pengarang: ' + info.pengarang) : '';
  document.getElementById('modalSampulSirkulasi').classList.add('buka');
}
function tutupSampulPinjaman() {
  document.getElementById('modalSampulSirkulasi').classList.remove('buka');
}

function bukaBuktiPembayaran(d) {
  document.getElementById('bpAnggota').textContent = d.anggota || '-';
  document.getElementById('bpJudul').textContent = d.judul || '-';
  document.getElementById('bpNominal').textContent = 'Rp ' + Number(d.nominal || 0).toLocaleString('id-ID');
  document.getElementById('bpKanal').textContent = (d.metode || '-') + (d.kanal && d.kanal !== '-' ? (' (' + d.kanal + ')') : '');
  document.getElementById('bpWaktu').textContent = d.tgl_bayar || '-';

  var wrap = document.getElementById('bpPreview');
  if (!d.url_bukti) {
    wrap.innerHTML = '<div style="padding:16px;font-size:13px;color:var(--muted)">File bukti belum ditemukan di folder <code>bukti_bayar/</code>' + (d.nama_file ? (' (<code>' + d.nama_file + '</code>)') : '') + '.</div>';
  } else if (/\.pdf($|\?)/i.test(d.url_bukti)) {
    wrap.innerHTML = '<a class="btn" href="' + d.url_bukti + '" target="_blank" rel="noopener">📄 Buka Bukti PDF</a>';
  } else {
    wrap.innerHTML = '<img src="' + d.url_bukti + '" alt="Bukti Transfer"><div style="margin-top:8px"><a href="' + d.url_bukti + '" target="_blank" rel="noopener" style="font-size:12px">Buka ukuran penuh ↗</a></div>';
  }

  var aksi = document.getElementById('bpAksi');
  if (d.status === 'lunas') {
    aksi.innerHTML = '<span class="badge-lunas">✓ Sudah Lunas</span>';
  } else {
    aksi.innerHTML =
      '<form method="post" style="margin:0">' +
        '<input type="hidden" name="csrf" value="' + CSRF_VAL + '">' +
        '<input type="hidden" name="aksi" value="tolak_atau_batal">' +
        '<input type="hidden" name="id" value="' + d.id + '">' +
        '<button type="submit" class="btn red">✕ Tolak</button>' +
      '</form>' +
      '<form method="post" style="margin:0">' +
        '<input type="hidden" name="csrf" value="' + CSRF_VAL + '">' +
        '<input type="hidden" name="aksi" value="verifikasi_online">' +
        '<input type="hidden" name="id" value="' + d.id + '">' +
        '<button type="submit" class="btn-lunas">✓ Verifikasi Lunas</button>' +
      '</form>';
  }

  document.getElementById('modalBuktiPembayaran').classList.add('buka');
}
function tutupBuktiPembayaran() {
  document.getElementById('modalBuktiPembayaran').classList.remove('buka');
}
</script>
<?php include 'footer.php'; ?>
<?php include 'footer.php'; ?>
