<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Handler;

use AdeMS\Dapur\User\IngatPerangkat;
use AdeMS\Dapur\User\Middleware\WajibMasukMiddleware;
use AdeMS\Dapur\User\Pintu;
use AdeMS\Dapur\User\RiwayatMasuk;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\TokenCsrf;
use AdeMS\Dapur\User\User;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Mengakhiri login; hanya menerima POST dengan token CSRF yang sah. Dipasang di belakang WajibMasukMiddleware. */
final class KeluarHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly Pintu $pintu,
        private readonly ?RiwayatMasuk $riwayat = null,
        private readonly ?IngatPerangkat $ingat = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $sesi = $request->getAttribute(Sesi::class);
        assert($sesi instanceof Sesi);

        $isi = (array) $request->getParsedBody();
        if (! (new TokenCsrf($sesi))->sah($isi[TokenCsrf::FIELD] ?? null)) {
            return new RedirectResponse($this->pintu->rute());
        }

        $user = $request->getAttribute(User::class);
        if ($user instanceof User) {
            $this->riwayat?->catat(
                RiwayatMasuk::KELUAR,
                $user->id,
                $this->pintu->lingkup,
                (string) ($request->getServerParams()['REMOTE_ADDR'] ?? ''),
                $request->getHeaderLine('User-Agent'),
                self::emailSesi($sesi),
            );
        }

        // Keluar juga melupakan perangkat ini ("Ingat saya"), agar tidak masuk lagi otomatis.
        $pemilih = $sesi->ambil(WajibMasukMiddleware::SESI_INGAT);
        $cookie  = $request->getCookieParams()[IngatPerangkat::NAMA_COOKIE] ?? null;
        if ($this->ingat !== null) {
            foreach ([$pemilih, $cookie] as $p) {
                if (is_string($p)) {
                    $this->ingat->lupakan($p);
                }
            }
        }

        $sesi->hancurkan();

        $alih = new RedirectResponse($this->pintu->alamatMasuk());

        return $cookie === null ? $alih : $alih->withAddedHeader('Set-Cookie', IngatPerangkat::headerCookie('', 0, $request->getUri()->getScheme() === 'https'));
    }

    /** Email yang dipakai untuk login di session ini, atau kosong (session dari versi sebelum 2.2). */
    public static function emailSesi(Sesi $sesi): string
    {
        $email = $sesi->ambil(\AdeMS\Dapur\User\Middleware\WajibMasukMiddleware::SESI_EMAIL);

        return is_string($email) ? $email : '';
    }
}
