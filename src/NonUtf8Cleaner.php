<?php

declare(strict_types=1);

namespace Webgriffe\Esb;

/**
 * @internal
 */
class NonUtf8Cleaner
{
    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function clean(array $data): array
    {
        array_walk_recursive(
            $data,
            static function (&$value): void {
                if (is_string($value)) {
                    $value = self::cleanString($value);
                }
            }
        );
        return $data;
    }

    public static function cleanString(string $data): string
    {
        if (preg_match('//u', $data)) {
            return $data;
        }

        $data = preg_replace_callback(
            '/[\x80-\xFF]+/',
            static function (array $matches): string {
                $converted = mb_convert_encoding($matches[0], 'UTF-8', 'ISO-8859-1');
                if (!is_string($converted)) {
                    throw new \RuntimeException('Failed to convert non UTF-8 data to UTF-8');
                }
                return $converted;
            },
            $data
        );
        if ($data === null) {
            throw new \RuntimeException('Failed to clean non UTF-8 data: ' . preg_last_error_msg());
        }

        return str_replace(
            ['¤', '¦', '¨', '´', '¸', '¼', '½', '¾'],
            ['€', 'Š', 'š', 'Ž', 'ž', 'Œ', 'œ', 'Ÿ'],
            $data
        );
    }
}
