<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/ketersediaan.php';
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/whatsapp.php';

wajib_login();

$idTransaksi = ambil_int('id', 'get');
if ($idTransaksi === null) {
    flash_set('error', 'ID transaksi tidak valid.');
    redirect('transaksi/list.php');
}

// Deteksi asal halaman rujukan (referrer)
$refAsal = trim((string) ($_GET['ref'] ?? ''));
if ($refAsal === 'dashboard') {
    $urlKembaliDaftar = base_url('dashboard/index.php');
    $labelKembaliDaftar = '&larr; Kembali ke Dashboard';
} else {
    $urlKembaliDaftar = base_url('transaksi/list.php');
    $labelKembaliDaftar = '&larr; Kembali ke Daftar';
}

try {
    // 1. Ambil data transaksi + penyewa + admin + aturan denda + pembayaran awal
    $stmt = $pdo->prepare(<<<'SQL'
        SELECT
            t.*,
            p.nama_penyewa,
            p.nomor_telepon,
            a.nama_lengkap AS nama_admin,
            d.keterangan   AS keterangan_denda,
            pb.jenis_pembayaran,
            pb.metode_pembayaran,
            pb.nominal_pembayaran,
            pb.path_bukti_pembayaran,
            (
                t.status_transaksi = 'disewa'
                AND t.tanggal_waktu_aktual_kembali IS NULL
                AND CURRENT_TIMESTAMP >= (t.tanggal_waktu_rencana_kembali - INTERVAL '6 hours')
            ) AS perlu_reminder_wa
        FROM transaksi t
        JOIN penyewa p ON p.id_penyewa = t.id_penyewa
        LEFT JOIN admin a ON a.id_admin = t.id_admin
        LEFT JOIN denda d ON d.id_denda = t.id_denda
        LEFT JOIN LATERAL (
            SELECT jenis_pembayaran, metode_pembayaran, nominal_pembayaran, path_bukti_pembayaran
            FROM pembayaran
            WHERE id_transaksi = t.id_transaksi
            ORDER BY id_pembayaran ASC
            LIMIT 1
        ) pb ON TRUE
        WHERE t.id_transaksi = :id
        LIMIT 1
    SQL);
    $stmt->execute([':id' => $idTransaksi]);
    $transaksi = $stmt->fetch();

    if (!$transaksi) {
        flash_set('error', 'Data transaksi tidak ditemukan.');
        redirect('transaksi/list.php');
    }

    // 2. Ambil daftar unit barang pada detail_transaksi (1 baris = 1 unit fisik)
    $stmtDetail = $pdo->prepare('
        SELECT
            dt.id_barang,
            dt.harga_sewa_per_hari,
            dt.durasi_sewa_hari,
            dt.subtotal_sewa,
            dt.status_pengembalian,
            b.kode_barang,
            b.nama_barang,
            b.path_foto_barang,
            b.status_barang,
            k.nama_kategori
        FROM detail_transaksi dt
        JOIN barang b ON b.id_barang = dt.id_barang
        JOIN kategori k ON k.id_kategori = b.id_kategori
        WHERE dt.id_transaksi = :id
        ORDER BY dt.id_barang ASC
    ');
    $stmtDetail->execute([':id' => $idTransaksi]);
    $daftarBarang = $stmtDetail->fetchAll();

    // 3. Ambil daftar jaminan yang sudah tersimpan (urutkan KTP di baris pertama)
    $stmtJaminan = $pdo->prepare("
        SELECT id_jaminan, jenis_jaminan, nomor_identitas, status_jaminan, catatan_jaminan
        FROM jaminan
        WHERE id_transaksi = :id
        ORDER BY CASE WHEN jenis_jaminan = 'KTP' THEN 0 ELSE 1 END, id_jaminan ASC
    ");
    $stmtJaminan->execute([':id' => $idTransaksi]);
    $daftarJaminan = $stmtJaminan->fetchAll();
} catch (PDOException $e) {
    error_log('[SnapRent] Error transaksi/detail.php: ' . $e->getMessage());
    flash_set('error', 'Gagal memuat detail transaksi.');
    redirect('transaksi/list.php');
}

// ── Hitung durasi sewa (hari) ────────────────────────────────────────────────
$tsMulai   = strtotime((string) $transaksi['tanggal_waktu_rencana_ambil']);
$tsKembali = strtotime((string) $transaksi['tanggal_waktu_rencana_kembali']);
$lamaHari  = max(1, (int) ceil(($tsKembali - $tsMulai) / 86400));

// ── Evaluasi kelengkapan jaminan & syarat status ────────────────────────────
$jumlahJaminan = count($daftarJaminan);
$jumlahKtp     = 0;
foreach ($daftarJaminan as $jm) {
    if ($jm['jenis_jaminan'] === 'KTP' && trim((string) $jm['nomor_identitas']) !== '') {
        $jumlahKtp++;
    }
}
$jaminanLengkap = ($jumlahJaminan >= 3 && $jumlahKtp >= 1);

$statusTrans = (string) $transaksi['status_transaksi'];
$statusBayar = (string) $transaksi['status_pembayaran'];
$skemaBayar  = (string) ($transaksi['jenis_pembayaran'] ?? 'lunas_awal');
$isDp50      = ($skemaBayar === 'dp_50');
$sudahLunas  = ($statusBayar === 'lunas');
$kodeOrder   = sprintf('#SR-%04d', $idTransaksi);

// ── Aturan ketersediaan tombol aksi beserta alasan bila nonaktif ─────────────
// 1. Simpan Jaminan
$bolehSimpanJaminan = in_array($statusTrans, ['menunggu_verifikasi', 'menunggu_diambil', 'disewa'], true);
$alasanJaminan      = $bolehSimpanJaminan
    ? 'Simpan atau perbarui 3 kartu identitas fisik penyewa.'
    : 'Tidak dapat diubah karena transaksi sudah berstatus ' . ucfirst($statusTrans) . '.';

// 2. Setujui (menunggu_verifikasi -> menunggu_diambil)
$bolehSetujui = ($statusTrans === 'menunggu_verifikasi');
if ($statusTrans !== 'menunggu_verifikasi') {
    $alasanSetujui = 'Nonaktif: Hanya berlaku untuk transaksi berstatus Menunggu Verifikasi (status saat ini: ' . ucfirst(str_replace('_', ' ', $statusTrans)) . ').';
} else {
    $alasanSetujui = 'Verifikasi bukti bayar awal dan setujui pesanan menjadi Menunggu Diambil.';
}

// 3. Tandai Lunas (Khusus Pelunasan DP 50% di Toko sebelum barang diambil)
$bolehTandaiLunas = ($isDp50 && !$sudahLunas && $statusTrans === 'menunggu_diambil');
if (!$isDp50) {
    $alasanLunas = 'Nonaktif: Pelunasan di halaman transaksi hanya berlaku untuk skema DP 50%.';
} elseif ($sudahLunas) {
    $alasanLunas = 'Nonaktif: Pembayaran sewa sudah berstatus Lunas.';
} elseif ($statusTrans === 'menunggu_verifikasi') {
    $alasanLunas = 'Nonaktif: Setujui booking terlebih dahulu sebelum mencatat pelunasan di toko.';
} elseif ($statusTrans === 'disewa') {
    $alasanLunas = 'Nonaktif: Pelunasan DP 50% sudah selesai. Jika terdapat denda, verifikasi pembayaran dilakukan di halaman Pengembalian.';
} elseif (in_array($statusTrans, ['dibatalkan', 'selesai'], true)) {
    $alasanLunas = 'Nonaktif: Transaksi sudah berstatus ' . ucfirst($statusTrans) . '.';
} else {
    $alasanLunas = 'Catat pelunasan sisa tagihan 50% yang dibayarkan tunai/transfer di toko.';
}

// 4. Mulai Sewa / Serahkan Barang (menunggu_diambil -> disewa)
$bolehMulaiSewa = ($statusTrans === 'menunggu_diambil' && $jaminanLengkap && $sudahLunas);
if ($statusTrans === 'menunggu_verifikasi') {
    $alasanMulaiSewa = 'Nonaktif: Pesanan harus Disetujui terlebih dahulu sebelum barang diserahkan.';
} elseif ($statusTrans === 'disewa') {
    $alasanMulaiSewa = 'Nonaktif: Barang sudah diserahkan dan sedang dalam masa sewa.';
} elseif (in_array($statusTrans, ['selesai', 'dibatalkan'], true)) {
    $alasanMulaiSewa = 'Nonaktif: Transaksi sudah berstatus ' . ucfirst($statusTrans) . '.';
} elseif (!$jaminanLengkap && !$sudahLunas) {
    $alasanMulaiSewa = 'Nonaktif: Jaminan fisik belum lengkap (wajib 3 kartu termasuk 1 KTP) dan pembayaran belum Lunas.';
} elseif (!$jaminanLengkap) {
    $alasanMulaiSewa = 'Nonaktif: Jaminan fisik belum lengkap (wajib minimal 3 kartu termasuk 1 KTP).';
} elseif (!$sudahLunas) {
    $alasanMulaiSewa = 'Nonaktif: Verifikasi bayar lunas terlebih dahulu sebelum barang diserahkan.';
} else {
    $alasanMulaiSewa = 'Syarat terpenuhi (jaminan lengkap & lunas). Serahkan unit kamera kepada penyewa.';
}

// 5. Batalkan (hanya dari menunggu_verifikasi atau menunggu_diambil)
$bolehBatalkan = in_array($statusTrans, ['menunggu_verifikasi', 'menunggu_diambil'], true);
if (!$bolehBatalkan) {
    $alasanBatalkan = 'Nonaktif: Pembatalan hanya diizinkan dari status Menunggu Verifikasi atau Menunggu Diambil.';
} else {
    $alasanBatalkan = 'Batalkan pesanan ini bila penyewa membatalkan atau tidak memenuhi syarat.';
}

// Siapkan nilai default untuk 3 baris form jaminan
$barisFormJaminan = [
    0 => [
        'jenis_jaminan'   => 'KTP',
        'nomor_identitas' => $daftarJaminan[0]['nomor_identitas'] ?? '',
        'catatan_jaminan' => $daftarJaminan[0]['catatan_jaminan'] ?? '',
    ],
    1 => [
        'jenis_jaminan'   => $daftarJaminan[1]['jenis_jaminan'] ?? 'SIM',
        'nomor_identitas' => $daftarJaminan[1]['nomor_identitas'] ?? '',
        'catatan_jaminan' => $daftarJaminan[1]['catatan_jaminan'] ?? '',
    ],
    2 => [
        'jenis_jaminan'   => $daftarJaminan[2]['jenis_jaminan'] ?? 'KTM',
        'nomor_identitas' => $daftarJaminan[2]['nomor_identitas'] ?? '',
        'catatan_jaminan' => $daftarJaminan[2]['catatan_jaminan'] ?? '',
    ],
];
$opsiJenisJaminan = ['SIM', 'KTM', 'STNK', 'Paspor', 'Kartu Pelajar', 'Lainnya'];

$badgeStatusTrans = match ($statusTrans) {
    'menunggu_verifikasi' => 'badge-kuning',
    'menunggu_diambil'    => 'badge-disetujui',
    'disewa'              => 'badge-disewa',
    'selesai'             => 'badge-selesai',
    'dibatalkan'          => 'badge-dibatalkan',
    default               => 'badge-normal',
};

// Ambil session kirim WA jika baru saja disetujui
$waAutoKirim = null;
if (!empty($_SESSION['kirim_wa_invoice'])) {
    $waAutoKirim = $_SESSION['kirim_wa_invoice'];
    unset($_SESSION['kirim_wa_invoice']);
}

// Link WA invoice (dapat dikirim kapan saja oleh admin jika status sudah disetujui / aktif)
$linkWaInvoice = buat_link_wa_invoice($transaksi, $daftarBarang);

$judul_halaman = 'Detail Transaksi ' . $kodeOrder;
require_once __DIR__ . '/../includes/header_admin.php';
?>

<!-- ══════════════════════════════════════════════════════════════════════════
     HEADER HALAMAN
     ═══════════════════════════════════════════════════════════════════════ -->
<div class="flex flex-wrap items-center justify-between gap-4 mb-6">
    <div>
        <div class="flex items-center gap-3">
            <h1 class="text-2xl font-bold text-[#111111] tracking-tight">
                Transaksi <?= e($kodeOrder) ?>
            </h1>
            <span class="badge <?= $badgeStatusTrans ?> text-xs px-3 py-1">
                <?= e(ucfirst(str_replace('_', ' ', $statusTrans))) ?>
            </span>
            <span class="badge <?= $sudahLunas ? 'badge-lunas' : 'badge-belum-dibayar' ?> text-xs px-3 py-1">
                <?= $sudahLunas ? 'Lunas' : e(ucfirst(str_replace('_', ' ', $statusBayar))) ?>
            </span>
        </div>
        <p class="text-xs text-gray-500 mt-1">
            Waktu Pemesanan: <strong><?= e(format_tanggal($transaksi['tanggal_waktu_pemesanan'])) ?></strong>
            <?php if (!empty($transaksi['nama_admin'])): ?>
                · Diproses oleh Admin: <strong><?= e($transaksi['nama_admin']) ?></strong>
            <?php endif; ?>
        </p>
    </div>

    <div class="flex items-center gap-2">
        <?php if (!empty($linkWaInvoice) && in_array($statusTrans, ['menunggu_diambil', 'disewa'], true)): ?>
            <a href="<?= e($linkWaInvoice) ?>"
               target="_blank"
               rel="noopener noreferrer"
               class="inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold rounded-full bg-emerald-600 hover:bg-emerald-700 text-white shadow-sm transition-colors"
               title="Kirim Invoice & Rincian Pemesanan via WhatsApp">
                <svg class="w-4 h-4 fill-current" viewBox="0 0 24 24">
                    <path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.582 2.128 2.182-.573c.978.58 1.911.928 3.145.929 3.178 0 5.767-2.587 5.768-5.766 0-3.18-2.587-5.771-5.764-5.771zm3.392 8.244c-.144.405-.837.774-1.17.824-.299.045-.677.063-1.092-.069-.252-.08-.575-.187-.988-.365-1.739-.751-2.874-2.502-2.961-2.617-.087-.116-.708-.94-.708-1.793s.448-1.273.607-1.446c.159-.173.346-.217.462-.217l.332.007c.106.005.249-.04.39.298.144.347.491 1.2.534 1.287.043.087.072.188.014.304-.058.116-.087.188-.173.289l-.26.304c-.087.086-.177.18-.076.354.101.174.449.741.964 1.201.662.591 1.221.774 1.394.86.174.086.275.072.376-.043.101-.116.433-.506.549-.68.116-.173.231-.145.39-.086s1.011.477 1.184.564.289.13.332.202c.043.073.043.419-.101.824z"/>
                    <path fill-rule="evenodd" d="M12 2C6.477 2 2 6.484 2 12.017c0 1.93.547 3.731 1.494 5.263L2 22l4.871-1.45a9.98 9.98 0 005.129 1.467c5.523 0 10-4.484 10-10.017C22 6.484 17.523 2 12 2zm0 18.2c-1.637 0-3.155-.494-4.422-1.341l-.317-.213-2.89.859.773-2.825-.231-.334A8.17 8.17 0 013.8 12.017C3.8 7.486 7.478 3.8 12 3.8c4.521 0 8.2 3.686 8.2 8.217 0 4.53-3.679 8.183-8.2 8.183z" clip-rule="evenodd"/>
                </svg>
                <span>Kirim Invoice WA</span>
            </a>
        <?php endif; ?>
        <?php if (boleh_kirim_reminder_wa($transaksi)): ?>
            <?php
            // Siapkan ringkasan daftar barang untuk reminder
            $arrNamaB = array_map(fn($it) => $it['nama_barang'], $daftarBarang);
            $strBarang = implode(', ', $arrNamaB);
            $dataReminder = array_merge($transaksi, ['daftar_barang' => $strBarang]);
            $linkWaKembali = buat_link_wa_reminder_kembali($dataReminder);
            ?>
            <?php if (!empty($linkWaKembali)): ?>
                <a href="<?= e($linkWaKembali) ?>"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="inline-flex items-center gap-1.5 px-3 py-2 text-xs font-semibold rounded-full bg-amber-600 hover:bg-amber-700 text-white shadow-sm transition-colors"
                   title="Kirim Pesan Pengingat Pengembalian Unit via WhatsApp">
                    <svg class="w-4 h-4 fill-current" viewBox="0 0 24 24">
                        <path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.582 2.128 2.182-.573c.978.58 1.911.928 3.145.929 3.178 0 5.767-2.587 5.768-5.766 0-3.18-2.587-5.771-5.764-5.771zm3.392 8.244c-.144.405-.837.774-1.17.824-.299.045-.677.063-1.092-.069-.252-.08-.575-.187-.988-.365-1.739-.751-2.874-2.502-2.961-2.617-.087-.116-.708-.94-.708-1.793s.448-1.273.607-1.446c.159-.173.346-.217.462-.217l.332.007c.106.005.249-.04.39.298.144.347.491 1.2.534 1.287.043.087.072.188.014.304-.058.116-.087.188-.173.289l-.26.304c-.087.086-.177.18-.076.354.101.174.449.741.964 1.201.662.591 1.221.774 1.394.86.174.086.275.072.376-.043.101-.116.433-.506.549-.68.116-.173.231-.145.39-.086s1.011.477 1.184.564.289.13.332.202c.043.073.043.419-.101.824z"/>
                        <path fill-rule="evenodd" d="M12 2C6.477 2 2 6.484 2 12.017c0 1.93.547 3.731 1.494 5.263L2 22l4.871-1.45a9.98 9.98 0 005.129 1.467c5.523 0 10-4.484 10-10.017C22 6.484 17.523 2 12 2zm0 18.2c-1.637 0-3.155-.494-4.422-1.341l-.317-.213-2.89.859.773-2.825-.231-.334A8.17 8.17 0 013.8 12.017C3.8 7.486 7.478 3.8 12 3.8c4.521 0 8.2 3.686 8.2 8.217 0 4.53-3.679 8.183-8.2 8.183z" clip-rule="evenodd"/>
                    </svg>
                    <span>Ingatkan Pengembalian WA</span>
                </a>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($statusTrans === 'disewa'): ?>
            <a href="<?= e(base_url('pengembalian/kembali.php?id=' . $idTransaksi . ($refAsal ? '&ref=' . urlencode($refAsal) : ''))) ?>"
               class="btn-utama">
                ↩ Proses Pengembalian Barang
            </a>
        <?php endif; ?>
        <a href="<?= e($urlKembaliDaftar) ?>" class="btn-sekunder">
            <?= $labelKembaliDaftar ?>
        </a>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     BARIS 1: INFO PENYEWA, JADWAL SEWA, & PEMBAYARAN
     ═══════════════════════════════════════════════════════════════════════ -->
<div class="grid grid-cols-1 lg:grid-cols-3 gap-5 mb-6">

    <!-- 1. Data Penyewa -->
    <div class="card-admin">
        <h2 class="text-sm font-bold text-[#111111] uppercase tracking-wider mb-3">Data Penyewa</h2>
        <div class="space-y-2.5 text-xs">
            <div class="flex justify-between py-1.5 border-b border-gray-100">
                <span class="text-gray-400">Nama Penyewa</span>
                <span class="font-bold text-gray-900"><?= e($transaksi['nama_penyewa']) ?></span>
            </div>
            <div class="flex justify-between py-1.5 border-b border-gray-100">
                <span class="text-gray-400">No. Telepon / WA</span>
                <span class="font-semibold text-gray-800"><?= e($transaksi['nomor_telepon']) ?></span>
            </div>
            <div class="flex justify-between py-1.5">
                <span class="text-gray-400">ID Penyewa</span>
                <span class="font-mono text-gray-600">#<?= e((string) $transaksi['id_penyewa']) ?></span>
            </div>
        </div>
    </div>

    <!-- 2. Jadwal Penyewaan -->
    <div class="card-admin">
        <h2 class="text-sm font-bold text-[#111111] uppercase tracking-wider mb-3">Jadwal Penyewaan</h2>
        <div class="space-y-2.5 text-xs">
            <div class="flex justify-between py-1.5 border-b border-gray-100">
                <span class="text-gray-400">Rencana Ambil</span>
                <span class="font-semibold text-gray-900"><?= e(format_tanggal($transaksi['tanggal_waktu_rencana_ambil'])) ?></span>
            </div>
            <?php if (!empty($transaksi['tanggal_waktu_aktual_ambil'])): ?>
                <div class="flex justify-between py-1.5 border-b border-gray-100">
                    <span class="text-gray-400">Aktual Ambil</span>
                    <span class="font-semibold text-emerald-700"><?= e(format_tanggal($transaksi['tanggal_waktu_aktual_ambil'])) ?></span>
                </div>
            <?php endif; ?>
            <div class="flex justify-between py-1.5 border-b border-gray-100">
                <span class="text-gray-400">Rencana Kembali</span>
                <span class="font-semibold text-gray-900"><?= e(format_tanggal($transaksi['tanggal_waktu_rencana_kembali'])) ?></span>
            </div>
            <div class="flex justify-between py-1.5 border-b border-gray-100">
                <span class="text-gray-400">Aktual Kembali</span>
                <span class="font-semibold text-gray-900">
                    <?= !empty($transaksi['tanggal_waktu_aktual_kembali']) ? e(format_tanggal($transaksi['tanggal_waktu_aktual_kembali'])) : '-' ?>
                </span>
            </div>
            <div class="flex justify-between py-1">
                <span class="text-gray-400">Durasi Sewa</span>
                <span class="font-bold text-[#111111]"><?= e((string) $lamaHari) ?> Hari</span>
            </div>
        </div>
    </div>

    <!-- 3. Ringkasan Pembayaran & Total -->
    <div class="card-admin">
        <h2 class="text-sm font-bold text-[#111111] uppercase tracking-wider mb-3">Pembayaran & Tagihan</h2>
        <div class="space-y-2.5 text-xs">
            <div class="flex justify-between py-1.5 border-b border-gray-100">
                <span class="text-gray-400">Metode Pembayaran</span>
                <span class="font-semibold text-gray-900"><?= e(ucfirst((string) ($transaksi['metode_pembayaran'] ?? '-'))) ?></span>
            </div>
            <div class="flex justify-between py-1.5 border-b border-gray-100">
                <span class="text-gray-400">Status Pembayaran</span>
                <span class="badge <?= $sudahLunas ? 'badge-lunas' : 'badge-belum-dibayar' ?>">
                    <?= $sudahLunas ? 'Lunas' : e(ucfirst(str_replace('_', ' ', $statusBayar))) ?>
                </span>
            </div>
            <div class="flex justify-between py-1.5 border-b border-gray-100 items-center">
                <span class="text-gray-400">Bukti Pembayaran</span>
                <span>
                    <?php if (!empty($transaksi['path_bukti_pembayaran'])): ?>
                        <?php
                        $urlBukti = base_url($transaksi['path_bukti_pembayaran']);
                        $extBukti = strtolower(pathinfo((string) $transaksi['path_bukti_pembayaran'], PATHINFO_EXTENSION));
                        $isImgBukti = in_array($extBukti, ['jpg', 'jpeg', 'png', 'webp'], true);
                        ?>
                        <button type="button"
                                onclick="bukaModalBuktiPembayaran(<?= e(json_encode($urlBukti)) ?>, <?= $isImgBukti ? 'true' : 'false' ?>)"
                                class="inline-flex items-center gap-1 font-bold text-blue-600 hover:text-blue-800 hover:underline cursor-pointer">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            Periksa Bukti
                        </button>
                    <?php else: ?>
                        <span class="text-gray-400 italic">Belum ada file</span>
                    <?php endif; ?>
                </span>
            </div>
            <?php if ((float) $transaksi['total_denda_keterlambatan'] > 0): ?>
                <div class="flex justify-between py-1.5 border-b border-gray-100">
                    <span class="text-gray-400">Denda Keterlambatan</span>
                    <span class="font-semibold text-red-600"><?= e(format_rupiah($transaksi['total_denda_keterlambatan'])) ?></span>
                </div>
            <?php endif; ?>
            <?php if ((float) $transaksi['total_biaya_kerusakan'] > 0): ?>
                <div class="flex justify-between py-1.5 border-b border-gray-100">
                    <span class="text-gray-400">Biaya Kerusakan</span>
                    <span class="font-semibold text-red-600"><?= e(format_rupiah($transaksi['total_biaya_kerusakan'])) ?></span>
                </div>
            <?php endif; ?>
            <div class="flex justify-between py-1.5 border-b border-gray-100">
                <span class="text-gray-400">Total Dibayar</span>
                <span class="font-semibold text-emerald-700"><?= e(format_rupiah($transaksi['total_dibayar'])) ?></span>
            </div>
            <div class="flex justify-between py-1.5 items-center">
                <span class="text-gray-500 font-semibold">Total Tagihan</span>
                <span class="text-base font-bold text-[#111111]"><?= e(format_rupiah($transaksi['total_tagihan'])) ?></span>
            </div>
            <?php if (!empty($transaksi['path_bukti_pembayaran'])): ?>
                <?php
                $ext = strtolower(pathinfo((string) $transaksi['path_bukti_pembayaran'], PATHINFO_EXTENSION));
                $isImg = in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true);
                ?>
                <?php if ($isImg): ?>
                    <div class="pt-2 border-t border-gray-100">
                        <span class="text-[11px] text-gray-400 block mb-1.5 font-medium">Pratinjau Bukti Transfer:</span>
                        <button type="button"
                                onclick="bukaModalBuktiPembayaran(<?= e(json_encode(base_url($transaksi['path_bukti_pembayaran']))) ?>, true)"
                                class="w-full block group relative overflow-hidden rounded-xl border border-gray-200 bg-gray-50 max-h-36 flex items-center justify-center p-1 cursor-pointer">
                            <img src="<?= e(base_url($transaksi['path_bukti_pembayaran'])) ?>" alt="Bukti Pembayaran" class="max-h-32 object-contain group-hover:scale-105 transition-transform duration-200">
                            <span class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 transition-opacity flex items-center justify-center text-white text-xs font-semibold gap-1">
                                Lihat Ukuran Asli
                            </span>
                        </button>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     BARIS 2: DAFTAR BARANG YANG DISEWA
     ═══════════════════════════════════════════════════════════════════════ -->
<div class="card-admin mb-6">
    <h2 class="text-base font-bold text-[#111111] mb-4">Daftar Barang yang Disewa</h2>
    <div class="tabel-wrapper">
        <table class="tabel-admin">
            <thead>
                <tr>
                    <th class="w-12">No</th>
                    <th>Nama Barang</th>
                    <th>Kategori</th>
                    <th>Harga Satuan / Hari</th>
                    <th>Durasi</th>
                    <th class="text-right">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daftarBarang)): ?>
                    <tr>
                        <td colspan="6" class="text-center text-gray-400 py-8">Tidak ada rincian barang pada transaksi ini.</td>
                    </tr>
                <?php else: ?>
                    <?php
                    $totalSubtotalBarang = 0.0;
                    foreach ($daftarBarang as $idx => $b):
                        $totalSubtotalBarang += (float) $b['subtotal_sewa'];
                        $durasiItem = (int) ($b['durasi_sewa_hari'] ?? $lamaHari);
                    ?>
                    <tr>
                        <td class="text-xs font-mono text-gray-500"><?= e((string) ($idx + 1)) ?></td>
                        <td>
                            <div class="font-semibold text-gray-900">
                                <?= e($b['nama_barang']) ?>
                            </div>
                            <div class="text-[11px] text-gray-400 font-mono">
                                <?= e($b['kode_barang']) ?> · ID #<?= e((string) $b['id_barang']) ?>
                            </div>
                        </td>
                        <td class="text-xs text-gray-700"><?= e($b['nama_kategori']) ?></td>
                        <td class="text-xs font-medium text-gray-800 whitespace-nowrap"><?= e(format_rupiah($b['harga_sewa_per_hari'])) ?></td>
                        <td class="text-xs text-gray-600 whitespace-nowrap"><?= e((string) $durasiItem) ?> hari</td>
                        <td class="text-xs font-bold text-[#111111] text-right whitespace-nowrap"><?= e(format_rupiah($b['subtotal_sewa'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
            <tfoot>
                <?php if ((float) $transaksi['total_denda_keterlambatan'] > 0 || (float) $transaksi['total_biaya_kerusakan'] > 0): ?>
                    <tr class="border-t border-gray-200 bg-gray-50/60">
                        <td colspan="5" class="px-3 py-2 text-right text-xs font-semibold text-gray-600">Subtotal Sewa</td>
                        <td class="px-3 py-2 text-right text-xs font-bold text-gray-800"><?= e(format_rupiah($totalSubtotalBarang ?? 0)) ?></td>
                    </tr>
                    <?php if ((float) $transaksi['total_denda_keterlambatan'] > 0): ?>
                        <tr class="bg-red-50/50">
                            <td colspan="5" class="px-3 py-2 text-right text-xs font-semibold text-red-700">
                                Denda Keterlambatan <?= !empty($transaksi['keterangan_denda']) ? '(' . e($transaksi['keterangan_denda']) . ')' : '' ?>
                            </td>
                            <td class="px-3 py-2 text-right text-xs font-bold text-red-700"><?= e(format_rupiah($transaksi['total_denda_keterlambatan'])) ?></td>
                        </tr>
                    <?php endif; ?>
                    <?php if ((float) $transaksi['total_biaya_kerusakan'] > 0): ?>
                        <tr class="bg-red-50/50">
                            <td colspan="5" class="px-3 py-2 text-right text-xs font-semibold text-red-700">
                                Biaya Kerusakan
                            </td>
                            <td class="px-3 py-2 text-right text-xs font-bold text-red-700"><?= e(format_rupiah($transaksi['total_biaya_kerusakan'])) ?></td>
                        </tr>
                    <?php endif; ?>
                <?php endif; ?>
                <tr class="border-t-2 border-gray-300 bg-gray-50">
                    <td colspan="5" class="px-3 py-3 text-right text-xs font-bold text-[#111111] uppercase">Total Tagihan</td>
                    <td class="px-3 py-3 text-right text-sm font-bold text-[#111111]"><?= e(format_rupiah($transaksi['total_tagihan'])) ?></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     BARIS 3: JAMINAN IDENTITAS FISIK (1 KTP + 2 KARTU PENDUKUNG) & TINDAKAN STATUS
     ═══════════════════════════════════════════════════════════════════════ -->
<div class="grid grid-cols-1 xl:grid-cols-12 gap-6">

    <!-- Kiri (7 Kolom): Daftar Jaminan Tersimpan + Form 3 Baris Jaminan -->
    <div id="panelJaminanFisik" class="card-admin xl:col-span-7">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
            <div>
                <h2 class="text-base font-bold text-[#111111]">Jaminan Identitas Fisik</h2>
                <p class="text-xs text-gray-400">
                    Wajib <strong>1 KTP Asli + 2 Kartu Identitas Pendukung</strong> (diserahkan penyewa di lokasi)
                </p>
            </div>
            <span class="badge <?= $jaminanLengkap ? 'badge-lunas' : 'badge-kuning' ?>">
                <?= $jaminanLengkap ? '✓ Jaminan Lengkap (' . e((string) $jumlahJaminan) . ' Kartu)' : '⚠ Belum Lengkap (' . e((string) $jumlahJaminan) . '/3 Kartu)' ?>
            </span>
        </div>

        <!-- Tabel Jaminan yang Sudah Tersimpan -->
        <?php if (!empty($daftarJaminan)): ?>
            <div class="mb-5">
                <h3 class="text-xs font-semibold text-gray-500 uppercase tracking-wider mb-2">Jaminan Tersimpan Saat Ini</h3>
                <div class="tabel-wrapper">
                    <table class="tabel-admin">
                        <thead>
                            <tr>
                                <th class="w-10">#</th>
                                <th>Jenis Kartu</th>
                                <th>No. Identitas</th>
                                <th>Catatan</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($daftarJaminan as $i => $jm): ?>
                                <tr>
                                    <td class="text-xs font-mono text-gray-500"><?= e((string) ($i + 1)) ?></td>
                                    <td class="font-semibold text-xs text-gray-900"><?= e($jm['jenis_jaminan']) ?></td>
                                    <td class="font-mono text-xs text-gray-800"><?= e($jm['nomor_identitas']) ?></td>
                                    <td class="text-xs text-gray-600"><?= e($jm['catatan_jaminan'] ?? '-') ?></td>
                                    <td>
                                        <span class="badge <?= $jm['status_jaminan'] === 'dikembalikan' ? 'badge-selesai' : 'badge-aktif' ?>">
                                            <?= e(ucfirst((string) $jm['status_jaminan'])) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php else: ?>
            <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-2xl px-4 py-3 text-xs mb-5">
                Belum ada kartu jaminan yang tercatat untuk transaksi ini. Silakan catat 3 kartu identitas di bawah sebelum menyetujui pesanan.
            </div>
        <?php endif; ?>

        <!-- Form Input / Perbarui 3 Baris Jaminan -->
        <form action="<?= e(base_url('transaksi/proses_jaminan.php')) ?>" method="POST" class="space-y-4">
            <?= csrf_field() ?>
            <input type="hidden" name="id_transaksi" value="<?= e((string) $idTransaksi) ?>">

            <!-- Baris 1: Wajib KTP -->
            <div class="p-4 rounded-2xl bg-gray-50 border border-gray-200">
                <div class="text-xs font-bold text-[#111111] mb-3">
                    Kartu 1 — Wajib KTP Utama <span class="text-red-500">*</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-12 gap-3">
                    <div class="sm:col-span-3">
                        <label class="form-label text-[11px]">Jenis Kartu</label>
                        <input type="hidden" name="jenis_jaminan[0]" value="KTP">
                        <input type="text"
                               value="KTP"
                               class="form-input bg-gray-200/70 font-semibold text-gray-700 cursor-not-allowed"
                               readonly>
                    </div>
                    <div class="sm:col-span-5">
                        <label for="nomor_identitas_0" class="form-label text-[11px]">Nomor Identitas (NIK) <span class="text-red-500">*</span></label>
                        <input type="text"
                               id="nomor_identitas_0"
                               name="nomor_identitas[0]"
                               maxlength="30"
                               value="<?= e($barisFormJaminan[0]['nomor_identitas']) ?>"
                               placeholder="Nomor NIK KTP"
                               class="form-input"
                               <?= !$bolehSimpanJaminan ? 'disabled' : '' ?>
                               required>
                    </div>
                    <div class="sm:col-span-4">
                        <label for="catatan_jaminan_0" class="form-label text-[11px]">Catatan Kondisi</label>
                        <input type="text"
                               id="catatan_jaminan_0"
                               name="catatan_jaminan[0]"
                               value="<?= e($barisFormJaminan[0]['catatan_jaminan']) ?>"
                               placeholder="Mis: KTP asli kondisi baik"
                               class="form-input"
                               <?= !$bolehSimpanJaminan ? 'disabled' : '' ?>>
                    </div>
                </div>
            </div>

            <!-- Baris 2: Kartu Pendukung 1 -->
            <div class="p-4 rounded-2xl bg-gray-50 border border-gray-200">
                <div class="text-xs font-bold text-[#111111] mb-3">
                    Kartu 2 — Identitas Pendukung Pertama <span class="text-red-500">*</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-12 gap-3">
                    <div class="sm:col-span-3">
                        <label for="jenis_jaminan_1" class="form-label text-[11px]">Jenis Kartu</label>
                        <select id="jenis_jaminan_1"
                                name="jenis_jaminan[1]"
                                class="form-input"
                                <?= !$bolehSimpanJaminan ? 'disabled' : '' ?>
                                required>
                            <?php foreach ($opsiJenisJaminan as $oj): ?>
                                <option value="<?= e($oj) ?>" <?= $barisFormJaminan[1]['jenis_jaminan'] === $oj ? 'selected' : '' ?>>
                                    <?= e($oj) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="sm:col-span-5">
                        <label for="nomor_identitas_1" class="form-label text-[11px]">Nomor Identitas <span class="text-red-500">*</span></label>
                        <input type="text"
                               id="nomor_identitas_1"
                               name="nomor_identitas[1]"
                               maxlength="30"
                               value="<?= e($barisFormJaminan[1]['nomor_identitas']) ?>"
                               placeholder="Nomor SIM / KTM / lainnya"
                               class="form-input"
                               <?= !$bolehSimpanJaminan ? 'disabled' : '' ?>
                               required>
                    </div>
                    <div class="sm:col-span-4">
                        <label for="catatan_jaminan_1" class="form-label text-[11px]">Catatan Kondisi</label>
                        <input type="text"
                               id="catatan_jaminan_1"
                               name="catatan_jaminan[1]"
                               value="<?= e($barisFormJaminan[1]['catatan_jaminan']) ?>"
                               placeholder="Opsional"
                               class="form-input"
                               <?= !$bolehSimpanJaminan ? 'disabled' : '' ?>>
                    </div>
                </div>
            </div>

            <!-- Baris 3: Kartu Pendukung 2 -->
            <div class="p-4 rounded-2xl bg-gray-50 border border-gray-200">
                <div class="text-xs font-bold text-[#111111] mb-3">
                    Kartu 3 — Identitas Pendukung Kedua <span class="text-red-500">*</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-12 gap-3">
                    <div class="sm:col-span-3">
                        <label for="jenis_jaminan_2" class="form-label text-[11px]">Jenis Kartu</label>
                        <select id="jenis_jaminan_2"
                                name="jenis_jaminan[2]"
                                class="form-input"
                                <?= !$bolehSimpanJaminan ? 'disabled' : '' ?>
                                required>
                            <?php foreach ($opsiJenisJaminan as $oj): ?>
                                <option value="<?= e($oj) ?>" <?= $barisFormJaminan[2]['jenis_jaminan'] === $oj ? 'selected' : '' ?>>
                                    <?= e($oj) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="sm:col-span-5">
                        <label for="nomor_identitas_2" class="form-label text-[11px]">Nomor Identitas <span class="text-red-500">*</span></label>
                        <input type="text"
                               id="nomor_identitas_2"
                               name="nomor_identitas[2]"
                               maxlength="30"
                               value="<?= e($barisFormJaminan[2]['nomor_identitas']) ?>"
                               placeholder="Nomor SIM / KTM / lainnya"
                               class="form-input"
                               <?= !$bolehSimpanJaminan ? 'disabled' : '' ?>
                               required>
                    </div>
                    <div class="sm:col-span-4">
                        <label for="catatan_jaminan_2" class="form-label text-[11px]">Catatan Kondisi</label>
                        <input type="text"
                               id="catatan_jaminan_2"
                               name="catatan_jaminan[2]"
                               value="<?= e($barisFormJaminan[2]['catatan_jaminan']) ?>"
                               placeholder="Opsional"
                               class="form-input"
                               <?= !$bolehSimpanJaminan ? 'disabled' : '' ?>>
                    </div>
                </div>
            </div>

            <!-- Tombol Simpan Jaminan -->
            <div class="flex flex-wrap items-center justify-between gap-3 pt-2">
                <span class="text-xs <?= $bolehSimpanJaminan ? 'text-gray-500' : 'text-amber-700 font-medium' ?>">
                    <?= e($alasanJaminan) ?>
                </span>
                <button type="submit"
                        <?= !$bolehSimpanJaminan ? 'disabled' : '' ?>
                        class="btn-utama py-2.5 px-6 disabled:opacity-40 disabled:cursor-not-allowed">
                    Simpan Jaminan
                </button>
            </div>
        </form>
    </div>

    <!-- Kanan (5 Kolom): Panel Tindakan Status Transaksi & Pembayaran -->
    <div id="panelTindakanAdmin" class="card-admin xl:col-span-5 flex flex-col justify-between">
        <div>
            <div class="flex items-center justify-between mb-1">
                <h2 class="text-base font-bold text-[#111111]">Tindakan Admin</h2>
                <span class="badge <?= $isDp50 ? 'badge-kuning' : 'badge-lunas' ?> text-[10px]">
                    <?= $isDp50 ? 'DP 50%' : 'Lunas 100%' ?>
                </span>
            </div>
            <p class="text-xs text-gray-400 mb-5">
                Alur status: <strong>Menunggu Verifikasi &rarr; Menunggu Diambil &rarr; Disewa &rarr; Selesai</strong>
            </p>

            <div class="space-y-4">

                <!-- 1. Setujui Booking (menunggu_verifikasi -> menunggu_diambil) -->
                <div class="p-4 rounded-2xl border <?= $bolehSetujui ? 'border-gray-300 bg-white shadow-sm' : 'border-gray-100 bg-gray-50' ?>">
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <div class="text-xs font-bold text-[#111111]">1. Setujui Booking</div>
                            <p class="text-[11px] <?= $bolehSetujui ? 'text-emerald-700 font-medium' : 'text-gray-400' ?> mt-0.5">
                                <?= e($alasanSetujui) ?>
                            </p>
                        </div>
                        <form action="<?= e(base_url('transaksi/proses_status.php')) ?>" method="POST">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id_transaksi" value="<?= e((string) $idTransaksi) ?>">
                            <input type="hidden" name="aksi" value="setujui">
                            <button type="submit"
                                    <?= !$bolehSetujui ? 'disabled' : '' ?>
                                    class="btn-utama text-xs py-2 px-4 disabled:opacity-40 disabled:cursor-not-allowed">
                                Setujui
                            </button>
                        </form>
                    </div>
                </div>

                <?php if ($isDp50): ?>
                    <!-- 2. Verifikasi Pembayaran Pelunasan (Khusus Customer DP 50%) -->
                    <div class="p-4 rounded-2xl border <?= $bolehTandaiLunas ? 'border-gray-300 bg-white shadow-sm' : 'border-gray-100 bg-gray-50' ?>">
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <div class="text-xs font-bold text-[#111111]">2. Verifikasi Bayar Lunas (Cash di Toko)</div>
                                <p class="text-[11px] <?= $bolehTandaiLunas ? 'text-emerald-700 font-medium' : 'text-gray-400' ?> mt-0.5">
                                    <?= e($alasanLunas) ?>
                                </p>
                            </div>
                            <form action="<?= e(base_url('transaksi/proses_status.php')) ?>" method="POST">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id_transaksi" value="<?= e((string) $idTransaksi) ?>">
                                <input type="hidden" name="aksi" value="lunas">
                                <button type="submit"
                                        <?= !$bolehTandaiLunas ? 'disabled' : '' ?>
                                        class="btn-utama text-xs py-2 px-4 disabled:opacity-40 disabled:cursor-not-allowed">
                                    Tandai Lunas
                                </button>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($statusTrans === 'disewa' && !$sudahLunas): ?>
                    <!-- Informasi Denda: Verifikasi di Halaman Pengembalian -->
                    <div class="p-4 rounded-2xl border border-amber-200 bg-amber-50/70">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <div class="text-xs font-bold text-amber-900">Tagihan Denda Pengembalian Belum Lunas</div>
                                <p class="text-[11px] text-amber-800 mt-0.5">
                                    Verifikasi pembayaran denda dilakukan langsung di halaman Pengembalian Barang.
                                </p>
                            </div>
                            <a href="<?= e(base_url('pengembalian/kembali.php?id=' . $idTransaksi . ($refAsal ? '&ref=' . urlencode($refAsal) : ''))) ?>"
                               class="btn-utama text-xs py-2 px-4">
                                Proses di Pengembalian
                            </a>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Mulai Sewa / Serahkan Barang -->
                <div class="p-4 rounded-2xl border <?= $bolehMulaiSewa ? 'border-gray-300 bg-white shadow-sm' : 'border-gray-100 bg-gray-50' ?>">
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <div class="text-xs font-bold text-[#111111]">
                                <?= $isDp50 ? '3. Mulai Sewa / Serahkan Barang' : '2. Mulai Sewa / Serahkan Barang' ?>
                            </div>
                            <p class="text-[11px] <?= $bolehMulaiSewa ? 'text-emerald-700 font-medium' : 'text-gray-400' ?> mt-0.5">
                                <?= e($alasanMulaiSewa) ?>
                            </p>
                        </div>
                        <form action="<?= e(base_url('transaksi/proses_status.php')) ?>" method="POST">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id_transaksi" value="<?= e((string) $idTransaksi) ?>">
                            <input type="hidden" name="aksi" value="disewa">
                            <button type="submit"
                                    <?= !$bolehMulaiSewa ? 'disabled' : '' ?>
                                    class="btn-utama text-xs py-2 px-4 disabled:opacity-40 disabled:cursor-not-allowed">
                                Mulai Sewa
                            </button>
                        </form>
                    </div>
                </div>

                <!-- Batalkan Transaksi -->
                <div class="p-4 rounded-2xl border-2 transition-all <?= $bolehBatalkan ? 'border-red-300 bg-red-50/70 shadow-sm' : 'border-gray-100 bg-gray-50' ?>">
                    <div class="flex items-center justify-between gap-3">
                        <div>
                            <div class="text-xs font-extrabold text-red-700 flex items-center gap-1.5">
                                <span><?= $isDp50 ? '4. Batalkan Transaksi' : '3. Batalkan Transaksi' ?></span>
                            </div>
                            <p class="text-[11px] <?= $bolehBatalkan ? 'text-red-700 font-medium' : 'text-gray-400' ?> mt-0.5">
                                <?= e($alasanBatalkan) ?>
                            </p>
                        </div>
                        <form id="formBatalkanTransaksi"
                              action="<?= e(base_url('transaksi/proses_status.php')) ?>"
                              method="POST">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id_transaksi" value="<?= e((string) $idTransaksi) ?>">
                            <input type="hidden" name="aksi" value="batalkan">
                            <button type="button"
                                    id="btnBukaModalBatal"
                                    <?= !$bolehBatalkan ? 'disabled' : '' ?>
                                    class="btn-bahaya-kuat text-xs py-2.5 px-5 disabled:opacity-40 disabled:cursor-not-allowed">
                                <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/>
                                </svg>
                                <span>Batalkan</span>
                            </button>
                        </form>
                    </div>
                </div>

            </div>
        </div>

        <!-- Catatan Bawah -->
        <div class="mt-6 pt-4 border-t border-gray-100 text-[11px] text-gray-400 leading-relaxed">
            Catatan: Sistem database secara otomatis memeriksa ketersediaan unit fisik pada rentang jadwal ketika status diubah menjadi <strong>Menunggu Diambil</strong> atau <strong>Disewa</strong>.
        </div>
    </div>

</div>

<?php require_once __DIR__ . '/../includes/footer_admin.php'; ?>

<?php if ($bolehBatalkan): ?>
<!-- Modal Pop-up Konfirmasi Pembatalan Transaksi -->
<div id="modalKonfirmasiBatal" class="fixed inset-0 z-[9999] hidden items-center justify-center bg-black/65 backdrop-blur-xs p-4 animate-fade-in">
    <div class="bg-white rounded-3xl max-w-md w-full p-6 sm:p-7 shadow-2xl border-2 border-red-100 relative text-center">
        <div class="w-16 h-16 bg-red-100 text-red-600 rounded-full flex items-center justify-center mx-auto mb-4 ring-8 ring-red-50">
            <svg class="w-8 h-8" fill="none" stroke="currentColor" stroke-width="2.3" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/>
            </svg>
        </div>

        <h3 class="text-lg font-extrabold text-gray-900 mb-1.5">Batalkan Transaksi <?= e($kodeOrder) ?>?</h3>
        <p class="text-xs text-gray-600 mb-5 leading-relaxed">
            Tindakan ini akan mengubah status pesanan atas nama <strong class="text-gray-900"><?= e($transaksi['nama_penyewa']) ?></strong> menjadi <strong class="text-red-600">Dibatalkan</strong> secara permanen dan mengembalikan kuota stok barang.
        </p>

        <div class="flex flex-col sm:flex-row gap-2.5">
            <button type="button"
                    id="btnTutupModalBatal"
                    class="flex-1 py-2.5 px-4 rounded-full text-xs font-semibold text-gray-700 bg-gray-100 hover:bg-gray-200 transition-colors cursor-pointer">
                Kembali
            </button>
            <button type="button"
                    id="btnKonfirmasiBatalFinal"
                    class="flex-1 py-2.5 px-5 rounded-full text-xs font-bold text-white bg-red-600 hover:bg-red-700 shadow-lg shadow-red-600/30 transition-all flex items-center justify-center gap-1.5 cursor-pointer">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                </svg>
                <span>Ya, Batalkan Sekarang</span>
            </button>
        </div>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        const btnBuka   = document.getElementById('btnBukaModalBatal');
        const modal     = document.getElementById('modalKonfirmasiBatal');
        const btnTutup  = document.getElementById('btnTutupModalBatal');
        const btnLanjut = document.getElementById('btnKonfirmasiBatalFinal');
        const formBatal = document.getElementById('formBatalkanTransaksi');

        if (!btnBuka || !modal || !formBatal) return;

        function bukaModalBatal() {
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        }

        function tutupModalBatal() {
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        btnBuka.addEventListener('click', bukaModalBatal);
        if (btnTutup) btnTutup.addEventListener('click', tutupModalBatal);

        modal.addEventListener('click', function (e) {
            if (e.target === modal) tutupModalBatal();
        });

        if (btnLanjut) {
            btnLanjut.addEventListener('click', function () {
                btnLanjut.disabled = true;
                if (typeof formBatal.requestSubmit === 'function') {
                    formBatal.requestSubmit();
                } else {
                    formBatal.submit();
                }
            });
        }
    });
</script>
<?php endif; ?>

<?php if ($waAutoKirim && !empty($waAutoKirim['link'])): ?>
<!-- Modal Pop-up Kirim WA Otomatis Pasca Setujui (Diletakkan di luar kontainer flex utama agar overlay menutupi seluruh layar termasuk sidebar) -->
<div id="modalWaInvoice" class="fixed inset-0 z-[9999] flex items-center justify-center bg-black/60 backdrop-blur-xs p-4 animate-fade-in">
    <div class="bg-white rounded-3xl max-w-md w-full p-6 sm:p-7 shadow-2xl relative text-center">
        <!-- Icon WhatsApp -->
        <div class="w-16 h-16 bg-emerald-100 text-emerald-600 rounded-full flex items-center justify-center mx-auto mb-4">
            <svg class="w-9 h-9 fill-current" viewBox="0 0 24 24">
                <path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.582 2.128 2.182-.573c.978.58 1.911.928 3.145.929 3.178 0 5.767-2.587 5.768-5.766 0-3.18-2.587-5.771-5.764-5.771zm3.392 8.244c-.144.405-.837.774-1.17.824-.299.045-.677.063-1.092-.069-.252-.08-.575-.187-.988-.365-1.739-.751-2.874-2.502-2.961-2.617-.087-.116-.708-.94-.708-1.793s.448-1.273.607-1.446c.159-.173.346-.217.462-.217l.332.007c.106.005.249-.04.39.298.144.347.491 1.2.534 1.287.043.087.072.188.014.304-.058.116-.087.188-.173.289l-.26.304c-.087.086-.177.18-.076.354.101.174.449.741.964 1.201.662.591 1.221.774 1.394.86.174.086.275.072.376-.043.101-.116.433-.506.549-.68.116-.173.231-.145.39-.086s1.011.477 1.184.564.289.13.332.202c.043.073.043.419-.101.824z"/>
                <path fill-rule="evenodd" d="M12 2C6.477 2 2 6.484 2 12.017c0 1.93.547 3.731 1.494 5.263L2 22l4.871-1.45a9.98 9.98 0 005.129 1.467c5.523 0 10-4.484 10-10.017C22 6.484 17.523 2 12 2zm0 18.2c-1.637 0-3.155-.494-4.422-1.341l-.317-.213-2.89.859.773-2.825-.231-.334A8.17 8.17 0 013.8 12.017C3.8 7.486 7.478 3.8 12 3.8c4.521 0 8.2 3.686 8.2 8.217 0 4.53-3.679 8.183-8.2 8.183z" clip-rule="evenodd"/>
            </svg>
        </div>

        <h3 class="text-lg font-bold text-gray-900 mb-1">Pesanan Berhasil Disetujui!</h3>
        <p class="text-xs text-gray-500 mb-5 leading-relaxed">
            Kirimkan invoice resmi dan rincian pemesanan ke WhatsApp Customer: <br>
            <strong class="text-gray-800"><?= e($waAutoKirim['nama_penyewa']) ?></strong> (<?= e($waAutoKirim['nomor_telepon']) ?>).
        </p>

        <div class="flex flex-col gap-2.5">
            <a id="btnBukaWaAuto"
               href="<?= e($waAutoKirim['link']) ?>"
               target="_blank"
               rel="noopener noreferrer"
               class="w-full py-2.5 px-4 rounded-xl text-xs font-bold text-white bg-emerald-600 hover:bg-emerald-700 shadow-sm transition-all flex items-center justify-center gap-2">
                <svg class="w-4 h-4 fill-current" viewBox="0 0 24 24">
                    <path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.582 2.128 2.182-.573c.978.58 1.911.928 3.145.929 3.178 0 5.767-2.587 5.768-5.766 0-3.18-2.587-5.771-5.764-5.771zm3.392 8.244c-.144.405-.837.774-1.17.824-.299.045-.677.063-1.092-.069-.252-.08-.575-.187-.988-.365-1.739-.751-2.874-2.502-2.961-2.617-.087-.116-.708-.94-.708-1.793s.448-1.273.607-1.446c.159-.173.346-.217.462-.217l.332.007c.106.005.249-.04.39.298.144.347.491 1.2.534 1.287.043.087.072.188.014.304-.058.116-.087.188-.173.289l-.26.304c-.087.086-.177.18-.076.354.101.174.449.741.964 1.201.662.591 1.221.774 1.394.86.174.086.275.072.376-.043.101-.116.433-.506.549-.68.116-.173.231-.145.39-.086s1.011.477 1.184.564.289.13.332.202c.043.073.043.419-.101.824z"/>
                    <path fill-rule="evenodd" d="M12 2C6.477 2 2 6.484 2 12.017c0 1.93.547 3.731 1.494 5.263L2 22l4.871-1.45a9.98 9.98 0 005.129 1.467c5.523 0 10-4.484 10-10.017C22 6.484 17.523 2 12 2zm0 18.2c-1.637 0-3.155-.494-4.422-1.341l-.317-.213-2.89.859.773-2.825-.231-.334A8.17 8.17 0 013.8 12.017C3.8 7.486 7.478 3.8 12 3.8c4.521 0 8.2 3.686 8.2 8.217 0 4.53-3.679 8.183-8.2 8.183z" clip-rule="evenodd"/>
                </svg>
                <span>Buka WhatsApp Sekarang</span>
            </a>
            <button type="button"
                    onclick="document.getElementById('modalWaInvoice').remove();"
                    class="w-full py-2.5 px-4 rounded-xl text-xs font-semibold text-gray-600 bg-gray-100 hover:bg-gray-200 transition-colors cursor-pointer">
                Nanti Saja
            </button>
        </div>
        <p class="text-[11px] text-gray-400 mt-3">
            Jika memilih Nanti Saja, invoice tetap bisa dikirim kapan saja melalui tombol <strong class="text-gray-600">Kirim Invoice WA</strong> di bagian atas halaman ini.
        </p>
    </div>
</div>
<?php endif; ?>

<!-- Modal Pop-up Pratinjau Bukti Pembayaran (Dalam Tab yang Sama) -->
<div id="modalBuktiPembayaran"
     class="fixed inset-0 z-[9999] hidden items-center justify-center bg-black/75 backdrop-blur-xs p-4"
     onclick="if (event.target === this) tutupModalBuktiPembayaran();">
    <div class="bg-white rounded-2xl max-w-3xl w-full max-h-[90vh] flex flex-col shadow-2xl overflow-hidden">
        <div class="flex items-center justify-between px-5 py-3.5 border-b border-gray-100">
            <h3 class="text-sm font-bold text-[#111111]">Bukti Pembayaran</h3>
            <button type="button"
                    onclick="tutupModalBuktiPembayaran()"
                    class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-600 flex items-center justify-center text-base font-bold cursor-pointer"
                    aria-label="Tutup pratinjau">&times;</button>
        </div>
        <div id="wadahIsiBuktiPembayaran" class="p-4 bg-gray-50 flex-1 overflow-auto flex items-center justify-center min-h-[260px]"></div>
    </div>
</div>

<script>
    function bukaModalBuktiPembayaran(url, isGambar) {
        const modal = document.getElementById('modalBuktiPembayaran');
        const wadah = document.getElementById('wadahIsiBuktiPembayaran');
        if (!modal || !wadah || !url) return;

        wadah.innerHTML = '';
        if (isGambar) {
            const img = document.createElement('img');
            img.src = url;
            img.alt = 'Bukti Pembayaran';
            img.className = 'max-w-full max-h-[75vh] object-contain rounded-lg shadow-sm';
            wadah.appendChild(img);
        } else {
            const frame = document.createElement('iframe');
            frame.src = url;
            frame.title = 'Bukti Pembayaran';
            frame.className = 'w-full h-[75vh] rounded-lg border border-gray-200 bg-white';
            wadah.appendChild(frame);
        }

        modal.classList.remove('hidden');
        modal.classList.add('flex');
    }

    function tutupModalBuktiPembayaran() {
        const modal = document.getElementById('modalBuktiPembayaran');
        const wadah = document.getElementById('wadahIsiBuktiPembayaran');
        if (!modal) return;
        modal.classList.add('hidden');
        modal.classList.remove('flex');
        if (wadah) wadah.innerHTML = '';
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            tutupModalBuktiPembayaran();
        }
    });
</script>
