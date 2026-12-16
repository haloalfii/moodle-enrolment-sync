<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\ParsedRow;
use PDO;

final class EnrolmentRepository
{
    private const int APPLY_LOCK_KEY = 20270801;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function acquireApplyLock(): void
    {
        $stmt = $this->pdo->prepare('SELECT pg_advisory_xact_lock(:key)');
        $stmt->execute([':key' => self::APPLY_LOCK_KEY]);
    }

    /**
     * Fetches existing enrolments keyed by "email\0course_code".
     *
     * @param list<array{email: string, course_code: string}> $pairs
     * @return array<string, array{
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     course_code: string,
     *     role: string,
     *     starts_at: DateTimeImmutable,
     *     ends_at: DateTimeImmutable,
     *     status: string,
     *     source_updated_at: DateTimeImmutable
     * }>
     */
    public function findByPairs(array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($pairs as $pair) {
            $placeholders[] = '(?::text, ?::text)';
            $params[] = $pair['email'];
            $params[] = $pair['course_code'];
        }

        $sql = sprintf(
            'SELECT e.email, e.first_name, e.last_name, e.course_code, e.role, '
            . 'e.starts_at, e.ends_at, e.status, e.source_updated_at '
            . 'FROM enrolments e '
            . 'JOIN (VALUES %s) AS v(email, course_code) '
            . 'ON e.email = v.email AND e.course_code = v.course_code',
            implode(', ', $placeholders)
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $utc = Normalizer::utcTimezone();
        $result = [];

        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $key = $row['email'] . "\0" . $row['course_code'];
            $result[$key] = [
                'email' => (string) $row['email'],
                'first_name' => (string) $row['first_name'],
                'last_name' => (string) $row['last_name'],
                'course_code' => (string) $row['course_code'],
                'role' => (string) $row['role'],
                'starts_at' => (new DateTimeImmutable((string) $row['starts_at']))->setTimezone($utc),
                'ends_at' => (new DateTimeImmutable((string) $row['ends_at']))->setTimezone($utc),
                'status' => (string) $row['status'],
                'source_updated_at' => (new DateTimeImmutable((string) $row['source_updated_at']))->setTimezone($utc),
            ];
        }

        return $result;
    }

    /**
     * @param list<ParsedRow> $rows
     */
    public function upsertBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $placeholders = [];
        $params = [];

        foreach ($rows as $row) {
            $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?)';
            $params[] = $row->email;
            $params[] = $row->firstName;
            $params[] = $row->lastName;
            $params[] = $row->courseCode;
            $params[] = $row->role->value;
            $params[] = $row->startsAt->format('Y-m-d H:i:s.uP');
            $params[] = $row->endsAt->format('Y-m-d H:i:s.uP');
            $params[] = $row->status->value;
            $params[] = $row->sourceUpdatedAt->format('Y-m-d H:i:s.uP');
        }

        $sql = sprintf(
            'INSERT INTO enrolments ('
            . 'email, first_name, last_name, course_code, role, '
            . 'starts_at, ends_at, status, source_updated_at'
            . ') VALUES %s '
            . 'ON CONFLICT (email, course_code) DO UPDATE SET '
            . 'first_name = EXCLUDED.first_name, '
            . 'last_name = EXCLUDED.last_name, '
            . 'role = EXCLUDED.role, '
            . 'starts_at = EXCLUDED.starts_at, '
            . 'ends_at = EXCLUDED.ends_at, '
            . 'status = EXCLUDED.status, '
            . 'source_updated_at = EXCLUDED.source_updated_at, '
            . 'updated_at = NOW() '
            . 'WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at',
            implode(', ', $placeholders)
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    public function recordImportRun(string $sourceName, ImportSummary $summary): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO import_runs ('
            . 'source_name, total_rows, created_count, updated_count, '
            . 'unchanged_count, skipped_count, conflict_count'
            . ') VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        $stmt->execute([
            $sourceName,
            $summary->totalRows,
            $summary->created,
            $summary->updated,
            $summary->unchanged,
            $summary->skipped,
            $summary->conflict,
        ]);
    }
}
