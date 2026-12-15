<?php

declare(strict_types=1);

namespace AdeMS\Dapur\User\Gabung;

/**
 * Kolom di tabel mana pun yang menunjuk tabel user lewat foreign key. Dibaca dari database, jadi tabel modul yang tidak
 * aktif, atau modul yang belum mengenal penggabungan akun, ikut terlihat.
 */
final class RelasiUser
{
    /** @return list<array{tabel: string, kolom: string, kosongkan: bool}> kosongkan = ON DELETE SET NULL */
    public static function daftar(KonteksGabung $k): array
    {
        $baris = match ($k->db->getPlatform()->getName()) {
            'PostgreSQL' => $k->baris(
                'SELECT c.relname AS tabel, a.attname AS kolom, f.confdeltype AS aksi FROM pg_constraint f'
                . ' JOIN pg_class c ON c.oid = f.conrelid JOIN pg_attribute a ON a.attrelid = f.conrelid AND a.attnum = f.conkey[1]'
                . " WHERE f.contype = 'f' AND f.confrelid = to_regclass(?) ORDER BY c.relname, a.attname",
                [$k->tabel('user')],
            ),
            'SQLite' => self::sqlite($k),
            default  => $k->baris(
                'SELECT u.TABLE_NAME AS tabel, u.COLUMN_NAME AS kolom, r.DELETE_RULE AS aksi FROM information_schema.KEY_COLUMN_USAGE u'
                . ' JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = u.CONSTRAINT_SCHEMA'
                . ' AND r.CONSTRAINT_NAME = u.CONSTRAINT_NAME AND r.TABLE_NAME = u.TABLE_NAME'
                . ' WHERE u.TABLE_SCHEMA = DATABASE() AND u.REFERENCED_TABLE_SCHEMA = DATABASE() AND u.REFERENCED_TABLE_NAME = ?'
                . ' ORDER BY u.TABLE_NAME, u.COLUMN_NAME',
                [$k->awalan . 'user'],
            ),
        };

        return array_map(static fn (array $b): array => [
            'tabel'     => (string) $b['tabel'],
            'kolom'     => (string) $b['kolom'],
            'kosongkan' => in_array((string) $b['aksi'], ['n', 'SET NULL'], true),
        ], $baris);
    }

    /** @return list<array{tabel: string, kolom: string, aksi: string}> */
    private static function sqlite(KonteksGabung $k): array
    {
        $hasil = [];
        foreach ($k->baris("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name") as $t) {
            $tabel = (string) $t['name'];
            foreach ($k->baris('SELECT "table" AS tujuan, "from" AS kolom, on_delete AS aksi FROM pragma_foreign_key_list(?)', [$tabel]) as $f) {
                if (strcasecmp((string) $f['tujuan'], $k->awalan . 'user') === 0) {
                    $hasil[] = ['tabel' => $tabel, 'kolom' => (string) $f['kolom'], 'aksi' => (string) $f['aksi']];
                }
            }
        }

        return $hasil;
    }
}
