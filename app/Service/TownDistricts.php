<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Looks up the district of a Sri Lankan town, so districts do not depend on
 * the model's (weak) geography.
 *
 * The table (resources/data/sri_lanka_towns.php) is built from two public
 * lists by resources/data/build_sri_lanka_towns.php. A town is "confirmed"
 * when both lists put it in the same district; "likely" when only one list
 * knows it or they disagree. Names that occur in several districts (e.g.
 * Kottawa, Colombo and Galle) are not in the table at all.
 */
final class TownDistricts
{
    public const DATA_FILE = __DIR__ . '/../../resources/data/sri_lanka_towns.php';

    /** @var array{confirmed:array<string,string>,likely:array<string,string>}|null */
    private static $table = null;

    /**
     * @return array{district:string,confirmed:bool}|null
     */
    public static function lookup(string $town): ?array
    {
        $key = self::key($town);
        if ($key === '') {
            return null;
        }

        $table = self::table();
        if (isset($table['confirmed'][$key])) {
            return ['district' => $table['confirmed'][$key], 'confirmed' => true];
        }
        if (isset($table['likely'][$key])) {
            return ['district' => $table['likely'][$key], 'confirmed' => false];
        }

        return null;
    }

    /**
     * Upper-case letters only, single spaced: "St. Anthony's" => "ST ANTHONY S".
     */
    public static function key(string $town): string
    {
        return trim((string) preg_replace('/[^A-Z]+/', ' ', strtoupper($town)));
    }

    /**
     * @return array{confirmed:array<string,string>,likely:array<string,string>}
     */
    private static function table(): array
    {
        if (self::$table === null) {
            $data = is_file(self::DATA_FILE) ? require self::DATA_FILE : [];
            self::$table = [
                'confirmed' => self::stringMap(is_array($data) ? ($data['confirmed'] ?? []) : []),
                'likely' => self::stringMap(is_array($data) ? ($data['likely'] ?? []) : []),
            ];
        }

        return self::$table;
    }

    /**
     * @return array<string,string>
     */
    private static function stringMap(mixed $values): array
    {
        $map = [];
        foreach (is_array($values) ? $values : [] as $town => $district) {
            if (is_string($district)) {
                $map[(string) $town] = $district;
            }
        }

        return $map;
    }
}
