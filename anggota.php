<?php
require_once 'config.php';
require_pustakawan();
csrf_check();

if (!function_exists('e')) {
    function e($str) {
        return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
    }
}

$kolom_anggota = [];
foreach ($pdo->query('SHOW COLUMNS FROM anggota')->fetchAll() as $c) {
    if (!empty($c['Field'])) {
        $kolom_anggota[] = $c['Field'];
    }
}

$ada_prodi    = in_array('prodi', $kolom_anggota, true);
$ada_alamat   = in_array('alamat', $kolom_anggota, true);
$kolom_kontak = in_array('no_hp', $kolom_anggota, true)
    ? 'no_hp'
    : (in_array('telepon', $kolom_anggota, true)
        ? 'telepon'
        : (in_array('kontak', $kolom_anggota, true) ? 'kontak' : ''));
$ada_kontak   = ($kolom_kontak !== '');
$ada_tgl_dft  = in_array('tgl_daftar', $kolom_anggota, true);
$ada_berlaku  = in_array('tgl_berlaku_sampai', $kolom_anggota, true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = isset($_POST['aksi']) ? trim((string)$_POST['aksi']) : '';

    if ($aksi === 'tambah') {
        $no_agt = trim((string)(isset($_POST['no_anggota']) ? $_POST['no_anggota'] : ''));
        $nama   = trim((string)(isset($_POST['nama']) ? $_POST['nama'] : ''));
        $prodi  = trim((string)(isset($_POST['prodi']) ? $_POST['prodi'] : ''));
        $alamat = trim((string)(isset($_POST['alamat']) ? $_POST['alamat'] : ''));
        $kontak = trim((string)(isset($_POST['kontak']) ? $_POST['kontak'] : ''));

        if ($no_agt === '' || $nama === '') {
            flash('No. Anggota dan Nama wajib diisi.');
            header('Location: ' . basename($_SERVER['PHP_SELF']));
            exit;
        }

        $cek = $pdo->prepare('SELECT COUNT(*) FROM anggota WHERE LOWER(TRIM(no_anggota)) = LOWER(?)');
        $cek->execute([$no_agt]);
        if ((int)$cek->fetchColumn() > 0) {
            flash('No. Anggota "' . $no_agt . '" sudah terdaftar.');
            header('Location: ' . basename($_SERVER['PHP_SELF']));
            exit;
        }

        $cols_ins = ['no_anggota', 'nama'];
        $vals_ins = [$no_agt, $nama];

        if ($ada_prodi) {
            $cols_ins[] = 'prodi';
            $vals_ins[] = $prodi !== '' ? $prodi : null;
        }
        if ($ada_alamat) {
            $cols_ins[] = 'alamat';
            $vals_ins[] = $alamat !== '' ? $alamat : null;
        }
        if ($ada_kontak) {
            $cols_ins[] = $kolom_kontak;
            $vals_ins[] = $kontak !== '' ? $kontak : null;
        }
        if ($ada_tgl_dft) {
            $cols_ins[] = 'tgl_daftar';
            $vals_ins[] = date('Y-m-d');
        }
        if ($ada_berlaku) {
            $cols_ins[] = 'tgl_berlaku_sampai';
            $vals_ins[] = date('Y-m-d', strtotime('+1 year'));
        }

        $ph = implode(', ', array_fill(0, count($cols_ins), '?'));
        $pdo->prepare('INSERT INTO anggota (' . implode(', ', $cols_ins) . ") VALUES ($ph)")
            ->execute($vals_ins);

        flash('Anggota baru berhasil ditambahkan.');
        header('Location: ' . basename($_SERVER['PHP_SELF']));
        exit;
    }

    if ($aksi === 'regis_ulang') {
        $id_agt = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        if ($id_agt > 0) {
            $sets = [];
            $pars = [];
            if ($ada_tgl_dft) {
                $sets[] = 'tgl_daftar = ?';
                $pars[] = date('Y-m-d');
            }
            if ($ada_berlaku) {
                $sets[] = 'tgl_berlaku_sampai = ?';
                $pars[] = date('Y-m-d', strtotime('+1 year'));
            }
            if ($sets) {
                $pars[] = $id_agt;
                $pdo->prepare('UPDATE anggota SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($pars);
            }
            flash('Masa aktif anggota berhasil diperpanjang 1 tahun.');
        }
        header('Location: ' . basename($_SERVER['PHP_SELF']));
        exit;
    }

    if ($aksi === 'hapus') {
        $id_agt = (int)(isset($_POST['id']) ? $_POST['id'] : 0);
        if ($id_agt > 0) {
            $cek_pinjam = $pdo->prepare('SELECT COUNT(*) FROM sirkulasi WHERE anggota_id = ? AND tgl_kembali IS NULL');
            $cek_pinjam->execute([$id_agt]);
            if ((int)$cek_pinjam->fetchColumn() > 0) {
                flash('Gagal menghapus: anggota masih memiliki peminjaman aktif.');
            } else {
                $pdo->prepare('DELETE FROM anggota WHERE id = ?')->execute([$id_agt]);
                flash('Data anggota berhasil dihapus.');
            }
        }
        header('Location: ' . basename($_SERVER['PHP_SELF']));
        exit;
    }
}

if (isset($_GET['cetak']) && $_GET['cetak'] === 'kartu') {
    $ids_raw = isset($_GET['ids']) ? explode(',', (string)$_GET['ids']) : [];
    $ids_clean = array_values(array_filter(array_map('intval', $ids_raw), function($v) { return $v > 0; }));
    $items_kartu = [];
    if ($ids_clean) {
        $ph = implode(',', array_fill(0, count($ids_clean), '?'));
        $st_k = $pdo->prepare("SELECT * FROM anggota WHERE id IN ($ph) ORDER BY id DESC");
        $st_k->execute($ids_clean);
        $items_kartu = $st_k->fetchAll();
    }
    ?>
    <!doctype html>
    <html lang="id">
    <head>
      <meta charset="utf-8">
      <title>Cetak Kartu Anggota Perpustakaan</title>
      <style>
        body {
          font-family: 'Segoe UI', Arial, sans-serif;
          margin: 20px;
          background: #f8fafc;
          color: #0f172a;
        }
        .toolbar {
          margin-bottom: 18px;
          display: flex;
          gap: 10px;
          align-items: center;
        }
        .toolbar button, .toolbar a {
          padding: 8px 16px;
          border-radius: 10px;
          border: 1px solid #cbd5e1;
          background: #ffffff;
          color: #0f172a;
          text-decoration: none;
          font-size: 13px;
          font-weight: 600;
          cursor: pointer;
        }
        .toolbar button.utama {
          background: #2563eb;
          border-color: #2563eb;
          color: #ffffff;
        }
        .grid-kartu {
          display: grid;
          grid-template-columns: repeat(2, minmax(0, 1fr));
          gap: 18px;
          max-width: 860px;
        }
        .kartu-anggota-proper {
          border-radius: 18px;
          overflow: hidden;
          background: linear-gradient(155deg, #ffffff 0%, #f4f7ff 100%);
          border: 1.5px solid #cbd5e1;
          box-shadow: 0 6px 18px rgba(37, 99, 235, 0.1);
          page-break-inside: avoid;
          -webkit-print-color-adjust: exact;
          print-color-adjust: exact;
        }
        .kartu-anggota-top {
          background: linear-gradient(120deg, #1d4ed8 0%, #4f46e5 65%, #7c3aed 100%);
          color: #ffffff;
          padding: 13px 16px;
          display: flex;
          align-items: center;
          justify-content: space-between;
          gap: 10px;
        }
        .kartu-anggota-instansi {
          font-size: 10.5px;
          font-weight: 800;
          letter-spacing: 1.1px;
          text-transform: uppercase;
          opacity: 0.92;
        }
        .kartu-anggota-subjudul {
          font-size: 12.5px;
          font-weight: 600;
          margin-top: 2px;
        }
        .kartu-anggota-status {
          padding: 3px 10px;
          border-radius: 999px;
          font-size: 10.5px;
          font-weight: 700;
          background: rgba(255, 255, 255, 0.2);
          color: #ffffff;
          border: 1px solid rgba(255, 255, 255, 0.35);
        }
        .kartu-anggota-body {
          padding: 14px 16px 12px;
          display: flex;
          align-items: center;
          gap: 12px;
        }
        .kartu-anggota-avatar {
          width: 48px;
          height: 48px;
          border-radius: 12px;
          background: linear-gradient(135deg, #dbeafe 0%, #ede9fe 100%);
          border: 1.5px solid #bfdbfe;
          color: #1e40af;
          font-size: 18px;
          font-weight: 800;
          display: flex;
          align-items: center;
          justify-content: center;
          flex-shrink: 0;
        }
        .kartu-anggota-nama {
          font-size: 16px;
          font-weight: 800;
          color: #0f172a;
          margin-bottom: 4px;
        }
        .kartu-anggota-meta {
          font-size: 12px;
          color: #334155;
          line-height: 1.45;
        }
        .kartu-anggota-foot {
          padding: 9px 16px 12px;
          border-top: 1px dashed #cbd5e1;
          display: flex;
          align-items: center;
          justify-content: space-between;
          background: rgba(241, 245, 249, 0.75);
        }
        .kartu-anggota-berlaku {
          font-size: 11px;
          font-weight: 600;
          color: #475569;
        }
        .kartu-anggota-barcode {
          height: 22px;
          min-width: 104px;
          border-radius: 4px;
          background: repeating-linear-gradient(90deg,#0f172a 0,#0f172a 2px,transparent 2px,transparent 4px,#0f172a 4px,#0f172a 6px,transparent 6px,transparent 9px,#0f172a 9px,#0f172a 10px,transparent 10px,transparent 12px);
        }
        @media print {
          .toolbar { display: none; }
          body { margin: 0; background: #ffffff; }
        }
      </style>
    </head>
    <body>
      <div class="toolbar">
        <button type="button" class="utama" onclick="window.print()">🖨️ Cetak / Simpan PDF</button>
        <a href="<?= e(basename($_SERVER['PHP_SELF'])) ?>">← Kembali ke Keanggotaan</a>
      </div>
      <?php if (!$items_kartu): ?>
        <p>Tidak ada anggota yang dipilih untuk dicetak.</p>
      <?php else: ?>
        <div class="grid-kartu">
          <?php foreach ($items_kartu as $a):
            $nama_k  = trim((string)$a['nama']);
            $inisial = $nama_k !== '' ? strtoupper(substr($nama_k, 0, 1)) : 'A';
            $prodi_k = ($ada_prodi && !empty($a['prodi'])) ? (string)$a['prodi'] : 'Umum';
            $berlaku_k = ($ada_berlaku && !empty($a['tgl_berlaku_sampai']) && $a['tgl_berlaku_sampai'] !== '0000-00-00')
                ? (string)$a['tgl_berlaku_sampai']
                : (($ada_tgl_dft && !empty($a['tgl_daftar']) && $a['tgl_daftar'] !== '0000-00-00')
                    ? date('Y-m-d', strtotime((string)$a['tgl_daftar'] . ' +1 year'))
                    : '');
            $status_k = ($berlaku_k !== '' && $berlaku_k < date('Y-m-d')) ? 'Berakhir' : 'Aktif';
          ?>
            <div class="kartu-anggota-proper">
              <div class="kartu-anggota-top">
                <div>
                  <div class="kartu-anggota-instansi">Perpustakaan Akamsi</div>
                  <div class="kartu-anggota-subjudul">Kartu Tanda Anggota</div>
                </div>
                <span class="kartu-anggota-status"><?= e($status_k) ?></span>
              </div>
              <div class="kartu-anggota-body">
                <div class="kartu-anggota-avatar"><?= e($inisial) ?></div>
                <div>
                  <div class="kartu-anggota-nama"><?= e($nama_k) ?></div>
                  <div class="kartu-anggota-meta">
                    <div>No. Anggota: <strong><?= e($a['no_anggota']) ?></strong></div>
                    <div>Prodi / Instansi: <strong><?= e($prodi_k) ?></strong></div>
                  </div>
                </div>
              </div>
              <div class="kartu-anggota-foot">
                <div class="kartu-anggota-berlaku"><?= $berlaku_k !== '' ? ('Berlaku s.d. ' . e($berlaku_k)) : 'Masa Aktif 1 Tahun' ?></div>
                <div class="kartu-anggota-barcode"></div>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </body>
    </html>
    <?php
    exit;
}

$q = trim((string)(isset($_GET['q']) ? $_GET['q'] : ''));
$where = [];
$params = [];
if ($q !== '') {
    $like = '%' . $q . '%';
    $sub = ['no_anggota LIKE ?', 'nama LIKE ?'];
    $params[] = $like;
    $params[] = $like;
    if ($ada_prodi) {
        $sub[] = 'prodi LIKE ?';
        $params[] = $like;
    }
    $where[] = '(' . implode(' OR ', $sub) . ')';
}

$sql = 'SELECT * FROM anggota' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY id DESC';
$st = $pdo->prepare($sql);
$st->execute($params);
$anggota_list = $st->fetchAll();

include 'header.php';
?>

<style>
.agt-toolbar {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
  justify-content: space-between;
  margin: 14px 0 10px;
}
.agt-toolbar-kiri {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}
.seleksi-agt-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
  margin: 10px 0 16px;
  padding: 10px 14px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.92);
  border: 1px solid #cbd5e1;
}
.seleksi-agt-label {
  font-size: 13px;
  font-weight: 700;
  color: #0f172a;
}
.seleksi-agt-count {
  font-size: 13px;
  font-weight: 600;
  color: #334155;
  margin-right: 4px;
}
.btn-seleksi-aksi {
  padding: 7px 14px !important;
  font-size: 12.5px !important;
  font-weight: 700 !important;
  border-radius: 10px !important;
  background: linear-gradient(120deg, #ef4444 0%, #dc2626 100%) !important;
  color: #ffffff !important;
  border: 1px solid #b91c1c !important;
  box-shadow: 0 3px 10px rgba(220, 38, 38, 0.24) !important;
  cursor: pointer;
}
.btn-seleksi-aksi:hover {
  filter: brightness(1.06);
  color: #ffffff !important;
}
.btn-cetak-terpilih {
  padding: 7px 15px !important;
  font-size: 12.5px !important;
  font-weight: 700 !important;
  border-radius: 10px !important;
  background: linear-gradient(120deg, #1d4ed8 0%, #4f46e5 100%) !important;
  color: #ffffff !important;
  border: 1px solid #1e40af !important;
  box-shadow: 0 4px 12px rgba(37, 99, 235, 0.25) !important;
  cursor: pointer;
}
.btn-cetak-terpilih:hover {
  filter: brightness(1.06);
}

.ka-modal-bg {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.62);
  z-index: 150;
  align-items: center;
  justify-content: center;
  padding: 16px;
}
.ka-modal-bg.buka {
  display: flex;
}
.ka-modal-box {
  background: var(--card, #ffffff);
  color: var(--ink, #0f172a);
  width: 100%;
  max-width: 520px;
  border-radius: 22px;
  padding: 20px 22px;
  box-shadow: 0 24px 60px rgba(0, 0, 0, 0.35);
}
.ka-modal-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}
.ka-modal-head h3 {
  margin: 0;
  font-size: 17px;
  font-weight: 700;
}
.ka-close-btn {
  width: 34px;
  height: 34px;
  border-radius: 999px !important;
  padding: 0 !important;
  margin: 0 !important;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: rgba(148, 163, 184, 0.18) !important;
  color: var(--ink, #0f172a) !important;
  box-shadow: none !important;
}

.kartu-anggota-proper {
  position: relative;
  border-radius: 18px;
  overflow: hidden;
  background: linear-gradient(155deg, #ffffff 0%, #f4f7ff 100%);
  border: 1.5px solid #cbd5e1;
  box-shadow: 0 14px 32px rgba(37, 99, 235, 0.14);
  color: #0f172a;
}
.kartu-anggota-top {
  background: linear-gradient(120deg, #1d4ed8 0%, #4f46e5 65%, #7c3aed 100%);
  color: #ffffff;
  padding: 14px 18px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}
.kartu-anggota-instansi {
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 1.1px;
  text-transform: uppercase;
  opacity: 0.92;
}
.kartu-anggota-subjudul {
  font-size: 13px;
  font-weight: 600;
  margin-top: 2px;
}
.kartu-anggota-status {
  padding: 4px 10px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 700;
  background: rgba(255, 255, 255, 0.2);
  color: #ffffff;
  border: 1px solid rgba(255, 255, 255, 0.35);
  white-space: nowrap;
}
.kartu-anggota-body {
  padding: 16px 18px 14px;
  display: flex;
  align-items: center;
  gap: 14px;
}
.kartu-anggota-avatar {
  width: 54px;
  height: 54px;
  border-radius: 14px;
  background: linear-gradient(135deg, #dbeafe 0%, #ede9fe 100%);
  border: 1.5px solid #bfdbfe;
  color: #1e40af;
  font-size: 20px;
  font-weight: 800;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.kartu-anggota-nama {
  font-size: 18px;
  font-weight: 800;
  line-height: 1.25;
  color: #0f172a;
  margin-bottom: 6px;
}
.kartu-anggota-meta {
  display: grid;
  grid-template-columns: 1fr;
  gap: 3px;
  font-size: 12.5px;
  color: #334155;
}
.kartu-anggota-meta span strong {
  color: #0f172a;
}
.kartu-anggota-foot {
  padding: 10px 18px 14px;
  border-top: 1px dashed #cbd5e1;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  background: rgba(241, 245, 249, 0.7);
}
.kartu-anggota-berlaku {
  font-size: 11.5px;
  font-weight: 600;
  color: #475569;
}
.kartu-anggota-barcode {
  height: 24px;
  min-width: 112px;
  border-radius: 4px;
  background: repeating-linear-gradient(
    90deg,
    #0f172a 0,
    #0f172a 2px,
    transparent 2px,
    transparent 4px,
    #0f172a 4px,
    #0f172a 6px,
    transparent 6px,
    transparent 9px,
    #0f172a 9px,
    #0f172a 10px,
    transparent 10px,
    transparent 12px
  );
  opacity: 0.88;
}

.ka-modal-foot {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 16px;
}
.ka-btn-cetak {
  background: linear-gradient(120deg, #0ea5e9 0%, #2563eb 100%) !important;
  color: #ffffff !important;
  border: 0 !important;
}

@media print {
  body * {
    visibility: hidden;
  }
  #kartuAnggotaPreview,
  #kartuAnggotaPreview * {
    visibility: visible;
  }
  #kartuAnggotaPreview {
    position: fixed;
    left: 50%;
    top: 40px;
    transform: translateX(-50%);
    width: 390px;
    box-shadow: none;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
}
</style>

<div class="card">
  <h2>Tambah Anggota</h2>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="aksi" value="tambah">
    <div class="row">
      <div>
        <label>No. Anggota</label>
        <input name="no_anggota" placeholder="Contoh: AGT-001" required>
      </div>
      <div>
        <label>Nama Lengkap</label>
        <input name="nama" placeholder="Nama anggota" required>
      </div>
      <div>
        <label>Prodi / Instansi</label>
        <input name="prodi" placeholder="Contoh: Ilmu Perpustakaan">
      </div>
      <div>
        <label>Alamat</label>
        <input name="alamat" placeholder="Alamat domisili">
      </div>
      <div>
        <label>Kontak</label>
        <input name="kontak" placeholder="No. HP / WhatsApp">
      </div>
    </div>
    <button type="submit">Simpan Anggota</button>
  </form>
</div>

<div class="agt-toolbar">
  <form method="get" class="agt-toolbar-kiri" style="margin:0">
    <input name="q" value="<?= e($q) ?>" placeholder="Cari no. anggota, nama, atau prodi..." style="margin:0;min-width:230px">
    <button type="submit">Cari</button>
    <?php if ($q !== ''): ?>
      <a class="btn grey" href="<?= e(basename($_SERVER['PHP_SELF'])) ?>">Reset</a>
    <?php endif; ?>
  </form>
</div>

<div class="seleksi-agt-bar">
  <span class="seleksi-agt-label">Seleksi:</span>
  <button type="button" class="btn-seleksi-aksi" onclick="setCentangSemuaAnggota(true)">✓ Pilih Semua</button>
  <button type="button" class="btn-seleksi-aksi" onclick="setCentangSemuaAnggota(false)">✕ Batal Pilih</button>
  <span id="labelAnggotaTerpilih" class="seleksi-agt-count">0 dari <?= count($anggota_list) ?> anggota dipilih</span>
  <button type="button" id="btnCetakKartuTerpilih" class="btn-cetak-terpilih" onclick="cetakKartuTerpilih()">🖨️ Cetak Kartu Terpilih</button>
</div>

<table>
  <tr>
    <th style="width:36px"><input type="checkbox" id="cekSemuaAnggotaHeader" onchange="setCentangSemuaAnggota(this.checked)"></th>
    <th>No. Anggota</th>
    <th>Nama</th>
    <th>Prodi / Instansi</th>
    <th>Masa Aktif (1 Tahun)</th>
    <th>Kontak</th>
    <th>Aksi</th>
  </tr>
  <?php foreach ($anggota_list as $a):
    $id_a     = (int)$a['id'];
    $no_a     = (string)$a['no_anggota'];
    $nama_a   = (string)$a['nama'];
    $prodi_a  = ($ada_prodi && !empty($a['prodi'])) ? (string)$a['prodi'] : 'Umum';
    $kontak_a = ($ada_kontak && !empty($a[$kolom_kontak])) ? (string)$a[$kolom_kontak] : '-';
    $berlaku_raw = ($ada_berlaku && !empty($a['tgl_berlaku_sampai']) && $a['tgl_berlaku_sampai'] !== '0000-00-00')
        ? (string)$a['tgl_berlaku_sampai']
        : (($ada_tgl_dft && !empty($a['tgl_daftar']) && $a['tgl_daftar'] !== '0000-00-00')
            ? date('Y-m-d', strtotime((string)$a['tgl_daftar'] . ' +1 year'))
            : '');
    $is_exp = ($berlaku_raw !== '' && $berlaku_raw < date('Y-m-d'));
    $status_label = $is_exp ? 'Berakhir' : 'Aktif';

    $payload_kartu = htmlspecialchars(json_encode([
        'id' => $id_a,
        'no_anggota' => $no_a,
        'nama' => $nama_a,
        'prodi' => $prodi_a,
        'status' => $status_label,
        'berlaku_sampai' => $berlaku_raw
    ]), ENT_QUOTES, 'UTF-8');
  ?>
  <tr>
    <td><input type="checkbox" class="cb-anggota" value="<?= $id_a ?>" onchange="updateLabelAnggotaTerpilih()"></td>
    <td><strong><?= e($no_a) ?></strong></td>
    <td><?= e($nama_a) ?></td>
    <td><?= e($prodi_a) ?></td>
    <td>
      <?php if ($berlaku_raw !== ''): ?>
        <span class="<?= $is_exp ? 'stok-0' : 'stok-ok' ?>"><?= e($status_label) ?> (s.d. <?= e($berlaku_raw) ?>)</span>
      <?php else: ?>
        <span class="stok-ok">Aktif (1 Tahun)</span>
      <?php endif; ?>
    </td>
    <td><?= e($kontak_a) ?></td>
    <td>
      <button type="button" class="btn grey" style="padding:5px 10px;font-size:12px" onclick='bukaModalKartu(<?= $payload_kartu ?>)'>🪪 Kartu</button>
      <form method="post" style="display:inline;margin:0">
        <?= csrf_field() ?>
        <input type="hidden" name="aksi" value="regis_ulang">
        <input type="hidden" name="id" value="<?= $id_a ?>">
        <button type="submit" style="padding:5px 10px;font-size:12px">Regis Ulang</button>
      </form>
      <form method="post" style="display:inline;margin:0" onsubmit="return confirm('Hapus data anggota ini?')">
        <?= csrf_field() ?>
        <input type="hidden" name="aksi" value="hapus">
        <input type="hidden" name="id" value="<?= $id_a ?>">
        <button type="submit" class="btn red" style="padding:5px 10px;font-size:12px">Hapus</button>
      </form>
    </td>
  </tr>
  <?php endforeach; if (!$anggota_list): ?>
    <tr><td colspan="7">Belum ada data anggota.</td></tr>
  <?php endif; ?>
</table>

<div class="ka-modal-bg" id="modalKartuAnggota" onclick="if(event.target===this)tutupModalKartu()">
  <div class="ka-modal-box">
    <div class="ka-modal-head">
      <h3>🪪 Kartu Anggota Perpustakaan</h3>
      <button type="button" class="ka-close-btn" onclick="tutupModalKartu()" aria-label="Tutup">✕</button>
    </div>

    <div class="kartu-anggota-proper" id="kartuAnggotaPreview">
      <div class="kartu-anggota-top">
        <div>
          <div class="kartu-anggota-instansi">Perpustakaan Akamsi</div>
          <div class="kartu-anggota-subjudul">Kartu Tanda Anggota</div>
        </div>
        <span class="kartu-anggota-status" id="kaStatus">Aktif</span>
      </div>

      <div class="kartu-anggota-body">
        <div class="kartu-anggota-avatar" id="kaInisial">A</div>
        <div style="min-width:0;flex:1">
          <div class="kartu-anggota-nama" id="kaNama">-</div>
          <div class="kartu-anggota-meta">
            <span>No. Anggota: <strong id="kaNomor">-</strong></span>
            <span>Prodi / Instansi: <strong id="kaProdi">-</strong></span>
          </div>
        </div>
      </div>

      <div class="kartu-anggota-foot">
        <div class="kartu-anggota-berlaku" id="kaBerlaku">Masa Aktif 1 Tahun</div>
        <div class="kartu-anggota-barcode" aria-hidden="true"></div>
      </div>
    </div>

    <div class="ka-modal-foot">
      <button type="button" class="btn grey" onclick="tutupModalKartu()">Tutup</button>
      <button type="button" class="ka-btn-cetak" onclick="window.print()">🖨️ Cetak Sekarang</button>
    </div>
  </div>
</div>

<script>
var FILE_KEANGGOTAAN = <?= json_encode(basename($_SERVER['PHP_SELF'])) ?>;

function ambilIdAnggotaTerpilih() {
  var ids = [];
  document.querySelectorAll('.cb-anggota:checked').forEach(function(el) {
    ids.push(el.value);
  });
  return ids;
}

function updateLabelAnggotaTerpilih() {
  var semua = document.querySelectorAll('.cb-anggota');
  var aktif = document.querySelectorAll('.cb-anggota:checked');
  var lbl = document.getElementById('labelAnggotaTerpilih');
  if (lbl) {
    lbl.textContent = aktif.length + ' dari ' + semua.length + ' anggota dipilih';
  }
  var hdr = document.getElementById('cekSemuaAnggotaHeader');
  if (hdr) {
    hdr.checked = (semua.length > 0 && aktif.length === semua.length);
  }
}

function setCentangSemuaAnggota(status) {
  document.querySelectorAll('.cb-anggota').forEach(function(el) {
    el.checked = status;
  });
  updateLabelAnggotaTerpilih();
}

function cetakKartuTerpilih() {
  var ids = ambilIdAnggotaTerpilih();
  if (ids.length === 0) {
    alert('Pilih minimal satu anggota terlebih dahulu.');
    return;
  }
  window.open(FILE_KEANGGOTAAN + '?cetak=kartu&ids=' + encodeURIComponent(ids.join(',')), '_blank');
}

function bukaModalKartu(data) {
  if (!data) return;
  var nama = (data.nama || 'Anggota').trim();
  var inisial = nama ? nama.charAt(0).toUpperCase() : 'A';
  document.getElementById('kaInisial').textContent = inisial;
  document.getElementById('kaNama').textContent = nama;
  document.getElementById('kaNomor').textContent = data.no_anggota || '-';
  document.getElementById('kaProdi').textContent = (data.prodi && String(data.prodi).trim() !== '') ? data.prodi : 'Umum';
  document.getElementById('kaStatus').textContent = data.status || 'Aktif';
  document.getElementById('kaBerlaku').textContent = data.berlaku_sampai
    ? ('Berlaku s.d. ' + data.berlaku_sampai)
    : 'Masa Aktif 1 Tahun';
  document.getElementById('modalKartuAnggota').classList.add('buka');
}

function tutupModalKartu() {
  document.getElementById('modalKartuAnggota').classList.remove('buka');
}
</script>

<?php include 'footer.php'; ?>
