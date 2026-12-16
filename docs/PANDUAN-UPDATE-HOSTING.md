# Panduan push dan pull hosting — Sistem Asrama

Diperiksa terhadap source lokal pada **15 Desember 2026**. Ini panduan **update aplikasi yang sudah berisi data**, bukan instalasi baru. Tidak ada perintah dalam dokumen ini yang sudah dijalankan pada hosting oleh AI.

## Alur singkat

**Komputer → build, commit, push → GitHub → backup hosting → maintenance → pull → Composer → migrasi yang sudah diperiksa → salin build → buka aplikasi dan periksa.**

Git mengirim kode dan aset, bukan isi database MySQL. `.env`, `storage/app`, dump database, environment Python dan hasil Graphify diabaikan Git. Namun migration/seeder/perintah aplikasi dapat mengubah database: backup dan pemeriksaan tetap diperlukan. Tidak ada prosedur yang menjamin nol risiko tanpa verifikasi pada hosting.

Repository: `workrahmattb/asramalaporan`, branch lokal saat panduan dibuat: `main`. Hosting harus memakai branch yang sama.

| Lokasi | Path |
| --- | --- |
| Komputer | `/Users/rahmattanri/Documents/Project Code/kerjaasrama` |
| Source hosting | `/home/ppsyafaa/asramalaporan` |
| Document root hosting | `/home/ppsyafaa/public_html/asrama.ppsyafaaturrasul.com` |

Path hosting berasal dari konfigurasi yang sebelumnya dikonfirmasi pemilik; periksa kembali bila struktur hosting berubah. Jangan mengganti source/document root dengan folder proyek lain.

## A. Push dari komputer ke GitHub

Jalankan di terminal komputer, bukan terminal hosting:

```sh
cd "/Users/rahmattanri/Documents/Project Code/kerjaasrama"
git branch --show-current
git status --short
npm run build
git diff --check
```

Branch diharapkan `main`. Build harus selesai sukses. Aset `public/build` harus ikut commit, agar hosting tidak perlu Node.js.

Untuk paket perubahan Asrama per Tahun Ajaran saat ini, pilih source, tes, dokumentasi dan hasil build berikut:

```sh
git add -A -- app resources database/migrations tests docs README.md .gitignore .graphifyignore public/build
git diff --cached --stat
git diff --cached --name-status
```

Tinjau daftar sebelum commit: harus memuat migration `2026_12_15_115923_add_academic_year_to_santri_placements.php`, perubahan modul, manifest, dan CSS hasil build. `.env`, data pribadi/upload, SQL, `vendor`, `node_modules`, `.venv-graphify` dan `graphify-out` tidak boleh masuk commit. Untuk update lain, sesuaikan daftar path; sertakan `composer.json`/`composer.lock`, konfigurasi, logo atau file lain bila memang diubah. Jangan ikutkan perubahan yang belum ditinjau.

```sh
git commit -m "Pisahkan penempatan santri per tahun ajaran"
git push origin main
git log -1 --oneline
```

Catat hash commit hasilnya. Jika push ditolak, berhenti dan periksa penyebab; jangan memakai force push. Commit/push tidak otomatis memperbarui hosting. Panduan ini tidak menjalankan commit atau push untuk Anda.

## B. Periksa hosting sebelum mengubah apa pun

Jalankan di terminal hosting, **satu per satu**. Hentikan jika ada perintah gagal.

```sh
cd /home/ppsyafaa/asramalaporan
git branch --show-current
git status --short
git rev-parse HEAD
git fetch origin
git log --oneline HEAD..origin/main
git diff --name-status HEAD..origin/main -- database/migrations
```

- Branch harus `main`; commit tujuan harus sesuai hasil push dari komputer.
- `git status --short` harus kosong. Jika ada perubahan lokal hosting, jangan langsung pull/reset/stash: simpan dan tinjau perubahannya dahulu.
- Jika tidak ada commit baru, jangan memaksakan update. Periksa apakah push sudah berhasil.
- Tinjau tahun ajaran aktif dan jumlah anggota asrama di aplikasi sebelum maintenance; catat jumlah rapor/laporan penting sebagai pembanding. Jangan mengganti tahun aktif hanya untuk mencoba fitur.

## C. Maintenance dan backup lengkap

Pilih waktu sepi dan minta pembina menyelesaikan penyimpanan terlebih dahulu. Jika ada queue worker/proses lain yang menulis database, hentikan sementara melalui pengelola hosting. Maintenance menutup akses web, tetapi tidak otomatis menghentikan worker atau permintaan yang sudah berjalan.

```sh
php artisan down --no-interaction
ASRAMA_WEBROOT=/home/ppsyafaa/public_html/asrama.ppsyafaaturrasul.com
ASRAMA_BACKUP="$HOME/asrama-backups/$(date +%Y%m%d-%H%M%S)"
mkdir -p "$ASRAMA_BACKUP"
chmod 700 "$HOME/asrama-backups" "$ASRAMA_BACKUP"
git rev-parse HEAD > "$ASRAMA_BACKUP/commit-before.txt"
tar -czf "$ASRAMA_BACKUP/environment-and-uploads.tar.gz" .env storage/app
tar -czf "$ASRAMA_BACKUP/public-root.tar.gz" -C "$ASRAMA_WEBROOT" .
```

Lalu backup **database MySQL yang dipakai aplikasi hosting**:

1. Buka cPanel → phpMyAdmin, pilih database sesuai `DB_DATABASE` di `.env` hosting. Lihat konfigurasi itu secara privat; jangan mengirim password atau isi `.env` ke chat.
2. Pilih **Export → Custom → semua tabel → struktur dan data → SQL**, lalu simpan hasilnya. Jangan hanya mengekspor tabel yang sedang terlihat.
3. Pastikan unduhan selesai, ukuran file masuk akal, dan arsip dapat dibuka. Simpan privat di komputer; jika diunggah ke hosting, simpan di folder backup di atas, **bukan public_html/GitHub**.
4. Verifikasi arsip file:

```sh
tar -tzf "$ASRAMA_BACKUP/environment-and-uploads.tar.gz" > /dev/null
tar -tzf "$ASRAMA_BACKUP/public-root.tar.gz" > /dev/null
ls -lh "$ASRAMA_BACKUP"
```

**Arsip file bukan backup database. Jangan lanjut sebelum keduanya tersedia.** Bukti terkuat backup SQL dapat dipakai adalah uji restore ke database percobaan terpisah, bukan menimpa database produksi. Jika backup gagal, hentikan update, selesaikan backup; bila membatalkan update sebelum pull, buka aplikasi lama kembali dengan `php artisan up --no-interaction`.

Variabel backup hanya tersimpan pada sesi terminal ini. Jika membuka sesi baru, atur ulang `ASRAMA_WEBROOT` dan gunakan path backup yang tadi dibuat.

## D. Pull kode dan pasang dependency

Setelah backup lengkap:

```sh
git pull --ff-only origin main
git log -1 --oneline
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
rm -f public/hot
php artisan optimize:clear --no-interaction
php artisan migrate:status --no-interaction
```

Hash harus sesuai commit yang di-push. `--ff-only` akan berhenti jika histori berbeda. Jika gagal, jangan menggantinya dengan reset atau force. Gunakan `composer install`, bukan `composer update`; jangan menyalin `.env`/database/storage dari komputer. `optimize:clear` membersihkan cache, bukan menghapus laporan/nilai/upload.

## E. Migrasi khusus update 15 Desember 2026

Migration baru yang diharapkan:

```text
2026_12_15_115923_add_academic_year_to_santri_placements
```

Migration menambah kolom pengaitan tahun yang nullable, foreign key dan indeks. Jika tepat satu tahun aktif, penempatan yang masih berjalan dikaitkan ke tahun itu. Riwayat berakhir atau kondisi tahun aktif tidak jelas tetap tersimpan sebagai **Data lama**. Nilai, rapor, catatan, laporan harian, dan upload tidak dihapus atau ditulis ulang.

Jika migration tersebut **Pending** dan seluruh migration sebelumnya sudah **Ran**, tinjau rencana:

```sh
php artisan migrate --pretend --force --no-interaction --path=database/migrations/2026_12_15_115923_add_academic_year_to_santri_placements.php
```

`--pretend` bukan eksekusi migrasi atau pengganti backup. Jika rencana sesuai dan backup tersedia, jalankan:

```sh
php artisan migrate --force --no-interaction --path=database/migrations/2026_12_15_115923_add_academic_year_to_santri_placements.php
php artisan migrate:status --no-interaction
```

Jika sudah **Ran**, tidak perlu menjalankannya lagi. Jika ada migration lain yang Pending, atau migration gagal/kolom sudah ada, berhenti dan tinjau kondisi aktual. Jangan mengulang dengan reset/fresh/rollback. Pada MySQL, sebagian perubahan schema bisa tetap ada walaupun migration gagal; simpan pesan error untuk diperiksa.

Untuk rilis berikutnya, nama/path migration akan berbeda: periksa setiap migration baru sebelum menjalankannya.

## F. Salin CSS/JS ke document root lalu buka aplikasi

Source dan document root hosting terpisah. File build harus disalin ke folder yang benar:

```sh
ASRAMA_WEBROOT=/home/ppsyafaa/public_html/asrama.ppsyafaaturrasul.com
test -s public/build/manifest.json
mkdir -p "$ASRAMA_WEBROOT/build"
cp -a public/build/. "$ASRAMA_WEBROOT/build/"
cmp public/build/manifest.json "$ASRAMA_WEBROOT/build/manifest.json"
php artisan optimize --no-interaction
php artisan up --no-interaction
```

`cmp` tanpa keluaran berarti manifest sama. Periksa juga bahwa aset CSS/JS yang disebut manifest tersedia pada document root. **Salin hanya isi `public/build` ke `build`** pada update ini. Jangan mengganti `public_html` seluruhnya atau menghapus aset lama di document root. Tidak perlu build npm di hosting untuk rilis yang sudah menyertakan aset.

Jika sebelumnya worker dihentikan, jalankan kembali melalui pengelola hosting setelah dependency/schema siap. Worker yang tetap berjalan perlu restart agar memakai kode terbaru.

## G. Pemeriksaan setelah update

Buka aplikasi dan periksa sebagai admin serta akun pembina yang berwenang:

- Login dan CSS tampil normal; muat ulang penuh bila browser masih menampilkan aset lama.
- Laporan harian lama, kendala/catatan, dan foto lama masih dapat dibuka.
- Nilai/rapor lama, catatan pembinaan dan cetak PDF masih tersedia.
- Tahun aktif dan jumlah anggota cocok dengan catatan sebelum update. Jika tampak kosong, periksa pilihan tahun dan **Data lama** dahulu; jangan menginput ulang semua santri atau menjalankan seeder.
- Admin → Asrama → pilih tahun → Kelola santri menampilkan anggota tahun yang dipilih. Pilihan ini tidak mengganti tahun global.
- Tahun baru kosong sampai anggota ditambah/disalin. Pilih sumber, centang santri yang dipilih (atau Pilih semua untuk seluruh halaman kandidat layak), tinjau dan konfirmasi **Salin penempatan** bila memang diperlukan. Jangan memakai salin sebagai percobaan pada tahun/asrama yang salah.
- Pembina melihat santri dalam tahun aktif dan cakupan asramanya. Hindari mengubah nilai sungguhan hanya untuk smoke check; gunakan data percobaan terpisah bila perlu menguji penyimpanan.

## Pemindahan antar asrama (update 16 Desember 2026)

Fitur checklist dan pindah massal tidak menambah migration baru. Migration tahun ajaran di bagian E tetap harus sudah Ran. Sertakan source, Blade, dokumentasi dan tes baru `AsramaTransferTest.php` saat commit; langkah staging pada bagian A sudah mencakupnya.

Admin → Asrama → pilih tahun → Kelola santri → centang anggota di tabel (atau pilih semua hasil pencarian, lintas halaman) → pilih asrama tujuan → Tinjau pemindahan → konfirmasi. Pilihan bertahan saat pencarian/pagination. Penempatan asal ditutup dan tujuan dibuat pada tahun yang dipilih; nilai/rapor/catatan lama serta tahun lain tetap. Rapor tersimpan tetap memakai asrama asal, sehingga koreksi periode yang sama perlu admin. Jangan mencoba pemindahan data sungguhan hanya untuk smoke check deployment.

## Jika ada masalah

Jika error berpotensi memengaruhi data, aktifkan maintenance kembali dan simpan pesan error/commit/migration status. Jangan mereset database. Sebelum mengembalikan source, periksa kecocokannya dengan schema saat ini; sebelum restore SQL, pertimbangkan input yang masuk sesudah backup. Restore backup dapat menimpa input baru, sehingga **jangan restore otomatis atau menimpa produksi tanpa rencana pemulihan**.

Jangan menjalankan pada hosting berisi data:

```text
php artisan migrate:fresh
php artisan migrate:refresh
php artisan migrate:reset
php artisan db:wipe
php artisan db:seed
php artisan migrate --seed
php artisan key:generate
composer run setup
```

Jangan memakai `git clean -fdx`, `git reset --hard`, mengganti APP_KEY lama, atau menyalin `.env`/database/upload lokal ke hosting untuk menyelesaikan update. Menghapus cache dan menyalin aset build berbeda dengan mereset data aplikasi.
