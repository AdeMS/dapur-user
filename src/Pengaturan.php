<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User;

use DateTimeZone;
use RuntimeException;
use Throwable;

/** Isi $config['user'] yang sudah diperiksa. */
final class Pengaturan
{
    /** Lama riwayat login disimpan bila tidak diatur. */
    public const RIWAYAT_HARI = 180;

    public readonly NamaTabel $tabel;

    /** Riwayat login yang lebih tua dari sekian hari dihapus otomatis; 0 berarti tidak pernah dihapus. */
    public readonly int $riwayatHari;

    /** Zona waktu untuk menampilkan waktu; database tetap menyimpan UTC. Bawaan: zona waktu PHP. */
    public readonly DateTimeZone $zonaWaktu;

    /**
     * Alamat website untuk tautan di email (undangan, lupa kata sandi), misalnya 'https://contoh.com'. Bila kosong,
     * alamat diambil dari request yang sedang berjalan.
     */
    public readonly ?string $alamatWebsite;

    /** Domain email yang diwajibkan di website ini (kosong: semua email diterima). */
    public readonly BatasanDomain $domainEmail;

    /**
     * Folder foto profil (FotoUser), di luar folder public dan harus bisa ditulis web server. Bawaan
     * data/upload/avatar di folder inti, dipakai bersama semua website karena foto milik akun.
     */
    public readonly string $folderFoto;

    /** Verifikasi dua langkah (2.19): tiap orang memilih sendiri. */
    public const DUA_LANGKAH_PILIHAN = 'pilihan';
    /** Wajib untuk Admin Super dan Admin Website. */
    public const DUA_LANGKAH_ADMIN = 'admin';
    /** Wajib untuk semua akun di website ini. */
    public const DUA_LANGKAH_SEMUA = 'semua';

    /** Kebijakan verifikasi dua langkah di website ini: `'user' => ['dua_langkah' => 'pilihan'|'admin'|'semua']`. */
    public readonly string $duaLangkah;

    /**
     * Kunci 32 byte untuk mengenkripsi rahasia verifikasi dua langkah, dari `'user' => ['kunci_dua_langkah' =>
     * '<base64>']`. Null bila tidak diatur: fiturnya tidak tersedia.
     */
    public readonly ?string $kunciDuaLangkah;

    /**
     * Isi $config['user'] dari konfigurasi lengkap. Awalan tabel bersama `'database' => ['awalan_tabel' => ...]`
     * (sejak 2.5, dipakai semua modul) menang atas `'user' => ['awalan_tabel' => ...]` yang lama.
     *
     * @return array<string, mixed>
     */
    public static function configUser(mixed $config): array
    {
        $config = is_array($config) ? $config : [];
        $user   = is_array($config['user'] ?? null) ? $config['user'] : [];
        if (isset($config['database']['awalan_tabel'])) {
            $user['awalan_tabel'] = $config['database']['awalan_tabel'];
        }

        return $user;
    }

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        $this->tabel = NamaTabel::dariPengaturan($config);

        $hari = $config['riwayat_hari'] ?? self::RIWAYAT_HARI;
        if (! is_int($hari) || $hari < 0) {
            throw new RuntimeException("Pengaturan 'riwayat_hari' user harus bilangan bulat 0 atau lebih.");
        }

        $this->riwayatHari = $hari;
        $this->zonaWaktu   = self::zona($config['zona_waktu'] ?? null);

        $alamat = $config['alamat_website'] ?? null;
        if ($alamat !== null && (! is_string($alamat) || preg_match('#^https?://[a-z0-9.-]+(:\d+)?/?$#i', $alamat) !== 1)) {
            throw new RuntimeException("Pengaturan 'alamat_website' user tidak sah; contoh: 'https://contoh.com'.");
        }

        $this->alamatWebsite = $alamat === null ? null : rtrim($alamat, '/');
        $this->domainEmail   = BatasanDomain::dariPengaturan($config['domain_email'] ?? null);

        $folder = $config['folder_foto'] ?? null;
        if ($folder !== null && (! is_string($folder) || $folder === '')) {
            throw new RuntimeException("Pengaturan 'folder_foto' user harus berupa path folder.");
        }

        $this->folderFoto = $folder === null ? Konteks::folderInti() . '/data/upload/avatar' : rtrim($folder, '/');

        $kebijakan = $config['dua_langkah'] ?? self::DUA_LANGKAH_PILIHAN;
        if (! in_array($kebijakan, [self::DUA_LANGKAH_PILIHAN, self::DUA_LANGKAH_ADMIN, self::DUA_LANGKAH_SEMUA], true)) {
            throw new RuntimeException("Pengaturan 'dua_langkah' user harus 'pilihan', 'admin', atau 'semua'.");
        }
        $this->duaLangkah = $kebijakan;

        $kunci = $config['kunci_dua_langkah'] ?? null;
        if ($kunci === null || $kunci === '') {
            $this->kunciDuaLangkah = null;
        } else {
            $biner = is_string($kunci) ? base64_decode($kunci, true) : false;
            if ($biner === false || strlen($biner) !== 32) {
                throw new RuntimeException("Pengaturan 'kunci_dua_langkah' user harus base64 dari 32 byte acak.");
            }
            $this->kunciDuaLangkah = $biner;
        }
    }

    /** Apakah kebijakan mewajibkan verifikasi dua langkah untuk peran ini. */
    public function wajibDuaLangkah(?string $peran): bool
    {
        return match ($this->duaLangkah) {
            self::DUA_LANGKAH_SEMUA => $peran !== null,
            self::DUA_LANGKAH_ADMIN => DaftarUser::peranAdmin($peran),
            default                 => false,
        };
    }

    private static function zona(mixed $nama): DateTimeZone
    {
        if ($nama === null) {
            return new DateTimeZone(date_default_timezone_get());
        }

        try {
            if (! is_string($nama) || $nama === '') {
                throw new RuntimeException();
            }

            return new DateTimeZone($nama);
        } catch (Throwable) {
            throw new RuntimeException("Pengaturan 'zona_waktu' user tidak sah; contoh: 'Asia/Jakarta'.");
        }
    }
}
