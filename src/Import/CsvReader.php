<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Generator;

final class CsvReader
{
    /** @var list<string> */
    public const array REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    /**
     * Streams CSV rows as [1-based data line, associative row map].
     *
     * @return Generator<int, array{0: int, 1: array<string, string>}>
     */
    public function read(string $filePath): Generator
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new ImportException(sprintf('CSV file not found or unreadable: %s', $filePath));
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            throw new ImportException(sprintf('Unable to open CSV file: %s', $filePath));
        }

        try {
            $header = fgetcsv($handle, 0, ',', '"', '');
            if ($header === false || $header === [null]) {
                throw new ImportException('Malformed CSV: file is empty or missing a header row.');
            }

            $normalizedHeaders = $this->parseHeaders($header);
            $columnPositions = $this->resolveRequiredPositions($normalizedHeaders);
            $lineNumber = 0;

            while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue;
                }

                $lineNumber++;
                $mapped = [];
                foreach ($columnPositions as $column => $index) {
                    $value = $row[$index] ?? '';
                    if (str_contains($value, "\0")) {
                        throw new ImportException(sprintf('Malformed CSV at line %d: unexpected null byte.', $lineNumber));
                    }
                    $mapped[$column] = $value;
                }

                yield [$lineNumber, $mapped];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param list<string|null> $rawHeaders
     * @return list<string>
     */
    private function parseHeaders(array $rawHeaders): array
    {
        $headers = [];
        $seen = [];

        foreach ($rawHeaders as $i => $col) {
            $colStr = (string) $col;
            if ($i === 0) {
                $colStr = preg_replace('/^\x{FEFF}/u', '', $colStr) ?? $colStr;
            }
            $normalized = strtolower(trim($colStr));
            if ($normalized !== '' && isset($seen[$normalized])) {
                throw new ImportException(sprintf('Malformed CSV: duplicate header column "%s".', $normalized));
            }
            if ($normalized !== '') {
                $seen[$normalized] = true;
            }
            $headers[] = $normalized;
        }

        return $headers;
    }

    /**
     * @param list<string> $headers
     * @return array<string, int>
     */
    private function resolveRequiredPositions(array $headers): array
    {
        $positions = [];
        $missing = [];

        foreach (self::REQUIRED_COLUMNS as $required) {
            $index = array_search($required, $headers, true);
            if ($index === false) {
                $missing[] = $required;
                continue;
            }
            $positions[$required] = $index;
        }

        if ($missing !== []) {
            throw new ImportException(
                sprintf('Malformed CSV: missing required header column(s): %s.', implode(', ', $missing))
            );
        }

        return $positions;
    }
}
