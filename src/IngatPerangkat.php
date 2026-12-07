<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User;

use Laminas\Db\Adapter\Adapter;
use Throwable;

/**
 * "Ingat saya di perangkat ini": login yang bertahan sesudah browser ditutup atau session habis.
 *
 * Cookie berisi "<pemilih>.<rahasia>". Pemilih (24 huruf/angka) mencari baris di tabel user_ingat; rahasianya (43
 * huruf/angka) hanya disimpan sebagai sidik jari SHA-256, jadi isi database saja tidak cukup untuk masuk. Setiap kali
 * login dipulihkan dari cookie, rahasianya diganti. Rahasia lama masih diterima sebentar (GRASI_DETIK) agar beberapa
 * permintaan yang berjalan bersamaan tidak saling menggagalkan; selebihnya rahasia yang salah untuk pemilih yang ada
 * dianggap cookie curian: semua perangkat diingat milik akun itu dilupakan.
 *
 * Berlaku HARI_DIAM hari sejak terakhir dipakai, paling lama HARI_MAKS hari sejak dibuat (sesudahnya harus masuk
 * dengan kata sandi lagi). Sidik jari kata sandi disimpan: sesudah kata sandi diganti (dari halaman, tautan email,
 * atau terminal), semua perangkat diingat tidak berlaku lagi.
 */
final class IngatPerangkat
{
    public const NAMA_COOKIE = 'dapur_ingat';
    public const HARI_DIAM   = 7;
    public const HARI_MAKS   = 30;
    public const GRASI_DETIK = 60;

    private const PANJANG_PEMILIH = 24;
    private const PANJANG_RAHASIA = 43;
    private const PANJANG_PERANGKAT = 255;

    private readonly string $tabel;
    private ?bool $tersedia = null;

    public function __construct(
        private readonly Adapter $db,
        NamaTabel $tabel = new NamaTabel(),
    ) {
        $this->tabel = $db->getPlatform()->quoteIdentifier($tabel->ingat());
    }

    /** Tabel user_ingat sudah dibuat (`php dapur pasang` dapur-user 2.10). */
    public function tersedia(): bool
    {
        if ($this->tersedia === null) {
            try {
                $this->baris("SELECT id FROM {$this->tabel} WHERE 1 = 0");
                $this->tersedia = true;
            } catch (Throwable) {
                $this->tersedia = false;
            }
        }

        return $this->tersedia;
    }

    /**
     * Mengingat perangkat sesudah login dengan kata sandi berhasil.
     *
     * @return array{nilai: string, pemilih: string, umur: int} isi cookie, pemilihnya (disimpan di session), dan umur
     *         cookie dalam detik
     */
    public function buat(User $user, string $lingkup, string $email, string $ip, string $perangkat): array
    {
        $pemilih = self::acak(self::PANJANG_PEMILIH);
        $rahasia = self::acak(self::PANJANG_RAHASIA);
        $kini    = time();
        $this->db->query(
            "INSERT INTO {$this->tabel} (user_id, lingkup, pemilih, hash, hash_lama, diganti_pada, sidik_sandi, email, ip, perangkat, dibuat_pada, dipakai_pada, kedaluwarsa)
             VALUES (?, ?, ?, ?, NULL, NULL, ?, ?, ?, ?, ?, ?, ?)",
            [$user->id, $lingkup, $pemilih, self::sidik($rahasia), $user->sidikSandi(), substr($email, 0, 190), substr($ip, 0, 45),
                self::potong($perangkat), self::waktu($kini), self::waktu($kini), self::waktu($kini + self::HARI_MAKS * 86400)],
        );
        $this->bersihkan();

        return ['nilai' => $pemilih . '.' . $rahasia, 'pemilih' => $pemilih, 'umur' => self::HARI_DIAM * 86400];
    }

    /**
     * Memulihkan login dari isi cookie. Hasil:
     * - null: cookie tidak dikenal, kedaluwarsa, atau kata sandi sudah diganti (cookie sebaiknya dihapus);
     * - ['curiga' => user id]: pemilih benar tetapi rahasia salah; semua perangkat diingat akun itu sudah dilupakan;
     * - ['user_id', 'email', 'pemilih', 'nilai' (isi cookie baru, atau null bila rahasia lama dalam masa grasi),
     *   'umur'].
     *
     * @param callable(int): ?User $cariUser
     * @return array{curiga: int}|array{user_id: int, user: User, email: string, pemilih: string, nilai: ?string, umur: int}|null
     */
    public function pulihkan(string $nilai, string $lingkup, callable $cariUser, string $ip, string $perangkat): ?array
    {
        $bagian = self::urai($nilai);
        if ($bagian === null || ! $this->tersedia()) {
            return null;
        }
        [$pemilih, $rahasia] = $bagian;
        $r = $this->baris("SELECT * FROM {$this->tabel} WHERE pemilih = ?", [$pemilih])[0] ?? null;
        if ($r === null || (string) $r['lingkup'] !== $lingkup) {
            return null;
        }

        $kini  = time();
        $id    = (int) $r['id'];
        $sidik = self::sidik($rahasia);
        if (strtotime((string) $r['kedaluwarsa'] . ' UTC') < $kini || strtotime((string) $r['dipakai_pada'] . ' UTC') < $kini - self::HARI_DIAM * 86400) {
            $this->hapusId($id);

            return null;
        }

        $lamaSah = $r['hash_lama'] !== null && $r['diganti_pada'] !== null
            && strtotime((string) $r['diganti_pada'] . ' UTC') >= $kini - self::GRASI_DETIK
            && hash_equals((string) $r['hash_lama'], $sidik);
        if (! hash_equals((string) $r['hash'], $sidik) && ! $lamaSah) {
            $this->lupakanSemua((int) $r['user_id']);

            return ['curiga' => (int) $r['user_id']];
        }

        $user = $cariUser((int) $r['user_id']);
        if ($user === null || ! $user->aktif || ! hash_equals((string) $r['sidik_sandi'], $user->sidikSandi())) {
            $this->hapusId($id);

            return null;
        }

        // Cookie tetap berlaku HARI_DIAM hari lagi, tetapi tidak melewati batas mutlak.
        $umur = max(60, min(self::HARI_DIAM * 86400, strtotime((string) $r['kedaluwarsa'] . ' UTC') - $kini));
        if ($lamaSah) {
            return ['user_id' => $user->id, 'user' => $user, 'email' => (string) $r['email'], 'pemilih' => $pemilih, 'nilai' => null, 'umur' => $umur];
        }

        $baru  = self::acak(self::PANJANG_RAHASIA);
        $hasil = $this->db->query(
            "UPDATE {$this->tabel} SET hash = ?, hash_lama = ?, diganti_pada = ?, dipakai_pada = ?, ip = ?, perangkat = ? WHERE id = ? AND hash = ?",
            [self::sidik($baru), (string) $r['hash'], self::waktu($kini), self::waktu($kini), substr($ip, 0, 45), self::potong($perangkat), $id, (string) $r['hash']],
        );
        if (method_exists($hasil, 'getAffectedRows') && $hasil->getAffectedRows() === 0) {
            // Permintaan lain baru saja mengganti rahasianya: cookie dari permintaan itu yang dipakai browser.
            return ['user_id' => $user->id, 'user' => $user, 'email' => (string) $r['email'], 'pemilih' => $pemilih, 'nilai' => null, 'umur' => $umur];
        }

        return ['user_id' => $user->id, 'user' => $user, 'email' => (string) $r['email'], 'pemilih' => $pemilih, 'nilai' => $pemilih . '.' . $baru, 'umur' => $umur];
    }

    /**
     * Menandai perangkat masih dipakai (session yang berjalan lama tanpa dipulihkan dari cookie). Mengembalikan umur
     * cookie yang baru, atau null bila perangkat itu sudah dilupakan atau kedaluwarsa.
     */
    public function sentuh(string $pemilih): ?int
    {
        $r = $this->baris("SELECT id, kedaluwarsa FROM {$this->tabel} WHERE pemilih = ?", [$pemilih])[0] ?? null;
        $kini = time();
        if ($r === null || strtotime((string) $r['kedaluwarsa'] . ' UTC') < $kini) {
            return null;
        }
        $this->db->query("UPDATE {$this->tabel} SET dipakai_pada = ? WHERE id = ?", [self::waktu($kini), (int) $r['id']]);

        return max(60, min(self::HARI_DIAM * 86400, strtotime((string) $r['kedaluwarsa'] . ' UTC') - $kini));
    }

    /** Perangkat masih diingat (belum dilupakan dan belum kedaluwarsa). */
    public function ada(string $pemilih): bool
    {
        if (! $this->tersedia()) {
            return true;
        }

        return $this->baris("SELECT id FROM {$this->tabel} WHERE pemilih = ? AND kedaluwarsa >= ?", [$pemilih, self::waktu(time())]) !== [];
    }

    /** Melupakan perangkat dari isi cookie atau pemilihnya (keluar). */
    public function lupakan(string $nilaiAtauPemilih): void
    {
        $pemilih = self::urai($nilaiAtauPemilih)[0] ?? $nilaiAtauPemilih;
        if ($this->tersedia() && preg_match('/^[0-9A-Za-z]{' . self::PANJANG_PEMILIH . '}$/', $pemilih) === 1) {
            $this->db->query("DELETE FROM {$this->tabel} WHERE pemilih = ?", [$pemilih]);
        }
    }

    /** Melupakan satu perangkat milik user (dari Pengaturan & Privasi). Mengembalikan pemilihnya, atau null. */
    public function lupakanId(int $userId, int $id): ?string
    {
        $r = $this->baris("SELECT pemilih FROM {$this->tabel} WHERE id = ? AND user_id = ?", [$id, $userId])[0] ?? null;
        if ($r === null) {
            return null;
        }
        $this->hapusId($id);

        return (string) $r['pemilih'];
    }

    /** Melupakan semua perangkat milik user. Mengembalikan jumlahnya. */
    public function lupakanSemua(int $userId): int
    {
        if (! $this->tersedia()) {
            return 0;
        }
        $n = count($this->baris("SELECT id FROM {$this->tabel} WHERE user_id = ?", [$userId]));
        $this->db->query("DELETE FROM {$this->tabel} WHERE user_id = ?", [$userId]);

        return $n;
    }

    /**
     * Perangkat yang masih diingat milik user, terbaru dipakai lebih dulu. Perangkat yang diingat sebelum kata sandi
     * terakhir diganti tidak berlaku lagi dan tidak ikut.
     *
     * @return list<array{id: int, lingkup: string, email: string, ip: string, perangkat: string, dibuat_pada: string, dipakai_pada: string, kedaluwarsa: string, pemilih: string}>
     */
    public function daftar(User $user): array
    {
        $userId = $user->id;
        if (! $this->tersedia()) {
            return [];
        }
        $batasDiam = self::waktu(time() - self::HARI_DIAM * 86400);
        $hasil = [];
        foreach ($this->baris(
            "SELECT id, lingkup, email, ip, perangkat, dibuat_pada, dipakai_pada, kedaluwarsa, pemilih FROM {$this->tabel}
             WHERE user_id = ? AND sidik_sandi = ? AND kedaluwarsa >= ? AND dipakai_pada >= ? ORDER BY dipakai_pada DESC, id DESC",
            [$userId, $user->sidikSandi(), self::waktu(time()), $batasDiam],
        ) as $r) {
            $hasil[] = [
                'id'           => (int) $r['id'],
                'lingkup'      => (string) $r['lingkup'],
                'email'        => (string) $r['email'],
                'ip'           => (string) $r['ip'],
                'perangkat'    => (string) $r['perangkat'],
                'dibuat_pada'  => substr((string) $r['dibuat_pada'], 0, 19),
                'dipakai_pada' => substr((string) $r['dipakai_pada'], 0, 19),
                'kedaluwarsa'  => substr((string) $r['kedaluwarsa'], 0, 19),
                'pemilih'      => (string) $r['pemilih'],
            ];
        }

        return $hasil;
    }

    /** Menghapus baris yang sudah tidak berlaku. */
    public function bersihkan(): void
    {
        $this->db->query(
            "DELETE FROM {$this->tabel} WHERE kedaluwarsa < ? OR dipakai_pada < ?",
            [self::waktu(time()), self::waktu(time() - self::HARI_DIAM * 86400)],
        );
    }

    /** Header Set-Cookie untuk cookie ingat; umur 0 = menghapus cookie. */
    public static function headerCookie(string $nilai, int $umur, bool $aman): string
    {
        return self::NAMA_COOKIE . '=' . ($umur > 0 ? $nilai : 'hapus')
            . '; Path=/; Max-Age=' . max(0, $umur)
            . '; Expires=' . gmdate('D, d M Y H:i:s \G\M\T', $umur > 0 ? time() + $umur : 0)
            . ($aman ? '; Secure' : '') . '; HttpOnly; SameSite=Lax';
    }

    /** @return array{0: string, 1: string}|null */
    private static function urai(string $nilai): ?array
    {
        if (preg_match('/^([0-9A-Za-z]{' . self::PANJANG_PEMILIH . '})\.([0-9A-Za-z]{' . self::PANJANG_RAHASIA . '})$/', $nilai, $m) !== 1) {
            return null;
        }

        return [$m[1], $m[2]];
    }

    private static function acak(int $panjang): string
    {
        $huruf = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $hasil = '';
        for ($i = 0; $i < $panjang; $i++) {
            $hasil .= $huruf[random_int(0, 61)];
        }

        return $hasil;
    }

    private static function sidik(string $rahasia): string
    {
        return hash('sha256', $rahasia);
    }

    private static function waktu(int $detik): string
    {
        return gmdate('Y-m-d H:i:s', $detik);
    }

    private static function potong(string $teks): string
    {
        return mb_strcut($teks, 0, self::PANJANG_PERANGKAT, 'UTF-8');
    }

    private function hapusId(int $id): void
    {
        $this->db->query("DELETE FROM {$this->tabel} WHERE id = ?", [$id]);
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
