<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\ParsedRow;
use EnrolmentSync\Domain\Reason;
use EnrolmentSync\Domain\RowDecision;
use PDO;

final class ImportService
{
    private const int CHUNK_SIZE = 1000;

    public function __construct(
        private readonly ?PDO $pdo = null,
        private readonly CsvReader $csvReader = new CsvReader(),
        private readonly RowValidator $validator = new RowValidator(),
    ) {
    }

    /**
     * Runs preview (dry-run) without modifying the database.
     *
     * @param null|callable(RowDecision): void $onDecision
     */
    public function preview(string $filePath, ?callable $onDecision = null, bool $includeRawRow = false): ImportSummary
    {
        return $this->execute($filePath, apply: false, sourceName: basename($filePath), onDecision: $onDecision, includeRawRow: $includeRawRow);
    }

    /**
     * Applies the CSV import inside a serialized advisory-locked transaction.
     *
     * @param null|callable(RowDecision): void $onDecision
     */
    public function apply(
        string $filePath,
        ?string $sourceName = null,
        ?callable $onDecision = null,
        bool $includeRawRow = false
    ): ImportSummary {
        if ($this->pdo === null) {
            throw new ImportException('Database connection is required for apply.');
        }

        return $this->execute(
            $filePath,
            apply: true,
            sourceName: $sourceName ?? basename($filePath),
            onDecision: $onDecision,
            includeRawRow: $includeRawRow
        );
    }

    /**
     * @param null|callable(RowDecision): void $onDecision
     */
    private function execute(
        string $filePath,
        bool $apply,
        string $sourceName,
        ?callable $onDecision,
        bool $includeRawRow
    ): ImportSummary {
        $startTime = hrtime(true);
        $summary = new ImportSummary();

        // Pass 1: stream CSV to build compact index of valid rows (detecting duplicates, stale rows, and role conflicts).
        $index = new CompactKeyIndex();
        foreach ($this->csvReader->read($filePath) as [$line, $rawRow]) {
            $validated = $this->validator->validate($line, $rawRow);
            if ($validated instanceof ParsedRow) {
                $index->record($validated);
            }
        }

        $repository = $this->pdo !== null ? new EnrolmentRepository($this->pdo) : null;
        $startedTransaction = false;

        if ($apply && $repository !== null && $this->pdo !== null) {
            if (!$this->pdo->inTransaction()) {
                $this->pdo->beginTransaction();
                $startedTransaction = true;
            }
            $repository->acquireApplyLock();
        }

        try {
            // Pass 2: stream CSV in bounded windows so peak memory stays well under 128M.
            $window = [];
            foreach ($this->csvReader->read($filePath) as [$line, $rawRow]) {
                $window[] = [$line, $rawRow];
                if (count($window) >= self::CHUNK_SIZE) {
                    $this->processWindow($window, $index, $repository, $apply, $summary, $onDecision, $includeRawRow);
                    $window = [];
                }
            }

            if ($window !== []) {
                $this->processWindow($window, $index, $repository, $apply, $summary, $onDecision, $includeRawRow);
            }

            if ($apply && $repository !== null) {
                $repository->recordImportRun($sourceName, $summary);
            }

            if ($startedTransaction && $this->pdo !== null) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTransaction && $this->pdo !== null && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $summary->durationMs = (hrtime(true) - $startTime) / 1_000_000;

        return $summary;
    }

    /**
     * @param list<array{0: int, 1: array<string, string>}> $window
     * @param null|callable(RowDecision): void $onDecision
     */
    private function processWindow(
        array $window,
        CompactKeyIndex $index,
        ?EnrolmentRepository $repository,
        bool $apply,
        ImportSummary $summary,
        ?callable $onDecision,
        bool $includeRawRow
    ): void {
        /** @var list<array{line: int, raw: array<string, string>, parsed: ?ParsedRow, inFileError: ?array{reason: Reason, message: string}}> $classified */
        $classified = [];
        $pairsToLookup = [];

        foreach ($window as [$line, $rawRow]) {
            $validated = $this->validator->validate($line, $rawRow);
            if (!$validated instanceof ParsedRow) {
                $classified[] = [
                    'line' => $line,
                    'raw' => $includeRawRow ? $rawRow : [],
                    'parsed' => null,
                    'inFileError' => $validated,
                ];
                continue;
            }

            $inFileReason = $index->classifyInFile($validated);
            if ($inFileReason !== null) {
                $classified[] = [
                    'line' => $line,
                    'raw' => $includeRawRow ? $rawRow : [],
                    'parsed' => $validated,
                    'inFileError' => [
                        'reason' => $inFileReason,
                        'message' => $this->inFileReasonMessage($inFileReason, $index->firstLineFor($validated)),
                    ],
                ];
                continue;
            }

            $pairsToLookup[$validated->pairKey()] = [
                'email' => $validated->email,
                'course_code' => $validated->courseCode,
            ];

            $classified[] = [
                'line' => $line,
                'raw' => $includeRawRow ? $rawRow : [],
                'parsed' => $validated,
                'inFileError' => null,
            ];
        }

        $existingByPair = $repository !== null
            ? $repository->findByPairs(array_values($pairsToLookup))
            : [];

        /** @var list<ParsedRow> $rowsToUpsert */
        $rowsToUpsert = [];

        foreach ($classified as $item) {
            if ($item['inFileError'] !== null) {
                $reason = $item['inFileError']['reason'];
                $action = $reason === Reason::ROLE_CONFLICT_IN_FILE ? Action::CONFLICT : Action::SKIP;
                $decision = new RowDecision(
                    line: $item['line'],
                    action: $action,
                    reason: $reason,
                    message: $item['inFileError']['message'],
                    parsedRow: $item['parsed'],
                    rawRow: $item['raw'],
                );
                $summary->record($action);
                if ($onDecision !== null) {
                    $onDecision($decision);
                }
                continue;
            }

            /** @var ParsedRow $parsed */
            $parsed = $item['parsed'];
            $existing = $existingByPair[$parsed->pairKey()] ?? null;

            $decision = $this->decideAgainstDatabase($parsed, $existing, $item['raw']);
            $summary->record($decision->action);

            if ($apply && ($decision->action === Action::CREATE || $decision->action === Action::UPDATE)) {
                $rowsToUpsert[] = $parsed;
            }

            if ($onDecision !== null) {
                $onDecision($decision);
            }
        }

        if ($apply && $repository !== null && $rowsToUpsert !== []) {
            $repository->upsertBatch($rowsToUpsert);
        }
    }

    /**
     * @param null|array{
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     course_code: string,
     *     role: string,
     *     starts_at: DateTimeImmutable,
     *     ends_at: DateTimeImmutable,
     *     status: string,
     *     source_updated_at: DateTimeImmutable
     * } $existing
     * @param array<string, string> $rawRow
     */
    private function decideAgainstDatabase(ParsedRow $parsed, ?array $existing, array $rawRow): RowDecision
    {
        if ($existing === null) {
            return new RowDecision(
                line: $parsed->line,
                action: Action::CREATE,
                reason: Reason::OK,
                message: 'New enrolment will be created.',
                parsedRow: $parsed,
                rawRow: $rawRow,
            );
        }

        $incomingMicros = $parsed->updatedAtMicros();
        $storedMicros = ((int) $existing['source_updated_at']->format('U') * 1_000_000)
            + (int) $existing['source_updated_at']->format('u');

        if ($incomingMicros < $storedMicros) {
            return new RowDecision(
                line: $parsed->line,
                action: Action::SKIP,
                reason: Reason::STALE_SOURCE,
                message: sprintf(
                    'Incoming source_updated_at (%s) is older than stored value (%s).',
                    $parsed->sourceUpdatedAt->format('Y-m-d\TH:i:s\Z'),
                    $existing['source_updated_at']->format('Y-m-d\TH:i:s\Z')
                ),
                parsedRow: $parsed,
                rawRow: $rawRow,
            );
        }

        if ($this->matchesStored($parsed, $existing)) {
            return new RowDecision(
                line: $parsed->line,
                action: Action::UNCHANGED,
                reason: Reason::OK,
                message: 'Stored enrolment already matches.',
                parsedRow: $parsed,
                rawRow: $rawRow,
            );
        }

        return new RowDecision(
            line: $parsed->line,
            action: Action::UPDATE,
            reason: Reason::OK,
            message: 'Existing enrolment will be updated.',
            parsedRow: $parsed,
            rawRow: $rawRow,
        );
    }

    /**
     * @param array{
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     course_code: string,
     *     role: string,
     *     starts_at: DateTimeImmutable,
     *     ends_at: DateTimeImmutable,
     *     status: string,
     *     source_updated_at: DateTimeImmutable
     * } $existing
     */
    private function matchesStored(ParsedRow $parsed, array $existing): bool
    {
        return $parsed->firstName === $existing['first_name']
            && $parsed->lastName === $existing['last_name']
            && $parsed->role->value === $existing['role']
            && $parsed->status->value === $existing['status']
            && $parsed->startsAt->format('Y-m-d H:i:s.u') === $existing['starts_at']->format('Y-m-d H:i:s.u')
            && $parsed->endsAt->format('Y-m-d H:i:s.u') === $existing['ends_at']->format('Y-m-d H:i:s.u')
            && $parsed->sourceUpdatedAt->format('Y-m-d H:i:s.u') === $existing['source_updated_at']->format('Y-m-d H:i:s.u');
    }

    private function inFileReasonMessage(Reason $reason, int $firstLine): string
    {
        return match ($reason) {
            Reason::ROLE_CONFLICT_IN_FILE => 'Conflicting roles found in file for the same email and course_code.',
            Reason::STALE_SOURCE => sprintf(
                'Duplicate (email, course_code, role) with older source_updated_at than line %d.',
                $firstLine
            ),
            Reason::DUPLICATE_IN_FILE => sprintf(
                'Duplicate (email, course_code, role) already seen at line %d.',
                $firstLine
            ),
            default => '',
        };
    }
}
