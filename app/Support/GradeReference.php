<?php

namespace App\Support;

use InvalidArgumentException;

class GradeReference
{
    public const LETTER_PATTERN = '/\A[A-Z][A-Z+\-]?\z/i';

    public const DEFAULT = [
        ['grade' => 'A', 'minimum' => 85],
        ['grade' => 'AB', 'minimum' => 80],
        ['grade' => 'B', 'minimum' => 75],
        ['grade' => 'BC', 'minimum' => 65],
        ['grade' => 'C', 'minimum' => 55],
        ['grade' => 'CD', 'minimum' => 45],
        ['grade' => 'D', 'minimum' => 40],
        ['grade' => 'E', 'minimum' => 0],
    ];

    public static function normalize(array $rows): array
    {
        $grades = [];
        $byMinimum = [];

        foreach ($rows as $row) {
            $code = $row['grade'] ?? null;
            $grade = is_string($code) ? strtoupper(trim($code)) : '';
            $minimum = TaskScore::parse($row['minimum'] ?? null);

            if (! preg_match(self::LETTER_PATTERN, $grade) || $minimum === null) {
                throw new InvalidArgumentException('Setiap baris harus memiliki grade yang valid dan batas bawah antara 0 dan 100.');
            }

            $key = $minimum === 0.0 ? '0' : (string) $minimum;
            if (isset($grades[$grade]) || isset($byMinimum[$key])) {
                throw new InvalidArgumentException('Grade dan batas bawah harus unik dalam satu acuan.');
            }

            $grades[$grade] = true;
            $byMinimum[$key] = ['grade' => $grade, 'minimum' => $minimum];
        }

        if ($rows !== [] && ! isset($byMinimum[0])) {
            throw new InvalidArgumentException('Tambahkan satu grade dengan batas bawah 0 agar semua nilai memiliki grade.');
        }

        krsort($byMinimum, SORT_NUMERIC);

        return array_values($byMinimum);
    }
}
