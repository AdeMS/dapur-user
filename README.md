# Dapur AdeMS User

Modul user untuk [Dapur AdeMS](https://github.com/AdeMS/dapur): akun, kata sandi, login dan keluar, halaman profil,
kelola user, hak akses dan peran per lingkup, pembatasan percobaan login, riwayat login, riwayat akun, serta email
undangan, lupa kata sandi, dan ganti email.

Paket ini tidak membuat halaman sendiri. Modul yang memerlukan login, misalnya
[adems/dapur-dashboard](https://github.com/AdeMS/dapur-dashboard), memasang halaman masuk, keluar, profil, dan
kelola user dari paket ini pada alamatnya sendiri. Satu akun user bisa diberi akses ke beberapa lingkup, misalnya dashboard utama dan
beberapa website.

## Kebutuhan

- Dapur AdeMS 2.6 atau lebih baru
- MariaDB/MySQL, PostgreSQL, atau SQLite yang sudah diatur di `config/autoload/database.local.php`
- [adems/dapur-multiwebsite](https://github.com/AdeMS/dapur-multiwebsite) 1.1 atau lebih baru, bila user dipakai
  per website
- [adems/dapur-email](https://github.com/AdeMS/dapur-email) 1.0 (ikut terpasang otomatis); fitur email aktif
  setelah pengiriman email diatur
- [adems/dapur-database](https://github.com/AdeMS/dapur-database) 1.0 (ikut terpasang otomatis) untuk memasang
  tabel; perintah `php dapur pasang` butuh Dapur AdeMS 2.10 atau lebih baru

## Pemasangan

Paket ini biasanya ikut terpasang sebagai kebutuhan modul lain. Untuk memasangnya sendiri, tulis di
`composer.local.json`, lalu jalankan `composer update`:

```json
{
    "require": {
        "adems/dapur-user": "^2.1"
    }
}
```

Bila tabel perlu awalan nama (misalnya karena database dipakai bersama aplikasi lain), atur awalannya lebih dulu
(lihat [Nama tabel](#nama-tabel)). Lalu buat tabel dan admin pertama dari folder inti. Admin yang dibuat di inti
menjadi **admin super**. Kata sandi diketik tanpa terlihat; minimal 12 karakter untuk admin dan 8 karakter untuk
anggota:

```bash
php dapur pasang
vendor/bin/dapur-user buat-admin admin@contoh.com --nama="Nama Lengkap"
```

`php dapur pasang` membuat tabel semua modul yang terpasang sekaligus (lihat README
[adems/dapur-database](https://github.com/AdeMS/dapur-database)). Pada Dapur AdeMS sebelum 2.10, pakai
`vendor/bin/dapur-user pasang`, yang hanya memasang tabel modul ini.

### Memperbarui dari 2.18 ke 2.19

**Jalankan `php dapur pasang`** (dua tabel baru: `user_dua_langkah` dan `user_kode_cadangan`). Sebelum itu semuanya
berjalan seperti 2.18.

Yang baru adalah [verifikasi dua langkah](#verifikasi-dua-langkah). Fitur ini baru tersedia sesudah kuncinya diisi:
salin `config/autoload/keamanan.local.php.dist` menjadi `keamanan.local.php`, isi `kunci_dua_langkah`, dan batasi
izinnya seperti `database.local.php` (grup web server, `640`). Tanpa kunci, login tidak berubah sama sekali.

Yang perlu diperhatikan:

- Modul yang memasang login sendiri (bukan lewat adems/dapur-dashboard) perlu menambahkan rute `<alamat
  dasar>/masuk/kode` dengan `PabrikLayanan::kodeMasuk()`. adems/dapur-dashboard 2.21 sudah melakukannya.
- Paket ini kini membutuhkan [chillerlan/php-qrcode](https://github.com/chillerlan/php-qrcode) (lisensi MIT) untuk
  menggambar kode QR, dan ekstensi PHP `sodium` (bawaan PHP) untuk mengenkripsi rahasianya.
- `Autentikasi::masuk()` bisa mengembalikan status baru `HasilMasuk::KODE`: kata sandi benar, tetapi kode harus
  dimasukkan dulu.

### Memperbarui dari 2.17 ke 2.18

Tanpa `php dapur pasang`. Tab Pengaturan di Pengaturan & Privasi mendapat bagian **Privasi**: sakelar "Tampilkan nama
saya kepada sesama penerima" (bawaan mati). Modul yang membagikan sesuatu kepada beberapa orang sekaligus (mis. label
Uang AdeMS) hanya menampilkan nama penerima yang menyalakannya kepada penerima lain; lihat
`PengaturanUser::bersediaTerlihat()`. Email tidak pernah ditampilkan.

### Memperbarui dari 2.15 ke 2.16

Nama tampilan peran "Admin Web" menjadi **Admin Website**. Nilai di database dan kode (`admin_web`) tidak berubah, jadi
tidak perlu `php dapur pasang`.

### Memperbarui dari 2.14 ke 2.15

[Gabungkan akun](#gabungkan-akun) kini ikut memindahkan data modul lain. **Sebelum 2.15, berkas, keanggotaan
organisasi, buku Uang, dan sambungan Google milik akun yang ditutup ikut terhapus.** Tidak ada perubahan tabel.

Perbarui semua modul sekaligus (`composer update "adems/*"`). Modul yang belum mendukung penggabungan tidak berbahaya:
bila akun yang akan ditutup masih punya data di sana, penggabungannya ditolak dan tidak ada yang berubah.

### Memperbarui dari 2.11 ke 2.12

Tidak ada perubahan tabel. Butuh `adems/dapur-database` ^1.3 dan `adems/dapur-email` ^1.1
(`composer update "adems/*"`). Sesudahnya `php dapur periksa` ikut memeriksa User dan Email (lihat
[Pemeriksaan server](#pemeriksaan-server)).

### Memperbarui dari 2.9 ke 2.10

Versi 2.10 menambah [Ingat saya](#ingat-saya) di halaman masuk dan tabel baru `user_ingat`. Jalankan `composer update`
lalu `php dapur pasang` dari folder inti. Sebelum tabel dibuat, kotak "Ingat saya" tidak tampil dan login berjalan
seperti sebelumnya. Modul yang membungkus `user::pengaturan-isi` dengan template sendiri perlu meneruskan `bisaIngat`
dan `perangkatIngat` agar tab **Perangkat diingat** tampil (adems/dapur-dashboard 2.14 sudah).

### Memperbarui dari 2.6 ke 2.7

Penyimpanan foto profil kini bisa diganti modul lain lewat interface `PenyimpanFoto` (lihat
[Foto profil](#foto-profil)). Tanpa modul lain, foto tetap disimpan di `data/upload/avatar` seperti 2.6.

Bila [adems/dapur-berkas](https://github.com/AdeMS/dapur-berkas) 1.1 terpasang (ikut bersama Dashboard 2.10), foto asli
disimpan sebagai berkas di folder **Foto Profil** milik akun, dan tab Profil mendapat pilihan **Pilih dari foto
sebelumnya**. Kode foto berkas berbentuk 22 huruf dan angka, sehingga modul yang memasang alamat
`<alamat dasar>/foto/<kode>` harus menerima pola `FotoUser::POLA_KODE` (Dashboard 2.10 sudah). Tanpa dapur-berkas,
tidak ada perubahan tabel dan tidak perlu `php dapur pasang`.

### Memperbarui dari 2.5 ke 2.6

Setiap akun kini punya **kode acak** (22 huruf dan angka) yang dipakai di alamat dan form, menggantikan nomor akun:

- profil rekan: `<alamat dasar>/profil?u=<kode akun>` (alamat lama `?id=<nomor>` dialihkan otomatis);
- form Kelola User mengirim kode akun, dan form email di Pengaturan & Privasi mengirim alamat email, bukan nomornya;
- modul lain (mis. adems/dapur-berkas) memakai kode akun untuk nama folder.

Nomor akun tetap dipakai di dalam database (hubungan antartabel), tetapi tidak lagi terlihat dari luar, sehingga akun
lain tidak bisa ditebak dengan mengganti angka.

**Wajib** dijalankan sekali sesudah `composer update`:

```bash
php dapur pasang
```

Perintah itu menambah kolom `user.kode` beserta indeks uniknya, lalu memberi kode pada semua akun yang sudah ada
(langkah `2.6-kode-user`). Sebelum itu, alamat dan form tetap memakai nomor akun seperti 2.5.

### Memperbarui dari 2.4 ke 2.5

Versi 2.5 memindahkan pemasangan tabel ke paket [adems/dapur-database](https://github.com/AdeMS/dapur-database)
(ikut terpasang otomatis), dan menyimpan email pelaku serta sasaran saat kejadian di riwayat akun (lihat
[Riwayat akun](#riwayat-akun)). Sesudah `composer update`, **wajib** jalankan sekali:

```bash
php dapur pasang
```

Perintah ini membuat tabel catatan `dapur_skema` (dengan awalan yang sama), menambah kolom `pelaku_email` dan
`sasaran_email` di tabel `user_riwayat_akun`, lalu mencatat langkah data lama (peran admin 2.0 dan email utama 2.2)
sebagai sudah dijalankan; data user tidak berubah. Catatan riwayat yang dibuat sebelum 2.5 tidak punya email saat
kejadian, jadi tampil seperti sebelumnya. Sebelum `pasang`, riwayat tetap dicatat tanpa kedua kolom itu. `vendor/bin/dapur-user
pasang` tetap bisa dipakai dan kini mengerjakan hal yang sama untuk modul user saja.

Awalan tabel kini bisa ditulis di satu tempat untuk semua modul, `'database' => ['awalan_tabel' => ...]`.
Pengaturan lama `'user' => ['awalan_tabel' => ...]` tetap dibaca; tidak perlu diubah.

### Memperbarui dari 2.3 ke 2.4

Versi 2.4 menambah **Gabungkan akun** (lihat [Gabungkan akun](#gabungkan-akun)) dan perintah `gabung-akun`. Tidak ada
tabel atau kolom baru, jadi `pasang` tidak perlu dijalankan lagi (asal sudah dijalankan untuk 2.3). Cukup:

```bash
composer update
```

lalu hapus cache konfigurasi. Modul yang memasang halaman Pengaturan & Privasi sendiri perlu meneruskan variabel
`gabungAkun` ke `user::pengaturan-isi`.

### Memperbarui dari 2.2 ke 2.3

Versi 2.3 menambah profil: nama depan, tengah, dan belakang, **foto**, bagian **Tentang**, dan **profil di website**
(nama dan foto khusus satu website). Ada tabel baru `user_profil` dan kolom baru `nama_depan`, `nama_tengah`,
`nama_belakang`, serta `foto` di tabel `user`. Jalankan dari folder inti:

```bash
composer update
vendor/bin/dapur-user pasang
```

lalu hapus cache konfigurasi. Sebelum `pasang`, halaman berjalan seperti 2.2 (tanpa bagian profil baru).

Foto disimpan di `data/upload/avatar` milik folder inti (lihat [Foto profil](#foto-profil)). Folder ini harus bisa
ditulis web server. Bila `data/` inti tidak bisa ditulis web server, buat lebih dulu `data/upload` dengan grup web
server dan izin `2770`, misalnya:

```bash
mkdir data/upload && chgrp <grup-web-server> data/upload && chmod 2770 data/upload
```

Sampai folder itu siap, halaman Pengaturan & Privasi menulis bahwa foto belum bisa diunggah; bagian lain tetap
berjalan. Modul yang memasang halaman user sendiri perlu menambah route foto dan lokasi (lihat
[Memakai login di modul lain](#memakai-login-di-modul-lain)).

Saran kota untuk isian Lokasi bersifat pilihan; lihat [Saran kota untuk Lokasi](#saran-kota-untuk-lokasi).

### Memperbarui dari 2.1 ke 2.2

Versi 2.2 membuat satu akun bisa punya beberapa email (lihat [Satu akun, banyak email](#satu-akun-banyak-email)),
dan website bisa mewajibkan email domain tertentu. Ada tabel baru `user_email` dan kolom baru
`user_akses.email_id` serta `user_riwayat_masuk.email`. Jalankan dari folder inti:

```bash
composer update
vendor/bin/dapur-user pasang
```

lalu hapus cache konfigurasi. `pasang` kini juga **menambah kolom** yang belum ada pada tabel lama (data tidak
diubah), lalu mencatat email setiap akun di tabel `user_email`. Sebelum `pasang` dijalankan, login dengan email
utama tetap berjalan seperti 2.1, tetapi bagian "Email saya" belum tampil.

### Memperbarui dari 2.0 ke 2.1

Versi 2.1 menambah email undangan, lupa kata sandi, dan ganti email, beserta tabel `user_token`. Jalankan dari
folder inti:

```bash
composer update
vendor/bin/dapur-user pasang
```

lalu hapus cache konfigurasi. Paket [adems/dapur-email](https://github.com/AdeMS/dapur-email) ikut terpasang.
Selama pengiriman email belum diatur, semuanya berjalan seperti 2.0: user baru mendapat kata sandi sementara, dan
tautan "Lupa kata sandi?" tidak tampil. Untuk mengaktifkan email, ikuti [Email](#email).

Ubah nama, ganti kata sandi, aktivitas, dan riwayat masuk pindah dari Profil ke halaman baru
[Pengaturan & Privasi](#pengaturan--privasi); Profil kini hanya untuk dibaca.
Modul yang memasang halaman user sendiri perlu menambah route untuk `PabrikLayanan::pengaturan()`; template yang
menimpa `user::profil-isi` perlu disesuaikan.

### Memperbarui dari 1.x ke 2.0

Versi 2.0 mengganti peran `admin` dengan **admin super** dan **admin website** (lihat [Peran](#peran)), dan menambah
tabel `user_pengaturan`. Jalankan dari folder inti:

```bash
composer update
vendor/bin/dapur-user pasang
```

lalu hapus cache konfigurasi. `pasang` membuat tabel yang belum ada dan mengubah peran lama: `admin` di dashboard
utama menjadi `admin_super`, `admin` di website menjadi `admin_web`. Sebelum `pasang` dijalankan, peran lama sudah
dibaca dengan arti yang sama, jadi login tetap berjalan. User tidak perlu login ulang.

Perubahan untuk kode yang memakai paket ini:

- Konstanta `DaftarUser::PERAN_ADMIN` dan `DaftarUser::PERAN` diganti `PERAN_ADMIN_SUPER`, `PERAN_ADMIN_WEB`,
  `PERAN_UTAMA`, dan `PERAN_WEBSITE`. Untuk memeriksa "admin mana pun", pakai `DaftarUser::peranAdmin($peran)`.
- `DaftarUser::jumlahAdmin()` diganti `jumlahAdminSuper()`.
- Atribut request `user.peran` berisi `admin_super`, `admin_web`, atau `anggota`. Admin super mendapat
  `admin_super` di website mana pun.
- Template `user::kelola-user-isi` menerima `peranTersedia` sebagai `nilai => label`, dan setiap baris user
  memiliki `labelPeran` serta `otomatis`.

Dari 1.0, lakukan juga langkah di bawah.

### Memperbarui dari 1.1

Versi 1.2 menambah tabel riwayat akun. Jalankan dari folder inti:

```bash
composer update
vendor/bin/dapur-user pasang
```

lalu hapus cache konfigurasi. `pasang` hanya membuat tabel `user_riwayat_akun`; tabel lain beserta isinya tidak
diubah. Sebelum `pasang` dijalankan, halaman kelola user dan perubahan nama di Profil akan gagal. User tidak perlu
login ulang.

### Memperbarui dari 1.0

Ikuti langkah dari 1.1 di atas. Selain itu, bila template `user::menu-user` ditimpa sendiri, tambahkan tautan ke
`$this->alamatProfil`.

### Gambar di halaman masuk

Lingkaran di atas form masuk menampilkan koki Dapur AdeMS dengan tanda AdeMS di topinya (template `user::gambar-masuk`).
Website bisa menggantinya tanpa menyalin halaman masuk:

```php
'templates' => ['map' => ['user::gambar-masuk' => '/path/ke/gambar-masuk.phtml']],
```

Tanda di gambar mengikuti pengaturan `'website' => ['tanda' => ...]` inti Dapur (2.13), dan bisa disembunyikan dengan
`false`.

## Pengaturan

Tulis di `config/autoload/*.php` milik inti. Pengaturan berlaku juga untuk semua website, kecuali website
tersebut menimpanya di `config/autoload/*.php` miliknya sendiri. Contoh lengkap dengan penjelasan tiap kunci ada di
[`config/user.local.php.dist`](config/user.local.php.dist):

```bash
cp vendor/adems/dapur-user/config/user.local.php.dist config/autoload/user.local.php
```

Ringkasnya:

```php
return [
    'user' => [
        'awalan_tabel' => 'xyz_', // awalan nama tabel, bawaan tanpa awalan
        'riwayat_hari' => 180,    // lama riwayat login disimpan; 0 = tidak pernah dihapus
        'zona_waktu'   => 'Asia/Jakarta', // zona waktu tampilan, bawaan zona waktu PHP
        'alamat_website' => 'https://contoh.com', // alamat untuk tautan di email; bawaan dari request
        'domain_email' => ['kantor.co.id'],       // hanya email domain ini di website ini; bawaan semua email
        'folder_foto'  => '/path/foto',           // folder foto profil; bawaan data/upload/avatar di folder inti
        'lokasi'       => [/* ... */],            // saran kota untuk isian Lokasi; lihat "Saran kota untuk Lokasi"
    ],
];
```

`domain_email` biasanya ditulis di `config/autoload/*.php` milik website tertentu, bukan di inti; lihat
[Batasan domain email](#batasan-domain-email).

### Nama tabel

| Tanpa `awalan_tabel` | Dengan `'awalan_tabel' => 'xyz_'` | Isi |
|---|---|---|
| `user` | `xyz_user` | Akun user |
| `user_akses` | `xyz_user_akses` | Hak akses per lingkup |
| `user_percobaan_masuk` | `xyz_user_percobaan_masuk` | Login gagal 15 menit terakhir, untuk pembatasan |
| `user_riwayat_masuk` | `xyz_user_riwayat_masuk` | Riwayat login |
| `user_riwayat_akun` | `xyz_user_riwayat_akun` | Riwayat perubahan akun |
| `user_pengaturan` | `xyz_user_pengaturan` | Pengaturan kecil per user |
| `user_token` | `xyz_user_token` | Token sekali pakai untuk tautan email (hanya hash-nya) |
| `user_email` | `xyz_user_email` | Semua email milik akun yang sudah dikonfirmasi |
| `user_profil` | `xyz_user_profil` | Isian profil: Tentang, dan profil per website |
| `user_ingat` | `xyz_user_ingat` | Perangkat yang diingat ("Ingat saya"; hanya sidik jari rahasianya) |
| `user_dua_langkah` | `xyz_user_dua_langkah` | Rahasia verifikasi dua langkah tiap akun, terenkripsi |
| `user_kode_cadangan` | `xyz_user_kode_cadangan` | Kode cadangan verifikasi dua langkah (hanya sidik jarinya) |

Sejak 2.5, awalan sebaiknya ditulis di pengaturan bersama semua modul (ikut dipakai tabel catatan `dapur_skema`):

```php
return ['database' => ['awalan_tabel' => 'xyz_']];
```

Pengaturan lama `'user' => ['awalan_tabel' => 'xyz_']` tetap dibaca; bila keduanya ada, `database` yang dipakai.
Awalan hanya boleh berisi huruf, angka, dan garis bawah, paling panjang 32 karakter. Atur awalan sebelum
menjalankan `pasang` pertama kali.

## Perintah

```bash
vendor/bin/dapur-user pasang                          # tabel modul user saja; untuk semua modul: php dapur pasang
vendor/bin/dapur-user buat-admin <email>              # membuat admin super (inti) atau admin website (--website)
vendor/bin/dapur-user ganti-sandi <email>             # mengganti kata sandi
vendor/bin/dapur-user riwayat <email> [--jumlah=20]   # menampilkan riwayat login user
vendor/bin/dapur-user daftar-akses [<email>]          # user di lingkup ini, atau semua akses satu user
vendor/bin/dapur-user cabut-akses <email>             # mencabut akses user dari lingkup ini
vendor/bin/dapur-user riwayat-akun [<email>]          # perubahan akun di lingkup ini, atau pada satu user
vendor/bin/dapur-user daftar-email <email>            # semua email satu akun
vendor/bin/dapur-user tambah-email <email> <baru>     # menambahkan email ke akun tanpa tautan konfirmasi
vendor/bin/dapur-user atur-ulang-dua-langkah <email>  # mematikan verifikasi dua langkah akun yang kehilangan HP-nya
vendor/bin/dapur-user gabung-akun <tetap> <tutup>     # menggabungkan akun <tutup> ke akun <tetap>
```

Dengan paket multi-website, tambahkan `--website=<domain>` untuk website tertentu. Lingkup akses yang diberikan
`buat-admin` adalah `dashboard` di inti (peran admin super), atau nama domain website (peran admin website).

`pasang` membuat tabel yang belum ada, menambahkan kolom baru ke tabel lama (`ALTER TABLE ... ADD COLUMN`), lalu
menjalankan langkah data yang belum pernah dijalankan, dan melaporkan setiap perubahan. Data yang sudah ada tidak
diubah; perintah ini tidak pernah menghapus tabel atau kolom. Sejak 2.5 pekerjaan ini dilakukan paket
[adems/dapur-database](https://github.com/AdeMS/dapur-database), sama seperti `php dapur pasang user`, tetapi tanpa
bertanya lebih dulu.

`tambah-email` cocok bila pengiriman email belum diatur, atau untuk membantu user yang tidak bisa membuka tautan
konfirmasi. Pastikan email itu memang milik orang yang sama, karena email tambahan bisa dipakai untuk masuk.

`gabung-akun` menggabungkan akun dengan email `<tutup>` ke akun dengan email `<tetap>` (lihat
[Gabungkan akun](#gabungkan-akun)). Berbeda dari halaman web, perintah ini juga bisa menggabungkan akun admin super.
Sebelum berjalan, perintah menampilkan email dan akses yang akan pindah, lalu meminta konfirmasi; dari skrip
(bukan terminal), tambahkan `--ya`. Penggabungan tidak bisa dibatalkan.

`cabut-akses` hanya mencabut akses ke lingkup yang dituju; akun user dan aksesnya ke lingkup lain tetap ada.
Admin super terakhir tidak bisa dicabut, agar Dapur tidak terkunci. Akses otomatis admin super ke website hanya
bisa dicabut dari inti. Bila dijalankan di terminal,
perintah ini meminta konfirmasi lebih dulu.

Kata sandi yang diganti lewat `ganti-sandi` atau `buat-admin` dicatat di riwayat, dan session user tersebut di
semua perangkat berakhir.

Bila email pada `buat-admin` sudah terdaftar, perintah memastikan user itu menjadi admin di lingkup yang dituju,
lalu menawarkan ganti kata sandi dengan jawaban bawaan "tidak". Tawaran ini hanya muncul bila perintah dijalankan
di terminal; dari skrip, kata sandi tidak diubah.

## Profil

Halaman profil berada di `<alamat dasar>/profil`, misalnya `/profil` di dashboard utama atau `/dashboard/profil`
di dashboard website. Tautannya ada di submenu avatar. Halaman ini hanya untuk dibaca: kartu user (foto, nama,
email, peran, status) dengan tombol **Pengaturan akun**, dan kartu **Tentang** (pendidikan, lokasi, keahlian,
biografi).

**Profil rekan:** `<alamat dasar>/profil?u=<kode akun>` menampilkan profil user lain, hanya bila user itu punya akses
ke lingkup yang sama; selain itu "User tidak ditemukan di sini" (404). Nama di daftar user halaman User membuka
halaman ini. Modul lain bisa menautkannya juga.

### Status

Di samping foto akun (Pengaturan & Privasi > Profil) ada isian **Status saat ini…**: kalimat singkat yang diketik
bebas, satu baris, paling panjang 100 karakter, misalnya "Sedang cuti sampai Senin". Status tampil di bawah nama
pada halaman Profil, di menu avatar (tanpa status muncul tautan **Atur status…**; keduanya membuka tab Profil), dan
kecil di bawah nama pada daftar user, sehingga bisa dilihat rekan di website yang sama, seperti bagian Tentang.
Status sama di semua website. Modul yang memakai `Identitas` bisa membacanya lewat `$identitas->status`. Kosongkan lalu simpan untuk
menghapusnya. Perubahan status tidak dicatat di riwayat akun, karena bisa sering berganti. Status disimpan di tabel
`user_profil` (kunci `status`), jadi tidak perlu `pasang`.

### Foto profil

Foto diunggah di Pengaturan & Privasi: JPG, PNG, atau WebP paling besar 2 MB. Foto dibuat ulang dengan ekstensi PHP
GD menjadi gambar persegi 256 piksel berformat WebP, sehingga metadata seperti EXIF dan lokasi GPS ikut terbuang.
Foto disajikan lewat `<alamat dasar>/foto/<kode>` hanya kepada user yang login dan berbagi lingkup dengan pemilik foto.
Admin super di dashboard utama melihat semua foto. Foto baru selalu mendapat kode baru, sehingga browser boleh
menyimpannya lama.

**Tempat penyimpanannya** ditentukan interface `PenyimpanFoto`:

| Penyimpan | Dipakai bila | Foto asli | Riwayat foto |
|---|---|---|---|
| `FotoUser` (bawaan) | tidak ada layanan `PenyimpanFoto::class` di container | tidak disimpan; hanya versi 256 piksel di `data/upload/avatar` (pengaturan `folder_foto`, izin `2770`); foto lama dihapus | tidak ada |
| `FotoBerkas` dari [adems/dapur-berkas](https://github.com/AdeMS/dapur-berkas) 1.1 | dapur-berkas terpasang | disimpan apa adanya di folder **Foto Profil** di Berkas Saya, ikut kuota | ada |

Dengan riwayat foto, menu foto di tab Profil punya pilihan **Pilih dari foto sebelumnya**: foto lama bisa dipakai lagi
sebagai foto akun atau foto di website ini, atau dibuang ke tempat sampah berkas. Foto yang sedang dipakai, sebagai
foto akun atau foto di website mana pun, tidak bisa dibuang. Foto di riwayat yang sedang tidak dipakai hanya bisa
dilihat pemiliknya. **Hapus foto** di menu foto hanya melepas foto dari profil; fotonya tetap di riwayat.

**Memotong foto** (dapur-user 2.14 dengan Dapur AdeMS 2.19 ke atas): foto yang diunggah dibuka dulu di jendela
**Potong Foto** (bingkai Persegi atau Bebas). Memilih foto dari riwayat juga membuka foto aslinya di jendela itu:
**Pakai utuh** memakai foto itu apa adanya, sedangkan hasil potongan disimpan sebagai foto baru. Foto asli diambil
lewat `<alamat dasar>/foto/<kode>?asli=1`, hanya untuk pemiliknya; penyimpan yang punya method `fileAsli()`
(FotoBerkas dari dapur-berkas 1.5) memberi foto aslinya, yang lain memberi versi 256 piksel. Di inti yang lebih lama
foto dikirim utuh seperti sebelumnya.

Modul lain bisa memasang penyimpan sendiri dengan mendaftarkan factory untuk `AdeMS\Dapur\User\PenyimpanFoto::class`.

### Saran kota untuk Lokasi

Isian **Lokasi** di bagian Tentang selalu boleh diisi teks bebas. Bila Anda punya tabel daftar kota di database,
isian itu bisa menampilkan saran saat diketik (minimal 2 huruf), misalnya "Kota Bandung, Jawa Barat, Indonesia".
Memilih saran juga menyimpan **nomor kota** (kunci `lokasi_id` di tabel `user_profil`), yang bisa dipakai fitur lain
nanti; bila teks diubah sesudah memilih, Lokasi kembali menjadi teks bebas. Tanpa pengaturan di bawah, tidak ada
saran.

```php
return [
    'user' => [
        'lokasi' => [
            // Hanya 'kota' => 'tabel' yang wajib. Kolom bawaan: 'id' => 'id', 'nama' => 'nama'.
            'kota'     => ['tabel' => 'dunia.kota', 'nama' => 'name', 'induk' => 'provinsi_id'],
            'provinsi' => ['tabel' => 'dunia.provinsi', 'nama' => 'name', 'induk' => 'negara_id'],
            'negara'   => ['tabel' => 'dunia.negara', 'nama' => 'name', 'kode' => 'iso2'],
            'awalan'       => ['Kota ', 'Kabupaten '], // "Band" juga menemukan "Kota Bandung"
            'negara_utama' => 'ID',                    // kota negara ini disarankan lebih dulu
            // 'adapter' => 'nama-layanan-koneksi',   // bila tabel kota ada di koneksi database lain
        ],
    ],
];
```

- Tabel kota boleh berada di **database lain pada server yang sama**: tulis `database.tabel`, lalu beri akun
  database Dapur hak baca, misalnya `GRANT SELECT ON dunia.* TO '<akun>'@'<host>';`. Satu koneksi cukup; koneksi
  terpisah (`'adapter'`) hanya perlu bila tabel kota ada di server lain atau memakai akun lain.
- Pencarian memakai awalan nama (`LIKE 'Band%'`), jadi **buat indeks pada kolom nama kota** agar tetap cepat di
  tabel besar, misalnya `CREATE INDEX name ON dunia.kota (name);`. Awalan seperti "Kota " dan "Kabupaten " dicoba
  juga, dan saran diurutkan menurut nama tanpa awalan itu.
- Saran diambil dari `<alamat dasar>/lokasi?cari=...` (JSON), paling banyak 5 kota per pencarian, hanya untuk user
  yang login, paling banyak 60 pencarian per menit per session.
- Sumber saran bisa diganti modul lain: daftarkan layanan bernama `AdeMS\Dapur\User\DaftarLokasi` (interface
  dengan `cari()` dan `ambil()`) di container; layanan itu dipakai lebih dulu daripada pengaturan `'lokasi'`.

### Profil di website

Di dashboard website, Pengaturan & Privasi punya bagian **Profil di website ini**: **nama** dan **foto** khusus
website itu. Keduanya hanya terlihat di website tersebut (menu avatar, Profil, daftar user, profil rekan) dan
menggantikan nama dan foto akun di sana. Kosongkan untuk kembali memakai nama dan foto akun. Riwayat akun tetap
memakai nama akun.

## Pengaturan & Privasi

Halaman `<alamat dasar>/pengaturan` (tautan "Pengaturan & Privasi" di submenu avatar) berisi tiga tab, yang bisa
dibuka langsung lewat `?tab=akun|aktivitas|riwayat`:

- **Akun Saya**: foto (Unggah/Ganti dan Hapus), **nama depan, tengah, dan belakang** yang diisi sendiri (nama
  lengkap disusun dari ketiganya; sebelum diisi, nama lama tetap dipakai), **Email saya** (lihat
  [Satu akun, banyak email](#satu-akun-banyak-email)), dan tombol yang membuka popup:
  - **Ubah** di samping email utama, bila pengiriman email aktif (lihat [Email](#email));
  - **Tambah email**, bila pengiriman email aktif;
  - **Atur kata sandi baru**. Kata sandi sekarang wajib diisi, dan salah ketik dihitung seperti login gagal.
    Setelah berhasil, session di perangkat lain berakhir, sedangkan perangkat yang dipakai tetap login.

  Bila isian di popup salah, halaman dimuat ulang dengan popup itu terbuka bersama pesannya.

  Di bawahnya ada **Tentang saya** (pendidikan, lokasi, keahlian, biografi), yang bisa dilihat rekan di website yang
  sama, dan di dashboard website juga **Profil di website ini** (lihat [Profil di website](#profil-di-website)).
- **Aktivitas**: 20 perubahan akun terakhir, baik perubahan pada akun user itu maupun perubahan yang ia lakukan
  pada akun lain. Email admin yang mengubah akunnya tidak ditampilkan (cukup "Admin").
- **Riwayat masuk**: 20 catatan login terakhir, dengan perangkat yang diringkas (misalnya `Edge 157 · Windows`).
  Teks user agent lengkap muncul saat kursor diarahkan ke nama perangkat.

Tab **Pengaturan** (`?tab=pengaturan`) berisi format jam dan **Privasi**: apakah nama Anda boleh terlihat oleh orang
lain yang menerima bagian yang sama (mis. sesama penerima sebuah label di Uang AdeMS). Bawaannya tidak.

Aktivitas dan Riwayat masuk punya tombol **Tampilkan lebih banyak** bila masih ada catatan lain: setiap klik
menambah 20 baris (`?tab=riwayat&jumlah=40`, dan seterusnya, paling banyak 480) dan melompat ke baris baru pertama.
Catatan yang lebih lama bisa dilihat dengan perintah `riwayat` dan `riwayat-akun`.

Tautan lama ke tab profil (`/profil?tab=sandi` dan sebagainya) dialihkan ke tab yang sesuai di halaman ini.

## Satu akun, banyak email

Satu orang bisa memakai email berbeda untuk website berbeda, misalnya email pribadi untuk website hobi dan email
kantor untuk website kantor, tetapi tetap **satu akun**: nama, kata sandi, dan riwayatnya sama. Semua email akun
bisa dipakai untuk masuk.

Di Pengaturan & Privasi, bagian **Email saya** menampilkan semua email akun:

- **Tambah email**: wajib memasukkan kata sandi sekarang. Tautan konfirmasi (berlaku 24 jam) dikirim ke email itu,
  dan email baru masuk ke akun setelah tautannya dibuka. Email yang sudah dimiliki akun lain ditolak.
- **Jadikan utama**: email utama dipakai untuk login biasa dan email dari dashboard utama.
- **Hapus**: email utama tidak bisa dihapus. Website yang memakai email itu kembali memakai email utama.
- **Email untuk website ini**: email yang dilihat rekan di website yang sedang dibuka, dan dipakai untuk email dari
  website itu (undangan, misalnya). Dipilih di halaman Pengaturan & Privasi website masing-masing, sehingga rekan
  kantor tidak melihat email pribadi.

Sistem hanya mengenali orang dari email. Dua email yang belum disatukan dalam satu akun berarti dua akun; tidak ada
penggabungan otomatis lewat perangkat, IP, atau nama, karena salah gabung bisa membuka akun orang lain.

Perubahan ini tercatat di riwayat akun: `tambah_email`, `hapus_email`, `email_utama`, dan `email_website`.

## Gabungkan akun

Kadang satu orang terlanjur punya dua akun, misalnya diundang ke website kantor dengan email kantor dan ke website
lain dengan email pribadi. Di Pengaturan & Privasi > Akun Saya, bagian **Gabungkan akun** menyatukan akun lain (B) ke
akun yang sedang dipakai (A):

1. Klik **Gabungkan dengan akun lain**, tulis email akun B, lalu buktikan bahwa akun itu milik Anda dengan salah
   satu cara:
   - **kata sandi akun B**: langsung digabung. Kata sandi yang salah dihitung seperti login gagal ke akun B;
   - **tautan konfirmasi ke email B** (bila pengiriman email aktif, berlaku 24 jam): halaman tautan menampilkan apa
     saja yang akan pindah, dan akun baru digabung setelah tombol konfirmasi ditekan.
2. Centang pernyataan bahwa penggabungan **tidak bisa dibatalkan**.

Hasilnya:

- semua email akun B menjadi email tambahan akun A, jadi tetap bisa dipakai untuk masuk, **dengan kata sandi A**;
- akses B ke setiap website pindah ke A. Bila keduanya punya akses ke website yang sama, yang dipakai adalah **peran
  yang lebih rendah** (demi keamanan); minta admin website itu menaikkannya bila perlu;
- riwayat masuk dan riwayat akun B pindah ke A;
- nama, kata sandi, foto akun, dan isian Tentang A tetap. Isian Tentang A yang masih kosong diisi dari B, dan profil
  khusus website milik B dipakai hanya untuk website yang belum punya profil khusus dari A. Sisanya dibuang;
- akun B ditutup, sehingga semua session akun B berakhir;
- kedua email (email utama A dan email utama B) menerima pemberitahuan, dan penggabungan tercatat di riwayat akun
  sebagai `gabung_akun`.

Akun **admin super** (sebagai A maupun B) tidak bisa digabung dari halaman ini; admin server memakai perintah
`vendor/bin/dapur-user gabung-akun <email-tetap> <email-tutup>`. Peran admin super tidak pernah turun karena
penggabungan: bila salah satu akun admin super, akun hasil gabungan tetap admin super di dashboard utama (aturan peran
yang lebih rendah hanya berlaku untuk peran lainnya). Penggabungan ditolak bila akun B nonaktif.

### Data modul lain

Menghapus akun B ikut menghapus semua baris yang menunjuknya di database. Karena itu setiap modul yang menyimpan data
milik akun menyediakan sebuah *pemindah*, yaitu kelas yang menerapkan `AdeMS\Dapur\User\Gabung\PemindahAkun`, dan
mendaftarkannya di `composer.json` paketnya:

```json
"extra": {
    "dapur": {
        "gabung": ["Nama\\Modul\\PemindahModul"]
    }
}
```

```php
final class PemindahModul implements PemindahAkun
{
    public function nama(): string { return 'Modul'; }
    public function tabel(): array { return ['modul_catatan']; }                  // tanpa awalan
    public function alasanDitolak(KonteksGabung $k): ?string { return null; }      // atau alasannya
    public function ringkasan(KonteksGabung $k): array { return []; }              // kalimat untuk konfirmasi
    public function pindah(KonteksGabung $k): void { $k->ganti('modul_catatan', 'user_id'); }
}
```

Pendaftarannya di `composer.json`, bukan di `ConfigProvider`, karena akun berlaku untuk semua website sedangkan modul
bisa saja hanya aktif di salah satunya.

Yang dijamin:

- `pindah()` berjalan dalam satu transaksi dengan penggabungan akunnya. Perubahan di luar database, misalnya memindah
  folder, didaftarkan pembatalannya dengan `$k->bilaBatal(...)`;
- kolom "oleh siapa" (foreign key `ON DELETE SET NULL`) diganti ke akun A secara otomatis, tanpa pemindah;
- bila masih ada data B di tabel yang tidak punya pemindah, penggabungan **ditolak** dengan menyebut nama tabelnya.
  Daftar tabelnya dibaca dari foreign key di database, jadi kolom yang menunjuk akun perlu punya foreign key.

Halaman ini sengaja tidak memberi tahu apakah sebuah email terdaftar: dengan kata sandi, email yang tidak ada dijawab
"email atau kata sandi salah"; dengan tautan, jawabannya selalu "bila email itu akun lain, tautan sudah dikirim".

## Batasan domain email

Website bisa mewajibkan email dengan domain tertentu, misalnya website kantor yang hanya menerima email kantor.
Tulis di `config/autoload/*.php` milik website itu:

```php
return ['user' => ['domain_email' => ['kantor.co.id']]];
```

Di website itu:

- **Tambah user dan undangan** hanya menerima email `@kantor.co.id`. Bila email itu sudah menjadi email tambahan
  sebuah akun, akun itulah yang diberi akses, dan email kantor menjadi email untuk website ini.
- **Login** hanya dengan email `@kantor.co.id`. Email lain dari akun yang sama ditolak dengan pesan yang menyebut
  domainnya; pesan ini baru muncul bila kata sandinya benar, agar tidak bisa dipakai menebak email. Di riwayat
  login, penolakan ini tercatat sebagai **Ditolak (domain)**, bukan Gagal.
- **Email untuk website ini** hanya bisa dipilih dari email domain tersebut.
- **Lupa kata sandi** tetap memberi jawaban yang sama, tetapi tautan hanya dikirim ke email domain tersebut.

Admin super tidak terkena batasan ini, karena berlaku di semua website. Website tanpa `domain_email` menerima email
apa pun.

## Peran

Setiap akses ke sebuah lingkup punya peran:

| Peran | Nilai | Bisa |
|---|---|---|
| Admin super | `admin_super` | Admin di dashboard utama, dan otomatis admin di **semua** website tanpa perlu diberi akses satu per satu. Hanya ada di lingkup `dashboard`. |
| Admin website | `admin_web` | Login, memakai halaman, dan mengelola user di website yang aksesnya diberikan. Hanya ada di lingkup website. |
| Anggota | `anggota` | Login dan memakai halaman di lingkup itu, tanpa mengelola user. |

Kata sandi admin super dan admin website minimal 12 karakter; anggota minimal 8 karakter.

Peran berlaku per lingkup: satu user bisa menjadi admin website di satu website dan anggota di website lain. Peran
user yang sedang login tersedia sebagai atribut request `WajibMasukMiddleware::ATRIBUT_PERAN`. Admin super pertama
dibuat lewat perintah `buat-admin` dari folder inti; user berikutnya bisa ditambahkan dari halaman kelola user.

Nama "admin website" dipilih agar tidak tertukar dengan "admin" sebagai staf administrasi sebuah perusahaan atau
organisasi.

## Kelola user

Halaman kelola user berada di `<alamat dasar>/user`, misalnya `/user` di dashboard utama atau `/dashboard/user`
di dashboard website, dan hanya bisa dibuka admin. Di halaman ini admin bisa:

- **menambah user.** Bila email sudah terdaftar, user itu cukup diberi akses ke lingkup ini. Bila belum, akunnya
  dibuat, lalu:
  - bila pengiriman email aktif, user menerima **undangan** berisi tautan untuk membuat kata sandinya sendiri;
  - bila email mati atau undangan gagal terkirim, kata sandi sementara ditampilkan **sekali** kepada admin,
    misalnya `k7mq-x3vt-9wcr-hp4n`. Admin menyampaikannya sendiri kepada user, lalu user menggantinya di Profil.
- **mengirim ulang undangan** kepada user yang belum pernah login, misalnya karena tautannya sudah kedaluwarsa.
- **mengubah peran**: antara admin super dan anggota di dashboard utama, atau antara admin website dan anggota di
  website.
- **mencabut akses** dari lingkup ini. Akun user tidak dihapus, dan aksesnya ke lingkup lain tetap ada.
- **mengaktifkan atau menonaktifkan akun**, hanya di dashboard utama. Akun nonaktif tidak bisa login di lingkup
  mana pun, dan session yang sedang berjalan langsung berakhir. Karena berlaku di semua website, admin website
  tidak bisa melakukannya.
- melihat **aktivitas terakhir** di lingkup ini, di tab tersendiri (`<alamat dasar>/user?tampil=aktivitas`). Di
  dashboard utama, admin super melihat perubahan di **semua lingkup** (dashboard dan semua website) dengan kolom
  Lingkup, pilihan saringan per lingkup (`&lingkup=<domain>`), dan tombol **Tampilkan lebih banyak** (20 baris setiap
  kali, paling banyak 480). Di dashboard website, admin website hanya melihat perubahan di website itu.

Tindakan untuk setiap user ada di menu titik tiga (⋮) di ujung barisnya.

Di dashboard utama, admin super juga bisa mengatur **akses website** tanpa membuka dashboard website itu:

- menu ⋮ **Atur akses website…** membuka popup berisi akses website akun itu (ubah peran Admin Website/Anggota, pilih
  email yang dipakai di website itu, atau cabut akses) dan form **Beri akses website**;
- form **Tambah user** punya pilihan **Akses ke**: dashboard ini atau salah satu website, sehingga orang baru bisa
  langsung diundang sebagai admin website suatu website tanpa diberi akses ke dashboard utama.

Batasan domain email website itu tetap berlaku: email yang dipakai di website harus sesuai `domain_email` website
tersebut. Perubahan dicatat di riwayat akun website itu, sehingga admin website di sana ikut melihatnya. Daftar
website diberikan modul yang memasang halaman ini lewat antarmuka `AdeMS\Dapur\User\DaftarWebsite` (argumen
terakhir `PabrikLayanan::kelolaUser()`); adems/dapur-dashboard memakai website terdaftar di adems/dapur-multiwebsite.
Tanpa daftar website, akses website hanya diatur dari dashboard website masing-masing.

Di dashboard utama, tab **Daftar User** milik admin super berisi **semua akun** di
database, termasuk akun yang hanya punya akses ke website atau belum punya akses sama sekali, dengan email utama,
jumlah email, akses per website beserta perannya, status, dan login terakhir. Peran dan cabut akses di baris itu berlaku untuk
dashboard utama (hanya bagi akun yang punya akses ke sana). Dari sana pula akun mana pun bisa diaktifkan
atau dinonaktifkan, dan email tambahan sebuah akun bisa **dilepas**, misalnya email kantor karyawan yang sudah keluar:
email itu tidak bisa dipakai login lagi, dan website yang memakainya kembali memakai email utama. Email utama tidak
bisa dilepas. Akses dimiliki akun, bukan email: semua email akun bisa dipakai login ke website yang aksesnya dimiliki
akun itu, kecuali di website dengan batasan domain email. Akses ke website tertentu tetap diatur dari dashboard website itu. Admin website tidak punya tampilan
ini, sehingga akun dan email dari website lain tidak terlihat olehnya.

Admin tidak bisa mengubah peran, mencabut akses, atau menonaktifkan dirinya sendiri, dan admin super terakhir
tidak bisa diturunkan, dicabut, atau dinonaktifkan, agar Dapur tidak terkunci. Hanya user yang punya akses ke
lingkup ini yang bisa diubah dari halamannya. Di website, admin super ikut terdaftar dengan keterangan "berlaku
di semua website" dan hanya bisa diubah dari dashboard utama, jadi admin website tidak bisa mengubahnya.

## Email

Bila pengiriman email diatur di [adems/dapur-email](https://github.com/AdeMS/dapur-email#pengaturan) (`'cara' =>
'smtp'`), tiga fitur ini aktif:

| Fitur | Tautan berlaku | Keterangan |
|---|---|---|
| **Undangan** user baru | 48 jam | User membuat kata sandinya sendiri, jadi admin tidak pernah tahu kata sandinya |
| **Lupa kata sandi** | 1 jam | Tautan "Lupa kata sandi?" di halaman masuk |
| **Ubah email** di Pengaturan & Privasi | 24 jam | Tautan konfirmasi dikirim ke email baru; email lama menerima pemberitahuan |
| **Tambah email** di Pengaturan & Privasi | 24 jam | Tautan konfirmasi dikirim ke email yang ditambahkan; email utama tidak berubah |

Halaman-halamannya berada di bawah alamat dasar pintu: `<alamat dasar>/lupa-sandi`, `/atur-sandi` (membuat kata
sandi dari undangan atau lupa kata sandi), dan `/verifikasi-email`.

Cara kerja tautan:

- Token di tautan dibuat acak (32 byte). Database hanya menyimpan hash SHA-256-nya, jadi orang yang bisa membaca
  database tidak bisa memakainya.
- Setiap token hanya bisa dipakai sekali, punya batas waktu, dan token baru membatalkan token lama sejenis.
- Membuka tautan hanya menampilkan formulir atau tombol konfirmasi. Token baru dipakai saat formulir dikirim, agar
  pemindai tautan di aplikasi email (yang membuka tautan secara otomatis) tidak menghabiskannya.
- Halaman lupa kata sandi selalu memberi jawaban yang sama, terdaftar atau tidak, agar orang lain tidak bisa
  menebak email mana yang punya akun. Permintaannya dibatasi seperti login gagal.
- Setelah kata sandi dibuat lewat tautan, semua session lama user itu berakhir.

Tautan di email harus berisi alamat lengkap. Bawaannya diambil dari request yang sedang berjalan; dengan
multi-website, hanya host yang terdaftar yang dilayani. Untuk memastikan tautan selalu menunjuk ke alamat yang
benar, atur `'user' => ['alamat_website' => 'https://contoh.com']`.

Email yang dikirim memakai template `user::email-undangan`, `user::email-lupa-sandi`, `user::email-verifikasi`,
dan `user::email-pemberitahuan` (masing-masing dengan versi `-teks`), yang bisa ditimpa seperti template lain.

## Riwayat akun

Setiap perubahan akun dicatat bersama pelaku, user sasaran, lingkup tempat perubahan dilakukan, keterangan
(misalnya `anggota → admin_web`), IP, dan perangkat: user dibuat, nama diubah, akses diberikan atau dicabut, peran
diubah, akun diaktifkan atau dinonaktifkan, email ditambah, dihapus, dijadikan utama, atau dipilih untuk
website, serta foto diganti atau dihapus (`ubah_foto`) dan isian Tentang atau nama di website diubah
(`ubah_profil`), serta akun lain digabungkan (`gabung_akun`). Perubahan lewat perintah di terminal dicatat tanpa pelaku, tetapi dengan nama akun sistem server
yang menjalankannya (misalnya `terminal (budi)`, atau `www, lewat sudo dari budi`). Nama itu akun sistem di server,
bukan akun Dapur, jadi tidak bisa membedakan orang yang memakai akun sistem yang sama.

Sejak 2.5, setiap catatan juga menyimpan **email pelaku dan sasaran saat kejadian** (kolom `pelaku_email` dan
`sasaran_email`). Pelaku dan sasaran tetap ditampilkan dengan identitas akun yang sekarang; bila email saat
kejadian berbeda, email itu ditulis di bawahnya, misalnya *sebagai lama@contoh.com*. Ini membuat riwayat tetap jujur
sesudah email berganti atau akun digabung: catatan yang dibuat akun B sebelum digabung tetap terlihat berasal dari
B. Keterangan ini hanya tampil di tab Aktivitas milik sendiri (untuk diri sendiri) dan di dashboard utama (admin
super); di dashboard website tidak ditampilkan, agar email pribadi tidak terlihat oleh rekan.

Riwayat akun disimpan selamanya. Lihat dengan `vendor/bin/dapur-user riwayat-akun`, atau di bagian aktivitas
terakhir pada halaman kelola user.

## Riwayat login

Setiap login berhasil (juga yang dipulihkan dari perangkat diingat), login gagal, keluar, dan ganti kata sandi dicatat bersama lingkup, IP, perangkat (user agent browser), dan
waktunya. Sejak 2.2 juga **email yang dipakai**, karena satu akun bisa punya beberapa email. Waktu disimpan dalam UTC; perintah `riwayat` menampilkannya menurut `zona_waktu` (bawaan: zona waktu
PHP).

- Login gagal dengan email yang tidak terdaftar dicatat tanpa user dan tanpa email. Email yang tidak dikenal tidak
  pernah disimpan, karena orang kadang salah mengetik kata sandi di kolom email.
- Login dengan kata sandi benar tetapi email di luar domain yang diwajibkan website tercatat sebagai
  `ditolak_domain` (Ditolak (domain)), bukan `gagal`.
- Email dicatat hanya bila milik akun itu. Catatan dari sebelum 2.2, dan perubahan lewat terminal, tanpa email.
- Percobaan yang ditolak karena terlalu sering tidak dicatat, agar riwayat tidak bisa dibanjiri.
- Catatan yang lebih tua dari `riwayat_hari` dihapus otomatis saat ada login berhasil.

Tabel `user_percobaan_masuk` berbeda tujuannya: tabel itu hanya menghitung login gagal untuk pembatasan, dan
isinya dihapus setelah login berhasil.

## Ingat saya

Halaman masuk punya kotak **Ingat saya di perangkat ini** (bawaan tidak dicentang). Tanpa centang, login berakhir
saat browser ditutup atau sesudah `batas_diam` (bawaan 1 jam) tanpa aktivitas. Dengan centang, browser menyimpan
cookie `dapur_ingat`; bila session sudah habis, login dipulihkan otomatis dan tercatat di riwayat login sebagai
**Masuk (diingat)**.

- Berlaku selama perangkat dipakai paling tidak sekali dalam **7 hari**, paling lama **30 hari** sejak login dengan
  kata sandi. Sesudahnya harus masuk dengan kata sandi lagi.
- Cookie berisi pemilih dan rahasia acak. Database hanya menyimpan sidik jari SHA-256 rahasianya, jadi salinan
  database saja tidak cukup untuk masuk. Rahasia diganti setiap kali login dipulihkan.
- Rahasia yang salah untuk pemilih yang ada dianggap cookie curian: semua perangkat diingat milik akun itu
  dilupakan dan tercatat sebagai **Cookie diingat ditolak**. Rahasia sebelumnya masih diterima 60 detik, agar
  beberapa permintaan yang berjalan bersamaan tidak saling menggagalkan.
- Cookie hanya berlaku di website (lingkup) tempat dibuat; HttpOnly, SameSite=Lax, dan Secure pada HTTPS.
- **Keluar** melupakan perangkat itu. Mengganti kata sandi (dari halaman, tautan email, atau terminal), atau
  menonaktifkan akun, membuat semua perangkat diingat tidak berlaku lagi.
- Pengaturan & Privasi > **Perangkat diingat**: daftar perangkat (browser, terakhir dipakai, batas berakhir, IP,
  lingkup) dengan tombol **Lupakan** dan **Lupakan semua**. Session yang dipulihkan dari perangkat yang dilupakan
  ikut berakhir.
- Mengganti kata sandi, mengganti email, dan menggabungkan akun tetap meminta kata sandi.

## Verifikasi dua langkah

Sejak 2.19, akun bisa meminta syarat kedua saat masuk: sesudah kata sandi, **kode enam angka dari aplikasi
autentikator** di HP (Google Authenticator, Microsoft Authenticator, Aegis, 2FAS, dan sejenisnya). Orang yang hanya
tahu kata sandi tidak bisa masuk.

Caranya mengikuti standar terbuka TOTP ([RFC 6238](https://datatracker.ietf.org/doc/html/rfc6238)): website dan
aplikasi menyimpan satu rahasia yang sama, lalu dari rahasia itu dan jam saat ini keduanya menghitung kode yang
berganti tiap 30 detik. Tidak ada SMS, layanan luar, maupun biaya. Hitungannya ada di kelas `Totp`, dan diuji dengan
contoh resmi RFC itu.

### Menyiapkan

1. Jalankan `php dapur pasang`.
2. Salin `config/autoload/keamanan.local.php.dist` menjadi `keamanan.local.php`, lalu isi kuncinya:

   ```bash
   php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
   ```

   ```php
   return ['user' => ['kunci_dua_langkah' => '<hasil perintah di atas>']];
   ```

3. Batasi izin berkas itu (grup web server, `640`), jalankan `php dapur periksa`, lalu hapus cache konfigurasi.

Taruh kunci di pengaturan **inti** supaya sama untuk semua website, karena akun dipakai bersama. **Simpan salinan
kunci di luar server.** Bila kunci hilang atau diganti, rahasia yang tersimpan tidak bisa dibuka lagi: akun yang sudah
mengaktifkan perlu diatur ulang dari terminal, lalu mengaktifkannya lagi.

### Untuk pemakai

Di Pengaturan & Privasi, tab **Keamanan**:

- **Aktifkan**: tulis kata sandi, pindai kode QR (atau ketik kuncinya), lalu tulis satu kode dari aplikasi. Verifikasi
  baru aktif sesudah kode itu benar, sehingga pemindaian yang gagal tidak mengunci akun.
- **Kode cadangan**: sepuluh kode sekali pakai, ditampilkan **satu kali** saat diaktifkan, untuk keadaan HP tidak ada.
  Bisa dibuat ulang kapan saja; kode lama langsung tidak berlaku.
- **Matikan**: butuh kata sandi dan satu kode. Semua perangkat yang diingat ikut dilupakan.

Saat masuk, halaman kedua meminta kode. Sampai kodenya benar, session belum dianggap masuk. Kode harus dimasukkan
dalam 5 menit; lewat itu, mulai lagi dari kata sandi.

Perangkat yang dicentang **Ingat saya** tidak ditanya kode lagi selama masih diingat. Kuki perangkat itu baru dibuat
sesudah kode benar.

### Mewajibkan

```php
'user' => ['dua_langkah' => 'admin'],   // 'pilihan' (bawaan), 'admin', atau 'semua'
```

| Nilai | Artinya |
|---|---|
| `pilihan` | Tiap orang memutuskan sendiri |
| `admin` | Wajib untuk Admin Super dan Admin Website |
| `semua` | Wajib untuk semua akun di website itu |

Pengaturan ini boleh berbeda tiap website. Orang yang wajib tetapi belum mengaktifkan tetap bisa masuk, lalu
diarahkan ke tab Keamanan dan tidak bisa membuka halaman lain sampai selesai. Bila kebijakan mewajibkan tetapi kunci
belum diisi, tidak ada yang ditahan, dan `php dapur periksa` melaporkannya sebagai kegagalan.

### Bila HP dan kode cadangan hilang

Pemilik akun tidak bisa memulihkannya sendiri. Yang bisa mengatur ulang:

- **Admin Super**, dari menu User di dashboard utama: **Atur ulang verifikasi dua langkah** pada akun itu. Pemilik akun
  dikabari lewat email.
- **Pengelola server**: `php vendor/bin/dapur-user atur-ulang-dua-langkah <email>`, misalnya untuk Admin Super
  terakhir yang terkunci.

Admin Website tidak bisa, karena akun berlaku di semua website. Pastikan dulu bahwa yang meminta memang pemilik
akunnya: mengatur ulang berarti akun itu kembali dijaga kata sandi saja.

"Lupa kata sandi" tidak mematikan verifikasi dua langkah. Kalau tidak begitu, orang yang menguasai email bisa
melewati langkah kedua.

### Yang disimpan dan pengamannya

- Rahasia tiap akun disimpan **terenkripsi** (libsodium) dengan kunci dari berkas pengaturan. Rahasia harus bisa
  dibaca lagi karena server ikut menghitung kode, jadi tidak bisa disimpan sebagai hash seperti kata sandi. Dengan
  enkripsi, salinan database saja tidak cukup untuk membuat kode.
- Kode cadangan disimpan sebagai sidik jari SHA-256.
- Satu kode tidak bisa dipakai dua kali: nomor selang waktu kode terakhir dicatat.
- Kode diterima untuk selang sekarang dan satu selang sebelum serta sesudahnya, untuk jam HP yang sedikit meleset.
  Jam **server** harus benar.
- Salah kode dibatasi per akun, dengan pembatas yang sama seperti kata sandi.
- Riwayat masuk mencatat **Kode salah** dan **Masuk (kode cadangan)**; riwayat akun mencatat diaktifkan, dimatikan,
  diatur ulang, dan kode cadangan dibuat ulang.
- Pemilik akun dikabari lewat email saat verifikasi diaktifkan, dimatikan, atau diatur ulang, saat kode cadangan
  dibuat ulang, dan saat satu kode cadangan dipakai untuk masuk. Email tidak pernah memuat kode atau rahasia.
- Kode QR digambar di server sendiri; rahasia tidak dikirim ke layanan mana pun.
- Saat dua akun digabungkan, verifikasi akun yang dipertahankan tetap, dan milik akun yang ditutup dibuang.

## Pemeriksaan server

Dengan [adems/dapur-database](https://github.com/AdeMS/dapur-database) 1.3 dan Dapur AdeMS 2.15, perintah
`php dapur periksa` ikut memeriksa User (dan Email dari adems/dapur-email, yang dimuat paket ini):

- sudah ada admin super (tanpa itu dashboard utama tidak bisa dimasuki; buat dengan `vendor/bin/dapur-user buat-admin`);
- ekstensi PHP gd (dengan WebP), fileinfo, dan exif ada untuk foto profil;
- folder foto bawaan (`'folder_foto'`) bisa ditulis web server, bila foto tidak disimpan oleh paket lain seperti
  adems/dapur-berkas;
- sumber saran kota (`'user' => ['lokasi' => ...]`, bila diatur) bisa dibaca.

Nama dan email pemakai tidak pernah ditampilkan.

## Memakai login di modul lain

Buat `Pintu` (lingkup akses, alamat dasar, batas diam, layout), lalu buat middleware dan handler lewat
`PabrikLayanan`. Contoh factory di modul sendiri:

```php
use AdeMS\Dapur\User\Middleware\MulaiSesiMiddleware;
use AdeMS\Dapur\User\PabrikLayanan;
use AdeMS\Dapur\User\Pintu;

$pintu = new Pintu('laporan', '/laporan');

// Layanan bernama milik modul, didaftarkan sebagai factory:
'laporan.wajib_masuk' => PabrikLayanan::wajibMasuk($container, $pintu),
'laporan.masuk'       => PabrikLayanan::masuk($container, $pintu),
'laporan.keluar'      => PabrikLayanan::keluar($container, $pintu),
'laporan.profil'      => PabrikLayanan::profil($container, $pintu),
'laporan.pengaturan'  => PabrikLayanan::pengaturan($container, $pintu),
'laporan.user'        => PabrikLayanan::kelolaUser($container, $pintu),
'laporan.lupa_sandi'  => PabrikLayanan::lupaSandi($container, $pintu),
'laporan.atur_sandi'  => PabrikLayanan::aturSandi($container, $pintu),
'laporan.verifikasi'  => PabrikLayanan::verifikasiEmail($container, $pintu),
'laporan.foto'        => PabrikLayanan::foto($container, $pintu),
'laporan.lokasi'      => PabrikLayanan::lokasi($container),

// Route:
$app->route('/laporan/masuk', [MulaiSesiMiddleware::class, 'laporan.masuk'], ['GET', 'POST']);
$app->post('/laporan/keluar', [MulaiSesiMiddleware::class, 'laporan.wajib_masuk', 'laporan.keluar']);
$app->route('/laporan/profil', [MulaiSesiMiddleware::class, 'laporan.wajib_masuk', 'laporan.profil'], ['GET', 'POST']);
$app->route('/laporan/pengaturan', [MulaiSesiMiddleware::class, 'laporan.wajib_masuk', 'laporan.pengaturan'], ['GET', 'POST']);
$app->route('/laporan/user', [MulaiSesiMiddleware::class, 'laporan.wajib_masuk', 'laporan.user'], ['GET', 'POST']);
$app->get('/laporan/foto/{kode:[a-f0-9]{32}}', [MulaiSesiMiddleware::class, 'laporan.wajib_masuk', 'laporan.foto']);
$app->get('/laporan/lokasi', [MulaiSesiMiddleware::class, 'laporan.wajib_masuk', 'laporan.lokasi']);
// Halaman tautan email, tanpa login:
$app->route('/laporan/lupa-sandi', [MulaiSesiMiddleware::class, 'laporan.lupa_sandi'], ['GET', 'POST']);
$app->route('/laporan/atur-sandi', [MulaiSesiMiddleware::class, 'laporan.atur_sandi'], ['GET', 'POST']);
$app->route('/laporan/verifikasi-email', [MulaiSesiMiddleware::class, 'laporan.verifikasi'], ['GET', 'POST']);
$app->get('/laporan', [MulaiSesiMiddleware::class, 'laporan.wajib_masuk', LaporanHandler::class]);
```

Sertakan isi `AdeMS\Dapur\User\ConfigProvider` di ConfigProvider modul tersebut. Setelah login, user tersedia
sebagai atribut request `AdeMS\Dapur\User\User::class`.

Template `user::menu-user` mengisi placeholder `menu-kanan` di navbar dengan avatar inisial user beserta
submenu nama, email, Profil, Pengaturan & Privasi, dan tombol keluar. Template `user::masuk` adalah halaman login,
dan `user::profil` adalah halaman profil yang berisi menu user serta `user::profil-isi`. Halaman Pengaturan &
Privasi dan kelola user tersusun dengan cara yang sama: `user::pengaturan` + `user::pengaturan-isi`, dan
`user::kelola-user` + `user::kelola-user-isi`. Semuanya bisa ditimpa lewat
`'templates' => ['paths' => ['user' => [...]]]`.

Agar halaman profil memakai menu modul sendiri, berikan penyaji halaman (kelas yang menerapkan
`AdeMS\Dapur\User\PenyajiHalaman`) dan template sendiri yang memanggil `$this->partial('user::profil-isi', ...)`:

```php
'laporan.profil' => PabrikLayanan::profil($container, $pintu, $penyajiLaporan, 'laporan::profil'),
```

Dashboard memakai cara ini untuk menampilkan menu dashboard di halaman profil dan kelola user.
`PabrikLayanan::kelolaUser()` menerima argumen kelima `$kelolaAkun`; isi `true` hanya untuk pintu utama, karena
aktif dan nonaktif berlaku di semua lingkup.

## Keamanan

- Kata sandi disimpan sebagai hash bcrypt.
- Cookie session memakai HttpOnly dan SameSite=Lax, ditambah Secure pada HTTPS. ID session diganti saat login.
- Semua form memakai token CSRF. Keluar hanya bisa lewat POST.
- Login gagal dibatasi per akun dan per IP selama 15 menit.
- Status, hak akses, dan sidik jari kata sandi user diperiksa ulang pada setiap request, sehingga session lain
  langsung berakhir setelah kata sandi diganti. Yang disimpan di session hanya hash dari hash kata sandi.
- Setelah login, user diarahkan kembali ke halaman yang diminta sebelumnya. Alamat itu disimpan di session,
  bukan di URL, dan hanya alamat di dalam pintu yang sama yang diterima.
- Session disimpan di `data/cache/session/`, jadi folder `data/cache/` harus bisa ditulis web server.
- Tautan email memakai token sekali pakai yang disimpan sebagai hash, dengan batas waktu (lihat [Email](#email)).
- "Ingat saya" (2.10) memakai cookie terpisah yang rahasianya diganti setiap kali dipakai dan hanya disimpan sebagai
  sidik jari; lihat [Ingat saya](#ingat-saya).
- Alamat dan form memakai kode acak akun (2.6), bukan nomor akun, sehingga akun lain tidak bisa ditebak dari alamat.
- Verifikasi dua langkah (2.19) dengan kode dari aplikasi autentikator; lihat
  [Verifikasi dua langkah](#verifikasi-dua-langkah).

## Uji

```bash
composer test
```

## Lisensi

BSD-3-Clause. Lihat [LICENSE.md](LICENSE.md).
