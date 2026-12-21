<?php

namespace App\Support;

class Utf8
{
    public static function scrub(mixed $value): mixed
    {
        if ($value instanceof \Illuminate\Support\Collection) {
            return self::scrub($value->all());
        }

        if (is_array($value)) {
            $clean = [];
            foreach ($value as $key => $item) {
                $clean[is_string($key) ? self::scrubString($key) : $key] = self::scrub($item);
            }

            return $clean;
        }

        if (is_string($value)) {
            return self::scrubString($value);
        }

        if (is_float($value) && (is_nan($value) || is_infinite($value))) {
            return null;
        }

        return $value;
    }

    public static function scrubString(string $value): string
    {
        if ($value === '' || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $converted = @mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        if (is_string($converted) && mb_check_encoding($converted, 'UTF-8')) {
            return $converted;
        }

        $ignored = @iconv('UTF-8', 'UTF-8//IGNORE', $value);

        return is_string($ignored) ? $ignored : '';
    }
}
