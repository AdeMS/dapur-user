<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Test;

use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\DuaLangkah;
use AdeMS\Dapur\User\Handler\KelolaUserHandler;
use AdeMS\Dapur\User\Handler\ProfilHandler;
use AdeMS\Dapur\User\IngatPerangkat;
use AdeMS\Dapur\User\Middleware\WajibMasukMiddleware;
use AdeMS\Dapur\User\NamaTabel;
use AdeMS\Dapur\User\PembatasPercobaan;
use AdeMS\Dapur\User\Pengaturan;
use AdeMS\Dapur\User\PenyajiDasar;
use AdeMS\Dapur\User\Perintah;
use AdeMS\Dapur\User\Pintu;
use AdeMS\Dapur\User\RiwayatAkun;
use AdeMS\Dapur\User\RiwayatMasuk;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\TokenCsrf;
use AdeMS\Dapur\User\Totp;
use AdeMS\Dapur\User\User;
use DateTimeZone;
use Laminas\Db\Adapter\Adapter;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require_once __DIR__ . '/BantuanUji.php';

/**
 * Verifikasi dua langkah di luar halaman masuk: tab Keamanan, kebijakan wajib, atur ulang oleh admin super dan
 * terminal, dan pengaturannya.
 */
final class KeamananTest extends TestCase
{
    private const SANDI = 'kata-sandi-yang-panjang';

    private Adapter $db;
    private DaftarUser $daftar;
    private DuaLangkah $dua;
    private IngatPerangkat $ingat;
    private RendererUji $renderer;
    private SesiLarik $sesi;
    private Pintu $pintu;
    private int $id;

    protected function setUp(): void
    {
        $this->db       = DatabaseUji::baru();
        $this->daftar   = new DaftarUser($this->db);
        $this->dua      = new DuaLangkah($this->db, new NamaTabel(), random_bytes(32));
        $this->ingat    = new IngatPerangkat($this->db);
        $this->renderer = new RendererUji();
        $this->sesi     = new SesiLarik();
        $this->pintu    = new Pintu('dashboard', '/');
        $this->id       = $this->daftar->buat('admin@contoh.com', 'Admin', self::SANDI);
        $this->daftar->tambahAkses($this->id, 'dashboard');
    }

    private function user(?int $id = null): User
    {
        return $this->daftar->cariId($id ?? $this->id) ?? throw new \RuntimeException('user hilang');
    }

    /** @param array<string, mixed> $config isi 'user' */
    private function atur(array $config = []): Pengaturan
    {
        return new Pengaturan($config);
    }

    private function pengaturan(?DuaLangkah $dua = null, ?Pengaturan $atur = null): ProfilHandler
    {
        return new ProfilHandler(
            $this->daftar,
            new PembatasPercobaan($this->db),
            new RiwayatMasuk($this->db),
            new PenyajiDasar($this->renderer, $this->pintu),
            $this->pintu,
            new DateTimeZone('Asia/Jakarta'),
            ProfilHandler::TEMPLATE_PENGATURAN,
            new RiwayatAkun($this->db),
            jenis: ProfilHandler::HALAMAN_PENGATURAN,
            ingat: $this->ingat,
            dua: $dua ?? $this->dua,
            atur: $atur,
        );
    }

    /** @param array<string, string> $isi */
    private function post(array $isi, ?DuaLangkah $dua = null): ResponseInterface
    {
        return $this->pengaturan($dua)->handle(
            (new ServerRequest(['REMOTE_ADDR' => '192.0.2.1'], [], 'https://contoh.com/pengaturan', 'POST'))
                ->withParsedBody($isi + [TokenCsrf::FIELD => (new TokenCsrf($this->sesi))->token()])
                ->withAttribute(Sesi::class, $this->sesi)
                ->withAttribute(User::class, $this->user()),
        );
    }

    /** @return array<string, mixed>|null data 'duaLangkah' yang diterima templat */
    private function lihat(?DuaLangkah $dua = null, ?Pengaturan $atur = null, string $peran = DaftarUser::PERAN_ADMIN_SUPER): ?array
    {
        $this->pengaturan($dua, $atur)->handle(
            (new ServerRequest([], [], 'https://contoh.com/pengaturan?tab=keamanan', 'GET'))
                ->withQueryParams(['tab' => 'keamanan'])
                ->withAttribute(Sesi::class, $this->sesi)
                ->withAttribute(WajibMasukMiddleware::ATRIBUT_PERAN, $peran)
                ->withAttribute(User::class, $this->user()),
        );
        self::assertSame('keamanan', $this->renderer->data['tab']);

        return $this->renderer->data['duaLangkah'];
    }

    /** Mengaktifkan lewat halaman, seperti pemakai. @return list<string> kode cadangan yang ditampilkan */
    private function aktifkanLewatHalaman(): array
    {
        self::assertSame(302, $this->post(['aksi' => 'dl_mulai', 'sandi' => self::SANDI])->getStatusCode());
        $baru    = $this->lihat()['baru'];
        $rahasia = str_replace(' ', '', $baru['kunci']);
        self::assertSame(302, $this->post(['aksi' => 'dl_aktifkan', 'kode' => (string) Totp::kode($rahasia, Totp::langkah() - 1)])->getStatusCode());

        return [$rahasia, (array) $this->lihat()['kodeBaru']];
    }

    public function testMengaktifkanDariTabKeamanan(): void
    {
        $awal = $this->lihat();
        self::assertTrue($awal['siap']);
        self::assertFalse($awal['aktif']);
        self::assertNull($awal['baru']);

        self::assertSame(422, $this->post(['aksi' => 'dl_mulai', 'sandi' => 'salah'])->getStatusCode());
        self::assertSame('dl_mulai', $this->renderer->data['galatBagian']);
        self::assertSame('keamanan', $this->renderer->data['tab']);
        self::assertNull($this->sesi->ambil(ProfilHandler::SESI_DL_BARU));

        self::assertSame(302, $this->post(['aksi' => 'dl_mulai', 'sandi' => self::SANDI])->getStatusCode());
        $baru = $this->lihat()['baru'];
        self::assertMatchesRegularExpression('/^([A-Z2-7]{4} ){7}[A-Z2-7]{4}$/', $baru['kunci']);
        self::assertStringContainsString('<svg', (string) $baru['qr']);
        self::assertStringStartsWith('otpauth://totp/', $baru['alamat']);
        self::assertFalse($this->dua->aktif($this->id), 'belum aktif sebelum kode dikonfirmasi');

        self::assertSame(422, $this->post(['aksi' => 'dl_aktifkan', 'kode' => '000000'])->getStatusCode());
        self::assertSame('dl_aktifkan', $this->renderer->data['galatBagian']);

        $rahasia = str_replace(' ', '', $baru['kunci']);
        self::assertSame(302, $this->post(['aksi' => 'dl_aktifkan', 'kode' => (string) Totp::kode($rahasia, Totp::langkah())])->getStatusCode());
        self::assertTrue($this->dua->aktif($this->id));
        self::assertTrue($this->sesi->ambil(WajibMasukMiddleware::SESI_DUA_LANGKAH));
        self::assertNull($this->sesi->ambil(ProfilHandler::SESI_DL_BARU));

        $sesudah = $this->lihat();
        self::assertTrue($sesudah['aktif']);
        self::assertCount(DuaLangkah::JUMLAH_CADANGAN, $sesudah['kodeBaru']);
        self::assertNull($this->lihat()['kodeBaru'], 'kode cadangan hanya tampil sekali');

        $catatan = (new RiwayatAkun($this->db))->untukUser($this->id, 5);
        self::assertSame(RiwayatAkun::DUA_LANGKAH_AKTIF, $catatan[0]['peristiwa']);
    }

    public function testKodeCadanganDibuatUlangDenganKataSandi(): void
    {
        [, $lama] = $this->aktifkanLewatHalaman();

        self::assertSame(422, $this->post(['aksi' => 'dl_cadangan', 'sandi' => 'salah'])->getStatusCode());
        self::assertSame(302, $this->post(['aksi' => 'dl_cadangan', 'sandi' => self::SANDI])->getStatusCode());
        $baru = (array) $this->lihat()['kodeBaru'];
        self::assertCount(DuaLangkah::JUMLAH_CADANGAN, $baru);
        self::assertNull($this->dua->periksa($this->id, $lama[0]));
        self::assertSame('cadangan', $this->dua->periksa($this->id, $baru[0]));
    }

    public function testMematikanButuhKataSandiDanKode(): void
    {
        [, $cadangan] = $this->aktifkanLewatHalaman();
        $this->ingat->buat($this->user(), 'dashboard', 'admin@contoh.com', '', '');

        self::assertSame(422, $this->post(['aksi' => 'dl_matikan', 'sandi' => 'salah', 'kode' => $cadangan[0]])->getStatusCode());
        self::assertSame(422, $this->post(['aksi' => 'dl_matikan', 'sandi' => self::SANDI, 'kode' => '000000'])->getStatusCode());
        self::assertTrue($this->dua->aktif($this->id));

        self::assertSame(302, $this->post(['aksi' => 'dl_matikan', 'sandi' => self::SANDI, 'kode' => $cadangan[0]])->getStatusCode());
        self::assertFalse($this->dua->aktif($this->id));
        self::assertNull($this->sesi->ambil(WajibMasukMiddleware::SESI_DUA_LANGKAH));
        self::assertSame([], $this->ingat->daftar($this->user()), 'perangkat diingat ikut dilupakan');
    }

    public function testTanpaKunciTabMemberiTahuDanAksiDitolak(): void
    {
        $tanpa = new DuaLangkah($this->db);
        self::assertFalse($this->lihat($tanpa)['siap']);
        self::assertSame(503, $this->post(['aksi' => 'dl_mulai', 'sandi' => self::SANDI], $tanpa)->getStatusCode());
    }

    public function testPengaturanKebijakanDanKunci(): void
    {
        $bawaan = $this->atur();
        self::assertSame(Pengaturan::DUA_LANGKAH_PILIHAN, $bawaan->duaLangkah);
        self::assertNull($bawaan->kunciDuaLangkah);
        self::assertFalse($bawaan->wajibDuaLangkah(DaftarUser::PERAN_ADMIN_SUPER));

        $admin = $this->atur(['dua_langkah' => 'admin', 'kunci_dua_langkah' => base64_encode(str_repeat('k', 32))]);
        self::assertSame(32, strlen((string) $admin->kunciDuaLangkah));
        self::assertTrue($admin->wajibDuaLangkah(DaftarUser::PERAN_ADMIN_SUPER));
        self::assertTrue($admin->wajibDuaLangkah(DaftarUser::PERAN_ADMIN_WEB));
        self::assertFalse($admin->wajibDuaLangkah(DaftarUser::PERAN_ANGGOTA));
        self::assertTrue($this->atur(['dua_langkah' => 'semua'])->wajibDuaLangkah(DaftarUser::PERAN_ANGGOTA));

        self::assertTrue($this->lihat(null, $admin)['wajib']);
        self::assertFalse($this->lihat(null, $admin, DaftarUser::PERAN_ANGGOTA)['wajib']);

        foreach ([['dua_langkah' => 'kadang'], ['kunci_dua_langkah' => 'pendek'], ['kunci_dua_langkah' => base64_encode('16 byte saja....')]] as $salah) {
            try {
                $this->atur($salah);
                self::fail('pengaturan salah diterima');
            } catch (\RuntimeException) {
            }
        }
    }

    private function lewat(string $alamat, Pengaturan $atur, string $metode = 'GET'): ResponseInterface
    {
        $this->sesi->simpan(WajibMasukMiddleware::SESI_USER, $this->id);
        $this->sesi->simpan(WajibMasukMiddleware::SESI_TERAKHIR, time());
        $middleware = new WajibMasukMiddleware($this->daftar, $this->pintu, null, null, null, $this->dua, $atur);

        return $middleware->process(
            (new ServerRequest([], [], 'https://contoh.com' . $alamat, $metode))->withAttribute(Sesi::class, $this->sesi),
            new class implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new EmptyResponse(200);
                }
            },
        );
    }

    public function testKebijakanWajibMengarahkanKePengaktifan(): void
    {
        $wajib = $this->atur(['dua_langkah' => 'admin']);

        $jawab = $this->lewat('/user', $wajib);
        self::assertSame(303, $jawab->getStatusCode());
        self::assertSame('/pengaturan?tab=keamanan', $jawab->getHeaderLine('Location'));
        self::assertSame(303, $this->lewat('/user', $wajib, 'POST')->getStatusCode());

        // Halaman pengaktifan, fotonya, dan Keluar tetap terbuka.
        self::assertSame(200, $this->lewat('/pengaturan', $wajib)->getStatusCode());
        self::assertSame(200, $this->lewat('/pengaturan', $wajib, 'POST')->getStatusCode());
        self::assertSame(200, $this->lewat('/keluar', $wajib, 'POST')->getStatusCode());
        self::assertSame(200, $this->lewat('/foto/abc', $wajib)->getStatusCode());

        // Kebijakan pilihan, atau peran yang tidak diwajibkan: tidak ditahan.
        self::assertSame(200, $this->lewat('/user', $this->atur())->getStatusCode());
        $anggota = $this->daftar->buat('budi@contoh.com', 'Budi', self::SANDI);
        $this->daftar->tambahAkses($anggota, 'dashboard', DaftarUser::PERAN_ANGGOTA);
        $admin      = $this->id;
        $this->id   = $anggota;
        $this->sesi = new SesiLarik();   // orang lain, session lain
        self::assertSame(200, $this->lewat('/berkas', $wajib)->getStatusCode());
        self::assertSame(303, $this->lewat('/berkas', $this->atur(['dua_langkah' => 'semua']))->getStatusCode());
        $this->id   = $admin;
        $this->sesi = new SesiLarik();

        // Sesudah diaktifkan semua halaman terbuka, dan session mengingatnya.
        $rahasia = Totp::rahasiaBaru();
        $this->dua->aktifkan($this->id, $rahasia, (string) Totp::kode($rahasia, Totp::langkah()));
        self::assertSame(200, $this->lewat('/user', $wajib)->getStatusCode());
        self::assertTrue($this->sesi->ambil(WajibMasukMiddleware::SESI_DUA_LANGKAH));
    }

    public function testWajibTanpaKunciTidakMengunciSiapaPun(): void
    {
        $this->sesi->simpan(WajibMasukMiddleware::SESI_USER, $this->id);
        $this->sesi->simpan(WajibMasukMiddleware::SESI_TERAKHIR, time());
        $middleware = new WajibMasukMiddleware($this->daftar, $this->pintu, null, null, null, new DuaLangkah($this->db), $this->atur(['dua_langkah' => 'semua']));
        $jawab      = $middleware->process(
            (new ServerRequest([], [], 'https://contoh.com/user', 'GET'))->withAttribute(Sesi::class, $this->sesi),
            new class implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return new EmptyResponse(200);
                }
            },
        );
        self::assertSame(200, $jawab->getStatusCode());
    }

    private function kelola(User $admin, array $isi, bool $utama = true): ResponseInterface
    {
        $h = new KelolaUserHandler(
            $this->daftar,
            new RiwayatAkun($this->db),
            new PenyajiDasar($this->renderer, $this->pintu),
            $this->pintu,
            new DateTimeZone('Asia/Jakarta'),
            $utama,
            dua: $this->dua,
            ingat: $this->ingat,
        );

        return $h->handle(
            (new ServerRequest(['REMOTE_ADDR' => '192.0.2.1'], [], 'https://contoh.com/user', 'POST'))
                ->withParsedBody($isi + [TokenCsrf::FIELD => (new TokenCsrf($this->sesi))->token()])
                ->withAttribute(Sesi::class, $this->sesi)
                ->withAttribute(WajibMasukMiddleware::ATRIBUT_PERAN, $this->daftar->peran($admin->id, 'dashboard'))
                ->withAttribute(User::class, $admin),
        );
    }

    public function testAdminSuperMengaturUlangAkunLain(): void
    {
        $budi = $this->daftar->buat('budi@contoh.com', 'Budi', self::SANDI);
        $this->daftar->tambahAkses($budi, 'dashboard', DaftarUser::PERAN_ANGGOTA);
        $rahasia = Totp::rahasiaBaru();
        $this->dua->aktifkan($budi, $rahasia, (string) Totp::kode($rahasia, Totp::langkah()));
        $this->ingat->buat($this->user($budi), 'dashboard', 'budi@contoh.com', '', '');
        $kodeBudi = (string) $this->user($budi)->kode;

        // Anggota tidak bisa, dan admin super tidak bisa lewat sini untuk akunnya sendiri.
        self::assertContains($this->kelola($this->user($budi), ['aksi' => 'atur_ulang_dl', 'user' => (string) $this->user()->kode])->getStatusCode(), [403, 404]);
        self::assertSame(422, $this->kelola($this->user(), ['aksi' => 'atur_ulang_dl', 'user' => (string) $this->user()->kode])->getStatusCode());
        // Di dashboard website (bukan utama) tindakan ini tidak ada.
        self::assertSame(403, $this->kelola($this->user(), ['aksi' => 'atur_ulang_dl', 'user' => $kodeBudi], false)->getStatusCode());
        self::assertTrue($this->dua->aktif($budi));

        self::assertSame(302, $this->kelola($this->user(), ['aksi' => 'atur_ulang_dl', 'user' => $kodeBudi])->getStatusCode());
        self::assertFalse($this->dua->aktif($budi));
        self::assertSame([], $this->ingat->daftar($this->user($budi)));
        $catatan = (new RiwayatAkun($this->db))->untukUser($budi, 5);
        self::assertSame(RiwayatAkun::DUA_LANGKAH_ULANG, $catatan[0]['peristiwa']);

        self::assertSame(409, $this->kelola($this->user(), ['aksi' => 'atur_ulang_dl', 'user' => $kodeBudi])->getStatusCode());
    }

    public function testAturUlangDariTerminal(): void
    {
        $rahasia = Totp::rahasiaBaru();
        $this->dua->aktifkan($this->id, $rahasia, (string) Totp::kode($rahasia, Totp::langkah()));

        // Terminal tidak butuh kunci enkripsi: cukup menghapus barisnya.
        $perintah = new Perintah($this->db, $this->daftar, static fn (): string => '', 'dashboard', null, new NamaTabel(), null, null, new RiwayatAkun($this->db), null, new DuaLangkah($this->db), $this->ingat);

        ob_start();
        $kode = $perintah->jalankan(['atur-ulang-dua-langkah', 'admin@contoh.com']);
        $teks = (string) ob_get_clean();
        self::assertSame(0, $kode);
        self::assertStringContainsString('sudah diatur ulang', $teks);
        self::assertFalse($this->dua->aktif($this->id));

        ob_start();
        self::assertSame(0, $perintah->jalankan(['atur-ulang-dua-langkah', 'admin@contoh.com']));
        self::assertStringContainsString('tidak memakai', (string) ob_get_clean());
    }
}
