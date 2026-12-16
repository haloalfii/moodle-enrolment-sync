<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\ParsedRow;
use EnrolmentSync\Domain\Reason;

/**
 * Memory-compact index tracking per-(email, course_code) state for 200k+ row imports inside 128M PHP memory.
 *
 * Each entry maps a 16-byte binary hash to a 17-byte packed record:
 *   - 1 byte: role code (1=student, 2=teacher, 3=assistant, 0=role_conflict_in_file)
 *   - 8 bytes: 1-based line number of the winning (first) occurrence
 *   - 8 bytes: winner source_updated_at in UTC microseconds
 */
final class CompactKeyIndex
{
    private const int ROLE_CONFLICT = 0;

    /** @var array<string, string> */
    private array $entries = [];

    public function record(ParsedRow $row): void
    {
        $key = hash('xxh128', $row->pairKey(), true);

        if (!isset($this->entries[$key])) {
            $this->entries[$key] = pack(
                'Cqq',
                $row->role->toCode(),
                $row->line,
                $row->updatedAtMicros()
            );
            return;
        }

        $unpacked = unpack('Crole/qfirstLine/qupdatedUs', $this->entries[$key]);
        if ($unpacked === false) {
            return;
        }

        if ($unpacked['role'] === self::ROLE_CONFLICT) {
            return;
        }

        if ($unpacked['role'] !== $row->role->toCode()) {
            $this->entries[$key] = pack(
                'Cqq',
                self::ROLE_CONFLICT,
                $unpacked['firstLine'],
                $unpacked['updatedUs']
            );
        }
    }

    /**
     * Classifies a valid row against in-file duplicates, stale timestamps, and role conflicts.
     * Returns null when this row is the winning occurrence in the file and should proceed to DB comparison.
     */
    public function classifyInFile(ParsedRow $row): ?Reason
    {
        $key = hash('xxh128', $row->pairKey(), true);
        if (!isset($this->entries[$key])) {
            return null;
        }

        $unpacked = unpack('Crole/qfirstLine/qupdatedUs', $this->entries[$key]);
        if ($unpacked === false) {
            return null;
        }

        if ($unpacked['role'] === self::ROLE_CONFLICT) {
            return Reason::ROLE_CONFLICT_IN_FILE;
        }

        if ($row->line === $unpacked['firstLine']) {
            return null;
        }

        if ($row->updatedAtMicros() < $unpacked['updatedUs']) {
            return Reason::STALE_SOURCE;
        }

        return Reason::DUPLICATE_IN_FILE;
    }

    public function firstLineFor(ParsedRow $row): int
    {
        $key = hash('xxh128', $row->pairKey(), true);
        if (!isset($this->entries[$key])) {
            return $row->line;
        }

        $unpacked = unpack('Crole/qfirstLine/qupdatedUs', $this->entries[$key]);
        return $unpacked !== false ? (int) $unpacked['firstLine'] : $row->line;
    }
}
