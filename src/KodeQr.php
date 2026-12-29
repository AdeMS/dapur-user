<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Throwable;

/**
 * Menggambar kode QR sebagai SVG, di server sendiri.
 *
 * Dipakai untuk rahasia verifikasi dua langkah, jadi isinya tidak boleh dikirim ke layanan pembuat QR di luar.
 * Gambarnya SVG supaya tajam di layar apa pun dan tidak butuh ekstensi gambar PHP. Pustakanya
 * chillerlan/php-qrcode; kelas ini satu-satunya tempat yang mengenalnya, sehingga bisa diganti tanpa mengubah yang lain.
 */
final class KodeQr
{
    /** @return string|null elemen <svg>, atau null bila gambar tidak bisa dibuat (kunci teks tetap bisa diketik) */
    public static function svg(string $isi): ?string
    {
        if ($isi === '' || ! class_exists(QRCode::class)) {
            return null;
        }

        try {
            $svg = (new QRCode(new QROptions([
                'outputType'       => QROutputInterface::MARKUP_SVG,
                'outputBase64'     => false,
                'svgAddXmlHeader'  => false,
                'eccLevel'         => EccLevel::M,
                'addQuietzone'     => true,
                'drawLightModules' => false,
            ])))->render($isi);
        } catch (Throwable $e) {
            error_log('dapur-user: kode QR gagal dibuat: ' . $e->getMessage());

            return null;
        }

        return is_string($svg) && str_contains($svg, '<svg') ? $svg : null;
    }
}
