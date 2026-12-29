<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User;

use AdeMS\Dapur\Email\PengirimEmail;
use AdeMS\Dapur\Email\SuratTemplat;
use AdeMS\Dapur\User\Handler\AturSandiHandler;
use AdeMS\Dapur\User\Handler\FotoHandler;
use AdeMS\Dapur\User\Handler\HalamanPublik;
use AdeMS\Dapur\User\Handler\KelolaUserHandler;
use AdeMS\Dapur\User\Handler\KeluarHandler;
use AdeMS\Dapur\User\Handler\KodeMasukHandler;
use AdeMS\Dapur\User\Handler\LokasiHandler;
use AdeMS\Dapur\User\Handler\LupaSandiHandler;
use AdeMS\Dapur\User\Handler\MasukHandler;
use AdeMS\Dapur\User\Handler\ProfilHandler;
use AdeMS\Dapur\User\Handler\VerifikasiEmailHandler;
use AdeMS\Dapur\User\Middleware\MulaiSesiMiddleware;
use AdeMS\Dapur\User\Middleware\WajibMasukMiddleware;
use Laminas\Db\Adapter\Adapter;
use Mezzio\Template\TemplateRendererInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Satu factory untuk semua layanan paket; berupa kelas agar konfigurasi tetap bisa di-cache.
 *
 * Metode statis di bawah dipakai modul lain untuk membuat middleware dan handler login bagi pintunya.
 */
final class PabrikLayanan
{
    public function __invoke(ContainerInterface $c, string $nama): object
    {
        return match ($nama) {
            Pengaturan::class => new Pengaturan(self::config($c)),
            DaftarUser::class => new DaftarUser($c->get(Adapter::class), self::tabel($c)),
            PembatasPercobaan::class => new PembatasPercobaan($c->get(Adapter::class), self::tabel($c)),
            RiwayatMasuk::class => new RiwayatMasuk(
                $c->get(Adapter::class),
                self::tabel($c),
                $c->get(Pengaturan::class)->riwayatHari,
            ),
            RiwayatAkun::class => new RiwayatAkun($c->get(Adapter::class), self::tabel($c)),
            PengaturanUser::class => new PengaturanUser($c->get(Adapter::class), self::tabel($c)),
            TokenUser::class => new TokenUser($c->get(Adapter::class), self::tabel($c)),
            IngatPerangkat::class => new IngatPerangkat($c->get(Adapter::class), self::tabel($c)),
            DuaLangkah::class => new DuaLangkah($c->get(Adapter::class), self::tabel($c), $c->get(Pengaturan::class)->kunciDuaLangkah),
            FotoUser::class => new FotoUser($c->get(Pengaturan::class)->folderFoto),
            GabungAkun::class => new GabungAkun(
                $c->get(Adapter::class),
                $c->get(DaftarUser::class),
                self::tabel($c),
                self::penyimpanFoto($c),
                is_array($config = $c->has('config') ? $c->get('config') : []) ? $config : [],
            ),
            SuratUser::class => new SuratUser(
                $c->get(PengirimEmail::class),
                $c->get(SuratTemplat::class),
                $c->get(Pengaturan::class)->alamatWebsite,
                $c->get(DaftarUser::class)->profil(),
            ),
            Autentikasi::class => new Autentikasi(
                $c->get(DaftarUser::class),
                $c->get(PembatasPercobaan::class),
                $c->get(RiwayatMasuk::class),
                $c->get(Pengaturan::class)->domainEmail,
                self::duaLangkah($c),
            ),
            MulaiSesiMiddleware::class => new MulaiSesiMiddleware(Konteks::folderSesi()),
            default => throw new RuntimeException("Layanan user tidak dikenal: {$nama}"),
        };
    }

    public static function wajibMasuk(ContainerInterface $c, Pintu $pintu): WajibMasukMiddleware
    {
        return new WajibMasukMiddleware($c->get(DaftarUser::class), $pintu, self::ingat($c), $c->get(RiwayatMasuk::class), self::terapkanFormatJam($c), self::duaLangkah($c), $c->get(Pengaturan::class));
    }

    /**
     * Menerapkan pilihan format jam akun (Pengaturan & Privasi) ke layanan format jam inti Dapur (App\Format\FormatJam,
     * sejak Dapur 2.14), sehingga semua jam yang ditulis helper tanggal() mengikutinya. Null bila inti belum punya
     * layanan itu.
     */
    public static function terapkanFormatJam(ContainerInterface $c): ?\Closure
    {
        $layanan = 'App\\Format\\FormatJam';
        if (! $c->has($layanan) || ! $c->has(PengaturanUser::class)) {
            return null;
        }

        return static function (User $user) use ($c, $layanan): void {
            try {
                $pilihan = $c->get(PengaturanUser::class)->ambil($user->id, PengaturanUser::FORMAT_JAM);
            } catch (\Throwable) {
                return; // tabel pengaturan belum dipasang: tetap format bawaan
            }
            if ($pilihan !== null) {
                $c->get($layanan)->atur($pilihan);
            }
        };
    }

    public static function masuk(ContainerInterface $c, Pintu $pintu): MasukHandler
    {
        return new MasukHandler($c->get(Autentikasi::class), $c->get(TemplateRendererInterface::class), $pintu, $c->get(SuratUser::class), self::ingat($c));
    }

    /**
     * Halaman kode verifikasi dua langkah (`<alamat dasar>/masuk/kode`, GET dan POST), di belakang
     * MulaiSesiMiddleware saja: orangnya belum masuk.
     */
    public static function kodeMasuk(ContainerInterface $c, Pintu $pintu): KodeMasukHandler
    {
        return new KodeMasukHandler(
            $c->get(Autentikasi::class),
            $c->get(DaftarUser::class),
            $c->get(DuaLangkah::class),
            $c->get(TemplateRendererInterface::class),
            $pintu,
            self::ingat($c),
            $c->get(SuratUser::class),
            self::namaWebsite($c),
        );
    }

    /** Layanan verifikasi dua langkah, atau null bila belum terdaftar di container (konfigurasi lama). */
    public static function duaLangkah(ContainerInterface $c): ?DuaLangkah
    {
        return $c->has(DuaLangkah::class) ? $c->get(DuaLangkah::class) : null;
    }

    public static function keluar(ContainerInterface $c, Pintu $pintu): KeluarHandler
    {
        return new KeluarHandler($pintu, $c->get(RiwayatMasuk::class), self::ingat($c));
    }

    /**
     * Halaman profil. Berikan penyaji milik modul agar halaman memakai menu modul tersebut; tanpa penyaji,
     * halaman memakai layout pintu dengan menu user saja.
     */
    public static function profil(
        ContainerInterface $c,
        Pintu $pintu,
        ?PenyajiHalaman $penyaji = null,
        string $template = ProfilHandler::TEMPLATE,
    ): ProfilHandler {
        return new ProfilHandler(
            $c->get(DaftarUser::class),
            $c->get(PembatasPercobaan::class),
            $c->get(RiwayatMasuk::class),
            $penyaji ?? new PenyajiDasar($c->get(TemplateRendererInterface::class), $pintu),
            $pintu,
            $c->get(Pengaturan::class)->zonaWaktu,
            $template,
            $c->get(RiwayatAkun::class),
            $c->get(TokenUser::class),
            $c->get(SuratUser::class),
            self::namaWebsite($c),
            ProfilHandler::HALAMAN_PROFIL,
            $c->get(Pengaturan::class)->domainEmail,
            self::penyimpanFoto($c),
            self::sumberLokasi($c),
        );
    }

    /**
     * Penyimpan foto profil: layanan `PenyimpanFoto::class` bila modul lain menyediakannya (mis. adems/dapur-berkas,
     * dengan riwayat foto), selain itu FotoUser (folder data/upload/avatar).
     */
    public static function penyimpanFoto(ContainerInterface $c): PenyimpanFoto
    {
        $penyimpan = $c->has(PenyimpanFoto::class) ? $c->get(PenyimpanFoto::class) : $c->get(FotoUser::class);
        assert($penyimpan instanceof PenyimpanFoto);

        return $penyimpan;
    }

    /**
     * Foto profil (`<alamat dasar>/foto/<kode>`), di belakang WajibMasukMiddleware untuk pintu yang sama.
     */
    public static function foto(ContainerInterface $c, Pintu $pintu): FotoHandler
    {
        return new FotoHandler($c->get(DaftarUser::class), self::penyimpanFoto($c), $pintu);
    }

    /**
     * Saran kota untuk isian Lokasi (`<alamat dasar>/lokasi`), di belakang WajibMasukMiddleware untuk pintu yang
     * sama. Menjawab 404 bila pengaturan 'user' => ['lokasi' => ...] tidak ada.
     */
    public static function lokasi(ContainerInterface $c): LokasiHandler
    {
        return new LokasiHandler(self::sumberLokasi($c));
    }

    /**
     * Sumber saran Lokasi, atau null bila tidak ada. Urutannya: layanan DaftarLokasi::class bila didaftarkan modul
     * lain (misalnya modul wilayah), lalu SumberLokasi dari pengaturan 'user' => ['lokasi' => ...]. Tabel kota dibaca
     * lewat koneksi database Dapur, kecuali 'lokasi' => ['adapter' => '<nama layanan>'] menunjuk koneksi lain.
     */
    public static function sumberLokasi(ContainerInterface $c): ?DaftarLokasi
    {
        if ($c->has(DaftarLokasi::class)) {
            $layanan = $c->get(DaftarLokasi::class);
            if (! $layanan instanceof DaftarLokasi) {
                throw new RuntimeException('Layanan ' . DaftarLokasi::class . ' harus menerapkan interface tersebut.');
            }

            return $layanan;
        }

        $config  = self::config($c);
        $adapter = is_array($config['lokasi'] ?? null) ? ($config['lokasi']['adapter'] ?? Adapter::class) : Adapter::class;
        if (! is_string($adapter) || $adapter === '') {
            throw new RuntimeException("Pengaturan 'lokasi.adapter' user harus nama layanan koneksi database.");
        }

        return ($config['lokasi'] ?? null) === null ? null : SumberLokasi::dariPengaturan($c->get($adapter), $config);
    }

    /**
     * Halaman Pengaturan & Privasi (kata sandi, email, riwayat masuk). Penyaji seperti pada profil().
     */
    public static function pengaturan(
        ContainerInterface $c,
        Pintu $pintu,
        ?PenyajiHalaman $penyaji = null,
        string $template = ProfilHandler::TEMPLATE_PENGATURAN,
    ): ProfilHandler {
        return new ProfilHandler(
            $c->get(DaftarUser::class),
            $c->get(PembatasPercobaan::class),
            $c->get(RiwayatMasuk::class),
            $penyaji ?? new PenyajiDasar($c->get(TemplateRendererInterface::class), $pintu),
            $pintu,
            $c->get(Pengaturan::class)->zonaWaktu,
            $template,
            $c->get(RiwayatAkun::class),
            $c->get(TokenUser::class),
            $c->get(SuratUser::class),
            self::namaWebsite($c),
            ProfilHandler::HALAMAN_PENGATURAN,
            $c->get(Pengaturan::class)->domainEmail,
            self::penyimpanFoto($c),
            self::sumberLokasi($c),
            $c->get(GabungAkun::class),
            self::ingat($c),
            $c->get(PengaturanUser::class),
            self::duaLangkah($c),
            $c->get(Pengaturan::class),
        );
    }

    /**
     * Halaman kelola user untuk admin pintu ini.
     *
     * @param bool $kelolaAkun izinkan aktif/nonaktif akun; akun berlaku di semua lingkup, jadi sebaiknya
     *                         hanya untuk dashboard utama
     * @param DaftarWebsite|null $daftarWebsite website yang aksesnya bisa diatur admin super dari halaman ini
     *                         (dashboard utama)
     */
    public static function kelolaUser(
        ContainerInterface $c,
        Pintu $pintu,
        ?PenyajiHalaman $penyaji = null,
        string $template = KelolaUserHandler::TEMPLATE,
        bool $kelolaAkun = false,
        ?DaftarWebsite $daftarWebsite = null,
    ): KelolaUserHandler {
        return new KelolaUserHandler(
            $c->get(DaftarUser::class),
            $c->get(RiwayatAkun::class),
            $penyaji ?? new PenyajiDasar($c->get(TemplateRendererInterface::class), $pintu),
            $pintu,
            $c->get(Pengaturan::class)->zonaWaktu,
            $kelolaAkun,
            $template,
            $c->get(TokenUser::class),
            $c->get(SuratUser::class),
            self::namaWebsite($c),
            $c->get(Pengaturan::class)->domainEmail,
            $daftarWebsite,
            self::duaLangkah($c),
            self::ingat($c),
        );
    }

    /** Halaman lupa kata sandi (tanpa login). */
    public static function lupaSandi(ContainerInterface $c, Pintu $pintu): LupaSandiHandler
    {
        return new LupaSandiHandler(
            $c->get(DaftarUser::class),
            $c->get(TokenUser::class),
            $c->get(SuratUser::class),
            $c->get(PembatasPercobaan::class),
            new HalamanPublik($c->get(TemplateRendererInterface::class), $pintu),
            $pintu,
            self::namaWebsite($c),
            $c->get(Pengaturan::class)->domainEmail,
        );
    }

    /** Halaman membuat kata sandi dari tautan undangan atau lupa kata sandi (tanpa login). */
    public static function aturSandi(ContainerInterface $c, Pintu $pintu): AturSandiHandler
    {
        return new AturSandiHandler(
            $c->get(DaftarUser::class),
            $c->get(TokenUser::class),
            $c->get(RiwayatMasuk::class),
            new HalamanPublik($c->get(TemplateRendererInterface::class), $pintu),
            $pintu,
        );
    }

    /** Halaman konfirmasi email baru dari tautan verifikasi (tanpa login). */
    public static function verifikasiEmail(ContainerInterface $c, Pintu $pintu): VerifikasiEmailHandler
    {
        return new VerifikasiEmailHandler(
            $c->get(DaftarUser::class),
            $c->get(TokenUser::class),
            $c->get(SuratUser::class),
            $c->get(RiwayatAkun::class),
            new HalamanPublik($c->get(TemplateRendererInterface::class), $pintu),
            $pintu,
            self::namaWebsite($c),
            $c->get(GabungAkun::class),
        );
    }

    /** Nama website untuk subjek dan isi email: judul website, atau "Dapur AdeMS". */
    public static function namaWebsite(ContainerInterface $c): string
    {
        $website = $c->get('config')['website'] ?? [];
        $judul   = is_array($website) ? ($website['judul'] ?? null) : null;

        return is_string($judul) && trim($judul) !== '' ? trim($judul) : 'Dapur AdeMS';
    }

    /** @return array<string, mixed> */
    private static function config(ContainerInterface $c): array
    {
        return Pengaturan::configUser($c->get('config'));
    }

    private static function tabel(ContainerInterface $c): NamaTabel
    {
        return $c->get(Pengaturan::class)->tabel;
    }

    /** "Ingat saya" (2.10); null bila layanan tidak terdaftar (container lama). */
    private static function ingat(ContainerInterface $c): ?IngatPerangkat
    {
        return $c->has(IngatPerangkat::class) ? $c->get(IngatPerangkat::class) : null;
    }
}
