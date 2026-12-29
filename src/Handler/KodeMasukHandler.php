<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Handler;

use AdeMS\Dapur\User\Autentikasi;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\DuaLangkah;
use AdeMS\Dapur\User\IngatPerangkat;
use AdeMS\Dapur\User\Middleware\WajibMasukMiddleware;
use AdeMS\Dapur\User\Pintu;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\SuratUser;
use AdeMS\Dapur\User\TokenCsrf;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\RedirectResponse;
use Mezzio\Template\TemplateRendererInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Langkah kedua login: kode dari aplikasi autentikator, atau satu kode cadangan.
 *
 * Halaman ini hanya bisa dibuka sesudah kata sandi benar (MasukHandler menyimpan siapa yang sedang menunggu di
 * session), dan hanya selama beberapa menit. Sampai kodenya benar, session belum dianggap masuk, jadi halaman lain
 * tetap tertutup.
 */
final class KodeMasukHandler implements RequestHandlerInterface
{
    public const TEMPLATE = 'user::masuk-kode';

    /** Sesudah kata sandi benar, kode harus dimasukkan dalam waktu ini. */
    public const BATAS_DETIK = 300;

    public function __construct(
        private readonly Autentikasi $autentikasi,
        private readonly DaftarUser $daftar,
        private readonly DuaLangkah $dua,
        private readonly TemplateRendererInterface $renderer,
        private readonly Pintu $pintu,
        private readonly ?IngatPerangkat $ingat = null,
        private readonly ?SuratUser $surat = null,
        private readonly string $namaWebsite = '',
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $sesi = $request->getAttribute(Sesi::class);
        assert($sesi instanceof Sesi);

        $tunggu = $sesi->ambil(WajibMasukMiddleware::SESI_MENUNGGU);
        $user   = is_array($tunggu) && is_int($tunggu['id'] ?? null) && is_int($tunggu['waktu'] ?? null)
            && time() - $tunggu['waktu'] <= self::BATAS_DETIK
            ? $this->daftar->cariId($tunggu['id'])
            : null;

        // Tidak sedang menunggu kode, terlalu lama, atau akunnya berubah: mulai lagi dari kata sandi.
        if ($user === null || ! $user->aktif || ! $this->dua->aktif($user->id) || $this->daftar->peran($user->id, $this->pintu->lingkup) === null) {
            $sesi->hapus(WajibMasukMiddleware::SESI_MENUNGGU);

            return new RedirectResponse($this->pintu->alamatMasuk());
        }

        $cadangan = ($request->getQueryParams()['cara'] ?? '') === 'cadangan';
        if ($request->getMethod() !== 'POST') {
            return $this->halaman($sesi, null, $cadangan);
        }

        $isi      = (array) $request->getParsedBody();
        $cadangan = ($isi['cara'] ?? '') === 'cadangan';
        if (! (new TokenCsrf($sesi))->sah($isi[TokenCsrf::FIELD] ?? null)) {
            return $this->halaman($sesi, 'Halaman sudah kedaluwarsa. Silakan coba lagi.', $cadangan, 400);
        }

        $email = is_string($tunggu['email'] ?? null) ? $tunggu['email'] : $user->email;
        $hasil = $this->autentikasi->kode(
            $user,
            is_string($isi['kode'] ?? null) ? substr($isi['kode'], 0, 40) : '',
            $email,
            (string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''),
            $this->pintu->lingkup,
            $request->getHeaderLine('User-Agent'),
        );

        if ($hasil === 'dibatasi') {
            return $this->halaman($sesi, 'Terlalu banyak percobaan. Silakan coba lagi nanti.', $cadangan, 429);
        }
        if ($hasil === 'salah') {
            return $this->halaman($sesi, $cadangan ? 'Kode cadangan salah atau sudah pernah dipakai.' : 'Kode salah. Periksa kode terbaru di aplikasi, lalu coba lagi.', $cadangan, 401);
        }

        if ($hasil === 'cadangan') {
            $this->kabari($user->id);
        }

        return MasukHandler::selesai($request, $sesi, $this->pintu, $user, $email, ($tunggu['ingat'] ?? false) === true, $this->ingat, true);
    }

    /** Kode cadangan dipakai: pemilik akun dikabari. Email yang gagal tidak boleh menggagalkan login. */
    private function kabari(int $userId): void
    {
        if ($this->surat === null || ! $this->surat->aktif()) {
            return;
        }

        try {
            $user = $this->daftar->cariId($userId);
            if ($user !== null) {
                $this->surat->kirimKabarKeamanan($user, SuratUser::KEAMANAN_CADANGAN, $this->namaWebsite, $this->dua->status($userId)['cadangan']);
            }
        } catch (Throwable $e) {
            error_log('dapur-user: kabar kode cadangan gagal dikirim: ' . $e->getMessage());
        }
    }

    private function halaman(Sesi $sesi, ?string $pesan, bool $cadangan, int $status = 200): ResponseInterface
    {
        return new HtmlResponse($this->renderer->render(self::TEMPLATE, [
            'layout'      => $this->pintu->layout,
            'pesan'       => $pesan,
            'cadangan'    => $cadangan,
            'alamatKode'  => $this->pintu->alamatKode(),
            'alamatMasuk' => $this->pintu->alamatMasuk(),
            'tokenCsrf'   => (new TokenCsrf($sesi))->token(),
            'fieldCsrf'   => TokenCsrf::FIELD,
        ]), $status);
    }
}
