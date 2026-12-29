<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Middleware;

use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\Pengaturan;
use AdeMS\Dapur\User\DuaLangkah;
use AdeMS\Dapur\User\Identitas;
use AdeMS\Dapur\User\IngatPerangkat;
use AdeMS\Dapur\User\Pintu;
use AdeMS\Dapur\User\RiwayatMasuk;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\User;
use Closure;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Mengarahkan pengunjung yang belum login ke halaman masuk pintu ini. Status user, hak aksesnya ke
 * lingkup pintu, dan sidik jari kata sandinya diperiksa ulang setiap request: setelah kata sandi diganti,
 * session di perangkat lain tidak berlaku lagi.
 *
 * Bila session sudah habis tetapi browser membawa cookie "Ingat saya" yang sah (IngatPerangkat), login dipulihkan
 * tanpa kata sandi: ID session diganti, rahasia cookie diganti, dan tercatat di riwayat sebagai "Masuk (diingat)".
 * Session yang dipulihkan dari perangkat diingat berakhir bila perangkat itu dilupakan dari perangkat lain.
 */
final class WajibMasukMiddleware implements MiddlewareInterface
{
    public const SESI_USER     = 'user.id';
    public const SESI_TERAKHIR = 'user.terakhir_aktif';
    /** Alamat yang diminta sebelum login; dituju lagi setelah login berhasil. */
    public const SESI_TUJUAN = 'user.tujuan';
    /** Sidik jari kata sandi saat login (User::sidikSandi()). */
    public const SESI_SANDI = 'user.sandi';

    /** Email yang dipakai untuk login di session ini (akun bisa punya beberapa email); untuk riwayat login. */
    public const SESI_EMAIL = 'user.email_masuk';

    /** Pemilih cookie "Ingat saya" milik session ini, dan kapan terakhir ditandai masih dipakai (2.10). */
    public const SESI_INGAT         = 'user.ingat';
    public const SESI_INGAT_SENTUH  = 'user.ingat_disentuh';

    /** Kata sandi sudah benar dan kode verifikasi dua langkah sedang ditunggu: [id, email, ingat, waktu] (2.19). */
    public const SESI_MENUNGGU = 'user.menunggu_kode';

    /** Akun ini sudah dipastikan memakai verifikasi dua langkah, supaya tidak ditanyakan ke database tiap halaman. */
    public const SESI_DUA_LANGKAH = 'user.dua_langkah';

    /** Nama atribut request berisi peran user di lingkup pintu ini: 'admin_super', 'admin_web', atau 'anggota'. */
    public const ATRIBUT_PERAN = 'user.peran';

    /**
     * Nama atribut request berisi email yang ditampilkan untuk user di lingkup ini: email pilihannya untuk website
     * itu (Pengaturan & Privasi), atau email utama.
     */
    public const ATRIBUT_EMAIL = 'user.email_tampil';

    /** Nama atribut request berisi Identitas user di lingkup ini: nama, email, dan foto yang ditampilkan. */
    public const ATRIBUT_IDENTITAS = 'user.identitas';

    public function __construct(
        private readonly DaftarUser $daftar,
        private readonly Pintu $pintu,
        private readonly ?IngatPerangkat $ingat = null,
        private readonly ?RiwayatMasuk $riwayat = null,
        /** Dipanggil sekali sesudah user dipastikan masuk, mis. menerapkan pilihan format jam akun (2.11). */
        private readonly ?Closure $sesudahMasuk = null,
        /** Verifikasi dua langkah dan kebijakan wajibnya (2.19); null = tidak ada yang diwajibkan. */
        private readonly ?DuaLangkah $dua = null,
        private readonly ?Pengaturan $atur = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $sesi = $request->getAttribute(Sesi::class);
        assert($sesi instanceof Sesi);

        $id       = $sesi->ambil(self::SESI_USER);
        $terakhir = $sesi->ambil(self::SESI_TERAKHIR);
        $user     = is_int($id) && is_int($terakhir) && time() - $terakhir <= $this->pintu->batasDiam
            ? $this->daftar->cariId($id)
            : null;

        $peran = $user !== null && $user->aktif && $this->sandiSama($sesi, $user) && $this->ingatMasihAda($sesi)
            ? $this->daftar->peran($user->id, $this->pintu->lingkup)
            : null;

        // Cookie yang perlu dikirim bersama jawaban: diperbarui, atau dihapus bila sudah tidak berlaku.
        $cookie = null;
        if ($user === null || $peran === null) {
            [$user, $peran, $cookie] = $this->pulihkan($request, $sesi);
        } elseif (is_string($sesi->ambil(self::SESI_INGAT))) {
            $cookie = $this->sentuh($request, $sesi);
        }

        if ($user === null || $peran === null) {
            if ($id !== null) {
                // Session tidak dihancurkan agar alamat tujuan di bawah tetap tersimpan.
                $sesi->hapus(self::SESI_USER);
                $sesi->hapus(self::SESI_TERAKHIR);
                $sesi->hapus(self::SESI_SANDI);
                $sesi->hapus(self::SESI_INGAT);
                $sesi->hapus(self::SESI_INGAT_SENTUH);
                $sesi->gantiId();
            }

            if ($request->getMethod() === 'GET') {
                $uri    = $request->getUri();
                $tujuan = $uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : '');
                if ($this->pintu->tujuanSah($tujuan)) {
                    $sesi->simpan(self::SESI_TUJUAN, $tujuan);
                }
            }

            $alih = new RedirectResponse($this->pintu->alamatMasuk());

            return $cookie === null ? $alih : $alih->withAddedHeader('Set-Cookie', $cookie);
        }

        $sesi->simpan(self::SESI_TERAKHIR, time());
        if ($this->sesudahMasuk !== null) {
            ($this->sesudahMasuk)($user);
        }

        // Kebijakan mewajibkan verifikasi dua langkah, tetapi akun ini belum mengaktifkannya: hanya halaman
        // Pengaturan & Privasi (tempat mengaktifkan), fotonya, dan Keluar yang terbuka.
        if ($this->harusPasangDuaLangkah($request, $sesi, $user, $peran)) {
            $alih = new RedirectResponse($this->pintu->alamatPengaturan() . '?tab=keamanan', 303);

            return $cookie === null ? $alih : $alih->withAddedHeader('Set-Cookie', $cookie);
        }

        $identitas = Identitas::untuk($user, $this->pintu->lingkup, $this->daftar, $this->pintu);

        $jawaban = $handler->handle(
            $request->withAttribute(User::class, $user)
                ->withAttribute(self::ATRIBUT_PERAN, $peran)
                ->withAttribute(self::ATRIBUT_EMAIL, $identitas->email)
                ->withAttribute(self::ATRIBUT_IDENTITAS, $identitas),
        );

        return $cookie === null ? $jawaban : $jawaban->withAddedHeader('Set-Cookie', $cookie);
    }

    private function harusPasangDuaLangkah(ServerRequestInterface $request, Sesi $sesi, User $user, string $peran): bool
    {
        if ($this->dua === null || $this->atur === null || ! $this->atur->wajibDuaLangkah($peran)) {
            return false;
        }
        // Sudah dipastikan aktif di session ini: tidak perlu bertanya ke database tiap halaman.
        if ($sesi->ambil(self::SESI_DUA_LANGKAH) === true) {
            return false;
        }
        // Server belum menyiapkan fiturnya (tanpa kunci atau belum pasang): tidak ada yang bisa diaktifkan, jadi
        // tidak ada yang ditahan. `php dapur periksa` melaporkan keadaan ini.
        if (! $this->dua->siap()) {
            return false;
        }
        if ($this->dua->aktif($user->id)) {
            $sesi->simpan(self::SESI_DUA_LANGKAH, true);

            return false;
        }

        $jalur = $request->getUri()->getPath();

        return ! in_array($jalur, [$this->pintu->alamatPengaturan(), $this->pintu->alamatKeluar()], true)
            && ! str_starts_with($jalur, $this->pintu->rute('/foto/'));
    }

    /**
     * Memulihkan login dari cookie "Ingat saya".
     *
     * @return array{0: ?User, 1: ?string, 2: ?string} user, peran, dan header Set-Cookie (atau null)
     */
    private function pulihkan(ServerRequestInterface $request, Sesi $sesi): array
    {
        $nilai = $request->getCookieParams()[IngatPerangkat::NAMA_COOKIE] ?? null;
        if (! is_string($nilai) || $this->ingat === null) {
            return [null, null, null];
        }

        $aman  = $request->getUri()->getScheme() === 'https';
        $hapus = IngatPerangkat::headerCookie('', 0, $aman);
        $ip    = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $alat  = $request->getHeaderLine('User-Agent');
        try {
            $hasil = $this->ingat->pulihkan($nilai, $this->pintu->lingkup, $this->daftar->cariId(...), $ip, $alat);
        } catch (\Throwable $e) {
            error_log('dapur-user: pulihkan "Ingat saya" gagal: ' . $e->getMessage());

            return [null, null, null];
        }

        if ($hasil === null) {
            return [null, null, $hapus];
        }
        if (isset($hasil['curiga'])) {
            $this->riwayat?->catat(RiwayatMasuk::INGAT_CURIGA, $hasil['curiga'], $this->pintu->lingkup, $ip, $alat);

            return [null, null, $hapus];
        }

        $user  = $hasil['user'];
        $peran = $this->daftar->peran($user->id, $this->pintu->lingkup);
        if ($peran === null) {
            return [null, null, null];
        }

        // Sama seperti login dengan kata sandi: session baru dengan ID baru.
        $sesi->gantiId();
        (new \AdeMS\Dapur\User\TokenCsrf($sesi))->baru();
        $sesi->simpan(self::SESI_USER, $user->id);
        $sesi->simpan(self::SESI_TERAKHIR, time());
        $sesi->simpan(self::SESI_SANDI, $user->sidikSandi());
        $sesi->simpan(self::SESI_EMAIL, $hasil['email']);
        $sesi->simpan(self::SESI_INGAT, $hasil['pemilih']);
        $sesi->simpan(self::SESI_INGAT_SENTUH, time());
        $this->riwayat?->catat(RiwayatMasuk::MASUK_INGAT, $user->id, $this->pintu->lingkup, $ip, $alat, $hasil['email']);

        return [$user, $peran, $hasil['nilai'] === null ? null : IngatPerangkat::headerCookie($hasil['nilai'], $hasil['umur'], $aman)];
    }

    /**
     * Session dari perangkat diingat yang masih berjalan: paling sering sekali sehari perangkat ditandai masih dipakai
     * dan umur cookie diperpanjang (tanpa mengganti rahasianya).
     */
    private function sentuh(ServerRequestInterface $request, Sesi $sesi): ?string
    {
        $kapan = $sesi->ambil(self::SESI_INGAT_SENTUH);
        $nilai = $request->getCookieParams()[IngatPerangkat::NAMA_COOKIE] ?? null;
        if ($this->ingat === null || (is_int($kapan) && time() - $kapan < 86400) || ! is_string($nilai)
            || ! str_starts_with($nilai, (string) $sesi->ambil(self::SESI_INGAT) . '.')) {
            return null;
        }
        $sesi->simpan(self::SESI_INGAT_SENTUH, time());
        $umur = $this->ingat->sentuh((string) $sesi->ambil(self::SESI_INGAT));

        return $umur === null ? null : IngatPerangkat::headerCookie($nilai, $umur, $request->getUri()->getScheme() === 'https');
    }

    /** Session yang dipulihkan dari perangkat diingat berakhir bila perangkat itu sudah dilupakan. */
    private function ingatMasihAda(Sesi $sesi): bool
    {
        $pemilih = $sesi->ambil(self::SESI_INGAT);

        return ! is_string($pemilih) || $this->ingat === null || $this->ingat->ada($pemilih);
    }

    /**
     * Session dari versi 1.0 belum menyimpan sidik jari; sidik jari saat ini dipakai sekali agar user tidak
     * perlu login ulang setelah pembaruan.
     */
    private function sandiSama(Sesi $sesi, User $user): bool
    {
        $sidik = $sesi->ambil(self::SESI_SANDI);
        if ($sidik === null) {
            $sesi->simpan(self::SESI_SANDI, $user->sidikSandi());

            return true;
        }

        return is_string($sidik) && hash_equals($user->sidikSandi(), $sidik);
    }
}
