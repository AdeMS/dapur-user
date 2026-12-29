<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Test;

use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\DuaLangkah;
use AdeMS\Dapur\User\NamaTabel;
use AdeMS\Dapur\User\Totp;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/BantuanUji.php';

/** Verifikasi dua langkah: mengaktifkan, mencocokkan kode, kode cadangan, dan mematikan. */
final class DuaLangkahTest extends TestCase
{
    private const WAKTU = 1_800_000_000;

    private Adapter $db;
    private DuaLangkah $dua;
    private int $id;
    private string $kunci;

    protected function setUp(): void
    {
        $this->db    = DatabaseUji::baru();
        $this->kunci = random_bytes(32);
        $this->dua   = new DuaLangkah($this->db, new NamaTabel(), $this->kunci);
        $this->id    = (new DaftarUser($this->db))->buat('budi@contoh.com', 'Budi', 'kata-sandi-yang-panjang');
    }

    private static function kode(string $rahasia, int $waktu = self::WAKTU): string
    {
        return (string) Totp::kode($rahasia, Totp::langkah($waktu));
    }

    public function testTanpaKunciTidakSiap(): void
    {
        $tanpa = new DuaLangkah($this->db);
        self::assertTrue($tanpa->tersedia());
        self::assertFalse($tanpa->siap());
        self::assertFalse($tanpa->aktif($this->id));
        self::assertNull($tanpa->periksa($this->id, '123456'));
        self::assertSame(['aktif' => false, 'sejak' => null, 'cadangan' => 0], $tanpa->status($this->id));

        $this->expectException(\RuntimeException::class);
        $tanpa->buatCadangan($this->id);
    }

    public function testMengaktifkanButuhKodeYangBenar(): void
    {
        $rahasia = Totp::rahasiaBaru();

        self::assertNull($this->dua->aktifkan($this->id, $rahasia, '000000', self::WAKTU));
        self::assertFalse($this->dua->aktif($this->id));

        $cadangan = $this->dua->aktifkan($this->id, $rahasia, self::kode($rahasia), self::WAKTU);
        self::assertIsArray($cadangan);
        self::assertCount(DuaLangkah::JUMLAH_CADANGAN, $cadangan);
        self::assertCount(DuaLangkah::JUMLAH_CADANGAN, array_unique($cadangan));
        foreach ($cadangan as $k) {
            self::assertMatchesRegularExpression('/^[a-z2-9]{4}-[a-z2-9]{4}$/', $k);
        }

        self::assertTrue($this->dua->aktif($this->id));
        self::assertSame([$this->id => true], $this->dua->aktifUntuk([$this->id, 999]));
        $status = $this->dua->status($this->id);
        self::assertTrue($status['aktif']);
        self::assertSame(DuaLangkah::JUMLAH_CADANGAN, $status['cadangan']);
    }

    public function testRahasiaDisimpanTerenkripsi(): void
    {
        $rahasia = Totp::rahasiaBaru();
        $this->dua->aktifkan($this->id, $rahasia, self::kode($rahasia), self::WAKTU);

        $isi = '';
        foreach ($this->db->query('SELECT rahasia FROM user_dua_langkah', []) as $b) {
            $isi = (string) $b['rahasia'];
        }
        self::assertNotSame('', $isi);
        self::assertStringNotContainsString($rahasia, $isi);
        self::assertStringNotContainsString($rahasia, (string) base64_decode($isi, true));

        foreach ($this->db->query('SELECT hash FROM user_kode_cadangan', []) as $b) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $b['hash']);
        }

        // Dengan kunci lain rahasia tidak bisa dibuka, jadi kode yang benar pun ditolak.
        $lain = new DuaLangkah($this->db, new NamaTabel(), random_bytes(32));
        self::assertNull($lain->periksa($this->id, self::kode($rahasia, self::WAKTU + 60), self::WAKTU + 60));
    }

    public function testKodeTidakBisaDipakaiDuaKali(): void
    {
        $rahasia = Totp::rahasiaBaru();
        $this->dua->aktifkan($this->id, $rahasia, self::kode($rahasia), self::WAKTU);

        // Kode yang dipakai saat mengaktifkan tidak berlaku lagi untuk masuk.
        self::assertNull($this->dua->periksa($this->id, self::kode($rahasia), self::WAKTU));

        $nanti = self::WAKTU + 90;
        $kode  = self::kode($rahasia, $nanti);
        self::assertNull($this->dua->periksa($this->id, '000000', $nanti));
        self::assertSame('kode', $this->dua->periksa($this->id, substr($kode, 0, 3) . ' ' . substr($kode, 3), $nanti));
        self::assertNull($this->dua->periksa($this->id, $kode, $nanti), 'kode yang sama ditolak');
        // Kode dari selang sebelumnya juga ditolak sesudah yang lebih baru dipakai.
        self::assertNull($this->dua->periksa($this->id, self::kode($rahasia, $nanti - 30), $nanti));
        self::assertSame('kode', $this->dua->periksa($this->id, self::kode($rahasia, $nanti + 30), $nanti + 30));
    }

    public function testKodeCadanganSekaliPakaiDanBisaDibuatUlang(): void
    {
        $rahasia  = Totp::rahasiaBaru();
        $cadangan = (array) $this->dua->aktifkan($this->id, $rahasia, self::kode($rahasia), self::WAKTU);

        self::assertNull($this->dua->periksa($this->id, 'aaaa-aaaa'));
        self::assertSame('cadangan', $this->dua->periksa($this->id, strtoupper(str_replace('-', ' ', $cadangan[0]))));
        self::assertNull($this->dua->periksa($this->id, $cadangan[0]), 'kode cadangan hanya sekali');
        self::assertSame(DuaLangkah::JUMLAH_CADANGAN - 1, $this->dua->status($this->id)['cadangan']);

        // Kode cadangan milik akun lain tidak berlaku.
        $lain = (new DaftarUser($this->db))->buat('siti@contoh.com', 'Siti', 'kata-sandi-yang-panjang');
        self::assertNull($this->dua->periksa($lain, $cadangan[1]));

        $baru = $this->dua->buatCadangan($this->id);
        self::assertNull($this->dua->periksa($this->id, $cadangan[1]), 'kode lama tidak berlaku');
        self::assertSame('cadangan', $this->dua->periksa($this->id, $baru[0]));
    }

    public function testMematikanMenghapusSemuanya(): void
    {
        $rahasia  = Totp::rahasiaBaru();
        $cadangan = (array) $this->dua->aktifkan($this->id, $rahasia, self::kode($rahasia), self::WAKTU);

        self::assertTrue($this->dua->matikan($this->id));
        self::assertFalse($this->dua->matikan($this->id));
        self::assertFalse($this->dua->aktif($this->id));
        self::assertNull($this->dua->periksa($this->id, $cadangan[0]));
        self::assertNull($this->dua->periksa($this->id, self::kode($rahasia, self::WAKTU + 90), self::WAKTU + 90));
    }

    public function testSebelumPasangTidakTersedia(): void
    {
        $this->db->query('DROP TABLE user_kode_cadangan', Adapter::QUERY_MODE_EXECUTE);
        $dua = new DuaLangkah($this->db, new NamaTabel(), $this->kunci);

        self::assertFalse($dua->tersedia());
        self::assertFalse($dua->siap());
        self::assertFalse($dua->aktif($this->id));
        self::assertSame([], $dua->aktifUntuk([$this->id]));
        self::assertFalse($dua->matikan($this->id));
    }
}
