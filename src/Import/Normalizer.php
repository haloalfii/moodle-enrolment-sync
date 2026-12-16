<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use DateTimeZone;

final class Normalizer
{
    private const string INSTITUTION_TIMEZONE = 'Pacific/Auckland';

    /** @var list<string> */
    private const array TIMESTAMP_FORMATS = [
        'Y-m-d\TH:i:s.u',
        'Y-m-d\TH:i:s',
        'Y-m-d H:i:s.u',
        'Y-m-d H:i:s',
    ];

    private static ?DateTimeZone $institutionTz = null;
    private static ?DateTimeZone $utcTz = null;

    public static function normalizeEmail(string $raw): string
    {
        $cleaned = preg_replace('/^\x{FEFF}|[\x00-\x1F\x7F]/u', '', $raw) ?? $raw;
        $trimmed = self::trimUnicode($cleaned);

        return mb_strtolower($trimmed, 'UTF-8');
    }

    public static function normalizeCourseCode(string $raw): string
    {
        $trimmed = self::trimUnicode($raw);
        $collapsed = preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;

        return mb_strtoupper($collapsed, 'UTF-8');
    }

    public static function normalizeDisplayName(string $raw): string
    {
        $trimmed = self::trimUnicode($raw);
        if ($trimmed === '') {
            return '';
        }

        $collapsed = preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;

        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($collapsed, \Normalizer::FORM_C);
            if ($normalized !== false) {
                $collapsed = $normalized;
            }
        }

        $lower = mb_strtolower($collapsed, 'UTF-8');
        $upper = mb_strtoupper($collapsed, 'UTF-8');

        // Only re-case uniform ALL-CAPS or all-lowercase names; preserve intentional mixed-case like McDonald or O'Brien.
        if ($collapsed === $lower || $collapsed === $upper) {
            return self::titleCaseWithSeparators($lower);
        }

        return $collapsed;
    }

    public static function parseInstitutionTimestamp(string $raw): ?DateTimeImmutable
    {
        $trimmed = self::trimUnicode($raw);
        if ($trimmed === '') {
            return null;
        }

        // Brief explicitly specifies local time without offset. Reject explicit offsets/Z.
        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $trimmed) === 1) {
            return null;
        }

        $institutionTz = self::institutionTimezone();
        $utcTz = self::utcTimezone();

        foreach (self::TIMESTAMP_FORMATS as $format) {
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $trimmed, $institutionTz);
            $errors = DateTimeImmutable::getLastErrors();

            $hasErrors = $errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
            if ($dt instanceof DateTimeImmutable && !$hasErrors) {
                return $dt->setTimezone($utcTz);
            }
        }

        return null;
    }

    public static function institutionTimezone(): DateTimeZone
    {
        return self::$institutionTz ??= new DateTimeZone(self::INSTITUTION_TIMEZONE);
    }

    public static function utcTimezone(): DateTimeZone
    {
        return self::$utcTz ??= new DateTimeZone('UTC');
    }

    private static function trimUnicode(string $value): string
    {
        return preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $value) ?? trim($value);
    }

    private static function titleCaseWithSeparators(string $lower): string
    {
        $result = preg_replace_callback(
            '/(^|[\s\-\'\x{2019}])(\p{L})/u',
            static fn (array $matches): string => $matches[1] . mb_strtoupper($matches[2], 'UTF-8'),
            $lower
        );

        return $result ?? $lower;
    }
}
