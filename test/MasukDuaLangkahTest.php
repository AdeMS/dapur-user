<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Test;

use AdeMS\Dapur\User\Autentikasi;
use AdeMS\Dapur\User\BatasanDomain;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\DuaLangkah;
use AdeMS\Dapur\User\Handler\KodeMasukHandler;
use AdeMS\Dapur\User\Handler\MasukHandler;
use AdeMS\Dapur\User\IngatPerangkat;
use AdeMS\Dapur\User\Middleware\WajibMasukMiddleware;
use AdeMS\Dapur\User\NamaTabel;
use AdeMS\Dapur\User\PembatasPercobaan;
use AdeMS\Dapur\User\Pintu;
use AdeMS\Dapur\User\RiwayatMasuk;
use AdeMS\Dapur\User\TokenCsrf;
use AdeMS\Dapur\User\Totp;
use Laminas\Db\Adapter\Adapter;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

require_once __DIR__ . '/BantuanUji.php';

/** Login dengan verifikasi dua langkah: kata sandi, lalu kode dari aplikasi atau kode cadangan. */
final class MasukDuaLangkahTest extends TestCase
{
    private const SANDI = 'kata-sandi-yang-panjang';

    private Adapter $db;
    private DaftarUser $daftar;
    private DuaLangkah $dua;
    private IngatPerangkat $ingat;
    private Pintu $pintu;
    private SesiLarik $sesi;
    private int $id;
    private string $rahasia;
    /** @var list<string> */
    private array $cadangan;

    protected function setUp(): void
    {
        $this->db     = DatabaseUji::baru();
        $this->daftar = new DaftarUser($this->db);
        $this->dua    = new DuaLangkah($this->db, new NamaTabel(), random_bytes(32));
        $this->ingat  = new IngatPerangkat($this->db);
        $this->pintu  = new Pintu('dashboard', '/');
        $this->sesi   = new SesiLarik();
        $this->id     = $this->daftar->buat('budi@contoh.com', 'Budi', self::SANDI);
        $this->daftar->tambahAkses($this->id, 'dashboard');

        // Diaktifkan dua menit lalu, supaya kode selang sekarang masih bisa dipakai untuk masuk.
        $lalu           = time() - 120;
        $this->rahasia  = Totp::rahasiaBaru();
        $this->cadangan = (array) $this->dua->aktifkan($this->id, $this->rahasia, (string) Totp::kode($this->rahasia, Totp::langkah($lalu)), $lalu);
    }

    private function autentikasi(): Autentikasi
    {
        return new Autentikasi($this->daftar, new PembatasPercobaan($this->db), new RiwayatMasuk($this->db), new BatasanDomain(), $this->dua);
    }

    /** @param array<string, string> $isi */
    private function permintaan(string $jalur, array $isi = [], string $metode = 'POST', string $query = ''): ServerRequest
    {
        parse_str($query, $q);

        return (new ServerRequest(['REMOTE_ADDR' => '10.0.0.1'], [], 'https://contoh.com' . $jalur . ($query !== '' ? '?' . $query : ''), $metode))
            ->withQueryParams($q)
            ->withParsedBody($isi + [TokenCsrf::FIELD => (new TokenCsrf($this->sesi))->token()])
            ->withAttribute(\AdeMS\Dapur\User\Sesi::class, $this->sesi);
    }

    /** @param array<string, string> $tambahan */
    private function sandi(array $tambahan = []): ResponseInterface
    {
        $h = new MasukHandler($this->autentikasi(), new RendererUji(), $this->pintu, null, $this->ingat);

        return $h->handle($this->permintaan('/masuk', ['email' => 'budi@contoh.com', 'kata_sandi' => self::SANDI] + $tambahan));
    }

    private function kode(string $kode, string $cara = ''): ResponseInterface
    {
        $h = new KodeMasukHandler($this->autentikasi(), $this->daftar, $this->dua, new RendererUji(), $this->pintu, $this->ingat);

        return $h->handle($this->permintaan('/masuk/kode', ['kode' => $kode] + ($cara !== '' ? ['cara' => $cara] : [])));
    }

    private function kodeKini(): string
    {
        return (string) Totp::kode($this->rahasia, Totp::langkah());
    }

    /** @return list<string> */
    private function riwayat(): array
    {
        $hasil = [];
        foreach ($this->db->query('SELECT peristiwa FROM user_riwayat_masuk ORDER BY id', Adapter::QUERY_MODE_EXECUTE) as $b) {
            $hasil[] = (string) $b['peristiwa'];
        }

        return $hasil;
    }

    public function testKataSandiBenarBelumDianggapMasuk(): void
    {
        $jawab = $this->sandi();

        self::assertSame(302, $jawab->getStatusCode());
        self::assertSame('/masuk/kode', $jawab->getHeaderLine('Location'));
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_USER));
        self::assertSame($this->id, $this->sesi->ambil(WajibMasukMiddleware::SESI_MENUNGGU)['id']);
        self::assertSame([], $this->riwayat(), '"Masuk" belum dicatat');
        self::assertSame('', $jawab->getHeaderLine('Set-Cookie'));
    }

    public function testKodeBenarMenyelesaikanLogin(): void
    {
        $this->sesi->simpan(WajibMasukMiddleware::SESI_TUJUAN, '/user?cari=a');
        $this->sandi();
        $jawab = $this->kode($this->kodeKini());

        self::assertSame(302, $jawab->getStatusCode());
        self::assertSame('/user?cari=a', $jawab->getHeaderLine('Location'));
        self::assertSame($this->id, $this->sesi->ambil(WajibMasukMiddleware::SESI_USER));
        self::assertTrue($this->sesi->ambil(WajibMasukMiddleware::SESI_DUA_LANGKAH));
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_MENUNGGU));
        self::assertSame([RiwayatMasuk::MASUK], $this->riwayat());
    }

    public function testKodeSalahDitolakDanDibatasi(): void
    {
        $this->sandi();

        $jawab = $this->kode('000000');
        self::assertSame(401, $jawab->getStatusCode());
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_USER));
        self::assertSame([RiwayatMasuk::KODE_SALAH], $this->riwayat());

        for ($i = 1; $i < PembatasPercobaan::BATAS_AKUN_IP; $i++) {
            self::assertSame(401, $this->kode('000000')->getStatusCode());
        }
        // Sesudah batas, kode yang benar pun ditahan, dan percobaannya tidak dicatat lagi.
        self::assertSame(429, $this->kode($this->kodeKini())->getStatusCode());
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_USER));
        self::assertCount(PembatasPercobaan::BATAS_AKUN_IP, $this->riwayat());
    }

    public function testKodeCadanganSekaliPakai(): void
    {
        $this->sandi();
        self::assertSame(302, $this->kode($this->cadangan[0], 'cadangan')->getStatusCode());
        self::assertSame([RiwayatMasuk::MASUK_CADANGAN], $this->riwayat());

        $this->sesi = new SesiLarik();
        $this->sandi();
        self::assertSame(401, $this->kode($this->cadangan[0], 'cadangan')->getStatusCode());
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_USER));
    }

    public function testTanpaKataSandiHalamanKodeTertutup(): void
    {
        $jawab = $this->kode($this->kodeKini());
        self::assertSame(302, $jawab->getStatusCode());
        self::assertSame('/masuk', $jawab->getHeaderLine('Location'));
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_USER));
    }

    public function testTerlaluLamaMulaiLagiDariKataSandi(): void
    {
        $this->sandi();
        $tunggu = $this->sesi->ambil(WajibMasukMiddleware::SESI_MENUNGGU);
        $this->sesi->simpan(WajibMasukMiddleware::SESI_MENUNGGU, ['waktu' => time() - KodeMasukHandler::BATAS_DETIK - 5] + $tunggu);

        $jawab = $this->kode($this->kodeKini());
        self::assertSame('/masuk', $jawab->getHeaderLine('Location'));
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_USER));
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_MENUNGGU));
    }

    public function testIngatSayaBaruDibuatSesudahKodeBenar(): void
    {
        self::assertSame('', $this->sandi(['ingat' => '1'])->getHeaderLine('Set-Cookie'));
        self::assertSame([], $this->ingat->daftar($this->daftar->cariId($this->id)));

        $jawab = $this->kode($this->kodeKini());
        self::assertStringContainsString(IngatPerangkat::NAMA_COOKIE . '=', $jawab->getHeaderLine('Set-Cookie'));
        self::assertCount(1, $this->ingat->daftar($this->daftar->cariId($this->id)));
    }

    public function testAkunTanpaDuaLangkahMasukSepertiBiasa(): void
    {
        $this->dua->matikan($this->id);
        $jawab = $this->sandi();

        self::assertSame('/', $jawab->getHeaderLine('Location'));
        self::assertSame($this->id, $this->sesi->ambil(WajibMasukMiddleware::SESI_USER));
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_DUA_LANGKAH));
        self::assertSame([RiwayatMasuk::MASUK], $this->riwayat());
    }

    public function testMembukaLagiHalamanMasukMembatalkanLangkahKode(): void
    {
        $this->sandi();
        $h = new MasukHandler($this->autentikasi(), new RendererUji(), $this->pintu, null, $this->ingat);
        self::assertSame(200, $h->handle($this->permintaan('/masuk', [], 'GET'))->getStatusCode());
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_MENUNGGU));
    }
}
