# Rancangan: verifikasi dua langkah

Status: **disetujui dan dikerjakan** di adems/dapur-user 2.19. Kelima pertanyaan di bagian 11 dijawab "setuju" sesuai saran. Cara pakainya ada di README, bagian Verifikasi dua langkah.
Rencana rilis: adems/dapur-user 2.19 (wajib `php dapur pasang`) dan adems/dapur-dashboard 2.21.

## 1. Tujuan

Kata sandi bisa bocor: ditebak, dipakai ulang dari website lain, atau terketik di halaman palsu. Verifikasi dua langkah menambah syarat kedua saat masuk, yaitu **kode enam angka dari HP** pemilik akun. Orang yang hanya tahu kata sandi tidak bisa masuk.

Yang dilindungi lebih dulu adalah akun admin, terutama Admin Super, karena satu akun itu berkuasa atas semua website.

## 2. Cara yang dipakai

**Kode dari aplikasi autentikator** (TOTP, [RFC 6238](https://datatracker.ietf.org/doc/html/rfc6238)): Google Authenticator, Microsoft Authenticator, Aegis, 2FAS, dan sejenisnya. Website dan aplikasi itu menyimpan satu rahasia yang sama; dari rahasia itu dan jam saat ini keduanya menghitung kode enam angka yang berganti tiap 30 detik.

Alasan memilih cara ini:

- tidak butuh layanan luar, pulsa, atau internet di HP;
- standar terbuka, sehingga pemakai bebas memilih aplikasinya;
- hitungannya pendek (HMAC-SHA1 dan Base32) dan bisa ditulis sendiri tanpa pustaka tambahan.

Yang **tidak** dibuat di tahap ini:

| Cara | Kenapa tidak sekarang |
|---|---|
| Kode lewat SMS | Butuh layanan berbayar, dan nomor HP bisa diambil alih |
| Kode lewat email | Email sering dibuka di perangkat yang sama, dan tidak semua pemasangan mengatur email. Bisa ditambahkan nanti sebagai cadangan |
| Passkey / kunci keamanan (WebAuthn) | Lebih kuat, tetapi jauh lebih besar pekerjaannya. Calon tahap berikutnya |

## 3. Alur bagi pemakai

### 3.1 Mengaktifkan

Di **Pengaturan & Privasi**, tab baru **Keamanan**:

1. Tekan **Aktifkan verifikasi dua langkah**, lalu tulis kata sandi.
2. Halaman menampilkan **kode QR** dan kunci dalam bentuk teks (untuk diketik bila kamera tidak bisa dipakai).
3. Pindai dengan aplikasi autentikator, lalu ketik kode enam angka yang tampil di aplikasi.
4. Bila kodenya benar, verifikasi aktif, dan halaman menampilkan **10 kode cadangan** satu kali, dengan tombol Salin dan Unduh.

Rahasia baru dianggap aktif sesudah langkah 3 berhasil. Dengan begitu tidak ada akun yang terkunci karena pemindaian gagal.

### 3.2 Masuk

1. Email dan kata sandi seperti biasa.
2. Bila akun itu memakai verifikasi dua langkah, tampil halaman kedua: **Kode dari aplikasi autentikator**.
3. Tautan kecil di bawahnya: **Pakai kode cadangan**.

Akun tanpa verifikasi dua langkah masuk seperti sekarang, tanpa perubahan.

### 3.3 Kode cadangan

Sepuluh kode sekali pakai berbentuk `xxxx-xxxx`, untuk keadaan HP hilang atau rusak. Tiap kode hanya berlaku sekali. Pemakai bisa **membuat ulang** kesepuluhnya kapan saja (yang lama langsung tidak berlaku), dan tab Keamanan menulis berapa yang tersisa.

### 3.4 Mematikan

Butuh kata sandi **dan** satu kode (dari aplikasi atau cadangan). Semua perangkat yang diingat ikut dilupakan.

### 3.5 Perangkat yang diingat

Perangkat yang dicentang "Ingat saya" **tidak ditanya kode lagi** selama masih diingat (dipakai paling tidak sekali dalam 7 hari, paling lama 30 hari). Kuki perangkat itu sudah berperan sebagai "sesuatu yang dimiliki".

Akibatnya, centang "Ingat saya" baru bekerja sesudah kode dimasukkan dengan benar, dan mematikan atau mengatur ulang verifikasi melupakan semua perangkat.

## 4. Kebijakan: pilihan atau wajib

Pengaturan per website, di berkas pengaturan:

```php
'user' => ['dua_langkah' => 'pilihan'],   // 'pilihan' (bawaan), 'admin', atau 'semua'
```

| Nilai | Artinya |
|---|---|
| `pilihan` | Tiap orang memutuskan sendiri |
| `admin` | Wajib untuk Admin Super dan Admin Website |
| `semua` | Wajib untuk semua akun di website itu |

Orang yang wajib tetapi belum mengaktifkan tetap bisa masuk, lalu **langsung diarahkan ke halaman pengaktifan** dan tidak bisa membuka halaman lain sampai selesai. Dengan cara ini mewajibkan tidak mengunci siapa pun di luar.

## 5. Bila HP dan kode cadangan sama-sama hilang

Pemilik akun tidak bisa memulihkan sendiri; itu memang tujuannya. Yang bisa mengatur ulang:

| Siapa | Lewat | Catatan |
|---|---|---|
| Admin Super | Menu User di dashboard utama: **Atur ulang verifikasi dua langkah** | Tercatat di riwayat akun, dan pemilik akun dikabari lewat email |
| Pengelola server | `php vendor/bin/dapur-user atur-ulang-dua-langkah <email>` | Untuk Admin Super terakhir yang terkunci |

Admin Website **tidak** bisa, karena akun berlaku di semua website.

"Lupa kata sandi" tidak mematikan verifikasi dua langkah. Sesudah membuat kata sandi baru, kode tetap diminta. Kalau tidak begitu, orang yang menguasai email bisa melewati langkah kedua.

## 6. Yang disimpan

Dua tabel baru:

| Tabel | Isi |
|---|---|
| `user_dua_langkah` | Satu baris per akun: rahasia (terenkripsi), kapan diaktifkan, dan nomor selang waktu kode terakhir yang diterima |
| `user_kode_cadangan` | Sidik (hash) tiap kode cadangan, dan kapan dipakai |

Dua hal yang perlu dijelaskan:

**Rahasia harus bisa dibaca kembali**, karena server ikut menghitung kode. Jadi ia tidak bisa disimpan sebagai hash seperti kata sandi. Rahasia dienkripsi (libsodium, bawaan PHP) dengan kunci di berkas pengaturan:

```php
'user' => ['kunci_dua_langkah' => '<base64 dari 32 byte acak>'],
```

Tanpa kunci itu fiturnya tidak tampil, dan `php dapur periksa` menuliskannya sebagai keterangan. Orang yang mendapatkan salinan database saja tidak bisa membuat kode. Bila kunci hilang, semua orang perlu mengaktifkan ulang.

**Kode cadangan disimpan sebagai sidik**, karena cukup dicocokkan.

Nomor selang waktu terakhir dicatat supaya satu kode tidak bisa dipakai dua kali, misalnya oleh orang yang mengintip layar.

## 7. Pengaman

- **Pembatas percobaan.** Enam angka hanya punya sejuta kemungkinan. Salah kode dihitung per akun dengan pembatas yang sama seperti kata sandi, dan percobaan berikutnya ditahan.
- **Jendela waktu sempit.** Kode diterima untuk selang sekarang, satu sebelum, dan satu sesudahnya, untuk menampung jam HP yang sedikit meleset.
- **Masa tunggu.** Sesudah kata sandi benar, kode harus dimasukkan dalam 5 menit. Lewat itu, mulai lagi dari kata sandi.
- **Nomor session diganti** sesudah langkah pertama dan sesudah langkah kedua.
- **Belum dianggap masuk** di antara dua langkah. Halaman lain tetap tertutup.
- **Kabar lewat email** saat verifikasi diaktifkan, dimatikan, atau diatur ulang, dan saat kode cadangan dipakai.
- **Riwayat.** Riwayat masuk mencatat kode yang salah dan pemakaian kode cadangan; riwayat akun mencatat aktif, mati, dan atur ulang beserta pelakunya.
- **Kode QR dibuat di server sendiri.** Rahasia tidak pernah dikirim ke layanan pembuat QR.

## 8. Yang berubah di kode

**adems/dapur-user**

| Bagian | Perubahan |
|---|---|
| `Totp` (baru) | Menghitung dan mencocokkan kode, Base32, alamat `otpauth://` |
| `DuaLangkah` (baru) | Mengaktifkan, mematikan, mencocokkan, kode cadangan, atur ulang |
| `MasukHandler` | Sesudah kata sandi benar: bila akun memakai dua langkah, simpan "menunggu kode" di session lalu alihkan ke halaman kode |
| `KodeMasukHandler` (baru) | Halaman kode dan kode cadangan |
| `WajibMasukMiddleware` | Mengarahkan ke pengaktifan bila kebijakan mewajibkan |
| `ProfilHandler` + templat | Tab Keamanan |
| `KelolaUserHandler` | Tindakan atur ulang (Admin Super, dashboard utama) |
| `Skema`, `UserSkema` | Dua tabel baru |
| `Perintah` | `atur-ulang-dua-langkah` |
| `PemeriksaanUser` | Kunci belum diatur; kebijakan wajib tanpa kunci = gagal |
| `GabungAkun` | Verifikasi akun yang dipertahankan tetap; milik akun yang ditutup dibuang |

**adems/dapur-dashboard**: rute halaman kode (`/masuk/kode`, dan `/dashboard/masuk/kode` di dashboard website) serta penerus data tab Keamanan.

**Kode QR**: satu pustaka kecil untuk menggambar QR sebagai SVG di server. Calon: [chillerlan/php-qrcode](https://github.com/chillerlan/php-qrcode) (MIT). Tanpa pustaka itu, kunci tetap bisa diketik dengan tangan.

## 9. Yang sengaja belum dibuat

- Kode diminta lagi untuk tindakan peka sesudah masuk (ganti kata sandi, ganti email, gabung akun). Sekarang cukup kata sandi.
- Kode lewat email sebagai cadangan.
- Passkey.
- Daftar "siapa yang belum mengaktifkan" bagi admin, selain kolom tanda di daftar user.

## 10. Urutan pengerjaan dan uji

1. `Totp` beserta uji dengan vektor resmi RFC 6238.
2. Tabel, `DuaLangkah`, dan kode cadangan.
3. Alur masuk dua langkah dan pembatasnya.
4. Tab Keamanan: aktifkan, matikan, buat ulang kode cadangan.
5. Kebijakan wajib dan atur ulang oleh Admin Super dan terminal.
6. Uji: PHPUnit di SQLite, lalu MariaDB dan PostgreSQL; browser HP dan komputer dengan login sungguhan; naik dari 2.18 sebelum dan sesudah `pasang`; pemasangan dari nol.

## 11. Yang diputuskan

Semua disetujui sesuai saran: perangkat yang diingat tidak ditanya kode lagi; kebijakan bawaan `pilihan`; hanya Admin Super dan terminal yang mengatur ulang; pustaka kode QR dipakai; kunci enkripsi wajib.

Pertanyaan aslinya:

1. **Perangkat yang diingat tidak ditanya kode lagi** (bagian 3.5). Setuju, atau kode tetap diminta tiap kali session baru?
2. **Kebijakan bawaan `pilihan`**, dengan `admin` dan `semua` sebagai pilihan per website (bagian 4). Setuju? Untuk pemasangan Anda sendiri, saran saya `admin` di dashboard utama.
3. **Hanya Admin Super dan terminal** yang bisa mengatur ulang (bagian 5). Setuju?
4. **Pustaka kode QR** ditambahkan sebagai kebutuhan dapur-user, atau cukup kunci teks dulu?
5. **Kunci enkripsi wajib** (bagian 6): tanpa kunci di berkas pengaturan, fitur tidak tersedia. Setuju, atau boleh disimpan tanpa enkripsi bila kunci tidak diatur?
