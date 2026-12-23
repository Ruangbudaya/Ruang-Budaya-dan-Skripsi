<?php
require_once 'config.php'; require_pustakawan(); csrf_check();

function pastikan_kolom_sinopsis_biblio(PDO $pdo) {
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM bibliografi')->fetchAll() as $c) {
        if (!empty($c['Field'])) $cols[] = $c['Field'];
    }
    if (!in_array('sinopsis', $cols, true)) {
        try {
            $pdo->exec('ALTER TABLE bibliografi ADD COLUMN sinopsis TEXT NULL DEFAULT NULL');
        } catch (Exception $e) {
            return false;
        }
    }
    return true;
}

function pastikan_kolom_media_biblio(PDO $pdo) {
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM bibliografi')->fetchAll() as $c) {
        if (!empty($c['Field'])) $cols[] = $c['Field'];
    }
    $alter = [];
    if (!in_array('sampul', $cols, true)) {
        $alter[] = 'ADD COLUMN sampul VARCHAR(255) NULL DEFAULT NULL';
    }
    if (!in_array('file_pdf', $cols, true)) {
        $alter[] = 'ADD COLUMN file_pdf VARCHAR(255) NULL DEFAULT NULL';
    }
    if ($alter) {
        try {
            $pdo->exec('ALTER TABLE bibliografi ' . implode(', ', $alter));
        } catch (Exception $e) {
            // abaikan jika tidak diizinkan
        }
    }
    return pastikan_kolom_sinopsis_biblio($pdo);
}

$ada_sinopsis = pastikan_kolom_media_biblio($pdo);

function unggah_sampul_buku($field = 'sampul') {
    if (empty($_FILES[$field]['name']) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        return null;
    }
    $ext = strtolower(pathinfo($_FILES[$field]['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        return '__ERR_EXT__';
    }
    if ($_FILES[$field]['size'] > 3 * 1024 * 1024) {
        return '__ERR_SIZE__';
    }
    $dir = __DIR__ . '/sampul';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $nama = 'sampul_' . time() . '_' . rand(100, 999) . '.' . $ext;
    if (move_uploaded_file($_FILES[$field]['tmp_name'], $dir . '/' . $nama)) {
        return $nama;
    }
    return null;
}

function unggah_ebook_pdf($field = 'ebook_pdf') {
    if (empty($_FILES[$field]['name']) || $_FILES[$field]['error'] !== UPLOAD_ERR_OK) {
        return null;
    }
    $ext = strtolower(pathinfo($_FILES[$field]['name'], PATHINFO_EXTENSION));
    if ($ext !== 'pdf') {
        return '__ERR_EXT__';
    }
    if ($_FILES[$field]['size'] > 20 * 1024 * 1024) {
        return '__ERR_SIZE__';
    }
    $dir = __DIR__ . '/ebook';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $nama = 'ebook_' . time() . '_' . rand(100, 999) . '.pdf';
    if (move_uploaded_file($_FILES[$field]['tmp_name'], $dir . '/' . $nama)) {
        return $nama;
    }
    return null;
}

function url_sampul_biblio($sampul_db = '') {
    $dir = __DIR__ . '/sampul';
    if ($sampul_db !== '' && is_file($dir . '/' . basename($sampul_db))) {
        return 'sampul/' . rawurlencode(basename($sampul_db));
    }
    return '';
}

function url_ebook_biblio($kode, $judul, $file_db = '') {
    $dir = __DIR__ . '/ebook';
    if (!is_dir($dir)) return null;
    if ($file_db !== '') {
        $bersih = basename($file_db);
        if (is_file($dir . '/' . $bersih)) {
            return 'ebook/' . rawurlencode($bersih);
        }
    }
    $norm_judul = preg_replace('/[^a-z0-9]/', '', strtolower((string)$judul));
    $norm_kode  = preg_replace('/[^a-z0-9]/', '', strtolower((string)$kode));
    foreach (scandir($dir) as $f) {
        if ($f === '.' || $f === '..' || !preg_match('/\.pdf$/i', $f)) continue;
        $norm_file = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($f, PATHINFO_FILENAME)));
        if ($norm_file === '') continue;
        if (($norm_judul !== '' && (strpos($norm_file, $norm_judul) !== false || strpos($norm_judul, $norm_file) !== false)) ||
            ($norm_kode !== '' && strpos($norm_file, $norm_kode) !== false)) {
            return 'ebook/' . rawurlencode($f);
        }
    }
    return null;
}

function cari_duplikat_bibliografi(PDO $pdo, $kode, $judul, $pengarang, $isbn, $exclude_id = 0) {
    $alasan = [];
    $kode_bersih = trim((string)$kode);
    $judul_bersih = trim((string)$judul);
    $pengarang_bersih = trim((string)$pengarang);
    $isbn_bersih = trim((string)$isbn);

    if ($kode_bersih !== '') {
        if ($exclude_id > 0) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM bibliografi WHERE LOWER(TRIM(kode)) = LOWER(?) AND id <> ?');
            $st->execute([$kode_bersih, $exclude_id]);
        } else {
            $st = $pdo->prepare('SELECT COUNT(*) FROM bibliografi WHERE LOWER(TRIM(kode)) = LOWER(?)');
            $st->execute([$kode_bersih]);
        }
        if ((int)$st->fetchColumn() > 0) {
            $alasan[] = 'Kode Koleksi "' . $kode_bersih . '" sudah terdaftar';
        }
    }

    if ($isbn_bersih !== '') {
        if ($exclude_id > 0) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM bibliografi WHERE isbn IS NOT NULL AND TRIM(isbn) <> '' AND REPLACE(TRIM(isbn), '-', '') = REPLACE(?, '-', '') AND id <> ?");
            $st->execute([$isbn_bersih, $exclude_id]);
        } else {
            $st = $pdo->prepare("SELECT COUNT(*) FROM bibliografi WHERE isbn IS NOT NULL AND TRIM(isbn) <> '' AND REPLACE(TRIM(isbn), '-', '') = REPLACE(?, '-', '')");
            $st->execute([$isbn_bersih]);
        }
        if ((int)$st->fetchColumn() > 0) {
            $alasan[] = 'ISBN "' . $isbn_bersih . '" sudah terdaftar';
        }
    }

    if ($judul_bersih !== '') {
        if ($pengarang_bersih !== '') {
            if ($exclude_id > 0) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM bibliografi WHERE LOWER(TRIM(judul)) = LOWER(?) AND LOWER(TRIM(pengarang)) = LOWER(?) AND id <> ?');
                $st->execute([$judul_bersih, $pengarang_bersih, $exclude_id]);
            } else {
                $st = $pdo->prepare('SELECT COUNT(*) FROM bibliografi WHERE LOWER(TRIM(judul)) = LOWER(?) AND LOWER(TRIM(pengarang)) = LOWER(?)');
                $st->execute([$judul_bersih, $pengarang_bersih]);
            }
        } else {
            if ($exclude_id > 0) {
                $st = $pdo->prepare('SELECT COUNT(*) FROM bibliografi WHERE LOWER(TRIM(judul)) = LOWER(?) AND id <> ?');
                $st->execute([$judul_bersih, $exclude_id]);
            } else {
                $st = $pdo->prepare('SELECT COUNT(*) FROM bibliografi WHERE LOWER(TRIM(judul)) = LOWER(?)');
                $st->execute([$judul_bersih]);
            }
        }
        if ((int)$st->fetchColumn() > 0) {
            $alasan[] = 'judul "' . $judul_bersih . '" sudah ada di katalog';
        }
    }

    return $alasan;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = isset($_POST['aksi']) ? $_POST['aksi'] : '';

    if ($aksi === 'tambah') {
        $kode_in      = trim(isset($_POST['kode']) ? $_POST['kode'] : '');
        $judul_in     = trim(isset($_POST['judul']) ? $_POST['judul'] : '');
        $pengarang_in = trim(isset($_POST['pengarang']) ? $_POST['pengarang'] : '');
        $penerbit_in  = trim(isset($_POST['penerbit']) ? $_POST['penerbit'] : '');
        $tahun_in     = (int)(isset($_POST['tahun']) ? $_POST['tahun'] : 0);
        $isbn_in      = trim(isset($_POST['isbn']) ? $_POST['isbn'] : '');
        $subjek_in    = trim(isset($_POST['subjek']) ? $_POST['subjek'] : '');
        $stok_tot     = max(1, (int)(isset($_POST['stok_total']) ? $_POST['stok_total'] : 1));
        $sinopsis     = trim(isset($_POST['sinopsis']) ? $_POST['sinopsis'] : '');

        $duplikat = cari_duplikat_bibliografi($pdo, $kode_in, $judul_in, $pengarang_in, $isbn_in, 0);
        if (!empty($duplikat)) {
            flash('Gagal menambahkan koleksi yang sama: ' . implode(', ', $duplikat) . '.');
            header('Location: bibliografi.php'); exit;
        }

        $up_sampul = unggah_sampul_buku('sampul');
        $up_pdf    = unggah_ebook_pdf('ebook_pdf');

        if ($up_sampul === '__ERR_EXT__' || $up_pdf === '__ERR_EXT__') {
            flash('Format file tidak sesuai (Sampul: JPG/PNG/WEBP, E-Book: PDF).');
            header('Location: bibliografi.php'); exit;
        }
        if ($up_sampul === '__ERR_SIZE__' || $up_pdf === '__ERR_SIZE__') {
            flash('Ukuran file melebihi batas (Sampul maks. 3 MB, E-Book maks. 20 MB).');
            header('Location: bibliografi.php'); exit;
        }

        $kolom_ins = ['kode', 'judul', 'pengarang', 'penerbit', 'tahun', 'isbn', 'subjek', 'stok', 'stok_total'];
        $val_ins   = [
            $kode_in,
            $judul_in,
            $pengarang_in,
            $penerbit_in,
            $tahun_in,
            $isbn_in,
            $subjek_in,
            $stok_tot,
            $stok_tot
        ];

        if ($ada_sinopsis) {
            $kolom_ins[] = 'sinopsis';
            $val_ins[]   = ($sinopsis !== '' ? $sinopsis : null);
        }
        if ($up_sampul) {
            $kolom_ins[] = 'sampul';
            $val_ins[]   = $up_sampul;
        }
        if ($up_pdf) {
            $kolom_ins[] = 'file_pdf';
            $val_ins[]   = $up_pdf;
        }

        try {
            $ph = implode(',', array_fill(0, count($kolom_ins), '?'));
            $pdo->prepare('INSERT INTO bibliografi (' . implode(',', $kolom_ins) . ") VALUES ($ph)")
                ->execute($val_ins);
            flash('Koleksi berhasil ditambahkan.');
        } catch (PDOException $e) {
            if ($e->getCode() === '23000' || (isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062)) {
                flash('Gagal menambahkan: koleksi bibliografi yang sama sudah terdaftar.');
            } else {
                flash('Gagal menambahkan koleksi: terjadi kendala saat menyimpan data.');
            }
        }
        header('Location: bibliografi.php'); exit;
    }

    if ($aksi === 'edit') {
        $id = (int)$_POST['id'];
        $lama_st = $pdo->prepare('SELECT * FROM bibliografi WHERE id=?');
        $lama_st->execute([$id]);
        $lama = $lama_st->fetch();

        if ($lama) {
            $kode_in      = trim(isset($_POST['kode']) ? $_POST['kode'] : '');
            $judul_in     = trim(isset($_POST['judul']) ? $_POST['judul'] : '');
            $pengarang_in = trim(isset($_POST['pengarang']) ? $_POST['pengarang'] : '');
            $penerbit_in  = trim(isset($_POST['penerbit']) ? $_POST['penerbit'] : '');
            $tahun_in     = (int)(isset($_POST['tahun']) ? $_POST['tahun'] : 0);
            $isbn_in      = trim(isset($_POST['isbn']) ? $_POST['isbn'] : '');
            $subjek_in    = trim(isset($_POST['subjek']) ? $_POST['subjek'] : '');
            $stok_tot     = max(1, (int)$_POST['stok_total']);
            $dipinjam     = max(0, (int)$lama['stok_total'] - (int)$lama['stok']);
            $stok_baru    = max(0, $stok_tot - $dipinjam);
            $sinopsis     = trim(isset($_POST['sinopsis']) ? $_POST['sinopsis'] : '');

            $duplikat = cari_duplikat_bibliografi($pdo, $kode_in, $judul_in, $pengarang_in, $isbn_in, $id);
            if (!empty($duplikat)) {
                flash('Gagal mengupdate: ' . implode(', ', $duplikat) . '.');
                header('Location: bibliografi.php?edit=' . $id); exit;
            }

            $up_sampul = unggah_sampul_buku('sampul');
            $up_pdf    = unggah_ebook_pdf('ebook_pdf');

            if ($up_sampul === '__ERR_EXT__' || $up_pdf === '__ERR_EXT__') {
                flash('Format file tidak sesuai (Sampul: JPG/PNG/WEBP, E-Book: PDF).');
                header('Location: bibliografi.php?edit=' . $id); exit;
            }
            if ($up_sampul === '__ERR_SIZE__' || $up_pdf === '__ERR_SIZE__') {
                flash('Ukuran file melebihi batas (Sampul maks. 3 MB, E-Book maks. 20 MB).');
                header('Location: bibliografi.php?edit=' . $id); exit;
            }

            $set_sql = ['kode=?', 'judul=?', 'pengarang=?', 'penerbit=?', 'tahun=?', 'isbn=?', 'subjek=?', 'stok=?', 'stok_total=?'];
            $val_upd = [
                $kode_in,
                $judul_in,
                $pengarang_in,
                $penerbit_in,
                $tahun_in,
                $isbn_in,
                $subjek_in,
                $stok_baru,
                $stok_tot
            ];

            if ($ada_sinopsis) {
                $set_sql[] = 'sinopsis=?';
                $val_upd[] = ($sinopsis !== '' ? $sinopsis : null);
            }
            if ($up_sampul) {
                $set_sql[] = 'sampul=?';
                $val_upd[] = $up_sampul;
                if (!empty($lama['sampul']) && is_file(__DIR__ . '/sampul/' . basename($lama['sampul']))) {
                    @unlink(__DIR__ . '/sampul/' . basename($lama['sampul']));
                }
            }
            if ($up_pdf) {
                $set_sql[] = 'file_pdf=?';
                $val_upd[] = $up_pdf;
                if (!empty($lama['file_pdf']) && is_file(__DIR__ . '/ebook/' . basename($lama['file_pdf']))) {
                    @unlink(__DIR__ . '/ebook/' . basename($lama['file_pdf']));
                }
            }

            $val_upd[] = $id;
            try {
                $pdo->prepare('UPDATE bibliografi SET ' . implode(',', $set_sql) . ' WHERE id=?')
                    ->execute($val_upd);
                flash('Koleksi berhasil diupdate.');
            } catch (PDOException $e) {
                if ($e->getCode() === '23000' || (isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062)) {
                    flash('Gagal mengupdate: data koleksi bibliografi yang sama sudah terdaftar.');
                } else {
                    flash('Gagal mengupdate koleksi: terjadi kendala saat menyimpan data.');
                }
            }
        }
        header('Location: bibliografi.php'); exit;
    }

    if ($aksi === 'hapus') {
        $id = (int)$_POST['id'];
        $cek = $pdo->prepare('SELECT COUNT(*) FROM sirkulasi WHERE biblio_id=? AND tgl_kembali IS NULL');
        $cek->execute([$id]);
        if ($cek->fetchColumn() > 0) {
            flash('Gagal: koleksi sedang dipinjam.');
        } else {
            $pdo->prepare('DELETE FROM bibliografi WHERE id=?')->execute([$id]);
            flash('Koleksi dihapus.');
        }
        header('Location: bibliografi.php'); exit;
    }
}

$mode_cetak = isset($_GET['cetak']) ? $_GET['cetak'] : '';
if ($mode_cetak === 'barcode' || $mode_cetak === 'katalog') {
    $ids_raw = isset($_GET['ids']) ? explode(',', (string)$_GET['ids']) : [];
    $ids_clean = array_values(array_filter(array_map('intval', $ids_raw), function($v) { return $v > 0; }));
    $items_cetak = [];
    if ($ids_clean) {
        $ph = implode(',', array_fill(0, count($ids_clean), '?'));
        $st_c = $pdo->prepare("SELECT * FROM bibliografi WHERE id IN ($ph) ORDER BY id DESC");
        $st_c->execute($ids_clean);
        $items_cetak = $st_c->fetchAll();
    }
    ?>
    <!doctype html>
    <html lang="id">
    <head>
      <meta charset="utf-8">
      <title><?= $mode_cetak === 'barcode' ? 'Cetak Barcode Koleksi' : 'Cetak Katalog Koleksi' ?></title>
      <style>
        body{font-family:Arial,sans-serif;margin:20px;color:#111827;background:#fff}
        .toolbar{margin-bottom:18px;display:flex;gap:10px;align-items:center}
        .toolbar button,.toolbar a{padding:8px 16px;border-radius:8px;border:1px solid #cbd5e1;background:#f8fafc;color:#111827;text-decoration:none;font-size:13px;font-weight:600;cursor:pointer}
        .toolbar button.utama{background:#2563eb;border-color:#2563eb;color:#fff}
        .grid-bc{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
        .box-bc{border:1px dashed #334155;border-radius:8px;padding:12px;text-align:center;page-break-inside:avoid}
        .garis-bc{height:40px;margin:8px auto;max-width:190px;background:repeating-linear-gradient(90deg,#000 0,#000 2px,#fff 2px,#fff 4px,#000 4px,#000 7px,#fff 7px,#fff 9px,#000 9px,#000 10px,#fff 10px,#fff 13px)}
        .kartu-kat{border:1px solid #334155;border-radius:8px;padding:12px 16px;margin-bottom:12px;font-size:13px;line-height:1.5;page-break-inside:avoid}
        @media print{.toolbar{display:none}body{margin:0}}
      </style>
    </head>
    <body>
      <div class="toolbar">
        <button type="button" class="utama" onclick="window.print()">🖨️ Cetak / Simpan PDF</button>
        <a href="bibliografi.php">← Kembali ke Bibliografi</a>
      </div>
      <?php if (!$items_cetak): ?>
        <p>Tidak ada koleksi yang dipilih untuk dicetak.</p>
      <?php elseif ($mode_cetak === 'barcode'): ?>
        <div class="grid-bc">
          <?php foreach ($items_cetak as $b): ?>
            <div class="box-bc">
              <div style="font-size:11px;font-weight:700">LABEL KOLEKSI</div>
              <div class="garis-bc"></div>
              <div style="font-weight:700;font-size:14px;letter-spacing:1px"><?= e($b['kode']) ?></div>
              <div style="font-size:12px;margin-top:4px"><?= e($b['judul']) ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <?php foreach ($items_cetak as $b):
          $sin_b = isset($b['sinopsis']) ? trim((string)$b['sinopsis']) : '';
        ?>
          <div class="kartu-kat">
            <div><strong>Kode:</strong> <?= e($b['kode']) ?> &nbsp;|&nbsp; <strong>Subjek:</strong> <?= e($b['subjek']) ?></div>
            <div style="font-size:15px;font-weight:700;margin:4px 0"><?= e($b['judul']) ?> / <?= e($b['pengarang']) ?></div>
            <div><strong>Penerbit:</strong> <?= e($b['penerbit']) ?> (<?= e($b['tahun']) ?>) &nbsp;|&nbsp; <strong>ISBN:</strong> <?= e($b['isbn']) ?></div>
            <?php if ($sin_b !== ''): ?>
              <div style="margin-top:6px;padding-top:6px;border-top:1px dashed #94a3b8"><strong>Sinopsis / Catatan:</strong> <?= nl2br(e($sin_b)) ?></div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </body>
    </html>
    <?php
    exit;
}

$rows = $pdo->query('SELECT * FROM bibliografi ORDER BY id DESC')->fetchAll();

$edit = null;
if (isset($_GET['edit'])) {
    $s = $pdo->prepare('SELECT * FROM bibliografi WHERE id=?');
    $s->execute([(int)$_GET['edit']]);
    $edit = $s->fetch();
}

include 'header.php';
?>

<style>
.seleksi-bar{
  display:flex;flex-wrap:wrap;gap:10px;align-items:center;
  margin:14px 0 12px;
}
.sinopsis-ringkas{
  display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;
  overflow:hidden;max-width:220px;font-size:12px;color:var(--muted);
}
</style>

<?php if ($edit): ?>
<div class="card">
  <h2>Edit Koleksi Bibliografi</h2>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="aksi" value="edit">
    <input type="hidden" name="id" value="<?= $edit['id'] ?>">
    <div class="row">
      <div><label>Kode Koleksi</label><input name="kode" value="<?= e($edit['kode']) ?>" required></div>
      <div><label>Judul Buku</label><input name="judul" value="<?= e($edit['judul']) ?>" required></div>
      <div><label>Pengarang</label><input name="pengarang" value="<?= e($edit['pengarang']) ?>"></div>
      <div><label>Penerbit</label><input name="penerbit" value="<?= e($edit['penerbit']) ?>"></div>
      <div><label>Tahun Terbit</label><input type="number" name="tahun" value="<?= e($edit['tahun']) ?>"></div>
      <div><label>ISBN</label><input name="isbn" value="<?= e($edit['isbn']) ?>"></div>
      <div><label>Subjek</label><input name="subjek" value="<?= e($edit['subjek']) ?>"></div>
      <div><label>Jumlah Eksemplar (Total)</label><input type="number" min="1" name="stok_total" value="<?= (int)$edit['stok_total'] ?>" required></div>
      <div><label>Ganti Sampul Buku (JPG/PNG)</label><input type="file" name="sampul" accept=".jpg,.jpeg,.png,.webp"></div>
      <div><label>Ganti File E-Book (PDF, opsional)</label><input type="file" name="ebook_pdf" accept=".pdf"></div>
      <div style="grid-column:1 / -1">
        <label>Sinopsis / Catatan Buku (opsional)</label>
        <textarea name="sinopsis" rows="3" placeholder="Ringkasan isi buku atau catatan koleksi..."><?= e(isset($edit['sinopsis']) ? (string)$edit['sinopsis'] : '') ?></textarea>
      </div>
    </div>
    <button>Simpan Perubahan</button>
    <a class="btn grey" href="bibliografi.php">Batal</a>
  </form>
</div>
<?php else: ?>
<div class="card">
  <h2>Tambah Koleksi Bibliografi</h2>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="aksi" value="tambah">
    <div class="row">
      <div><label>Kode Koleksi</label><input name="kode" placeholder="Misal: A001" required></div>
      <div><label>Judul Buku</label><input name="judul" required></div>
      <div><label>Pengarang</label><input name="pengarang"></div>
      <div><label>Penerbit</label><input name="penerbit"></div>
      <div><label>Tahun Terbit</label><input type="number" name="tahun"></div>
      <div><label>ISBN</label><input name="isbn"></div>
      <div><label>Subjek</label><input name="subjek"></div>
      <div><label>Jumlah Eksemplar (Total)</label><input type="number" min="1" name="stok_total" value="1" required></div>
      <div><label>Sampul Buku (JPG/PNG)</label><input type="file" name="sampul" accept=".jpg,.jpeg,.png,.webp"></div>
      <div><label>File E-Book (PDF, opsional)</label><input type="file" name="ebook_pdf" accept=".pdf"></div>
      <div style="grid-column:1 / -1">
        <label>Sinopsis / Catatan Buku (opsional)</label>
        <textarea name="sinopsis" rows="3" placeholder="Ringkasan isi buku, catatan kondisi fisik, atau informasi tambahan koleksi..."></textarea>
      </div>
    </div>
    <button>Simpan</button>
  </form>
</div>
<?php endif; ?>

<div class="seleksi-bar">
  <span style="font-size:13px;font-weight:600">Seleksi:</span>
  <button type="button" class="btn grey" onclick="setCentangSemua(true)">✓ Pilih Semua</button>
  <button type="button" class="btn grey" onclick="setCentangSemua(false)">✕ Batal Pilih</button>
  <span id="labelTerpilih" style="font-size:13px;color:var(--muted)">0 dari <?= count($rows) ?> koleksi dipilih</span>
  <span style="font-size:13px;font-weight:600;margin-left:8px">Cetak:</span>
  <button type="button" onclick="cetakTerpilih('barcode')">🏷️ Cetak Barcode Terpilih</button>
  <button type="button" onclick="cetakTerpilih('katalog')">📄 Cetak Katalog Terpilih (PDF)</button>
</div>

<table>
  <tr>
    <th style="width:36px"><input type="checkbox" id="cekSemuaHeader" onchange="setCentangSemua(this.checked)"></th>
    <th>Sampul</th>
    <th>Kode</th>
    <th>Judul</th>
    <th>Sinopsis / Catatan</th>
    <th>Pengarang</th>
    <th>Tahun</th>
    <th>Stok</th>
    <th>E-Book</th>
    <th>Aksi</th>
  </tr>
  <?php foreach ($rows as $r):
    $smp = url_sampul_biblio(isset($r['sampul']) ? (string)$r['sampul'] : '');
    $pdf = url_ebook_biblio($r['kode'], $r['judul'], isset($r['file_pdf']) ? (string)$r['file_pdf'] : '');
    $sin = isset($r['sinopsis']) ? trim((string)$r['sinopsis']) : '';
  ?>
  <tr>
    <td><input type="checkbox" class="cb-biblio" value="<?= (int)$r['id'] ?>" onchange="updateLabelTerpilih()"></td>
    <td>
      <?php if ($smp !== ''): ?>
        <img src="<?= e($smp) ?>" alt="<?= e($r['judul']) ?>" style="width:42px;height:56px;object-fit:cover;border-radius:6px;display:block">
      <?php else: ?>
        <span style="font-size:11px;color:var(--muted)">-</span>
      <?php endif; ?>
    </td>
    <td><strong><?= e($r['kode']) ?></strong></td>
    <td><?= e($r['judul']) ?></td>
    <td>
      <?php if ($sin !== ''): ?>
        <div class="sinopsis-ringkas" title="<?= e($sin) ?>"><?= e($sin) ?></div>
      <?php else: ?>
        <span style="font-size:12px;color:var(--muted)">-</span>
      <?php endif; ?>
    </td>
    <td><?= e($r['pengarang']) ?></td>
    <td><?= e($r['tahun']) ?></td>
    <td><?= (int)$r['stok'] . '/' . (int)$r['stok_total'] ?></td>
    <td>
      <?php if ($pdf): ?>
        <a class="btn" href="<?= e($pdf) ?>" target="_blank" rel="noopener">📖 Buka</a>
      <?php else: ?>
        <span style="font-size:12px;color:var(--muted)">-</span>
      <?php endif; ?>
    </td>
    <td>
      <a class="btn grey" href="bibliografi.php?edit=<?= $r['id'] ?>">Edit</a>
      <form method="post" style="display:inline" onsubmit="return confirm('Hapus koleksi ini?')">
        <?= csrf_field() ?>
        <input type="hidden" name="aksi" value="hapus">
        <input type="hidden" name="id" value="<?= $r['id'] ?>">
        <button class="red">Hapus</button>
      </form>
    </td>
  </tr>
  <?php endforeach; if (!$rows): ?>
    <tr><td colspan="10">Belum ada data bibliografi.</td></tr>
  <?php endif; ?>
</table>

<script>
function ambilIdTerpilih() {
  var ids = [];
  document.querySelectorAll('.cb-biblio:checked').forEach(function(el) {
    ids.push(el.value);
  });
  return ids;
}

function updateLabelTerpilih() {
  var semua = document.querySelectorAll('.cb-biblio');
  var aktif = document.querySelectorAll('.cb-biblio:checked');
  var lbl = document.getElementById('labelTerpilih');
  if (lbl) lbl.textContent = aktif.length + ' dari ' + semua.length + ' koleksi dipilih';
  var hdr = document.getElementById('cekSemuaHeader');
  if (hdr) hdr.checked = (semua.length > 0 && aktif.length === semua.length);
}

function setCentangSemua(status) {
  document.querySelectorAll('.cb-biblio').forEach(function(el) {
    el.checked = status;
  });
  updateLabelTerpilih();
}

function cetakTerpilih(jenis) {
  var ids = ambilIdTerpilih();
  if (ids.length === 0) {
    alert('Pilih minimal satu koleksi terlebih dahulu.');
    return;
  }
  window.open('bibliografi.php?cetak=' + encodeURIComponent(jenis) + '&ids=' + encodeURIComponent(ids.join(',')), '_blank');
}
</script>
<?php include 'footer.php'; ?>
