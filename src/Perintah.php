<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User;

use AdeMS\Dapur\Database\KonteksSkema;
use AdeMS\Dapur\Database\Pemasang;
use AdeMS\Dapur\Database\Perintah as PerintahPasang;
use Closure;
use Laminas\Db\Adapter\Adapter;

/**
 * Perintah baris: pasang, buat-admin, ganti-sandi, riwayat, daftar-akses, cabut-akses, riwayat-akun, daftar-email,
 * tambah-email.
 */
final class Perintah
{
    /** Isi kolom perangkat sebelum 2.2; sekarang perintah ini mencatat Perangkat::terminal() bersama nama akun sistem. */
    public const PERANGKAT_TERMINAL = Perangkat::TERMINAL;

    /**
     * @param Closure(string): string      $bacaSandi meminta kata sandi tanpa menampilkannya
     * @param (Closure(string): string)|null $tanya   meminta jawaban biasa; null bila tidak dijalankan di
     *                                               terminal, sehingga tidak ada yang ditanyakan
     */
    public function __construct(
        private readonly Adapter $db,
        private readonly DaftarUser $user,
        private readonly Closure $bacaSandi,
        private readonly string $lingkup,
        private readonly ?Closure $tanya = null,
        private readonly NamaTabel $tabel = new NamaTabel(),
        private readonly ?RiwayatMasuk $riwayat = null,
        private readonly ?\DateTimeZone $zonaWaktu = null,
        private readonly ?RiwayatAkun $riwayatAkun = null,
        private readonly ?GabungAkun $gabung = null,
        /** Verifikasi dua langkah (2.19); hanya tabelnya yang dipakai, jadi tidak perlu kunci enkripsi. */
        private readonly ?DuaLangkah $dua = null,
        private readonly ?IngatPerangkat $ingat = null,
    ) {
    }

    /** @param list<string> $argumen tanpa nama program */
    public function jalankan(array $argumen): int
    {
        // --website=<domain> sudah dibaca paket multi-website sebelum perintah ini berjalan.
        $argumen = array_values(array_filter($argumen, static fn (string $a): bool => ! str_starts_with($a, '--website=')));
        $utama   = array_values(array_filter($argumen, static fn (string $a): bool => ! str_starts_with($a, '--')));

        return match ($utama[0] ?? '') {
            'pasang'       => $this->pasang(),
            'buat-admin'   => $this->buatAdmin($utama[1] ?? '', $this->opsi($argumen, 'nama')),
            'ganti-sandi'  => $this->gantiSandi($utama[1] ?? ''),
            'riwayat'      => $this->tampilkanRiwayat($utama[1] ?? '', $this->opsi($argumen, 'jumlah')),
            'daftar-akses' => $this->daftarAkses($utama[1] ?? null),
            'cabut-akses'  => $this->cabutAkses($utama[1] ?? ''),
            'riwayat-akun' => $this->tampilkanRiwayatAkun($utama[1] ?? null, $this->opsi($argumen, 'jumlah')),
            'daftar-email' => $this->daftarEmail($utama[1] ?? ''),
            'tambah-email' => $this->tambahEmail($utama[1] ?? '', $utama[2] ?? ''),
            'atur-ulang-dua-langkah' => $this->aturUlangDuaLangkah($utama[1] ?? ''),
            'gabung-akun'  => $this->gabungAkun($utama[1] ?? '', $utama[2] ?? '', in_array('--ya', $argumen, true)),
            default        => $this->bantuan(($utama[0] ?? '') === '' ? 0 : 1),
        };
    }

    /**
     * Membuat tabel dan kolom user yang belum ada, lalu menjalankan langkah data yang belum pernah dijalankan (mis.
     * peran 'admin' dari 1.x). Sejak 2.5 dikerjakan oleh adems/dapur-database; `php dapur pasang` di inti memasang
     * tabel semua modul sekaligus. Perintah ini tetap ada sebagai jalan pintas untuk modul user saja, tanpa bertanya.
     */
    private function pasang(): int
    {
        $pemasang = new Pemasang(new KonteksSkema($this->db, $this->tabel->awalan), [new UserSkema()]);
        $kode     = (new PerintahPasang($pemasang))->jalankan([UserSkema::NAMA, '--ya']);
        if ($kode === PerintahPasang::KELUAR_SIAP) {
            echo PHP_EOL . 'Tabel user sudah siap; data yang sudah ada tidak diubah. Untuk semua modul sekaligus: php dapur pasang' . PHP_EOL;
        }

        return $kode;
    }

    private function buatAdmin(string $email, ?string $nama): int
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->gagal('Pemakaian: dapur-user buat-admin <email> [--nama="Nama Lengkap"]');
        }

        $ada = $this->user->cariEmail($email);
        if ($ada !== null) {
            return $this->userSudahAda($ada);
        }

        $sandi = $this->mintaSandiBaru(true);
        if ($sandi === null) {
            return 1;
        }

        $peran = DaftarUser::peranAdminUntuk($this->lingkup);
        $id    = $this->user->buat($email, $nama ?? $email, $sandi);
        $this->user->tambahAkses($id, $this->lingkup, $peran);
        $this->catatAkun(RiwayatAkun::BUAT_USER, $id, $nama ?? $email);
        $this->catatAkun(RiwayatAkun::BERI_AKSES, $id, 'peran ' . $peran);
        printf("%s %s dibuat untuk lingkup '%s'.%s", DaftarUser::label($peran), DaftarUser::normalkanEmail($email), $this->lingkup, PHP_EOL);

        return 0;
    }

    /** Memastikan akses ke lingkup ini, lalu menawarkan ganti kata sandi (bawaan: tidak). */
    private function userSudahAda(User $user): int
    {
        $peran = DaftarUser::peranAdminUntuk($this->lingkup);
        $lama  = $this->user->peranTersimpan($user->id, $this->lingkup);
        if ($lama === $peran) {
            printf("User %s sudah ada dan sudah menjadi %s di '%s'.%s", $user->email, strtolower(DaftarUser::label($peran)), $this->lingkup, PHP_EOL);
        } elseif ($lama !== null) {
            $this->user->ubahPeran($user->id, $this->lingkup, $peran);
            $this->catatAkun(RiwayatAkun::UBAH_PERAN, $user->id, $lama . ' → ' . $peran);
            printf("User %s sudah ada; perannya di '%s' diubah menjadi %s.%s", $user->email, $this->lingkup, strtolower(DaftarUser::label($peran)), PHP_EOL);
        } else {
            $this->user->tambahAkses($user->id, $this->lingkup, $peran);
            $this->catatAkun(RiwayatAkun::BERI_AKSES, $user->id, 'peran ' . $peran);
            printf("User %s sudah ada; akses %s ke '%s' ditambahkan.%s", $user->email, strtolower(DaftarUser::label($peran)), $this->lingkup, PHP_EOL);
        }

        if ($this->tanya === null) {
            echo 'Kata sandi tidak diubah. Gunakan perintah ganti-sandi untuk menggantinya.' . PHP_EOL;

            return 0;
        }

        $jawaban = strtolower(trim(($this->tanya)('Ganti kata sandinya sekarang? [y/N]: ')));
        if (! in_array($jawaban, ['y', 'ya'], true)) {
            echo 'Kata sandi tidak diubah.' . PHP_EOL;

            return 0;
        }

        $sandi = $this->mintaSandiBaru($this->user->adalahAdmin($user->id));
        if ($sandi === null) {
            return 1;
        }

        $this->simpanSandi($user, $sandi);

        return 0;
    }

    private function gantiSandi(string $email): int
    {
        $user = $email !== '' ? $this->user->cariEmail($email) : null;
        if ($user === null) {
            return $this->gagal('User tidak ditemukan. Pemakaian: dapur-user ganti-sandi <email>');
        }

        $sandi = $this->mintaSandiBaru($this->user->adalahAdmin($user->id));
        if ($sandi === null) {
            return 1;
        }

        $this->simpanSandi($user, $sandi);

        return 0;
    }

    /**
     * Mematikan verifikasi dua langkah sebuah akun yang kehilangan HP dan kode cadangannya, misalnya admin super
     * terakhir yang terkunci. Akun itu lalu masuk dengan kata sandi saja sampai mengaktifkannya lagi.
     */
    private function aturUlangDuaLangkah(string $email): int
    {
        $user = $email !== '' ? $this->user->cariEmail($email) : null;
        if ($user === null) {
            return $this->gagal('User tidak ditemukan. Pemakaian: dapur-user atur-ulang-dua-langkah <email>');
        }
        if ($this->dua === null || ! $this->dua->tersedia()) {
            return $this->gagal('Tabel verifikasi dua langkah belum dipasang. Jalankan "php dapur pasang" dari folder inti Dapur.');
        }
        if (! $this->dua->matikan($user->id)) {
            printf('%s tidak memakai verifikasi dua langkah.%s', $user->email, PHP_EOL);

            return 0;
        }

        if ($this->ingat !== null && $this->ingat->tersedia()) {
            $this->ingat->lupakanSemua($user->id);
        }
        $this->catatAkun(RiwayatAkun::DUA_LANGKAH_ULANG, $user->id, 'Verifikasi dua langkah diatur ulang');
        printf('Verifikasi dua langkah %s sudah diatur ulang. Akun itu kini masuk dengan kata sandi saja.%s', $user->email, PHP_EOL);

        return 0;
    }

    /** Mengganti kata sandi dan mencatatnya di riwayat; session user di semua perangkat ikut berakhir. */
    private function simpanSandi(User $user, string $sandi): void
    {
        $this->user->gantiSandi($user->id, $sandi);
        $this->riwayat?->catat(RiwayatMasuk::GANTI_SANDI, $user->id, $this->lingkup, '', Perangkat::terminal());
        printf('Kata sandi %s sudah diganti. Session yang sedang login di semua perangkat berakhir.%s', $user->email, PHP_EOL);
    }

    /**
     * Tanpa email: semua user yang punya akses ke lingkup ini. Dengan email: semua lingkup milik user itu.
     */
    private function daftarAkses(?string $email): int
    {
        if ($email !== null) {
            $user = $this->user->cariEmail($email);
            if ($user === null) {
                return $this->gagal('User tidak ditemukan. Pemakaian: dapur-user daftar-akses [<email>]');
            }

            $akses = $this->user->aksesUser($user->id);
            if ($akses === []) {
                printf('%s belum punya akses ke lingkup mana pun.%s', $user->email, PHP_EOL);

                return 0;
            }

            printf('Akses %s%s:%s', $user->email, $user->aktif ? '' : ' (nonaktif)', PHP_EOL);
            foreach ($akses as $a) {
                printf('  %-30s  %s%s', $a['lingkup'], DaftarUser::label($a['peran']), PHP_EOL);
            }

            if ($this->user->adalahAdminSuper($user->id)) {
                echo '  Sebagai admin super, user ini juga admin di semua website.' . PHP_EOL;
            }

            return 0;
        }

        $daftar = $this->user->userDiLingkup($this->lingkup);
        if ($daftar === []) {
            printf("Belum ada user dengan akses ke '%s'.%s", $this->lingkup, PHP_EOL);

            return 0;
        }

        $zona = $this->zona();
        printf("User dengan akses ke '%s' (waktu %s):%s", $this->lingkup, $zona->getName(), PHP_EOL);
        foreach ($daftar as $u) {
            printf(
                '  %-32s  %-24s  %-8s  %s  %s%s',
                $u['email'],
                DaftarUser::label($u['peran']) . ($u['otomatis'] ? ' (otomatis)' : ''),
                $u['aktif'] ? 'aktif' : 'nonaktif',
                $u['terakhir_masuk'] === null ? 'belum pernah login' : 'login ' . $this->waktu($u['terakhir_masuk'], $zona),
                $u['nama'],
                PHP_EOL,
            );
        }

        return 0;
    }

    /** Mencabut akses user dari lingkup ini; admin super terakhir tidak bisa dicabut agar Dapur tidak terkunci. */
    private function cabutAkses(string $email): int
    {
        $user = $email !== '' ? $this->user->cariEmail($email) : null;
        if ($user === null) {
            return $this->gagal('User tidak ditemukan. Pemakaian: dapur-user cabut-akses <email>');
        }

        $peran = $this->user->peranTersimpan($user->id, $this->lingkup);
        if ($peran === null) {
            $pesan = $this->user->adalahAdminSuper($user->id)
                ? sprintf("%s adalah admin super; aksesnya ke '%s' berlaku otomatis dan hanya bisa dicabut dari dashboard utama.", $user->email, $this->lingkup)
                : sprintf("%s tidak punya akses ke '%s'.", $user->email, $this->lingkup);

            return $this->gagal($pesan);
        }

        if ($peran === DaftarUser::PERAN_ADMIN_SUPER && $this->user->jumlahAdminSuper() <= 1) {
            return $this->gagal(sprintf(
                '%s adalah admin super terakhir; buat admin super lain lebih dulu dengan buat-admin dari folder inti.',
                $user->email,
            ));
        }

        if ($this->tanya !== null) {
            $jawaban = strtolower(trim(($this->tanya)(sprintf("Cabut akses %s ke '%s'? [y/N]: ", $user->email, $this->lingkup))));
            if (! in_array($jawaban, ['y', 'ya'], true)) {
                echo 'Akses tidak diubah.' . PHP_EOL;

                return 0;
            }
        }

        $this->user->cabutAkses($user->id, $this->lingkup);
        $this->catatAkun(RiwayatAkun::CABUT_AKSES, $user->id, "peran {$peran}");
        printf("Akses %s ke '%s' dicabut. Akun user tidak dihapus.%s", $user->email, $this->lingkup, PHP_EOL);

        return 0;
    }

    /** Perubahan akun lewat terminal dicatat tanpa pelaku. */
    private function catatAkun(string $peristiwa, int $sasaranId, string $keterangan = ''): void
    {
        $this->riwayatAkun?->catat($peristiwa, null, $sasaranId, $this->lingkup, $keterangan, '', Perangkat::terminal());
    }

    /** Tanpa email: perubahan akun di lingkup ini. Dengan email: perubahan pada akun user itu di semua lingkup. */
    private function tampilkanRiwayatAkun(?string $email, ?string $jumlah): int
    {
        if ($this->riwayatAkun === null) {
            return $this->gagal('Riwayat akun tidak tersedia.');
        }

        $batas = $jumlah !== null && ctype_digit($jumlah) ? (int) $jumlah : 20;
        if ($email !== null) {
            $user = $this->user->cariEmail($email);
            if ($user === null) {
                return $this->gagal('User tidak ditemukan. Pemakaian: dapur-user riwayat-akun [<email>] [--jumlah=20]');
            }

            $baris = $this->riwayatAkun->untukUser($user->id, $batas);
            $judul = "Riwayat akun {$user->email}";
        } else {
            $baris = $this->riwayatAkun->untukLingkup($this->lingkup, $batas);
            $judul = "Riwayat akun di '{$this->lingkup}'";
        }

        if ($baris === []) {
            echo 'Belum ada riwayat akun.' . PHP_EOL;

            return 0;
        }

        $zona = $this->zona();
        printf('%s (waktu %s):%s', $judul, $zona->getName(), PHP_EOL);
        foreach ($baris as $b) {
            printf(
                '%s  %-13s  %-28s  oleh %-28s  %-20s  %s%s',
                $this->waktu($b['waktu'], $zona),
                $b['peristiwa'],
                $b['sasaran'],
                $b['pelaku'] ?? (($akun = Perangkat::akunTerminal($b['perangkat'])) === null ? '(terminal)' : "(terminal: {$akun})"),
                $b['lingkup'],
                $b['keterangan'],
                PHP_EOL,
            );
        }

        return 0;
    }

    private function zona(): \DateTimeZone
    {
        return $this->zonaWaktu ?? new \DateTimeZone(date_default_timezone_get());
    }

    /** Waktu UTC dari database menurut zona waktu tampilan. */
    private function waktu(string $utc, \DateTimeZone $zona): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($zona)->format('Y-m-d H:i:s');
    }

    /** Riwayat login satu user, terbaru lebih dulu, dengan waktu menurut pengaturan 'zona_waktu'. */
    private function tampilkanRiwayat(string $email, ?string $jumlah): int
    {
        $user = $email !== '' ? $this->user->cariEmail($email) : null;
        if ($user === null || $this->riwayat === null) {
            return $this->gagal('User tidak ditemukan. Pemakaian: dapur-user riwayat <email> [--jumlah=20]');
        }

        $baris = $this->riwayat->untukUser($user->id, $jumlah !== null && ctype_digit($jumlah) ? (int) $jumlah : 20);
        if ($baris === []) {
            printf('Belum ada riwayat login untuk %s.%s', $user->email, PHP_EOL);

            return 0;
        }

        $zona = $this->zona();
        printf('Riwayat login %s (waktu %s):%s', $user->email, $zona->getName(), PHP_EOL);
        foreach ($baris as $b) {
            printf(
                '%s  %-14s  %-30s  %-20s  %-15s  %s%s',
                $this->waktu($b['waktu'], $zona),
                $b['peristiwa'],
                $b['email'] === '' ? '-' : $b['email'],
                $b['lingkup'],
                $b['ip'],
                $b['perangkat'],
                PHP_EOL,
            );
        }

        return 0;
    }

    private function mintaSandiBaru(bool $admin): ?string
    {
        $minimal = AturanKataSandi::panjangMinimal($admin);
        $sandi   = ($this->bacaSandi)(sprintf('Kata sandi baru (minimal %d karakter): ', $minimal));
        if (strlen($sandi) < $minimal) {
            $this->gagal(sprintf('Kata sandi minimal %d karakter.', $minimal));

            return null;
        }

        if (! hash_equals($sandi, ($this->bacaSandi)('Ulangi kata sandi: '))) {
            $this->gagal('Kedua kata sandi tidak sama.');

            return null;
        }

        return $sandi;
    }

    /** @param list<string> $argumen */
    private function opsi(array $argumen, string $nama): ?string
    {
        foreach ($argumen as $a) {
            if (str_starts_with($a, "--{$nama}=")) {
                return substr($a, strlen($nama) + 3);
            }
        }

        return null;
    }

    private function gagal(string $pesan): int
    {
        fwrite(STDERR, $pesan . PHP_EOL);

        return 1;
    }

    private function daftarEmail(string $email): int
    {
        $user = $this->user->cariEmail($email);
        if ($user === null) {
            return $this->gagal('User tidak ditemukan. Pemakaian: dapur-user daftar-email <email>');
        }

        $daftar = $this->user->email();
        if (! $daftar->tersedia()) {
            return $this->gagal(EmailUser::PESAN_BELUM_DIPASANG);
        }

        printf('Email akun %s:%s', $user->nama, PHP_EOL);
        foreach ($daftar->daftar($user->id) as $e) {
            printf('  %-40s  %s%s', $e['email'], $e['utama'] ? 'utama' : '', PHP_EOL);
        }

        $akses = array_filter(
            $this->user->aksesUser($user->id),
            static fn (array $a): bool => $daftar->emailIdLingkup($user->id, $a['lingkup']) !== null,
        );
        if ($akses !== []) {
            echo 'Email khusus website:' . PHP_EOL;
            foreach ($akses as $a) {
                printf('  %-30s  %s%s', $a['lingkup'], $daftar->emailLingkup($user->id, $a['lingkup']), PHP_EOL);
            }
        }

        return 0;
    }

    /**
     * Menambahkan email ke akun tanpa tautan konfirmasi, untuk admin di terminal server (misalnya bila pengiriman
     * email belum diatur). Pastikan email itu memang milik orang yang sama.
     */
    private function tambahEmail(string $email, string $emailBaru): int
    {
        $pemakaian = 'Pemakaian: dapur-user tambah-email <email-akun> <email-baru>';
        $user      = $this->user->cariEmail($email);
        if ($user === null) {
            return $this->gagal("User tidak ditemukan. {$pemakaian}");
        }

        $emailBaru = DaftarUser::normalkanEmail($emailBaru);
        if (filter_var($emailBaru, FILTER_VALIDATE_EMAIL) === false || strlen($emailBaru) > 190) {
            return $this->gagal("Email baru tidak sah. {$pemakaian}");
        }

        $daftar = $this->user->email();
        if (! $daftar->tersedia()) {
            return $this->gagal(EmailUser::PESAN_BELUM_DIPASANG);
        }

        $pemilik = $daftar->pemilik($emailBaru);
        if ($pemilik === $user->id) {
            printf('%s sudah ada di akun %s.%s', $emailBaru, $user->email, PHP_EOL);

            return 0;
        }

        if ($pemilik !== null) {
            return $this->gagal("{$emailBaru} sudah dimiliki akun lain.");
        }

        $daftar->tambah($user->id, $emailBaru);
        $this->riwayatAkun?->catat(RiwayatAkun::TAMBAH_EMAIL, null, $user->id, $this->lingkup, $emailBaru, '', Perangkat::terminal());
        printf('%s ditambahkan ke akun %s dan bisa dipakai untuk masuk.%s', $emailBaru, $user->email, PHP_EOL);

        return 0;
    }

    /**
     * Menggabungkan akun <email-ditutup> ke akun <email-dipertahankan>, untuk admin server. Berbeda dari halaman
     * Pengaturan & Privasi, perintah ini juga bisa menggabungkan akun admin super. Tidak bisa dibatalkan, jadi selalu
     * meminta konfirmasi (di luar terminal, tambahkan --ya).
     */
    private function gabungAkun(string $emailA, string $emailB, bool $ya): int
    {
        $pemakaian = 'Pemakaian: dapur-user gabung-akun <email-dipertahankan> <email-ditutup> [--ya]';
        $a         = $emailA !== '' ? $this->user->cariEmail($emailA) : null;
        $b         = $emailB !== '' ? $this->user->cariEmail($emailB) : null;
        if ($a === null || $b === null) {
            return $this->gagal(($a === null ? 'Akun yang dipertahankan' : 'Akun yang ditutup') . " tidak ditemukan. {$pemakaian}");
        }

        $gabung = $this->gabung ?? new GabungAkun($this->db, $this->user, $this->tabel);
        $alasan = $gabung->alasanDitolak($a, $b, false);
        if ($alasan !== null) {
            return $this->gagal($alasan === 'Email itu sudah milik akun Anda.' ? 'Kedua email milik akun yang sama.' : $alasan);
        }

        $ringkasan = $gabung->ringkasan($a, $b);
        printf('Akun %s (%s) akan digabungkan ke akun %s (%s):%s', $b->email, $b->nama, $a->email, $a->nama, PHP_EOL);
        printf('  email yang pindah: %s%s', implode(', ', $ringkasan['email'] ?: [$b->email]), PHP_EOL);
        foreach ($ringkasan['akses'] as $x) {
            printf(
                "  akses '%s': %s%s%s",
                $x['lingkup'],
                DaftarUser::label($x['peranAkhir']),
                $x['peranA'] === null || $x['peranA'] === $x['peranB'] ? '' : ($x['peranAkhir'] === DaftarUser::PERAN_ADMIN_SUPER
                    ? ' (admin super dipertahankan)'
                    : ' (peran lebih rendah dipakai)'),
                PHP_EOL,
            );
        }
        foreach ($ringkasan['modul'] as $x) {
            echo '  ' . $x . PHP_EOL;
        }
        echo '  nama, kata sandi, dan foto akun tetap milik ' . $a->email . '; akun ' . $b->email . ' ditutup.' . PHP_EOL;

        if (! $ya) {
            if ($this->tanya === null) {
                return $this->gagal('Penggabungan tidak bisa dibatalkan. Tambahkan --ya untuk menjalankannya di luar terminal.');
            }

            $jawaban = strtolower(trim(($this->tanya)('Gabungkan? Ini tidak bisa dibatalkan. [y/N]: ')));
            if (! in_array($jawaban, ['y', 'ya'], true)) {
                echo 'Akun tidak diubah.' . PHP_EOL;

                return 0;
            }
        }

        $gabung->gabung($a, $b);
        $akses = array_column($ringkasan['akses'], 'lingkup');
        $this->catatAkun(
            RiwayatAkun::GABUNG_AKUN,
            $a->id,
            "akun {$b->email} ({$b->nama}) digabungkan" . ($akses === [] ? '' : '; akses: ' . implode(', ', $akses)),
        );
        printf('Akun %s sudah digabungkan ke akun %s.%s', $b->email, $a->email, PHP_EOL);

        return 0;
    }

    private function bantuan(int $kode): int
    {
        echo <<<BANTUAN
            Pemakaian: dapur-user <perintah>

              pasang                          Membuat tabel dan kolom yang belum ada, memperbarui data lama (aman diulang)
              buat-admin <email> [--nama=..]  Membuat admin super (di inti) atau admin website (dengan --website),
                                              atau menjadikan user yang sudah ada admin di lingkup ini
              ganti-sandi <email>             Mengganti kata sandi user
              riwayat <email> [--jumlah=20]   Menampilkan riwayat login user
              daftar-akses [<email>]          Menampilkan user di lingkup ini, atau semua akses satu user
              cabut-akses <email>             Mencabut akses user dari lingkup ini (akun tidak dihapus)
              riwayat-akun [<email>]          Menampilkan perubahan akun di lingkup ini, atau pada satu user
              daftar-email <email>            Menampilkan semua email satu akun
              tambah-email <email> <baru>     Menambahkan email ke akun tanpa tautan konfirmasi
              atur-ulang-dua-langkah <email>  Mematikan verifikasi dua langkah akun yang kehilangan HP dan kode
                                              cadangannya
              gabung-akun <tetap> <tutup>     Menggabungkan akun <tutup> ke akun <tetap> (tidak bisa dibatalkan;
                                              --ya untuk menjalankan tanpa pertanyaan)

            Dengan paket adems/dapur-multiwebsite, tambahkan --website=<domain> untuk website tertentu.

            BANTUAN;

        return $kode;
    }
}
