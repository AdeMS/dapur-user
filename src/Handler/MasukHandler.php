<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Handler;

use AdeMS\Dapur\User\Autentikasi;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\HasilMasuk;
use AdeMS\Dapur\User\IngatPerangkat;
use AdeMS\Dapur\User\Middleware\WajibMasukMiddleware;
use AdeMS\Dapur\User\Pintu;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\SuratUser;
use AdeMS\Dapur\User\TokenCsrf;
use AdeMS\Dapur\User\User;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\RedirectResponse;
use Mezzio\Template\TemplateRendererInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Halaman dan proses login untuk satu pintu. */
final class MasukHandler implements RequestHandlerInterface
{
    public const TEMPLATE = 'user::masuk';

    public function __construct(
        private readonly Autentikasi $autentikasi,
        private readonly TemplateRendererInterface $renderer,
        private readonly Pintu $pintu,
        private readonly ?SuratUser $surat = null,
        private readonly ?IngatPerangkat $ingat = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $sesi = $request->getAttribute(Sesi::class);
        assert($sesi instanceof Sesi);

        if ($request->getMethod() !== 'POST') {
            if ($sesi->ambil(WajibMasukMiddleware::SESI_USER) !== null) {
                return new RedirectResponse($this->pintu->rute());
            }
            // Perangkat diingat: halaman dashboard memulihkan loginnya (bila cookie tidak berlaku, cookie dihapus di
            // sana lalu kembali ke sini dengan form).
            if ($this->bisaIngat() && preg_match('/^[0-9A-Za-z]{24}\.[0-9A-Za-z]{43}$/', (string) ($request->getCookieParams()[IngatPerangkat::NAMA_COOKIE] ?? '')) === 1) {
                return new RedirectResponse($this->pintu->rute());
            }

            // Kembali ke halaman ini berarti langkah kode ditinggalkan: mulai lagi dari kata sandi.
            $sesi->hapus(WajibMasukMiddleware::SESI_MENUNGGU);

            // Pesan dari halaman lain, misalnya setelah kata sandi dibuat lewat tautan email.
            $info = $sesi->ambil(ProfilHandler::SESI_PESAN);
            $sesi->hapus(ProfilHandler::SESI_PESAN);

            return $this->halaman($sesi, null, '', 200, is_string($info) ? $info : null);
        }

        $isi   = (array) $request->getParsedBody();
        $email = is_string($isi['email'] ?? null) ? $isi['email'] : '';
        $csrf  = new TokenCsrf($sesi);

        if (! $csrf->sah($isi[TokenCsrf::FIELD] ?? null)) {
            return $this->halaman($sesi, 'Halaman sudah kedaluwarsa. Silakan coba lagi.', $email, 400, null, ($isi['ingat'] ?? '') === '1');
        }

        $hasil = $this->autentikasi->masuk(
            $email,
            is_string($isi['kata_sandi'] ?? null) ? $isi['kata_sandi'] : '',
            (string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''),
            $this->pintu->lingkup,
            $request->getHeaderLine('User-Agent'),
        );

        if ($hasil->status === HasilMasuk::DIBATASI) {
            return $this->halaman($sesi, 'Terlalu banyak percobaan. Silakan coba lagi nanti.', $email, 429, null, ($isi['ingat'] ?? '') === '1');
        }

        if ($hasil->status === HasilMasuk::DOMAIN) {
            return $this->halaman($sesi, 'Website ini hanya menerima email ' . $this->autentikasi->batasan()->teks() . '. Masuk dengan email tersebut.', $email, 403, null, ($isi['ingat'] ?? '') === '1');
        }

        $ingat = ($isi['ingat'] ?? '') === '1';

        if ($hasil->status === HasilMasuk::KODE && $hasil->user !== null) {
            // Belum dianggap masuk: hanya dicatat siapa yang sedang menunggu kode, lalu pindah ke halaman kode.
            $sesi->gantiId();
            $csrf->baru();
            $sesi->simpan(WajibMasukMiddleware::SESI_MENUNGGU, [
                'id'    => $hasil->user->id,
                'email' => DaftarUser::normalkanEmail($email),
                'ingat' => $ingat,
                'waktu' => time(),
            ]);

            return new RedirectResponse($this->pintu->alamatKode());
        }

        if ($hasil->status !== HasilMasuk::BERHASIL || $hasil->user === null) {
            return $this->halaman($sesi, 'Email atau kata sandi salah.', $email, 401, null, $ingat);
        }

        return self::selesai($request, $sesi, $this->pintu, $hasil->user, DaftarUser::normalkanEmail($email), $ingat, $this->ingat);
    }

    /**
     * Menjadikan session ini "sudah masuk" dan mengalihkan ke halaman yang tadi dituju. Dipakai sesudah kata sandi
     * benar, dan sesudah kode verifikasi dua langkah benar (KodeMasukHandler).
     *
     * @param bool $ingat kotak "Ingat saya" dicentang
     */
    public static function selesai(
        ServerRequestInterface $request,
        Sesi $sesi,
        Pintu $pintu,
        User $user,
        string $email,
        bool $ingat,
        ?IngatPerangkat $perangkat,
        bool $duaLangkah = false,
    ): ResponseInterface {
        $tujuan = $sesi->ambil(WajibMasukMiddleware::SESI_TUJUAN);
        $sesi->hapus(WajibMasukMiddleware::SESI_TUJUAN);
        $sesi->hapus(WajibMasukMiddleware::SESI_MENUNGGU);

        $sesi->gantiId();
        (new TokenCsrf($sesi))->baru();
        $sesi->simpan(WajibMasukMiddleware::SESI_USER, $user->id);
        $sesi->simpan(WajibMasukMiddleware::SESI_TERAKHIR, time());
        $sesi->simpan(WajibMasukMiddleware::SESI_SANDI, $user->sidikSandi());
        $sesi->simpan(WajibMasukMiddleware::SESI_EMAIL, $email);
        if ($duaLangkah) {
            $sesi->simpan(WajibMasukMiddleware::SESI_DUA_LANGKAH, true);
        } else {
            $sesi->hapus(WajibMasukMiddleware::SESI_DUA_LANGKAH);
        }

        $alih = new RedirectResponse($pintu->tujuanSah($tujuan) ? $tujuan : $pintu->rute());
        if (! $ingat || $perangkat === null || ! $perangkat->tersedia()) {
            return $alih;
        }

        // "Ingat saya": cookie lama di browser ini (mis. akun lain) dilupakan dulu.
        $lama = $request->getCookieParams()[IngatPerangkat::NAMA_COOKIE] ?? null;
        if (is_string($lama)) {
            $perangkat->lupakan($lama);
        }
        $baru = $perangkat->buat(
            $user,
            $pintu->lingkup,
            $email,
            (string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''),
            $request->getHeaderLine('User-Agent'),
        );
        $sesi->simpan(WajibMasukMiddleware::SESI_INGAT, $baru['pemilih']);
        $sesi->simpan(WajibMasukMiddleware::SESI_INGAT_SENTUH, time());

        return $alih->withAddedHeader('Set-Cookie', IngatPerangkat::headerCookie($baru['nilai'], $baru['umur'], $request->getUri()->getScheme() === 'https'));
    }

    /** "Ingat saya" bisa dipakai: layanannya ada dan tabelnya sudah dipasang. */
    private function bisaIngat(): bool
    {
        return $this->ingat !== null && $this->ingat->tersedia();
    }

    private function halaman(Sesi $sesi, ?string $pesan, string $email, int $status = 200, ?string $info = null, bool $ingat = false): ResponseInterface
    {
        return new HtmlResponse($this->renderer->render(self::TEMPLATE, [
            'layout'      => $this->pintu->layout,
            'pesan'       => $pesan,
            'info'        => $info,
            // Tautan lupa kata sandi hanya tampil bila email bisa dikirim.
            'alamatLupa'  => $this->surat?->aktif() ? $this->pintu->alamatLupaSandi() : null,
            'email'       => $email,
            // Kotak "Ingat saya" hanya tampil bila tabelnya sudah dipasang.
            'bisaIngat'   => $this->bisaIngat(),
            'ingat'       => $ingat,
            'hariIngat'   => IngatPerangkat::HARI_DIAM,
            'alamatMasuk' => $this->pintu->alamatMasuk(),
            'tokenCsrf'   => (new TokenCsrf($sesi))->token(),
            'fieldCsrf'   => TokenCsrf::FIELD,
        ]), $status);
    }
}
