<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Gabung;

use Composer\Autoload\ClassLoader;

/** Pemindah akun dari semua paket yang terpasang (`extra.dapur.gabung` di composer.json masing-masing). */
final class DaftarPemindah
{
    /**
     * @param string|null $fileInstalled vendor/composer/installed.json; null = dicari dari autoloader Composer
     * @return list<PemindahAkun>
     */
    public static function dariComposer(?string $fileInstalled = null): array
    {
        $hasil = [];
        foreach ($fileInstalled !== null ? [$fileInstalled] : self::cariInstalled() as $file) {
            $isi   = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            $paket = is_array($isi) ? ($isi['packages'] ?? $isi) : [];
            foreach (is_array($paket) ? $paket : [] as $p) {
                $kelas = is_array($p) ? ($p['extra']['dapur']['gabung'] ?? []) : [];
                foreach (is_array($kelas) ? $kelas : [] as $nama) {
                    if (is_string($nama) && ! isset($hasil[$nama]) && is_subclass_of($nama, PemindahAkun::class)) {
                        $hasil[$nama] = new $nama();
                    }
                }
            }
        }

        return array_values($hasil);
    }

    /** @return list<string> */
    private static function cariInstalled(): array
    {
        return array_map(
            static fn (string $vendor): string => $vendor . '/composer/installed.json',
            array_keys(ClassLoader::getRegisteredLoaders()),
        );
    }
}
