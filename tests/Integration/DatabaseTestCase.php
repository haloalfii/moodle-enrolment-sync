<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use PDO;
use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    protected PDO $pdo;
    protected string $tempDir;

    protected function setUp(): void
    {
        $this->pdo = ConnectionFactory::create(DatabaseConfig::fromEnv());
        (new SchemaManager($this->pdo))->createSchema();
        $this->pdo->exec('TRUNCATE TABLE enrolments, import_runs RESTART IDENTITY');

        $this->tempDir = sys_get_temp_dir() . '/enrolment-sync-int-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->deleteDir($this->tempDir);
    }

    protected function writeCsv(string $name, string $content): string
    {
        $path = $this->tempDir . '/' . $name;
        file_put_contents($path, $content);
        return $path;
    }

    private function deleteDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $dir . '/' . $entry;
            if (is_dir($full)) {
                $this->deleteDir($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($dir);
    }
}

