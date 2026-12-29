<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Test;

use AdeMS\Dapur\User\Totp;
use PHPUnit\Framework\TestCase;

/** Hitungan kode autentikator dicocokkan dengan contoh resmi RFC 6238 dan RFC 4648. */
final class TotpTest extends TestCase
{
    /** Rahasia contoh RFC 6238 ("12345678901234567890") dalam Base32. */
    private const RAHASIA = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testBase32SesuaiRfc4648(): void
    {
        self::assertSame('MZXW6YTBOI', Totp::base32('foobar'));
        self::assertSame('foobar', Totp::dariBase32('MZXW6YTBOI======'));
        self::assertSame('foobar', Totp::dariBase32('mzxw 6ytb oi'));
        self::assertSame(self::RAHASIA, Totp::base32('12345678901234567890'));
        self::assertNull(Totp::dariBase32('MZXW1'));
        self::assertNull(Totp::dariBase32(''));
    }

    public function testKodeSesuaiContohRfc6238(): void
    {
        // RFC 6238 Lampiran B memakai delapan angka; enam angka adalah enam angka terakhirnya.
        $contoh = [59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'];
        foreach ($contoh as $waktu => $kode) {
            self::assertSame($kode, Totp::kode(self::RAHASIA, Totp::langkah($waktu)), "waktu {$waktu}");
        }
        self::assertNull(Totp::kode('bukan base32!', 1));
    }

    public function testCocokMenerimaSelangTetanggaDanMenolakYangSudahDipakai(): void
    {
        $waktu = 1111111111;
        $kini  = Totp::langkah($waktu);
        $kode  = (string) Totp::kode(self::RAHASIA, $kini);

        self::assertSame($kini, Totp::cocok(self::RAHASIA, $kode, $waktu));
        self::assertSame($kini, Totp::cocok(self::RAHASIA, substr($kode, 0, 3) . ' ' . substr($kode, 3), $waktu));
        self::assertSame($kini, Totp::cocok(self::RAHASIA, $kode, $waktu + Totp::SELANG), 'jam HP terlambat satu selang');
        self::assertSame($kini, Totp::cocok(self::RAHASIA, $kode, $waktu - Totp::SELANG), 'jam HP lebih cepat satu selang');
        self::assertNull(Totp::cocok(self::RAHASIA, $kode, $waktu + 2 * Totp::SELANG));
        self::assertNull(Totp::cocok(self::RAHASIA, $kode, $waktu, $kini), 'kode yang sudah dipakai');
        self::assertNull(Totp::cocok(self::RAHASIA, '12345', $waktu));
        self::assertNull(Totp::cocok(self::RAHASIA, 'abcdef', $waktu));
    }

    public function testRahasiaBaruDanAlamat(): void
    {
        $rahasia = Totp::rahasiaBaru();
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $rahasia);
        self::assertNotSame($rahasia, Totp::rahasiaBaru());
        self::assertSame(20, strlen((string) Totp::dariBase32($rahasia)));

        $alamat = Totp::alamat($rahasia, 'budi@contoh.com', 'Toko: Contoh');
        self::assertStringStartsWith('otpauth://totp/Toko%20%20Contoh%3Abudi%40contoh.com?secret=' . $rahasia, $alamat);
        self::assertStringContainsString('&issuer=Toko%20%20Contoh&algorithm=SHA1&digits=6&period=30', $alamat);
        self::assertSame(39, strlen(Totp::tampil($rahasia)));
    }
}
