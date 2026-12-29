<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User;

use Laminas\Db\Adapter\Adapter;
use RuntimeException;
use Throwable;

/**
 * Verifikasi dua langkah: sesudah kata sandi, akun diminta kode enam angka dari aplikasi autentikator (Totp), atau
 * satu kode cadangan sekali pakai.
 *
 * Yang disimpan:
 * - rahasia tiap akun, TERENKRIPSI dengan kunci dari pengaturan `'user' => ['kunci_dua_langkah' => ...]`. Rahasia harus
 *   bisa dibaca lagi karena server ikut menghitung kode, jadi tidak bisa disimpan sebagai hash seperti kata sandi.
 *   Dengan enkripsi, salinan database saja tidak cukup untuk membuat kode;
 * - nomor selang waktu kode terakhir yang diterima, supaya satu kode tidak bisa dipakai dua kali;
 * - sidik (SHA-256) kode cadangan. Kodenya acak dan panjang, jadi sidik biasa sudah cukup.
 *
 * Tanpa kunci, tanpa ekstensi sodium, atau sebelum `php dapur pasang`, fitur ini tidak tersedia (siap() false) dan
 * login berjalan seperti sebelumnya.
 */
final class DuaLangkah
{
    public const JUMLAH_CADANGAN = 10;

    /** Huruf dan angka kode cadangan, tanpa yang mudah tertukar (0/o, 1/l/i). */
    private const ABJAD_CADANGAN = 'abcdefghjkmnpqrstuvwxyz23456789';

    private readonly string $tabel;
    private readonly string $tabelCadangan;
    private ?bool $tersedia = null;

    /** @param string|null $kunci 32 byte (Pengaturan::$kunciDuaLangkah) */
    public function __construct(
        private readonly Adapter $db,
        NamaTabel $tabel = new NamaTabel(),
        private readonly ?string $kunci = null,
    ) {
        $q = $db->getPlatform()->quoteIdentifier(...);
        $this->tabel         = $q($tabel->duaLangkah());
        $this->tabelCadangan = $q($tabel->kodeCadangan());
    }

    /** Kunci enkripsi diatur dan ekstensi sodium ada. */
    public function berkunci(): bool
    {
        return $this->kunci !== null && strlen($this->kunci) === 32 && function_exists('sodium_crypto_secretbox');
    }

    /** Tabelnya sudah dibuat (`php dapur pasang`, dapur-user 2.19). */
    public function tersedia(): bool
    {
        if ($this->tersedia === null) {
            try {
                $this->baris("SELECT user_id FROM {$this->tabel} WHERE 1 = 0");
                $this->baris("SELECT id FROM {$this->tabelCadangan} WHERE 1 = 0");
                $this->tersedia = true;
            } catch (Throwable) {
                $this->tersedia = false;
            }
        }

        return $this->tersedia;
    }

    /** Fitur bisa dipakai: kunci ada dan tabel sudah dipasang. */
    public function siap(): bool
    {
        return $this->berkunci() && $this->tersedia();
    }

    public function aktif(int $userId): bool
    {
        return $this->siap() && $this->baris("SELECT user_id FROM {$this->tabel} WHERE user_id = ?", [$userId]) !== [];
    }

    /**
     * Akun mana saja dari daftar ini yang sudah mengaktifkan (untuk tanda di daftar user).
     *
     * @param list<int> $userId
     * @return array<int, true>
     */
    public function aktifUntuk(array $userId): array
    {
        if ($userId === [] || ! $this->siap()) {
            return [];
        }

        $hasil = [];
        foreach (array_chunk(array_values(array_unique($userId)), 500) as $bagian) {
            $tanda = implode(', ', array_fill(0, count($bagian), '?'));
            foreach ($this->baris("SELECT user_id FROM {$this->tabel} WHERE user_id IN ({$tanda})", $bagian) as $b) {
                $hasil[(int) $b['user_id']] = true;
            }
        }

        return $hasil;
    }

    /**
     * @return array{aktif: bool, sejak: ?string, cadangan: int} sejak dalam UTC ('Y-m-d H:i:s'); cadangan = kode
     *         cadangan yang belum dipakai
     */
    public function status(int $userId): array
    {
        if (! $this->siap()) {
            return ['aktif' => false, 'sejak' => null, 'cadangan' => 0];
        }

        $b = $this->baris("SELECT aktif_pada FROM {$this->tabel} WHERE user_id = ?", [$userId])[0] ?? null;
        if ($b === null) {
            return ['aktif' => false, 'sejak' => null, 'cadangan' => 0];
        }

        $sisa = $this->baris("SELECT COUNT(*) AS n FROM {$this->tabelCadangan} WHERE user_id = ? AND dipakai_pada IS NULL", [$userId]);

        return ['aktif' => true, 'sejak' => (string) $b['aktif_pada'], 'cadangan' => (int) ($sisa[0]['n'] ?? 0)];
    }

    /**
     * Mengaktifkan dengan rahasia yang baru dipindai. Kode dari aplikasi harus cocok dulu, supaya tidak ada akun yang
     * terkunci karena pemindaian gagal.
     *
     * @return list<string>|null kode cadangan (ditampilkan sekali), atau null bila kodenya salah
     */
    public function aktifkan(int $userId, string $rahasia, string $kode, ?int $waktu = null): ?array
    {
        $this->harusSiap();

        $langkah = Totp::cocok($rahasia, $kode, $waktu);
        if ($langkah === null) {
            return null;
        }

        $this->db->query("DELETE FROM {$this->tabel} WHERE user_id = ?", [$userId]);
        $this->db->query(
            "INSERT INTO {$this->tabel} (user_id, rahasia, langkah_terakhir, aktif_pada) VALUES (?, ?, ?, ?)",
            [$userId, $this->sandikan($rahasia), $langkah, gmdate('Y-m-d H:i:s')],
        );

        return $this->buatCadangan($userId);
    }

    /** Mematikan: rahasia dan semua kode cadangan dihapus. */
    public function matikan(int $userId): bool
    {
        if (! $this->tersedia()) {
            return false;
        }

        $ada = $this->baris("SELECT user_id FROM {$this->tabel} WHERE user_id = ?", [$userId]) !== [];
        $this->db->query("DELETE FROM {$this->tabelCadangan} WHERE user_id = ?", [$userId]);
        $this->db->query("DELETE FROM {$this->tabel} WHERE user_id = ?", [$userId]);

        return $ada;
    }

    /**
     * Mencocokkan yang diketik user: kode enam angka dari aplikasi, atau kode cadangan.
     *
     * @return 'kode'|'cadangan'|null cara yang cocok, atau null bila salah
     */
    public function periksa(int $userId, string $masukan, ?int $waktu = null): ?string
    {
        if (! $this->siap()) {
            return null;
        }

        $rapi = Totp::rapikan($masukan);
        if (preg_match('/^\d{' . Totp::ANGKA . '}$/', $rapi) === 1) {
            return $this->periksaKode($userId, $rapi, $waktu) ? 'kode' : null;
        }

        return $this->pakaiCadangan($userId, $masukan) ? 'cadangan' : null;
    }

    /**
     * Membuat sepuluh kode cadangan baru; yang lama langsung tidak berlaku.
     *
     * @return list<string> kode berbentuk xxxx-xxxx, hanya dikembalikan sekali ini
     */
    public function buatCadangan(int $userId): array
    {
        $this->harusSiap();

        $this->db->query("DELETE FROM {$this->tabelCadangan} WHERE user_id = ?", [$userId]);

        $kode = [];
        while (count($kode) < self::JUMLAH_CADANGAN) {
            $baru = self::acak(4) . '-' . self::acak(4);
            if (! in_array($baru, $kode, true)) {
                $kode[] = $baru;
                $this->db->query("INSERT INTO {$this->tabelCadangan} (user_id, hash) VALUES (?, ?)", [$userId, self::sidik($baru)]);
            }
        }

        return $kode;
    }

    private function periksaKode(int $userId, string $kode, ?int $waktu): bool
    {
        $b = $this->baris("SELECT rahasia, langkah_terakhir FROM {$this->tabel} WHERE user_id = ?", [$userId])[0] ?? null;
        if ($b === null) {
            return false;
        }

        $rahasia = $this->buka((string) $b['rahasia']);
        $langkah = $rahasia === null ? null : Totp::cocok($rahasia, $kode, $waktu, (int) $b['langkah_terakhir']);
        if ($langkah === null) {
            return false;
        }

        // Syarat di WHERE menjaga dua permintaan bersamaan dengan kode yang sama: hanya satu yang mengubah baris.
        $hasil = $this->db->query(
            "UPDATE {$this->tabel} SET langkah_terakhir = ? WHERE user_id = ? AND langkah_terakhir < ?",
            [$langkah, $userId, $langkah],
        );

        return $hasil->getAffectedRows() === 1;
    }

    private function pakaiCadangan(int $userId, string $masukan): bool
    {
        $rapi = strtolower(preg_replace('/[^0-9A-Za-z]/', '', $masukan) ?? '');
        if (strlen($rapi) !== 8) {
            return false;
        }

        $hasil = $this->db->query(
            "UPDATE {$this->tabelCadangan} SET dipakai_pada = ? WHERE user_id = ? AND hash = ? AND dipakai_pada IS NULL",
            [gmdate('Y-m-d H:i:s'), $userId, self::sidik(substr($rapi, 0, 4) . '-' . substr($rapi, 4))],
        );

        return $hasil->getAffectedRows() === 1;
    }

    private function harusSiap(): void
    {
        if (! $this->siap()) {
            throw new RuntimeException('Verifikasi dua langkah belum tersedia: kunci belum diatur atau tabel belum dipasang.');
        }
    }

    private function sandikan(string $rahasia): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($rahasia, $nonce, (string) $this->kunci));
    }

    /** @return string|null rahasia, atau null bila tidak bisa dibuka (kunci berganti atau data rusak) */
    private function buka(string $tersandi): ?string
    {
        $biner = base64_decode($tersandi, true);
        if ($biner === false || strlen($biner) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $hasil = sodium_crypto_secretbox_open(
            substr($biner, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($biner, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            (string) $this->kunci,
        );

        return $hasil === false ? null : $hasil;
    }

    private static function acak(int $panjang): string
    {
        $hasil = '';
        $maks  = strlen(self::ABJAD_CADANGAN) - 1;
        for ($i = 0; $i < $panjang; $i++) {
            $hasil .= self::ABJAD_CADANGAN[random_int(0, $maks)];
        }

        return $hasil;
    }

    private static function sidik(string $kode): string
    {
        return hash('sha256', $kode);
    }

    /**
     * @param list<mixed> $nilai
     * @return list<array<string, mixed>>
     */
    private function baris(string $sql, array $nilai = []): array
    {
        $hasil = [];
        foreach ($this->db->query($sql, $nilai === [] ? Adapter::QUERY_MODE_EXECUTE : $nilai) as $r) {
            $hasil[] = is_array($r) ? $r : (array) $r->getArrayCopy();
        }

        return $hasil;
    }
}
