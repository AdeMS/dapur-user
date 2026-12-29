<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User;

final class HasilMasuk
{
    public const BERHASIL = 'berhasil';
    public const GAGAL    = 'gagal';
    public const DIBATASI = 'dibatasi';

    /** Email dan kata sandi benar, tetapi website ini mewajibkan email dengan domain tertentu. */
    public const DOMAIN = 'domain';

    /** Kata sandi benar, tetapi akun memakai verifikasi dua langkah: kode harus dimasukkan dulu (2.19). */
    public const KODE = 'kode';

    public function __construct(
        public readonly string $status,
        public readonly ?User $user = null,
    ) {
    }
}
