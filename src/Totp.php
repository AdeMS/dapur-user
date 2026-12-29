<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User;

/**
 * Kode enam angka dari aplikasi autentikator (TOTP, RFC 6238).
 *
 * Website dan aplikasi di HP menyimpan satu rahasia yang sama. Dari rahasia itu dan jam saat ini keduanya menghitung
 * kode yang berganti tiap 30 detik: HMAC-SHA1 atas nomor selang waktu, lalu enam angka diambil dari hasilnya (RFC 4226).
 * Rahasia ditulis dalam Base32 karena begitulah aplikasi autentikator membacanya.
 *
 * Kelas ini hanya berhitung; penyimpanan rahasia dan pencegahan kode dipakai ulang ada di DuaLangkah.
 */
final class Totp
{
    public const ANGKA      = 6;
    public const SELANG     = 30;
    /** Selang sebelum dan sesudah yang masih diterima, untuk jam HP yang sedikit meleset. */
    public const KELONGGARAN = 1;

    private const ABJAD = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Rahasia baru: 20 byte acak (160 bit, ukuran yang disarankan RFC 4226), ditulis 32 huruf Base32. */
    public static function rahasiaBaru(): string
    {
        return self::base32(random_bytes(20));
    }

    /** Nomor selang waktu untuk satu saat (detik Unix). */
    public static function langkah(?int $waktu = null): int
    {
        return intdiv($waktu ?? time(), self::SELANG);
    }

    /** Kode untuk satu selang waktu, atau null bila rahasianya bukan Base32 yang sah. */
    public static function kode(string $rahasia, int $langkah): ?string
    {
        $kunci = self::dariBase32($rahasia);
        if ($kunci === null || $langkah < 0) {
            return null;
        }

        $hash  = hash_hmac('sha1', pack('J', $langkah), $kunci, true);
        $geser = ord($hash[19]) & 0x0f;
        $nilai = ((ord($hash[$geser]) & 0x7f) << 24)
            | (ord($hash[$geser + 1]) << 16)
            | (ord($hash[$geser + 2]) << 8)
            | ord($hash[$geser + 3]);

        return str_pad((string) ($nilai % 10 ** self::ANGKA), self::ANGKA, '0', STR_PAD_LEFT);
    }

    /**
     * Mencocokkan kode yang diketik dengan selang sekarang dan tetangganya.
     *
     * @param int $sesudah hanya selang yang lebih besar dari ini yang diterima, supaya kode yang sudah dipakai tidak
     *                     bisa dipakai lagi
     * @return int|null nomor selang yang cocok, atau null
     */
    public static function cocok(string $rahasia, string $kode, ?int $waktu = null, int $sesudah = -1): ?int
    {
        $kode = self::rapikan($kode);
        if (strlen($kode) !== self::ANGKA) {
            return null;
        }

        $kini  = self::langkah($waktu);
        $cocok = null;
        // Semua selang dihitung, tidak berhenti di yang pertama cocok, supaya lama hitungan tidak membocorkan apa pun.
        for ($l = $kini - self::KELONGGARAN; $l <= $kini + self::KELONGGARAN; $l++) {
            $benar = self::kode($rahasia, $l);
            if ($benar !== null && hash_equals($benar, $kode) && $l > $sesudah && $cocok === null) {
                $cocok = $l;
            }
        }

        return $cocok;
    }

    /** Membuang spasi dan tanda hubung yang sering ikut terketik ("123 456"). */
    public static function rapikan(string $kode): string
    {
        return preg_replace('/[\s-]+/', '', $kode) ?? '';
    }

    /**
     * Alamat otpauth:// yang dibaca aplikasi autentikator dari kode QR.
     *
     * @param string $akun     yang tampil di aplikasi, biasanya email
     * @param string $penerbit nama website
     */
    public static function alamat(string $rahasia, string $akun, string $penerbit): string
    {
        $penerbit = trim(str_replace(':', ' ', $penerbit));
        $akun     = trim(str_replace(':', ' ', $akun));

        return 'otpauth://totp/' . rawurlencode($penerbit . ':' . $akun)
            . '?secret=' . $rahasia
            . '&issuer=' . rawurlencode($penerbit)
            . '&algorithm=SHA1&digits=' . self::ANGKA . '&period=' . self::SELANG;
    }

    /** Rahasia dipenggal empat-empat supaya mudah diketik dengan tangan. */
    public static function tampil(string $rahasia): string
    {
        return trim(chunk_split($rahasia, 4, ' '));
    }

    public static function base32(string $biner): string
    {
        $bit = '';
        foreach (str_split($biner) as $byte) {
            $bit .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $hasil = '';
        foreach (str_split($bit, 5) as $lima) {
            $hasil .= self::ABJAD[(int) bindec(str_pad($lima, 5, '0'))];
        }

        return $hasil;
    }

    /** @return string|null isi biner, atau null bila ada huruf di luar abjad Base32 */
    public static function dariBase32(string $teks): ?string
    {
        $teks = strtoupper(rtrim(preg_replace('/\s+/', '', $teks) ?? '', '='));
        if ($teks === '' || strspn($teks, self::ABJAD) !== strlen($teks)) {
            return null;
        }

        $bit = '';
        foreach (str_split($teks) as $huruf) {
            $bit .= str_pad(decbin((int) strpos(self::ABJAD, $huruf)), 5, '0', STR_PAD_LEFT);
        }

        $hasil = '';
        foreach (str_split($bit, 8) as $delapan) {
            if (strlen($delapan) === 8) {
                $hasil .= chr((int) bindec($delapan));
            }
        }

        return $hasil;
    }
}
