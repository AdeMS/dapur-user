<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Gabung;

/**
 * Memindahkan data sebuah modul saat dua akun digabungkan (lihat GabungAkun): data milik akun yang ditutup (B) menjadi
 * milik akun yang dipertahankan (A).
 *
 * Modul mendaftarkan kelasnya di composer.json paketnya, BUKAN di ConfigProvider:
 *
 *     "extra": { "dapur": { "gabung": ["Nama\\Modul\\PemindahModul"] } }
 *
 * Alasannya: akun berlaku untuk semua website, sedangkan modul bisa saja hanya aktif di satu website. Dengan cara ini
 * pemindah tetap berjalan walaupun penggabungan dilakukan dari website atau inti yang tidak memakai modul itu.
 *
 * Kelas dibuat tanpa argumen. Semua method dipanggil hanya bila salah satu tabel() ada di database.
 */
interface PemindahAkun
{
    /** Nama modul untuk ditampilkan, mis. "Berkas". */
    public function nama(): string;

    /** @return list<string> nama tabel (tanpa awalan) yang barisnya dipindahkan oleh kelas ini */
    public function tabel(): array;

    /** Alasan data modul ini tidak bisa dipindah, atau null bila bisa. Dipanggil sebelum ada yang berubah. */
    public function alasanDitolak(KonteksGabung $k): ?string;

    /** @return list<string> kalimat singkat tentang yang akan pindah, untuk konfirmasi; kosong bila tidak ada */
    public function ringkasan(KonteksGabung $k): array;

    /**
     * Memindahkan data. Dijalankan di dalam transaksi database, sesudah email dan akses B pindah ke A. Jangan membuka
     * transaksi sendiri. Perubahan di luar database (mis. memindah file) didaftarkan pembatalannya lewat
     * KonteksGabung::bilaBatal().
     */
    public function pindah(KonteksGabung $k): void;
}
