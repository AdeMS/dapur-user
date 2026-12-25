<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\ResultSet\ResultSetInterface;

/**
 * Pengaturan kecil milik masing-masing user, disimpan sebagai pasangan kunci dan nilai teks (paling panjang
 * 255 byte), misalnya waktu terakhir user membuka halaman Pesan Error di dashboard.
 *
 * Kunci sebaiknya diawali nama modul, misalnya 'dashboard.error_dibaca.contoh.com', agar tidak bertabrakan.
 */
final class PengaturanUser
{
    /** Pilihan format jam akun: '24' atau '12' (berlaku di semua website; dipakai helper tanggal() inti). */
    public const FORMAT_JAM = 'user.format_jam';
    /**
     * Privasi (2.18): '1' = nama dan foto user boleh dilihat orang lain yang berbagi hal yang sama dengannya (mis. sesama
     * penerima satu label di Uang AdeMS). Tanpa nilai = tidak terlihat.
     */
    public const TAMPIL_KE_SESAMA = 'user.tampil_ke_sesama';

    private const PANJANG_KUNCI = 190;
    private const PANJANG_NILAI = 255;

    private readonly string $tabel;

    public function __construct(
        private readonly Adapter $db,
        NamaTabel $tabel = new NamaTabel(),
    ) {
        $this->tabel = $db->getPlatform()->quoteIdentifier($tabel->pengaturan());
    }

    public function ambil(int $userId, string $kunci): ?string
    {
        $hasil = $this->db->query("SELECT nilai FROM {$this->tabel} WHERE user_id = ? AND kunci = ?", [$userId, self::kunci($kunci)]);
        $baris = $hasil instanceof ResultSetInterface ? array_values($hasil->toArray()) : [];

        return $baris === [] ? null : (string) $baris[0]['nilai'];
    }

    public function simpan(int $userId, string $kunci, string $nilai): void
    {
        $kunci = self::kunci($kunci);
        $nilai = substr($nilai, 0, self::PANJANG_NILAI);

        // Hapus lalu tulis ulang: berjalan sama di MySQL/MariaDB dan SQLite.
        $this->db->getDriver()->getConnection()->beginTransaction();
        try {
            $this->db->query("DELETE FROM {$this->tabel} WHERE user_id = ? AND kunci = ?", [$userId, $kunci]);
            $this->db->query("INSERT INTO {$this->tabel} (user_id, kunci, nilai) VALUES (?, ?, ?)", [$userId, $kunci, $nilai]);
            $this->db->getDriver()->getConnection()->commit();
        } catch (\Throwable $e) {
            $this->db->getDriver()->getConnection()->rollback();

            throw $e;
        }
    }

    /**
     * Dari daftar user ini, siapa yang bersedia terlihat oleh sesamanya (TAMPIL_KE_SESAMA). Dipakai modul yang
     * menampilkan "juga dibagikan kepada ...": yang tidak bersedia hanya dihitung, tidak disebut namanya.
     *
     * @param list<int> $userId
     * @return list<int>
     */
    public function bersediaTerlihat(array $userId): array
    {
        $userId = array_values(array_unique(array_map('intval', $userId)));
        if ($userId === []) {
            return [];
        }
        try {
            $hasil = $this->db->query(
                "SELECT user_id FROM {$this->tabel} WHERE kunci = ? AND nilai = ? AND user_id IN (" . implode(', ', array_fill(0, count($userId), '?')) . ')',
                [self::TAMPIL_KE_SESAMA, '1', ...$userId],
            );
        } catch (\Throwable) {
            return [];
        }
        $baris = $hasil instanceof ResultSetInterface ? $hasil->toArray() : [];

        return array_map(static fn (array $b): int => (int) $b['user_id'], array_values($baris));
    }

    public function hapus(int $userId, string $kunci): void
    {
        $this->db->query("DELETE FROM {$this->tabel} WHERE user_id = ? AND kunci = ?", [$userId, self::kunci($kunci)]);
    }

    /** Apakah tabel pengaturan sudah ada (setelah memperbarui dari 1.x, baru ada sesudah perintah pasang). */
    public function tersedia(): bool
    {
        try {
            $this->db->query("SELECT 1 FROM {$this->tabel} WHERE 1 = 0", Adapter::QUERY_MODE_EXECUTE);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function kunci(string $kunci): string
    {
        return substr($kunci, 0, self::PANJANG_KUNCI);
    }
}
