<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Test;

use AdeMS\Dapur\Database\Periksa\Hasil;
use AdeMS\Dapur\Database\Periksa\KonteksPeriksa;
use AdeMS\Dapur\User\DaftarLokasi;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\FotoUser;
use AdeMS\Dapur\User\Konteks;
use AdeMS\Dapur\User\PemeriksaanUser;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/** `php dapur periksa`: admin super, folder foto bawaan, dan sumber saran kota. */
final class PemeriksaanUserTest extends TestCase
{
    /**
     * @param array<string, mixed> $layanan
     * @return array<string, string> uraian => status
     */
    private function periksa(array $layanan, string $folder): array
    {
        $c = new class ($layanan) implements ContainerInterface {
            /** @param array<string, mixed> $l */
            public function __construct(private array $l)
            {
            }

            public function get(string $id): mixed
            {
                return $this->l[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->l[$id]);
            }
        };
        $k = new KonteksPeriksa($folder, null, [], $folder . '/data', (int) filegroup($folder), 'uji', 'uji', [], $c);
        $hasil = [];
        foreach ((new PemeriksaanUser())->periksa($k) as $h) {
            $hasil[$h->uraian] = $h->status;
        }

        return $hasil;
    }

    public function testAdminSuperFotoDanLokasi(): void
    {
        $folder = sys_get_temp_dir() . '/periksa-user-' . bin2hex(random_bytes(4));
        mkdir($folder . '/data/upload', 02770, true);
        try {
            $daftar  = new DaftarUser(DatabaseUji::baru());
            $layanan = ['config' => [], DaftarUser::class => $daftar, FotoUser::class => new FotoUser($folder . '/data/upload/avatar')];

            $hasil = $this->periksa($layanan, $folder);
            self::assertSame(Hasil::GAGAL, $hasil['Belum ada admin super; dashboard utama belum bisa dimasuki siapa pun.']);
            if (FotoUser::didukung()) {
                self::assertSame(Hasil::OK, $hasil['data/upload/avatar/ (foto profil) belum ada; dibuat web server saat dibutuhkan.']);
            }

            $id = $daftar->buat('admin@contoh.test', 'Admin', 'sandi-rahasia-panjang');
            $daftar->tambahAkses($id, Konteks::LINGKUP_UTAMA, DaftarUser::PERAN_ADMIN_SUPER);
            $layanan[DaftarLokasi::class] = new class implements DaftarLokasi {
                public function cari(string $teks, int $jumlah = 5): array
                {
                    return [];
                }

                public function ambil(int $id): ?array
                {
                    throw new RuntimeException('SELECT command denied');
                }
            };
            $hasil = $this->periksa($layanan, $folder);
            self::assertSame(Hasil::OK, $hasil['1 admin super']);
            self::assertSame(Hasil::PERINGATAN, $hasil['Saran kota tidak bisa dibaca (isian Lokasi tetap teks bebas): SELECT command denied']);
            foreach (array_keys($hasil) as $uraian) {
                self::assertStringNotContainsString('admin@contoh.test', $uraian);
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($folder));
        }
    }
}
