# Koperasi: Pegawai, Simpanan, SHU

Kembali ke indeks dokumentasi: `docs/README.md`

## Tujuan

Menyatukan data pegawai, simpanan anggota, dan penjualan POS dalam **satu identitas pegawai (NIP)**
sehingga perhitungan SHU tidak lagi memerlukan pencocokan nama manual antar file Excel.

## Model data

| Tabel | Isi |
|-------|-----|
| `customers` (+kolom) | Pegawai = customer dengan `employee_type` (PNS/PPPK/PPNPN/LAINNYA), `nip` (unik), `rank`, `grade`, `position`, `work_unit`, `employment_status` |
| `customer_aliases` | Ejaan nama lain (mis. "AGUS Y") → pegawai. Terisi otomatis saat user mencocokkan nama di import |
| `member_contributions` | Pembayaran per bulan: `pokok`, `wajib`, `sukarela`, `angsuran` (pinjaman). `amount` negatif = penarikan |
| `external_sales` | Penjualan dari Excel per pembeli per tanggal, sumber SHU sebelum POS dipakai |
| `shu_periods` / `shu_allocations` | Pengaturan SHU per tahun buku dan hasil per orang |

Transaksi POS memakai `transactions.customer_id`, jadi belanja pegawai di kasir otomatis masuk SHU.

## Menu

### Koperasi → Data Pegawai (`employees.*`)
- CRUD pegawai + alias nama, filter jenis/status, export Excel.
- **Import Excel** dua langkah (pratinjau → simpan). Kolom: NIP, Nama / "N A M A", Jenis, Pangkat, Gol, Jabatan, Unit, Status, Alias (pisahkan dengan `;`).
  - NIP sudah ada & data sama → **dilewati**
  - NIP sudah ada & data beda → **dikonfirmasi** (tampil perbedaan lama → baru)
  - Belum ada → **langsung diimport**
  - NIP mirip (beda 1–2 digit), nama mirip dengan NIP beda, NIP sama tapi nama jauh beda,
    NIP dobel di file, atau format NIP salah → **perlu dicek**, default dilewati (NIP salah tidak pernah diimport otomatis)
- Validasi NIP 18 digit: tanggal lahir, bulan TMT, digit jenis kelamin, dan akhiran `000`
  (tanda NIP dibulatkan Excel karena disimpan sebagai angka).

### Koperasi → Simpanan Anggota (`savings.*`)
- Rekap per anggota per tahun: kolom Pokok, Wajib, Sukarela = **setoran** tahun itu; kolom **Penarikan** =
  pengembalian/tarik simpanan (catatan bernilai negatif); Total = setoran − penarikan; Saldo s.d. tahun itu.
- Setor / tarik manual (penarikan dibatasi saldo jenis simpanan tersebut).
- **Generate potongan bulanan** wajib/pokok untuk pegawai berstatus AKTIF (pokok hanya sekali per orang).
- **Import Excel** — format dikenali otomatis per sheet (sheet lain, mis. daftar gaji/rekening, dilewati):
  1. Sheet "Master" (header bertingkat didukung): Nama Pegawai, Wajib, Pokok, Sukarela, Angsuran Koperasi,
     Bulan, Tahun; NIP opsional. Juga file hasil tombol Data (kolom Total Pokok/Wajib/Sukarela).
  2. Rekap bulanan per nama (kolom JAN s.d. DES, mis. rekap simpanan PPNPN): tahun dari baris judul
     ("Periode : 2025") atau nama sheet; jenis simpanan dari judul/nama sheet/nama file (bawaan wajib).
  3. Pengembalian simpanan: Nama, Tanggal, Pengembalian Wajib/Pokok/Sukarela → catatan negatif di bulan tanggal itu.
  Nama yang belum cocok dipetakan di layar (saran nama mirip, atau buat pegawai baru; keterangan "PPNPN" di nama
  diabaikan saat mencocokkan). Import ulang menimpa catatan import lama di periode & jenis yang sama, tidak dobel
  (setoran mengganti setoran, pengembalian mengganti pengembalian).
- **Validasi sebelum simpan** (`ContributionImportService::validate`, tombol *Validasi ulang* setelah mengubah pilihan
  nama): total per bulan vs baris Jumlah di file, jenis & tahun sama di dua sheet, periode di masa depan, pengembalian
  melebihi saldo → **kesalahan** (simpan ditolak, juga di server). Nama belum dipilih, pegawai bukan AKTIF tapi menyetor,
  nilai tidak lazim, catatan manual di bulan yang sama (bisa dobel), penerima pengembalian masih AKTIF → **peringatan**.

### Koperasi → SHU (`shu.*`)
- Satu perhitungan per **tahun buku Y** (dibagikan di Y+1), pengaturan disalin dari tahun sebelumnya.
- Pengaturan: total SHU, base per orang, porsi % jasa simpanan / pembelian / pendapatan pembiayaan (total 100%),
  jenis simpanan yang dihitung, periode simpanan (tahun Y saja / sejak awal), sumber penjualan
  (**POS** atau **Excel**), pengecualian, pembulatan.
- Panel **Aturan SHU** menampilkan aturan yang berlaku dalam bahasa biasa.
- Sumber Excel: upload file penjualan (TGL BELANJA, NAMA PEGAWAI / Nama Final, TOTAL HARGA),
  petakan nama yang belum cocok → tersimpan sebagai alias.
- Hitung → hasil per orang → Export Excel → Kunci (final) / buka kunci.

## Aturan SHU (semua bisa diatur per tahun buku)

- Penarikan simpanan di tahun Y (mis. diambil saat mutasi) **tidak mengurangi** hak SHU tahun Y: dasar iuran = setoran.

1. **Hanya pegawai aktif di tahun Y** yang ikut: masa aktif (`active_from`–`active_until` di Data Pegawai,
   kosong = aktif) mencakup tahun Y. Non-pegawai tidak dapat walau belanja. Pengecualian tidak dapat apa pun.
2. Penerima harus punya simpanan, pembelian, atau angsuran pinjaman di Y.
3. **Base SHU** (nominal bisa diganti):
   - *Siapa*: hanya pembayar simpanan (default) **atau** semua pegawai aktif yang ikut.
   - *PPNPN dapat base?* default **ya**, bisa dimatikan.
   - *Besaran*: penuh per orang **atau** proporsional bulan membayar (base × bulan ÷ 12).
   - Pegawai yang belanja tapi tidak menyimpan: dapat jasa pembelian, tanpa base (bila base hanya untuk pembayar).
4. **SHU Pengurus Koperasi** hanya untuk pengurus yang membayar Simpanan Koperasi di tahun Y, dan hanya untuk bulan yang
   dibayar simpanannya (bulan tanpa simpanan karena pindah/pensiun otomatis tidak dicentang). Yang tidak membayar sama sekali
   ditandai merah "tidak diperhitungkan" di halaman SHU. Nominal **per orang per bulan bertugas**; bulan bertugas tiap pengurus
   dicentang (Jan–Des) karena susunan pengurus bisa berganti di tengah tahun. SHU pengurus = nominal × jumlah
   bulan dicentang, dipotong dari SHU lebih dulu.
5. **Koreksi manual per orang** (base pengganti, tambahan/pengurangan nominal, mis. SHU pengurus koperasi) disimpan
   terpisah, tetap berlaku saat dihitung ulang, dan dipotong dari SHU lebih dulu.
6. Sisa = total − base − SHU pengurus − koreksi, dibagi ke **3 komponen** dengan porsi (%) yang bisa diubah dan wajib total 100%
   (bawaan periode baru: simpanan 40%, belanja 40%, pendapatan pembiayaan 20%):
   - Simpanan: jenis (pokok/wajib/sukarela) dan periode (tahun Y / sejak awal) bisa dipilih.
   - Belanja: POS (`paid`/`unpaid`, dikurangi retur `completed`) atau import Excel.
   - Pendapatan pembiayaan (satu porsi, `portion_financing`): per pegawai = **biaya formulir** pembiayaan dana yang
     dicairkan di Y + **biaya lain** pembiayaan barang yang dicairkan di Y + **bagi hasil** dari cicilan barang yang dibayar di Y.
     Bagian ini dalam rupiah paling banyak **30% dari total pendapatan pembiayaan koperasi** di Y (dicek saat simpan & hitung).
   - Cicilan/angsuran tidak dihitung. Kolom lama `portion_loans`, `portion_financing_dana`, `portion_financing_barang`
     tidak dipakai lagi (nilainya dipindah ke `portion_financing`).
6. Pembulatan: terdekat / ke atas / ke bawah / tidak, dengan kelipatan Rp 100–10.000.

## Pencocokan Nama (`name-links.*`)

Satu daftar untuk semua nama: nama pembeli di penjualan Excel, nama di file simpanan (`member_contributions.source_name`),
dan alias. Kolom SHU menampilkan hasil SHU tahun terpilih per pegawai. Menghubungkan/memindahkan nama langsung
memindahkan baris datanya dan menyimpan alias untuk import berikutnya. Nama penjualan dan alias bisa diputus;
nama simpanan hanya bisa dipindahkan ke pegawai lain.

## Pembiayaan Dana & Pembiayaan Barang (`financing.*`)

- **Dana**: pinjaman uang tanpa bagi hasil, jangka waktu bawaan & maksimal 12 bulan. Biaya formulir pegawai Rp 250.000 /
  PPNPN Rp 150.000 per Rp 5 jt pembiayaan; plafon pegawai Rp 15 jt, PPNPN Rp 10 jt.
- **Barang**: harga + bagi hasil 7,5% dicicil (bawaan 12 bulan, bisa dilunasi lebih cepat); biaya lain 1,5% dipotong saat cair.
- **Aturan terpisah** per jenis (`FinancingSettings::KEYS`, tombol Aturan di masing-masing menu) dan dipakai di formulir cetak.
- Identitas koperasi di formulir **tidak diisi ulang**: nama/alamat/kota dari Profil Toko (`store_name`, `store_address`,
  `store_city`); nama Ketua & Kepala Unit Usaha dari SK Pengurus yang berlaku (`BoardService::currentHolder`).
- Dokumen pendukung (`financing_documents`) melekat per pembiayaan: beberapa berkas per jenis (bawaan KK, KTP, Surat Keterangan, Dokumen Lainnya; daftar bisa diubah). Berkas di disk `financing` (`FINANCING_DOCUMENTS_PATH`, di luar OneDrive) dan otomatis disalin ke disk `financing_backup` (`FINANCING_BACKUP_PATH`): `<dana|barang>/<nomor pembiayaan>/<jenis>-<id>.<ext>`.
- Alur & otorisasi: pengajuan (`financing-create`) → diperiksa Divisi Pembiayaan (`financing-check`) → direview Kepala
  Unit Usaha (`financing-review`) → disetujui Ketua (`financing-approve`) → dicairkan Bendahara (`financing-disburse`,
  membuat jadwal cicilan mulai bulan berikutnya). Bisa ditolak dengan alasan sebelum cair.
- **Atas nama atasan**: bila atasan tidak login, akun yang punya izin tahap itu (satu akun boleh merangkap staf dan
  atasan, mis. role manager) mencatat persetujuan/penolakan dengan *nama pejabat* (`*_signer`, saran dari SK pengurus)
  dan *tanggal keputusan* (`*_at`, boleh mundur, tidak boleh ke depan atau sebelum tahap sebelumnya). Akun pencatat
  (`*_by`) dan waktu pencatatan (`*_recorded_at`) tetap disimpan; formulir cetak/Word memakai nama pejabat.
- Cicilan dicentang lunas manual, otomatis dari potongan gaji, atau pelunasan dipercepat. Tanda macet; peringatan
  bila pegawai mutasi (`active_until`) masih punya sisa.
- Cetak: formulir permohonan (versi pegawai/PPNPN untuk dana, versi barang), formulir kosong, bukti pencairan (dengan terbilang).
- **Formulir Word koperasi** (`FinancingWordForm`): template .docx (dana pegawai, dana PPNPN, barang) diunggah sekali di
  Aturan, disimpan di `storage/app/financing-templates` (tidak masuk git). Tombol *Unduh formulir (Word)* di detail
  pengajuan mengisi titik-titik isian (nomor, nama/NIP, jabatan, bidang, rekening, telepon, keluarga, jumlah ☑/☐,
  jangka waktu, kota & tanggal, tanda tangan, kolom persetujuan) — kop surat, gaya, dan S&K tetap seperti template.
- **Cek Angsuran** (`financing.reconcile`): per pegawai per bulan membandingkan jadwal cicilan, status lunas (monitoring),
  dan potongan gaji `angsuran` dari rekap Master → selisih + tombol tandai lunas sesuai potongan.
- **Impor**: daftar dana (PEMBIAYAAN KOPERASI / Data Pembiayaan LK), daftar barang, dan Permohonan Pencairan (biaya formulir,
  rekening) — dikenali otomatis per sheet, tidak dobel saat diimpor ulang.

## Angsuran & Potongan Koperasi (`deductions.*`)

- Rekap potongan gaji per pegawai per tahun/bulan: Simpanan Koperasi (Pinjaman, Wajib, Pokok, Sukarela), Angsuran
  Koperasi, Potong Gaji Koperasi (`member_contributions` jenis `pinjaman`, `wajib`, `pokok`, `sukarela`, `angsuran`, `pg`).
  Simpanan untuk SHU tetap pokok + wajib + sukarela.
- Impor bertahap (`DeductionImportService`): unggah → pilih sheet & baris judul (tebakan otomatis, judul bertingkat
  boleh) → cocokkan kolom → cocokkan nama (NIP/alias/nama persis; yang mirip ≥ 90 diisi otomatis) → pratinjau.
  Per pegawai × jenis × bulan: **sama** dilewati, **baru** disimpan, **beda** hanya bila dicentang (total bulan itu =
  nilai file; catatan manual/tunai tetap). Nilai 0/kosong di file tidak menghapus data.
- Setelah impor, Angsuran Koperasi menandai cicilan pembiayaan pegawai itu lunas (`markPaidFromPayroll`).

## Cara bayar kasir & kantin

- Kasir (POS): **Tunai**, **QRIS** (`qris_manual`, langsung lunas, kasir cek dana masuk; QRIS gateway tetap dipakai bila
  Midtrans/Xendit aktif), **Transfer** (muncul bila ada Rekening Bank aktif), **Kartu Debit/Kredit** (`card`, langsung lunas),
  **Potong Gaji** (`potong_gaji`, pelanggan wajib pegawai → piutang `source=potong_gaji`, jatuh tempo akhir bulan).
- Akuntansi kantin: penjualan kantin bukan omzet toko. Jurnalnya uang muka (21112), lalu dibagi ke komisi koperasi (43101) dan hutang ke ibu kantin (21104). Halaman **Rekap Kantin** menampilkan histori per hari dengan tombol **Buat invoice** dan **Bayar**; satu tanggal hanya bisa masuk satu invoice. Omzet di Dashboard, Laporan Penjualan, Laporan Keuntungan, dan Insights hanya memuat komisinya (`Transaction::REVENUE_SQL`); nilai kotor tetap tersimpan per transaksi. Dashboard dan Laporan Penjualan menampilkan kedua cara berdampingan (`KantinRevenue.jsx`) sampai dasar SHU diputuskan. Dasar belanja anggota untuk SHU masih nilai penuh sampai diputuskan rapat. Kasir boleh membayar (`kantin-pay`); bayar tunai tercatat sebagai kas keluar laci kasir.
- Kantin: pesanan yang sudah diterima punya tombol **Bayar** dengan cara bayar yang sama (Potong Gaji memilih pegawai).
- `PayrollReceivableService::allocate()` dijalankan setelah impor Angsuran & Potongan: total Potong Gaji Koperasi pegawai
  melunasi piutang potong gaji terlama lebih dulu (berbasis selisih, aman diulang).

## Pengurus Koperasi (`board.*`)

- Upload SK pengurus (PDF/Word/foto, maks 20 MB). File disimpan di storage privat (`storage/app/private/board-decrees`,
  tidak masuk git) dan hanya bisa dibuka pengguna dengan izin `board-access`.
- Nama pengurus dibaca otomatis: Word di server (`BoardService::text`, baris tabel jadi "Jabatan : Nama"), PDF di
  browser (pdf.js, `?worker`). Pola SK "Jabatan : Nama" — nama bernomor di baris bawah ikut jabatan itu; label yang
  terpotong ("Divisi Pembiayaan" / "Barang") disambung. Nama dicocokkan lewat NIP, nama persis/alias, atau nama mirip
  (ditandai *periksa*); yang tidak ketemu tetap tampil untuk dipilih manual. Tanggal SK diambil dari bagian "Ditetapkan di … pada tanggal …" (tanpa tanggal hari → tanggal 1). Scan/foto tidak terbaca → diisi manual.
- Jabatan dibakukan: Pembina, Ketua, Wakil Ketua, Sekretaris, Bendahara, Ketua Pengawas, Pengawas, Kepala Unit Usaha,
  Anggota Pengurus. Divisi bertanda "-" = Anggota Pengurus; bagian lain (Akuntansi dan Pelaporan, IT Support) = orang
  pertama Kepala Unit Usaha, sisanya Anggota Pengurus. Label asli SK ditampilkan sebagai keterangan.
- Masa berlaku: `effective_from` s.d. `effective_until`, atau sehari sebelum SK berikutnya mulai. Bulan bertugas =
  SK yang berlaku di **akhir bulan** (`BoardService::membersForYear`).
- SHU: periode baru langsung terisi pengurus + bulan dari SK; di halaman SHU ada tombol *Ambil dari SK pengurus*.

## Unduh & unggah data

Semua file unduhan bisa diedit lalu diunggah ulang; unggah ulang **memperbarui**, tidak membuat data dobel.

| Data | Unduh | Unggah ulang (kunci pencocokan) |
|------|-------|---------------------------------|
| Pegawai | Data Pegawai → Unduh pegawai | Impor Excel pegawai (NIP; beda → konfirmasi) |
| Anggota | Data Pegawai → Unduh anggota | — (anggota otomatis dari pembayar simpanan) |
| Simpanan | Simpanan → Data {tahun} (kolom `Total Pokok/Wajib/Sukarela`) | Impor Excel simpanan: nilai = total bulan itu; catatan import disesuaikan dengan selisih terhadap catatan manual/tunai |
| Pembiayaan | Pembiayaan Dana/Barang → Unduh Excel | Impor Excel pembiayaan (jenis + pegawai + nominal + tanggal cair) |
| Pengurus | Pengurus Koperasi → Unduh Excel | Upload SK |
| SHU | SHU → Ekspor Excel | — |

Impor simpanan hanya menimpa jenis yang ada kolomnya di file (file tanpa kolom angsuran tidak menghapus angsuran).

**Impor penjualan Excel (SHU → Penjualan dari Excel → Pratinjau & validasi, `shu.sales-import.*`)**: kolom TGL BELANJA,
NAMA PEGAWAI (atau Nama Final), TOTAL HARGA per baris barang — termasuk rekap setahun "Penjualan 2025" (Sheet1, dengan
kolom TOTAL BELANJA dan PG/QR/CASH/VC). Sebelum disimpan: total per bulan, TOTAL BELANJA vs TOTAL HARGA, jumlah cara bayar
vs total, baris di luar tahun/tanpa tanggal, nama pembeli yang belum dikenali (bisa langsung dipilih pegawainya, disimpan
sebagai alias), dan data lama yang akan diganti. SHU final → ditolak. Pencocokan otomatis memakai alias, lalu hubungan
nama → pelanggan yang sudah tersimpan di penjualan Excel sebelumnya (impor ulang tidak menghapus pencocokan lama).
Kolom berformat teks (`ArrayExport` format `@`) ditulis sebagai teks supaya NIP 18 digit tidak berubah jadi angka.

## Anggota & customer

- Pembayar simpanan pokok/wajib/sukarela otomatis ditandai **anggota** (member, kode = NIP atau `AGT-xxxxx`).
- Nama pembeli di data penjualan Excel yang bukan pegawai otomatis dibuat sebagai **customer biasa** (non-member, tanpa SHU).
- Jalan saat impor simpanan/penjualan, saat migrasi, atau manual: `php artisan koperasi:sync-anggota`.
- Impor rekap simpanan memakai sheet berformat Master dengan data **paling baru** (mis. "Master (backup)" s.d. 2026).

## Tampilan Menu

Pengaturan → Tampilan Menu (`menu-settings`): sembunyikan menu sidebar yang tidak dipakai (disimpan di setting
`hidden_menus`). Hanya tampilan; hak akses tetap lewat Role.

## Permission

`employees-access|create|edit|delete|import`, `savings-access|create|delete|import`,
`shu-access|manage|finalize`, `financing-access|create|check|review|approve|disburse|import`, `deductions-access|import`, `board-access|manage`, `menu-settings`. Dibuat oleh `PermissionSeeder` dan oleh migrasi
`2026_10_31_000002_add_cooperative_permissions` (untuk instalasi yang sudah berjalan).

## File terkait

- `app/Services/Cooperative/` — `EmployeeImportService`, `ContributionImportService`,
  `ExternalSalesImportService`, `ShuCalculator`, `NameMatcher`, `Nip`, `SpreadsheetReader`
- `app/Http/Controllers/Apps/{Employee,MemberContribution,Shu}Controller.php`
- `resources/js/Pages/Dashboard/Cooperative/`
- `tests/Feature/Cooperative/`
