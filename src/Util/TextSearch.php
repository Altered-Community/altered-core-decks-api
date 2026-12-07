<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Case- and accent-insensitive text normalization helpers for SQL unaccent(...) search.
 */
final class TextSearch
{
    private const FALLBACK_MAP = [
        '’' => "'", '‘' => "'",
        'œ' => 'oe', 'Œ' => 'oe',
        'æ' => 'ae', 'Æ' => 'ae',
        'ß' => 'ss',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
        'À' => 'a', 'Á' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Ä' => 'a', 'Å' => 'a',
        'ç' => 'c', 'Ç' => 'c',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'È' => 'e', 'É' => 'e', 'Ê' => 'e', 'Ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'Ì' => 'i', 'Í' => 'i', 'Î' => 'i', 'Ï' => 'i',
        'ñ' => 'n', 'Ñ' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o',
        'Ò' => 'o', 'Ó' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ö' => 'o', 'Ø' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'Ù' => 'u', 'Ú' => 'u', 'Û' => 'u', 'Ü' => 'u',
        'ý' => 'y', 'ÿ' => 'y', 'Ý' => 'y', 'Ÿ' => 'y',
        'ł' => 'l', 'Ł' => 'l', 'đ' => 'd', 'Đ' => 'd', 'ð' => 'd', 'Ð' => 'd',
        'þ' => 'th', 'Þ' => 'th',
    ];

    public static function normalize(string $value): string
    {
        if ('' === $value) {
            return '';
        }

        $s = strtr($value, [
            '’' => "'", '‘' => "'",
            'œ' => 'oe', 'Œ' => 'oe',
            'æ' => 'ae', 'Æ' => 'ae',
            'ß' => 'ss',
            'ø' => 'o', 'Ø' => 'o',
            'ł' => 'l', 'Ł' => 'l',
            'đ' => 'd', 'Đ' => 'd', 'ð' => 'd', 'Ð' => 'd',
            'þ' => 'th', 'Þ' => 'th',
        ]);

        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $s = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $decomposed;
            }
        } else {
            $s = strtr($s, self::FALLBACK_MAP);
        }

        return mb_strtolower($s, 'UTF-8');
    }

    /**
     * @return list<string>
     */
    public static function terms(string $query): array
    {
        $normalized = trim(self::normalize($query));
        if ('' === $normalized) {
            return [];
        }

        $parts = preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY);

        return is_array($parts) ? array_values($parts) : [];
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
