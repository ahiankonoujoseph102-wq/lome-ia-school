<?php

namespace App\Backup;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copie complète de la base de données en un fichier SQL (format MySQL), pour changer d'hébergement
 * sans rien perdre : à importer tel quel dans la base de Hostinger (phpMyAdmin accepte le fichier .sql.gz).
 *
 * Toutes les tables sont copiées, y compris « migrations » (la mise à jour suivante ne refait rien) et
 * « jobs » (e-mails en attente), sauf le cache, recalculé tout seul.
 */
class DatabaseDump
{
    /**
     * Tables jamais copiées : le cache se reconstruit tout seul.
     */
    public const array SKIPPED_TABLES = ['cache', 'cache_locks'];

    /**
     * Lignes par instruction INSERT.
     */
    private const int ROWS_PER_INSERT = 100;

    /**
     * Tables à copier, par ordre alphabétique.
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        $names = array_map(fn (array $table): string => (string) $table['name'], Schema::getTables());

        $names = array_values(array_filter(
            $names,
            fn (string $name): bool => ! str_starts_with($name, 'sqlite_') && ! in_array($name, self::SKIPPED_TABLES, true),
        ));

        sort($names);

        return $names;
    }

    /**
     * Écrit la copie morceau par morceau (jamais toute en mémoire).
     *
     * @param  callable(string): void  $write
     */
    public static function write(callable $write): void
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();

        $write('-- Sauvegarde complète de la base de données de '.config('app.name')."\n");
        $write('-- Faite le '.now()->format('Y-m-d H:i:s').' (heure de Lomé)'."\n");
        $write("-- À importer dans une base MySQL vide (phpMyAdmin : onglet « Importer »).\n\n");
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

        foreach (self::tables() as $table) {
            $quoted = '`'.str_replace('`', '``', $table).'`';

            $write("-- Table {$table}\n");
            $write("DROP TABLE IF EXISTS {$quoted};\n");
            $write(rtrim(self::createStatement($table), "; \n").";\n");

            $batch = [];
            $columns = [];

            foreach ($connection->table($table)->cursor() as $row) {
                $columns = (array) $row;
                $values = array_map(fn (mixed $value): string => self::value($value, $pdo), $columns);
                $batch[] = '('.implode(',', $values).')';

                if (count($batch) === self::ROWS_PER_INSERT) {
                    $write(self::insert($quoted, $columns, $batch));
                    $batch = [];
                }
            }

            if ($batch !== []) {
                $write(self::insert($quoted, $columns, $batch));
            }

            $write("\n");
        }

        $write("SET FOREIGN_KEY_CHECKS=1;\n-- Fin de la sauvegarde\n");
    }

    /**
     * Instruction qui recrée la table, telle que la base la décrit.
     */
    private static function createStatement(string $table): string
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $row = (array) DB::selectOne('SHOW CREATE TABLE `'.str_replace('`', '``', $table).'`');

            return (string) ($row['Create Table'] ?? array_values($row)[1] ?? '');
        }

        // Base SQLite (développement et tests) : même description, au format SQLite.
        return (string) DB::table('sqlite_master')->where('type', 'table')->where('name', $table)->value('sql');
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $batch
     */
    private static function insert(string $table, array $row, array $batch): string
    {
        $columns = implode(',', array_map(fn (string $column): string => '`'.str_replace('`', '``', $column).'`', array_keys($row)));

        return "INSERT INTO {$table} ({$columns}) VALUES\n".implode(",\n", $batch).";\n";
    }

    private static function value(mixed $value, \PDO $pdo): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value), is_float($value) => (string) $value,
            default => (string) $pdo->quote((string) $value),
        };
    }
}
