<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\Normalizer;
use PHPUnit\Framework\TestCase;

final class NormalizerTest extends TestCase
{
    public function testNormalizesEmail(): void
    {
        self::assertSame('user15@example.com', Normalizer::normalizeEmail(" \xEF\xBB\xBFUSER15@EXAMPLE.COM "));
    }

    public function testNormalizesDisplayNamesPreservingMixedCaseAndSeparators(): void
    {
        self::assertSame('John', Normalizer::normalizeDisplayName('  john  '));
        self::assertSame('Van Der Berg', Normalizer::normalizeDisplayName('VAN   DER   BERG'));
        self::assertSame("O'Brien", Normalizer::normalizeDisplayName("o'brien"));
        self::assertSame("O'Brien", Normalizer::normalizeDisplayName("O'BRIEN"));
        self::assertSame('Anne-Marie', Normalizer::normalizeDisplayName('anne-marie'));
        self::assertSame('McDonald', Normalizer::normalizeDisplayName('McDonald'));
    }

    public function testConvertsPacificAucklandLocalTimeToUtcAcrossDst(): void
    {
        // March 2026 in Auckland is NZDT (+13:00)
        $summer = Normalizer::parseInstitutionTimestamp('2026-03-11T09:00:00');
        self::assertNotNull($summer);
        self::assertSame('UTC', $summer->getTimezone()->getName());
        self::assertSame('2026-03-10T20:00:00Z', $summer->format('Y-m-d\TH:i:s\Z'));

        // July 2026 in Auckland is NZST (+12:00)
        $winter = Normalizer::parseInstitutionTimestamp('2026-07-15T09:00:00');
        self::assertNotNull($winter);
        self::assertSame('2026-07-14T21:00:00Z', $winter->format('Y-m-d\TH:i:s\Z'));
    }

    public function testRejectsInvalidCalendarDatesAndExplicitOffsets(): void
    {
        self::assertNull(Normalizer::parseInstitutionTimestamp('2026-02-30T09:00:00'));
        self::assertNull(Normalizer::parseInstitutionTimestamp('2026-03-11T09:00:00Z'));
        self::assertNull(Normalizer::parseInstitutionTimestamp('2026-03-11T09:00:00+13:00'));
        self::assertNull(Normalizer::parseInstitutionTimestamp('not-a-timestamp'));
    }
}

