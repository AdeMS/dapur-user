<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User;

use AdeMS\Dapur\Database\Periksa\FolderData;
use AdeMS\Dapur\Database\Periksa\Hasil;
use AdeMS\Dapur\Database\Periksa\KonteksPeriksa;
use AdeMS\Dapur\Database\Periksa\Pemeriksaan;
use Throwable;

/**
 * Pemeriksaan User untuk `php dapur periksa` (adems/dapur-database 1.3): sudah ada admin super, foto profil bisa
 * diproses (GD dengan WebP) dan disimpan, dan sumber saran kota (bila diatur) bisa dibaca. Tidak menampilkan nama atau
 * email pemakai. Hanya membaca.
 */
final class PemeriksaanUser implements Pemeriksaan
{
    public const BAGIAN = 'User';

    public function periksa(KonteksPeriksa $k): iterable
    {
        $c = $k->container;
        if ($c === null || ! $c->has(DaftarUser::class)) {
            return;
        }

        try {
            $super = $c->get(DaftarUser::class)->jumlahAdminSuper();
            yield $super > 0
                ? Hasil::ok(self::BAGIAN, "{$super} admin super")
                : Hasil::gagal(self::BAGIAN, 'Belum ada admin super; dashboard utama belum bisa dimasuki siapa pun.', 'php vendor/bin/dapur-user buat-admin <email>');
        } catch (Throwable) {
            // Tabel belum dipasang: sudah dilaporkan pemeriksaan database (`php dapur pasang`).
        }

        // Foto profil: disimpan paket lain (mis. adems/dapur-berkas, diperiksa di sana) atau di folder foto bawaan.
        $foto = PabrikLayanan::penyimpanFoto($c);
        if (! FotoUser::didukung()) {
            yield Hasil::peringatan(self::BAGIAN, 'Ekstensi PHP gd (dengan WebP) atau fileinfo tidak ada; foto profil tidak bisa diunggah.', 'pasang ekstensi gd dan fileinfo untuk PHP web server');
        } elseif ($foto instanceof FotoUser) {
            yield FolderData::periksa($k, self::BAGIAN, $foto->folder, false, 'foto profil');
        }
        if (! function_exists('exif_read_data')) {
            yield Hasil::peringatan(self::BAGIAN, 'Ekstensi PHP exif tidak ada; foto dari kamera HP bisa tampil miring.', 'pasang ekstensi exif untuk PHP web server');
        }

        // Saran kota untuk isian Lokasi (pilihan).
        try {
            $lokasi = PabrikLayanan::sumberLokasi($c);
        } catch (Throwable $e) {
            yield Hasil::gagal(self::BAGIAN, 'Pengaturan saran kota tidak sah: ' . self::satuBaris($e), "periksa 'user' => ['lokasi' => ...]");

            return;
        }
        if ($lokasi !== null) {
            try {
                $lokasi->ambil(0);
                yield Hasil::ok(self::BAGIAN, 'saran kota untuk isian Lokasi bisa dibaca');
            } catch (Throwable $e) {
                yield Hasil::peringatan(
                    self::BAGIAN,
                    'Saran kota tidak bisa dibaca (isian Lokasi tetap teks bebas): ' . self::satuBaris($e),
                    "periksa tabel di 'user' => ['lokasi' => ...] dan hak SELECT akun database",
                );
            }
        }
    }

    private static function satuBaris(Throwable $e): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
    }
}
