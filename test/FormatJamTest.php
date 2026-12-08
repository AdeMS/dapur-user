<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Test;

use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\PabrikLayanan;
use AdeMS\Dapur\User\PengaturanUser;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

require_once __DIR__ . '/BantuanUji.php';

/** Pilihan format jam akun diterapkan ke layanan format jam inti (App\Format\FormatJam) sesudah user masuk. */
final class FormatJamTest extends TestCase
{
    public function testPilihanAkunDiterapkanKeLayananInti(): void
    {
        $db         = DatabaseUji::baru();
        $daftar     = new DaftarUser($db);
        $id         = $daftar->buat('ade@contoh.com', 'Ade', 'kata-sandi-yang-panjang');
        $pengaturan = new PengaturanUser($db);
        $format     = new class {
            public string $format = '24';

            public function atur(?string $f): void
            {
                $this->format = $f ?? $this->format;
            }
        };
        $c = new class (['App\\Format\\FormatJam' => $format, PengaturanUser::class => $pengaturan]) implements ContainerInterface {
            /** @param array<string, object> $isi */
            public function __construct(private array $isi)
            {
            }

            public function get(string $id): mixed
            {
                return $this->isi[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->isi[$id]);
            }
        };

        $terapkan = PabrikLayanan::terapkanFormatJam($c);
        self::assertNotNull($terapkan);
        $user = $daftar->cariId($id);

        $terapkan($user);
        self::assertSame('24', $format->format, 'belum memilih: tetap bawaan');

        $pengaturan->simpan($id, PengaturanUser::FORMAT_JAM, '12');
        $terapkan($user);
        self::assertSame('12', $format->format);

        // Inti tanpa layanan format jam (Dapur < 2.14): tidak ada yang diterapkan.
        self::assertNull(PabrikLayanan::terapkanFormatJam(new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException($id);
            }

            public function has(string $id): bool
            {
                return false;
            }
        }));
    }
}
