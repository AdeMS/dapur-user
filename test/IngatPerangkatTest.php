<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Test;

use AdeMS\Dapur\User\Autentikasi;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\Handler\MasukHandler;
use AdeMS\Dapur\User\PembatasPercobaan;
use AdeMS\Dapur\User\Handler\KeluarHandler;
use AdeMS\Dapur\User\IngatPerangkat;
use AdeMS\Dapur\User\Middleware\WajibMasukMiddleware;
use AdeMS\Dapur\User\Pintu;
use AdeMS\Dapur\User\RiwayatMasuk;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\User;
use AdeMS\Dapur\User\TokenCsrf;
use Laminas\Db\Adapter\Adapter;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require_once __DIR__ . '/BantuanUji.php';

/** "Ingat saya": cookie perangkat diingat, pemulihan login, pencurian, kedaluwarsa, dan keluar. */
final class IngatPerangkatTest extends TestCase
{
    private Adapter $db;
    private DaftarUser $daftar;
    private IngatPerangkat $ingat;
    private RiwayatMasuk $riwayat;
    private int $id;

    protected function setUp(): void
    {
        $this->db      = DatabaseUji::baru();
        $this->daftar  = new DaftarUser($this->db);
        $this->ingat   = new IngatPerangkat($this->db);
        $this->riwayat = new RiwayatMasuk($this->db);
        $this->id      = $this->daftar->buat('ade@contoh.com', 'Ade', 'kata-sandi-yang-panjang');
        $this->daftar->tambahAkses($this->id, 'dashboard');
    }

    private function user(): User
    {
        return $this->daftar->cariId($this->id) ?? throw new \RuntimeException('user hilang');
    }

    /** @return array{curiga: int}|array<string, mixed>|null */
    private function pulihkan(string $nilai, string $lingkup = 'dashboard'): ?array
    {
        return $this->ingat->pulihkan($nilai, $lingkup, $this->daftar->cariId(...), '10.0.0.2', 'Mozilla/5.0 Firefox/150.0');
    }

    public function testCookieDiputarDanRahasiaLamaHanyaBerlakuSebentar(): void
    {
        self::assertTrue($this->ingat->tersedia());
        $baru = $this->ingat->buat($this->user(), 'dashboard', 'ade@contoh.com', '10.0.0.1', 'Mozilla/5.0 Firefox/150.0');
        self::assertMatchesRegularExpression('/^[0-9A-Za-z]{24}\.[0-9A-Za-z]{43}$/', $baru['nilai']);
        self::assertSame(IngatPerangkat::HARI_DIAM * 86400, $baru['umur']);
        // Rahasia tidak disimpan apa adanya.
        $baris = $this->db->query('SELECT hash FROM user_ingat', Adapter::QUERY_MODE_EXECUTE)->current();
        self::assertStringNotContainsString(explode('.', $baru['nilai'])[1], (string) $baris['hash']);

        // Website lain tidak menerima cookie ini.
        self::assertNull($this->pulihkan($baru['nilai'], 'toko.contoh.com'));

        $satu = $this->pulihkan($baru['nilai']);
        self::assertSame($this->id, $satu['user_id'] ?? null);
        self::assertSame('ade@contoh.com', $satu['email']);
        self::assertNotSame($baru['nilai'], $satu['nilai']);
        self::assertSame($baru['pemilih'], $satu['pemilih']);

        // Permintaan lain yang masih membawa rahasia lama (berjalan bersamaan) diterima tanpa cookie baru.
        $bersamaan = $this->pulihkan($baru['nilai']);
        self::assertSame($this->id, $bersamaan['user_id'] ?? null);
        self::assertNull($bersamaan['nilai']);

        // Sesudah masa grasi, rahasia lama = cookie curian: semua perangkat akun dilupakan.
        $this->db->query("UPDATE user_ingat SET diganti_pada = '2000-01-01 00:00:00'", Adapter::QUERY_MODE_EXECUTE);
        $lain = $this->ingat->buat($this->user(), 'dashboard', 'ade@contoh.com', '10.0.0.9', 'HP');
        self::assertSame(['curiga' => $this->id], $this->pulihkan($baru['nilai']));
        self::assertNull($this->pulihkan((string) $satu['nilai']));
        self::assertNull($this->pulihkan($lain['nilai']));
        self::assertSame([], $this->ingat->daftar($this->user()));

        self::assertNull($this->pulihkan('bukan-cookie'));
    }

    public function testKedaluwarsaDanKataSandiBaru(): void
    {
        $a = $this->ingat->buat($this->user(), 'dashboard', 'ade@contoh.com', '', '');
        $b = $this->ingat->buat($this->user(), 'dashboard', 'ade@contoh.com', '', '');
        $c = $this->ingat->buat($this->user(), 'dashboard', 'ade@contoh.com', '', '');
        self::assertCount(3, $this->ingat->daftar($this->user()));

        // Tidak dipakai lebih dari 7 hari.
        $this->db->query("UPDATE user_ingat SET dipakai_pada = ? WHERE pemilih = ?", [gmdate('Y-m-d H:i:s', time() - 8 * 86400), $a['pemilih']]);
        self::assertNull($this->pulihkan($a['nilai']));
        // Melewati batas mutlak 30 hari walaupun baru dipakai.
        $this->db->query("UPDATE user_ingat SET kedaluwarsa = ? WHERE pemilih = ?", [gmdate('Y-m-d H:i:s', time() - 60), $b['pemilih']]);
        self::assertNull($this->pulihkan($b['nilai']));
        self::assertCount(1, $this->ingat->daftar($this->user()));

        // Kata sandi diganti: perangkat diingat tidak berlaku lagi.
        $this->daftar->gantiSandi($this->id, 'kata-sandi-baru-yang-panjang');
        self::assertSame([], $this->ingat->daftar($this->user()));
        self::assertNull($this->pulihkan($c['nilai']));

        // Akun nonaktif.
        $d = $this->ingat->buat($this->user(), 'dashboard', 'ade@contoh.com', '', '');
        $this->daftar->aturAktif($this->id, false);
        self::assertNull($this->pulihkan($d['nilai']));
    }

    public function testMiddlewareMemulihkanLoginDanKeluarMelupakan(): void
    {
        $baru = $this->ingat->buat($this->user(), 'dashboard', 'ade@contoh.com', '', '');
        $sesi = new SesiLarik();

        $jawab = $this->proses($sesi, $baru['nilai']);
        self::assertSame(200, $jawab->getStatusCode());
        self::assertSame($this->id, $sesi->ambil(WajibMasukMiddleware::SESI_USER));
        self::assertSame($baru['pemilih'], $sesi->ambil(WajibMasukMiddleware::SESI_INGAT));
        self::assertSame(1, $sesi->gantiId);
        $cookie = $jawab->getHeaderLine('Set-Cookie');
        self::assertMatchesRegularExpression('/^dapur_ingat=[0-9A-Za-z]{24}\.[0-9A-Za-z]{43}; Path=\/; Max-Age=604800; .*; Secure; HttpOnly; SameSite=Lax$/', $cookie);
        self::assertSame(RiwayatMasuk::MASUK_INGAT, $this->riwayat->untukUser($this->id, 1)[0]['peristiwa']);

        // Perangkat dilupakan dari perangkat lain: session yang dipulihkan dari perangkat ini ikut berakhir.
        $this->ingat->lupakanSemua($this->id);
        $jawab = $this->proses($sesi, null);
        self::assertSame(302, $jawab->getStatusCode());
        self::assertNull($sesi->ambil(WajibMasukMiddleware::SESI_USER));

        // Cookie yang tidak berlaku dihapus dari browser.
        $sesi  = new SesiLarik();
        $jawab = $this->proses($sesi, preg_replace('/^dapur_ingat=([^;]+);.*$/', '$1', $cookie));
        self::assertSame(302, $jawab->getStatusCode());
        self::assertStringStartsWith('dapur_ingat=hapus; Path=/; Max-Age=0', $jawab->getHeaderLine('Set-Cookie'));

        // Keluar melupakan perangkat ini dan menghapus cookie.
        $lagi = $this->ingat->buat($this->user(), 'dashboard', 'ade@contoh.com', '', '');
        $sesi = new SesiLarik();
        $sesi->simpan(WajibMasukMiddleware::SESI_INGAT, $lagi['pemilih']);
        $csrf = (new TokenCsrf($sesi))->token();
        $keluar = (new KeluarHandler(new Pintu('dashboard', '/', 3600), $this->riwayat, $this->ingat))->handle(
            (new ServerRequest([], [], 'https://dapur.contoh.com/keluar', 'POST'))
                ->withCookieParams([IngatPerangkat::NAMA_COOKIE => $lagi['nilai']])
                ->withParsedBody([TokenCsrf::FIELD => $csrf])
                ->withAttribute(Sesi::class, $sesi)
                ->withAttribute(User::class, $this->user()),
        );
        self::assertStringStartsWith('dapur_ingat=hapus', $keluar->getHeaderLine('Set-Cookie'));
        self::assertNull($this->pulihkan($lagi['nilai']));
    }

    public function testCentangIngatSayaDiHalamanMasuk(): void
    {
        $masuk = new MasukHandler(
            new Autentikasi($this->daftar, new PembatasPercobaan($this->db), $this->riwayat),
            $renderer = new RendererUji(),
            new Pintu('dashboard', '/', 3600),
            null,
            $this->ingat,
        );
        $kirim = function (array $isi) use ($masuk): array {
            $sesi = new SesiLarik();
            $isi += ['email' => 'ade@contoh.com', 'kata_sandi' => 'kata-sandi-yang-panjang', TokenCsrf::FIELD => (new TokenCsrf($sesi))->token()];

            return [$masuk->handle((new ServerRequest([], [], 'https://dapur.contoh.com/masuk', 'POST'))->withParsedBody($isi)->withAttribute(Sesi::class, $sesi)), $sesi];
        };

        // Kotak tampil sesudah tabelnya dipasang.
        $masuk->handle((new ServerRequest([], [], 'https://dapur.contoh.com/masuk', 'GET'))->withAttribute(Sesi::class, new SesiLarik()));
        self::assertTrue($renderer->data['bisaIngat']);

        [$tanpa] = $kirim([]);
        self::assertSame(302, $tanpa->getStatusCode());
        self::assertSame('', $tanpa->getHeaderLine('Set-Cookie'));

        [$dengan, $sesi] = $kirim(['ingat' => '1']);
        self::assertStringStartsWith('dapur_ingat=', $dengan->getHeaderLine('Set-Cookie'));
        self::assertIsString($sesi->ambil(WajibMasukMiddleware::SESI_INGAT));
        self::assertCount(1, $this->ingat->daftar($this->user()));

        // Sandi salah: centang tetap terisi di form.
        [$salah] = $kirim(['ingat' => '1', 'kata_sandi' => 'salah']);
        self::assertSame(401, $salah->getStatusCode());
        self::assertTrue($renderer->data['ingat']);
        self::assertCount(1, $this->ingat->daftar($this->user()));
    }

    private function proses(SesiLarik $sesi, ?string $cookie): ResponseInterface
    {
        $middleware = new WajibMasukMiddleware($this->daftar, new Pintu('dashboard', '/', 3600), $this->ingat, $this->riwayat);
        $request    = (new ServerRequest([], [], 'https://dapur.contoh.com/', 'GET'))->withAttribute(Sesi::class, $sesi);

        return $middleware->process(
            $cookie === null ? $request : $request->withCookieParams([IngatPerangkat::NAMA_COOKIE => $cookie]),
            new class implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new EmptyResponse(200);
                }
            },
        );
    }
}
