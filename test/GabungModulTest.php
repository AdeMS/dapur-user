<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Test;

use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\Gabung\DaftarPemindah;
use AdeMS\Dapur\User\Gabung\KonteksGabung;
use AdeMS\Dapur\User\Gabung\PemindahAkun;
use AdeMS\Dapur\User\GabungAkun;
use AdeMS\Dapur\User\User;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/BantuanUji.php';

/** Kait gabung akun untuk modul lain: pemindah data, kolom pelaku, dan penolakan bila ada data yang akan hilang. */
final class GabungModulTest extends TestCase
{
    private Adapter $db;
    private DaftarUser $daftar;
    private User $a;
    private User $b;

    protected function setUp(): void
    {
        $this->db = DatabaseUji::baru();
        $this->db->query('PRAGMA foreign_keys = ON', Adapter::QUERY_MODE_EXECUTE);
        $this->db->query('CREATE TABLE catatan (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES user (id) ON DELETE CASCADE, oleh INTEGER NULL REFERENCES user (id) ON DELETE SET NULL)', Adapter::QUERY_MODE_EXECUTE);
        $this->daftar = new DaftarUser($this->db);
        $this->a      = $this->daftar->cariId($this->daftar->buat('a@contoh.com', 'A', 'kata-sandi-panjang-a'));
        $this->b      = $this->daftar->cariId($this->daftar->buat('b@contoh.com', 'B', 'kata-sandi-panjang-b'));
    }

    private function catatan(int $user, ?int $oleh): void
    {
        $this->db->query('INSERT INTO catatan (user_id, oleh) VALUES (?, ?)', [$user, $oleh]);
    }

    /** @return list<array<string, mixed>> */
    private function isi(): array
    {
        return array_values($this->db->query('SELECT user_id, oleh FROM catatan ORDER BY id', [])->toArray());
    }

    public function testDitolakBilaDataModulAkanHilang(): void
    {
        $this->catatan($this->b->id, null);
        $gabung = new GabungAkun($this->db, $this->daftar, pemindah: []);

        self::assertStringContainsString('catatan', (string) $gabung->alasanDitolak($this->a, $this->b, false));
        self::assertNull($gabung->alasanDitolak($this->a, $this->b, false, false), 'Tanpa memeriksa modul.');
        try {
            $gabung->gabung($this->a, $this->b);
            self::fail('Seharusnya ditolak.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('catatan', $e->getMessage());
        }
        self::assertNotNull($this->daftar->cariId($this->b->id), 'Tidak ada yang berubah.');
        self::assertSame($this->b->id, $this->daftar->cariEmail('b@contoh.com')?->id);
        self::assertCount(1, $this->isi());
    }

    public function testKolomPelakuDiganti(): void
    {
        $this->catatan($this->a->id, $this->b->id);
        $gabung = new GabungAkun($this->db, $this->daftar, pemindah: []);

        self::assertNull($gabung->alasanDitolak($this->a, $this->b, false));
        $gabung->gabung($this->a, $this->b);
        self::assertSame([['user_id' => $this->a->id, 'oleh' => $this->a->id]], $this->isi());
    }

    public function testPemindahModul(): void
    {
        $this->catatan($this->b->id, null);
        $gabung = new GabungAkun($this->db, $this->daftar, pemindah: [new PemindahCatatan(), new PemindahTanpaTabel()]);

        self::assertNull($gabung->alasanDitolak($this->a, $this->b, false));
        self::assertSame(['1 catatan'], $gabung->ringkasan($this->a, $this->b)['modul']);
        $gabung->gabung($this->a, $this->b);
        self::assertSame([['user_id' => $this->a->id, 'oleh' => null]], $this->isi());
        self::assertNull($this->daftar->cariId($this->b->id));
    }

    public function testPembatalanDiLuarDatabase(): void
    {
        $this->catatan($this->b->id, null);
        $pemindah = new PemindahCatatan(gagal: true);
        try {
            (new GabungAkun($this->db, $this->daftar, pemindah: [$pemindah]))->gabung($this->a, $this->b);
            self::fail('Seharusnya gagal.');
        } catch (\RuntimeException) {
        }
        self::assertSame(['kedua', 'pertama'], $pemindah->dibatalkan, 'Dari yang terakhir.');
        self::assertSame($this->b->id, (int) $this->isi()[0]['user_id']);
    }

    public function testDaftarDariComposer(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'dapur-installed-');
        file_put_contents($file, json_encode(['packages' => [
            ['name' => 'contoh/a', 'extra' => ['dapur' => ['gabung' => [PemindahCatatan::class, 'Tidak\\Ada', self::class]]]],
            ['name' => 'contoh/b'],
            ['name' => 'contoh/c', 'extra' => ['dapur' => ['gabung' => 'bukan daftar']]],
        ]]));
        try {
            self::assertSame([PemindahCatatan::class], array_map(get_class(...), DaftarPemindah::dariComposer($file)));
        } finally {
            unlink($file);
        }
    }
}

final class PemindahCatatan implements PemindahAkun
{
    /** @var list<string> */
    public array $dibatalkan = [];

    public function __construct(private readonly bool $gagal = false)
    {
    }

    public function nama(): string
    {
        return 'Catatan';
    }

    public function tabel(): array
    {
        return ['catatan'];
    }

    public function alasanDitolak(KonteksGabung $k): ?string
    {
        return null;
    }

    public function ringkasan(KonteksGabung $k): array
    {
        return [$k->jumlah('catatan', 'user_id', $k->b->id) . ' catatan'];
    }

    public function pindah(KonteksGabung $k): void
    {
        $k->ganti('catatan', 'user_id');
        if ($this->gagal) {
            $k->bilaBatal(function (): void {
                $this->dibatalkan[] = 'pertama';
            });
            $k->bilaBatal(function (): void {
                $this->dibatalkan[] = 'kedua';
            });
            throw new \RuntimeException('gagal');
        }
    }
}

/** Tabelnya tidak ada di database ini, jadi tidak pernah dipanggil. */
final class PemindahTanpaTabel implements PemindahAkun
{
    public function nama(): string
    {
        return 'Lain';
    }

    public function tabel(): array
    {
        return ['tidak_ada'];
    }

    public function alasanDitolak(KonteksGabung $k): ?string
    {
        throw new \LogicException();
    }

    public function ringkasan(KonteksGabung $k): array
    {
        throw new \LogicException();
    }

    public function pindah(KonteksGabung $k): void
    {
        throw new \LogicException();
    }
}
