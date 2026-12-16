<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\RowDecision;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportService;
use InvalidArgumentException;
use JsonException;
use PDOException;
use Throwable;

final class ConsoleApplication
{
    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(
        private $stdout = STDOUT,
        private $stderr = STDERR,
    ) {
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? null;

        if ($command === null || $command === '--help' || $command === '-h') {
            $this->printUsage();
            return $command === null ? 2 : 0;
        }

        try {
            return match ($command) {
                'create-schema' => $this->handleCreateSchema(array_slice($argv, 2)),
                'import' => $this->handleImport(array_slice($argv, 2)),
                default => $this->fail(sprintf('Unknown command "%s".', $command), 2, showUsage: true),
            };
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage(), 2, showUsage: true);
        } catch (ImportException $e) {
            return $this->fail($e->getMessage(), 1);
        } catch (PDOException $e) {
            return $this->fail('Database error: ' . $e->getMessage(), 1);
        } catch (Throwable $e) {
            return $this->fail('Unexpected error: ' . $e->getMessage(), 1);
        }
    }

    /**
     * @param list<string> $args
     */
    private function handleCreateSchema(array $args): int
    {
        if ($args !== []) {
            throw new InvalidArgumentException(
                sprintf('Unexpected argument(s) for create-schema: %s', implode(' ', $args))
            );
        }

        $pdo = ConnectionFactory::create(DatabaseConfig::fromEnv());
        (new SchemaManager($pdo))->createSchema();

        fwrite($this->stdout, "Schema created successfully.\n");
        return 0;
    }

    /**
     * @param list<string> $args
     */
    private function handleImport(array $args): int
    {
        $options = $this->parseImportArgs($args);
        $pdo = ConnectionFactory::create(DatabaseConfig::fromEnv());
        $service = new ImportService($pdo);

        if ($options['format'] === 'json') {
            return $this->runJsonImport($service, $options['file'], $options['dryRun']);
        }

        return $this->runTextImport($service, $options['file'], $options['dryRun']);
    }

    private function runJsonImport(ImportService $service, string $file, bool $dryRun): int
    {
        if ($dryRun) {
            fwrite($this->stdout, '{"rows":[');
            $first = true;

            $service->preview($file, function (RowDecision $decision) use (&$first): void {
                $encoded = json_encode($decision->toContractArray(), JSON_THROW_ON_ERROR);
                fwrite($this->stdout, ($first ? '' : ',') . $encoded);
                $first = false;
            });

            fwrite($this->stdout, "]}\n");
            return 0;
        }

        fwrite($this->stdout, '{"rows":[');
        $first = true;

        $summary = $service->apply($file, onDecision: function (RowDecision $decision) use (&$first): void {
            $encoded = json_encode($decision->toContractArray(), JSON_THROW_ON_ERROR);
            fwrite($this->stdout, ($first ? '' : ',') . $encoded);
            $first = false;
        });

        try {
            $summaryJson = json_encode($summary->toArray(), JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ImportException('Failed to encode import summary: ' . $e->getMessage(), 0, $e);
        }

        fwrite($this->stdout, '],"summary":' . $summaryJson . "}\n");
        return 0;
    }

    private function runTextImport(ImportService $service, string $file, bool $dryRun): int
    {
        $problems = [];
        $callback = static function (RowDecision $decision) use (&$problems): void {
            if ($decision->isRejected() && count($problems) < 100) {
                $problems[] = $decision;
            }
        };

        $summary = $dryRun
            ? $service->preview($file, $callback)
            : $service->apply($file, onDecision: $callback);

        $modeLabel = $dryRun ? 'DRY-RUN PREVIEW' : 'IMPORT APPLIED';
        fwrite($this->stdout, sprintf("=== %s ===\n", $modeLabel));
        $this->writeSummaryText($summary);

        if ($problems !== []) {
            fwrite($this->stdout, "\nIssues (first " . count($problems) . "):\n");
            foreach ($problems as $decision) {
                fwrite(
                    $this->stdout,
                    sprintf(
                        "  line %d [%s/%s] %s\n",
                        $decision->line,
                        $decision->action->value,
                        $decision->reason->value,
                        $decision->message
                    )
                );
            }
        }

        return 0;
    }

    private function writeSummaryText(ImportSummary $summary): void
    {
        fwrite(
            $this->stdout,
            sprintf(
                "Total rows : %d\nCreated    : %d\nUpdated    : %d\nUnchanged  : %d\nSkipped    : %d\nConflict   : %d\nDuration   : %.2f ms\n",
                $summary->totalRows,
                $summary->created,
                $summary->updated,
                $summary->unchanged,
                $summary->skipped,
                $summary->conflict,
                $summary->durationMs
            )
        );
    }

    /**
     * @param list<string> $args
     * @return array{file: string, dryRun: bool, format: string}
     */
    private function parseImportArgs(array $args): array
    {
        $file = null;
        $dryRun = false;
        $format = 'text';

        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];

            if ($arg === '--dry-run') {
                $dryRun = true;
                continue;
            }

            if ($arg === '--file') {
                if (!isset($args[$i + 1]) || str_starts_with($args[$i + 1], '--')) {
                    throw new InvalidArgumentException('Option --file requires a CSV path.');
                }
                $file = $args[++$i];
                continue;
            }

            if (str_starts_with($arg, '--file=')) {
                $file = substr($arg, strlen('--file='));
                continue;
            }

            if ($arg === '--format') {
                if (!isset($args[$i + 1])) {
                    throw new InvalidArgumentException('Option --format requires json or text.');
                }
                $format = $args[++$i];
                continue;
            }

            if (str_starts_with($arg, '--format=')) {
                $format = substr($arg, strlen('--format='));
                continue;
            }

            throw new InvalidArgumentException(sprintf('Unknown option "%s".', $arg));
        }

        if ($file === null || trim($file) === '') {
            throw new InvalidArgumentException('Missing required option: --file <csv>.');
        }

        if ($format !== 'json' && $format !== 'text') {
            throw new InvalidArgumentException(sprintf('Invalid --format "%s"; expected json or text.', $format));
        }

        return [
            'file' => $file,
            'dryRun' => $dryRun,
            'format' => $format,
        ];
    }

    private function fail(string $message, int $exitCode, bool $showUsage = false): int
    {
        fwrite($this->stderr, 'Error: ' . $message . "\n");
        if ($showUsage) {
            $this->printUsage($this->stderr);
        }
        return $exitCode;
    }

    /**
     * @param null|resource $stream
     */
    private function printUsage($stream = null): void
    {
        $target = $stream ?? $this->stdout;
        fwrite(
            $target,
            "Usage:\n"
            . "  php bin/sync create-schema\n"
            . "  php bin/sync import --file <csv> [--dry-run] [--format=json|text]\n"
        );
    }
}
