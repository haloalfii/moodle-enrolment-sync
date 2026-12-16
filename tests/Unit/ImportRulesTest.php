<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Domain\RowDecision;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportService;
use PHPUnit\Framework\TestCase;

final class ImportRulesTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/enrolment-sync-unit-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->tempDir . '/*') ?: [];
        foreach ($files as $file) {
            @unlink($file);
        }
        @rmdir($this->tempDir);
    }

    public function testSampleCsvDryRunMatchesExpectedDecisions(): void
    {
        $samplePath = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        $decisions = [];
        $summary = (new ImportService())->preview($samplePath, function (RowDecision $d) use (&$decisions): void {
            $decisions[$d->line] = $d->toContractArray();
        });

        self::assertSame(36, $summary->totalRows);
        self::assertSame(32, $summary->created);
        self::assertSame(2, $summary->skipped);
        self::assertSame(2, $summary->conflict);

        self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $decisions[5]);
        self::assertSame(['line' => 10, 'action' => 'skip', 'reason' => 'missing_field'], $decisions[10]);
        self::assertSame(['line' => 15, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $decisions[15]);
        self::assertSame(['line' => 16, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $decisions[16]);
        self::assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $decisions[1]);
    }

    public function testInvalidRowsDoNotTriggerConflictsOrDuplicates(): void
    {
        $csv = implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'alice@example.com,Alice,Ng,CS101,teacher,2026-03-10T09:00:00,2026-03-01T09:00:00,active,2026-02-01T08:00:00',
            'alice@example.com,Alice,Ng,CS101,student,2026-03-10T09:00:00,2026-10-01T09:00:00,active,2026-02-02T08:00:00',
            'alice@example.com,Alice,Ng,CS101,student,bad-date,2026-10-01T09:00:00,active,2026-02-03T08:00:00',
        ]);
        $file = $this->writeCsv('validation_order.csv', $csv);

        $decisions = [];
        (new ImportService())->preview($file, function (RowDecision $d) use (&$decisions): void {
            $decisions[] = $d->toContractArray();
        });

        self::assertSame([
            ['line' => 1, 'action' => 'skip', 'reason' => 'ends_before_start'],
            ['line' => 2, 'action' => 'create', 'reason' => 'ok'],
            ['line' => 3, 'action' => 'skip', 'reason' => 'bad_date'],
        ], $decisions);
    }

    public function testDuplicateAndStaleSourceWithinSameFile(): void
    {
        $csv = implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'bob@example.com,Bob,Lee,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00',
            'BOB@EXAMPLE.COM,Bob,Lee,math101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00',
            'bob@example.com,Bob,Lee,MATH101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-09T08:00:00',
        ]);
        $file = $this->writeCsv('dups.csv', $csv);

        $decisions = [];
        (new ImportService())->preview($file, function (RowDecision $d) use (&$decisions): void {
            $decisions[] = $d->toContractArray();
        });

        self::assertSame([
            ['line' => 1, 'action' => 'create', 'reason' => 'ok'],
            ['line' => 2, 'action' => 'skip', 'reason' => 'duplicate_in_file'],
            ['line' => 3, 'action' => 'skip', 'reason' => 'stale_source'],
        ], $decisions);
    }

    public function testRoleConflictMarksAllMatchingRowsInFile(): void
    {
        $csv = implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'c@example.com,Cara,Lim,BIO101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00',
            'c@example.com,Cara,Lim,BIO101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00',
            'c@example.com,Cara,Lim,BIO101,assistant,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-11T08:00:00',
        ]);
        $file = $this->writeCsv('conflict.csv', $csv);

        $decisions = [];
        (new ImportService())->preview($file, function (RowDecision $d) use (&$decisions): void {
            $decisions[] = $d->toContractArray();
        });

        self::assertSame([
            ['line' => 1, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'],
            ['line' => 2, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'],
            ['line' => 3, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'],
        ], $decisions);
    }

    public function testThrowsClearExceptionOnMissingFileOrMissingHeaders(): void
    {
        $service = new ImportService();

        try {
            $service->preview($this->tempDir . '/does_not_exist.csv');
            self::fail('Expected ImportException for missing file.');
        } catch (ImportException $e) {
            self::assertStringContainsString('not found', $e->getMessage());
        }

        $badHeader = $this->writeCsv('bad_header.csv', "email,first_name\nuser@example.com,Jane\n");
        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('missing required header');
        $service->preview($badHeader);
    }

    private function writeCsv(string $name, string $content): string
    {
        $path = $this->tempDir . '/' . $name;
        file_put_contents($path, $content);
        return $path;
    }
}

