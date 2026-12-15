<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Gabung;

use AdeMS\Dapur\User\User;
use Closure;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\ResultSet\ResultSetInterface;

/** Bekal untuk PemindahAkun: kedua akun, database, dan konfigurasi aplikasi. */
final class KonteksGabung
{
    /** @var list<Closure(): void> */
    private array $bilaBatal = [];

    /** @var array<string, bool> */
    private array $ada = [];

    /**
     * @param User $a akun yang dipertahankan
     * @param User $b akun yang ditutup
     * @param array<string, mixed> $config konfigurasi aplikasi ('config' di container)
     */
    public function __construct(
        public readonly Adapter $db,
        public readonly string $awalan,
        public readonly User $a,
        public readonly User $b,
        public readonly array $config = [],
    ) {
    }

    /** Nama tabel berawalan dan sudah diberi tanda kutip, siap ditulis di SQL. */
    public function tabel(string $nama): string
    {
        return $this->db->getPlatform()->quoteIdentifier($this->awalan . $nama);
    }

    /** Apakah tabel (tanpa awalan) ada. Dibaca dari katalog, sehingga aman di tengah transaksi PostgreSQL. */
    public function ada(string $nama): bool
    {
        return $this->ada[$nama] ??= match ($this->db->getPlatform()->getName()) {
            'PostgreSQL' => $this->baris('SELECT to_regclass(?) IS NOT NULL AS ada', [$this->tabel($nama)])[0]['ada'] === true,
            'SQLite'     => $this->baris("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", [$this->awalan . $nama]) !== [],
            default      => $this->baris('SELECT 1 AS ada FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$this->awalan . $nama]) !== [],
        };
    }

    /** Jumlah baris tabel yang kolomnya menunjuk akun ini. */
    public function jumlah(string $nama, string $kolom, int $userId): int
    {
        return (int) $this->baris(
            'SELECT COUNT(*) AS n FROM ' . $this->tabel($nama) . ' WHERE ' . $this->db->getPlatform()->quoteIdentifier($kolom) . ' = ?',
            [$userId],
        )[0]['n'];
    }

    /** Mengganti nomor akun B menjadi A di satu kolom. */
    public function ganti(string $nama, string $kolom): void
    {
        $q = $this->db->getPlatform()->quoteIdentifier($kolom);
        $this->jalankan('UPDATE ' . $this->tabel($nama) . " SET {$q} = ? WHERE {$q} = ?", [$this->a->id, $this->b->id]);
    }

    /**
     * @param list<mixed> $parameter
     * @return list<array<string, mixed>>
     */
    public function baris(string $sql, array $parameter = []): array
    {
        $hasil = $this->db->query($sql, $parameter);

        return $hasil instanceof ResultSetInterface ? array_values($hasil->toArray()) : [];
    }

    /** @param list<mixed> $parameter */
    public function jalankan(string $sql, array $parameter = []): void
    {
        $this->db->query($sql, $parameter);
    }

    /** Mendaftarkan pembatalan perubahan di luar database, dijalankan bila penggabungan gagal. */
    public function bilaBatal(Closure $tugas): void
    {
        $this->bilaBatal[] = $tugas;
    }

    /** Menjalankan semua pembatalan, dari yang terakhir didaftarkan. */
    public function batalkan(): void
    {
        foreach (array_reverse($this->bilaBatal) as $tugas) {
            try {
                $tugas();
            } catch (\Throwable $e) {
                error_log('dapur-user: pembatalan penggabungan akun tidak tuntas: ' . $e->getMessage());
            }
        }
        $this->bilaBatal = [];
    }
}
