<?php

namespace App\Support;

class TaskScore
{
    public static function format(float|string|null $score): ?string
    {
        if ($score === null) {
            return null;
        }

        $value = (string) $score;

        return ctype_digit($value) ? $value.',0' : str_replace('.', ',', $value);
    }

    public static function parse(mixed $value): ?float
    {
        if (! is_string($value) && ! is_float($value) && ! is_int($value)) {
            return null;
        }

        $normalized = str_replace(',', '.', trim((string) $value));
        if (! is_numeric($normalized)) {
            return null;
        }

        $score = (float) $normalized;

        return $score >= 0 && $score <= 100 ? $score : null;
    }
}
