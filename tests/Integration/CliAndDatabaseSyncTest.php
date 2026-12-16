<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Preview\PreviewStore;

final class CliAndDatabaseSyncTest extends DatabaseTestCase
{
    public function testDryRunDoesNotModifyDatabaseAndMatchesJsonContract(): void
    {
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        $output = $this->runCli(['import', '--file', $sample, '--dry-run', '--format=json'], $exitCode);

        self::assertSame(0, $exitCode, $output['stderr']);
        $decoded = json_decode($output['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('rows', $decoded);
        self::assertCount(36, $decoded['rows']);
        self::assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $decoded['rows'][0]);

        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
        self::assertSame(0, $count);
    }

    public function testApplyIsIdempotentAndProtectsAgainstStaleSource(): void
    {
        $csvV1 = $this->writeCsv('v1.csv', implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'ALICE@EXAMPLE.COM,alice,smith,cs101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-15T08:00:00',
        ]));

        $service = new ImportService($this->pdo);

        // First apply -> created
        $first = $service->apply($csvV1);
        self::assertSame(1, $first->created);

        // Second apply of identical file -> unchanged
        $second = $service->apply($csvV1);
        self::assertSame(1, $second->unchanged);
        self::assertSame(0, $second->created);
        self::assertSame(0, $second->updated);

        // Older source_updated_at -> skipped as stale_source, DB untouched
        $csvOlder = $this->writeCsv('older.csv', implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'alice@example.com,Alice,OldName,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-02-10T08:00:00',
        ]));
        $olderResult = $service->apply($csvOlder);
        self::assertSame(1, $olderResult->skipped);
        self::assertSame(0, $olderResult->updated);

        $stored = $this->pdo->query("SELECT first_name, last_name, role, status, starts_at AT TIME ZONE 'UTC' AS starts_utc FROM enrolments WHERE email = 'alice@example.com'")->fetch();
        self::assertSame('Alice', $stored['first_name']);
        self::assertSame('Smith', $stored['last_name']);
        self::assertSame('student', $stored['role']);
        self::assertSame('active', $stored['status']);
        self::assertStringStartsWith('2026-03-10 20:00:00', (string) $stored['starts_utc']);

        // Newer source_updated_at -> updated
        $csvNewer = $this->writeCsv('newer.csv', implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'alice@example.com,Alice,Smith,CS101,assistant,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-02-20T08:00:00',
        ]));
        $newerResult = $service->apply($csvNewer);
        self::assertSame(1, $newerResult->updated);

        $updated = $this->pdo->query("SELECT role, status FROM enrolments WHERE email = 'alice@example.com'")->fetch();
        self::assertSame('assistant', $updated['role']);
        self::assertSame('suspended', $updated['status']);
    }

    public function testConcurrentImportsDoNotCorruptData(): void
    {
        $rowsA = ['email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at'];
        $rowsB = ['email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at'];

        for ($i = 1; $i <= 200; $i++) {
            $rowsA[] = "u{$i}@example.com,User{$i},Alpha,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-10T08:00:00";
            $rowsB[] = "u{$i}@example.com,User{$i},Beta,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-02-20T08:00:00";
        }

        $fileA = $this->writeCsv('a.csv', implode("\n", $rowsA));
        $fileB = $this->writeCsv('b.csv', implode("\n", $rowsB));

        $bin = dirname(__DIR__, 2) . '/bin/sync';
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

        $procA = proc_open(['php', $bin, 'import', '--file', $fileA], $descriptors, $pipesA);
        $procB = proc_open(['php', $bin, 'import', '--file', $fileB], $descriptors, $pipesB);

        self::assertIsResource($procA);
        self::assertIsResource($procB);

        fclose($pipesA[0]);
        fclose($pipesB[0]);
        $errA = stream_get_contents($pipesA[2]);
        $errB = stream_get_contents($pipesB[2]);
        fclose($pipesA[1]);
        fclose($pipesA[2]);
        fclose($pipesB[1]);
        fclose($pipesB[2]);

        $codeA = proc_close($procA);
        $codeB = proc_close($procB);

        self::assertSame(0, $codeA, (string) $errA);
        self::assertSame(0, $codeB, (string) $errB);

        $total = (int) $this->pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
        $newestCount = (int) $this->pdo->query("SELECT COUNT(*) FROM enrolments WHERE last_name = 'Beta' AND role = 'teacher'")->fetchColumn();
        self::assertSame(200, $total);
        self::assertSame(200, $newestCount);
    }

    public function testPreviewStoreFilteringAndRejectsCsvGeneration(): void
    {
        $sample = dirname(__DIR__, 2) . '/sample/enrolments_sample.csv';
        $store = new PreviewStore($this->tempDir . '/previews');
        $meta = $store->createFromFile(new ImportService($this->pdo), $sample, 'enrolments_sample.csv');

        $conflicts = $store->queryRows((string) $meta['id'], action: 'conflict');
        self::assertSame(2, $conflicts['total']);

        $skips = $store->queryRows((string) $meta['id'], reason: 'invalid_email');
        self::assertSame(1, $skips['total']);
        self::assertSame(5, $skips['items'][0]['line']);

        $rejectsCsv = file_get_contents($store->rejectsPath((string) $meta['id']));
        self::assertIsString($rejectsCsv);
        self::assertStringContainsString('invalid_email', $rejectsCsv);
        self::assertStringContainsString('role_conflict_in_file', $rejectsCsv);
        self::assertStringContainsString('missing_field', $rejectsCsv);
    }

    public function testCliRejectsInvalidArgumentsGracefully(): void
    {
        $res = $this->runCli(['import', '--format=xml'], $exitCode);
        self::assertSame(2, $exitCode);
        self::assertStringContainsString('Missing required option', $res['stderr']);
    }

    /**
     * @param list<string> $args
     * @return array{stdout: string, stderr: string}
     */
    private function runCli(array $args, ?int &$exitCode): array
    {
        $bin = dirname(__DIR__, 2) . '/bin/sync';
        $cmd = array_merge(['php', $bin], $args);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return ['stdout' => $stdout, 'stderr' => $stderr];
    }
}

