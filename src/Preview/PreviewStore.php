<?php

declare(strict_types=1);

namespace EnrolmentSync\Preview;

use EnrolmentSync\Domain\ImportSummary;
use EnrolmentSync\Domain\RowDecision;
use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportService;

final class PreviewStore
{
    private readonly string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        $envDir = getenv('PREVIEW_STORAGE_DIR');
        $resolved = $baseDir ?? ($envDir !== false && $envDir !== '' ? $envDir : sys_get_temp_dir() . '/enrolment-sync-previews');
        $this->baseDir = rtrim($resolved, '/');
    }

    /**
     * Creates a preview session for the given CSV file, streaming decisions & rejects.csv to disk.
     *
     * @return array{
     *     id: string,
     *     token: string,
     *     filename: string,
     *     file_sha256: string,
     *     created_at: string,
     *     applied: bool,
     *     summary: array<string, int|float>
     * }
     */
    public function createFromFile(
        ImportService $importService,
        string $sourcePath,
        string $originalFilename,
        bool $copyFile = true
    ): array {
        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new ImportException(sprintf('File not found or unreadable: %s', $sourcePath));
        }

        $fileHash = hash_file('sha256', $sourcePath);
        if ($fileHash === false) {
            throw new ImportException('Failed to hash source CSV file.');
        }

        $id = bin2hex(random_bytes(12));
        $token = bin2hex(random_bytes(24));
        $dir = $this->sessionDir($id);

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new ImportException(sprintf('Unable to create preview directory: %s', $dir));
        }

        $storedCsvPath = $dir . '/source.csv';
        if ($copyFile) {
            if (!copy($sourcePath, $storedCsvPath)) {
                throw new ImportException('Failed to store uploaded CSV file.');
            }
        } else {
            $storedCsvPath = realpath($sourcePath) ?: $sourcePath;
        }

        $decisionsPath = $dir . '/decisions.jsonl';
        $rejectsPath = $dir . '/rejects.csv';

        $decisionsHandle = fopen($decisionsPath, 'wb');
        $rejectsHandle = fopen($rejectsPath, 'wb');
        if ($decisionsHandle === false || $rejectsHandle === false) {
            throw new ImportException('Failed to open preview output streams.');
        }

        $rejectHeaders = array_merge(['line', 'action', 'reason', 'error_message'], CsvReader::REQUIRED_COLUMNS);
        fputcsv($rejectsHandle, $rejectHeaders, ',', '"', '');

        try {
            $summary = $importService->preview(
                $storedCsvPath,
                function (RowDecision $decision) use ($decisionsHandle, $rejectsHandle): void {
                    $parsed = $decision->parsedRow;
                    $raw = $decision->rawRow;

                    $record = [
                        'line' => $decision->line,
                        'action' => $decision->action->value,
                        'reason' => $decision->reason->value,
                        'message' => $decision->message,
                        'email' => $parsed !== null ? $parsed->email : ($raw['email'] ?? ''),
                        'first_name' => $parsed !== null ? $parsed->firstName : ($raw['first_name'] ?? ''),
                        'last_name' => $parsed !== null ? $parsed->lastName : ($raw['last_name'] ?? ''),
                        'course_code' => $parsed !== null ? $parsed->courseCode : ($raw['course_code'] ?? ''),
                        'role' => $parsed !== null ? $parsed->role->value : ($raw['role'] ?? ''),
                        'status' => $parsed !== null ? $parsed->status->value : ($raw['status'] ?? ''),
                        'starts_at' => $parsed !== null ? $parsed->startsAt->format('Y-m-d\TH:i:s\Z') : ($raw['starts_at'] ?? ''),
                        'ends_at' => $parsed !== null ? $parsed->endsAt->format('Y-m-d\TH:i:s\Z') : ($raw['ends_at'] ?? ''),
                        'source_updated_at' => $parsed !== null ? $parsed->sourceUpdatedAt->format('Y-m-d\TH:i:s\Z') : ($raw['source_updated_at'] ?? ''),
                    ];

                    fwrite($decisionsHandle, json_encode($record, JSON_THROW_ON_ERROR) . "\n");

                    if ($decision->isRejected()) {
                        fputcsv(
                            $rejectsHandle,
                            [
                                (string) $decision->line,
                                $decision->action->value,
                                $decision->reason->value,
                                $decision->message,
                                $raw['email'] ?? '',
                                $raw['first_name'] ?? '',
                                $raw['last_name'] ?? '',
                                $raw['course_code'] ?? '',
                                $raw['role'] ?? '',
                                $raw['starts_at'] ?? '',
                                $raw['ends_at'] ?? '',
                                $raw['status'] ?? '',
                                $raw['source_updated_at'] ?? '',
                            ],
                            ',',
                            '"',
                            ''
                        );
                    }
                },
                includeRawRow: true
            );
        } catch (\Throwable $e) {
            fclose($decisionsHandle);
            fclose($rejectsHandle);
            $this->cleanupDir($dir);
            throw $e;
        }

        fclose($decisionsHandle);
        fclose($rejectsHandle);

        $meta = [
            'id' => $id,
            'token' => $token,
            'filename' => $originalFilename,
            'source_path' => $storedCsvPath,
            'file_sha256' => $fileHash,
            'created_at' => gmdate('c'),
            'applied' => false,
            'summary' => $summary->toArray(),
        ];

        $this->writeMeta($id, $meta);

        return $meta;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(string $id): array
    {
        $metaPath = $this->sessionDir($id) . '/meta.json';
        if (!is_file($metaPath)) {
            throw new ImportException('Preview session not found.');
        }

        $raw = file_get_contents($metaPath);
        if ($raw === false) {
            throw new ImportException('Failed to read preview metadata.');
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        return $decoded;
    }

    /**
     * Verifies a preview token for a given session ID or file path.
     *
     * @return array<string, mixed>
     */
    public function verifyTokenById(string $id, string $token): array
    {
        $meta = $this->getMeta($id);
        $expectedToken = (string) ($meta['token'] ?? '');
        if ($token === '' || !hash_equals($expectedToken, $token)) {
            throw new ImportException('Invalid or missing preview token.');
        }

        $sourcePath = (string) ($meta['source_path'] ?? '');
        $expectedHash = (string) ($meta['file_sha256'] ?? '');
        $actualHash = is_file($sourcePath) ? hash_file('sha256', $sourcePath) : false;

        if ($actualHash === false || !hash_equals($expectedHash, $actualHash)) {
            throw new ImportException('Source file changed or missing since preview was generated.');
        }

        return $meta;
    }

    /**
     * Verifies an MCP-style token against a file path (scans matching session token).
     *
     * @return array<string, mixed>
     */
    public function verifyTokenForFile(string $filePath, string $token): array
    {
        if ($token === '') {
            throw new ImportException('apply_import requires a valid preview_token issued by preview_import.');
        }

        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new ImportException(sprintf('File not found or unreadable: %s', $filePath));
        }

        $actualHash = hash_file('sha256', $filePath);
        if ($actualHash === false) {
            throw new ImportException('Unable to hash file for token verification.');
        }

        if (!is_dir($this->baseDir)) {
            throw new ImportException('No preview sessions found. Run preview_import first.');
        }

        $entries = scandir($this->baseDir);
        if ($entries === false) {
            throw new ImportException('Failed to inspect preview storage.');
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $metaPath = $this->baseDir . '/' . $entry . '/meta.json';
            if (!is_file($metaPath)) {
                continue;
            }
            $raw = file_get_contents($metaPath);
            if ($raw === false) {
                continue;
            }
            $meta = json_decode($raw, true);
            if (!is_array($meta)) {
                continue;
            }
            $storedToken = (string) ($meta['token'] ?? '');
            if ($storedToken !== '' && hash_equals($storedToken, $token)) {
                $storedHash = (string) ($meta['file_sha256'] ?? '');
                if (!hash_equals($storedHash, $actualHash)) {
                    throw new ImportException('preview_token does not match this file content; run preview_import again.');
                }
                return $meta;
            }
        }

        throw new ImportException('Invalid preview_token; run preview_import for this file first.');
    }

    public function markApplied(string $id, ImportSummary $summary): void
    {
        $meta = $this->getMeta($id);
        $meta['applied'] = true;
        $meta['applied_at'] = gmdate('c');
        $meta['applied_summary'] = $summary->toArray();
        $this->writeMeta($id, $meta);
    }

    /**
     * @return array{
     *     items: list<array<string, mixed>>,
     *     page: int,
     *     per_page: int,
     *     total: int,
     *     total_pages: int
     * }
     */
    public function queryRows(
        string $id,
        ?string $action = null,
        ?string $reason = null,
        ?string $search = null,
        int $page = 1,
        int $perPage = 50
    ): array {
        $decisionsPath = $this->sessionDir($id) . '/decisions.jsonl';
        if (!is_file($decisionsPath)) {
            throw new ImportException('Preview session not found.');
        }

        $page = max(1, $page);
        $perPage = max(1, min(200, $perPage));
        $offset = ($page - 1) * $perPage;

        $actionFilter = $action !== null && $action !== '' ? strtolower(trim($action)) : null;
        $reasonFilter = $reason !== null && $reason !== '' ? strtolower(trim($reason)) : null;
        $searchFilter = $search !== null && trim($search) !== '' ? mb_strtolower(trim($search), 'UTF-8') : null;

        $handle = fopen($decisionsPath, 'rb');
        if ($handle === false) {
            throw new ImportException('Unable to read preview decisions.');
        }

        $matchedTotal = 0;
        $items = [];

        try {
            while (($line = fgets($handle)) !== false) {
                $row = json_decode($line, true);
                if (!is_array($row)) {
                    continue;
                }

                if ($actionFilter !== null && ($row['action'] ?? '') !== $actionFilter) {
                    continue;
                }

                if ($reasonFilter !== null && ($row['reason'] ?? '') !== $reasonFilter) {
                    continue;
                }

                if ($searchFilter !== null) {
                    $haystack = mb_strtolower(
                        sprintf(
                            '%s %s %s %s %s',
                            (string) ($row['email'] ?? ''),
                            (string) ($row['first_name'] ?? ''),
                            (string) ($row['last_name'] ?? ''),
                            (string) ($row['course_code'] ?? ''),
                            (string) ($row['message'] ?? '')
                        ),
                        'UTF-8'
                    );
                    if (!str_contains($haystack, $searchFilter)) {
                        continue;
                    }
                }

                if ($matchedTotal >= $offset && count($items) < $perPage) {
                    $items[] = $row;
                }
                $matchedTotal++;
            }
        } finally {
            fclose($handle);
        }

        $totalPages = $matchedTotal === 0 ? 1 : (int) ceil($matchedTotal / $perPage);

        return [
            'items' => $items,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $matchedTotal,
            'total_pages' => $totalPages,
        ];
    }

    public function rejectsPath(string $id): string
    {
        $path = $this->sessionDir($id) . '/rejects.csv';
        if (!is_file($path)) {
            throw new ImportException('Rejects CSV not found for preview session.');
        }
        return $path;
    }

    private function sessionDir(string $id): string
    {
        if (preg_match('/^[a-f0-9]{24}$/', $id) !== 1) {
            throw new ImportException('Invalid preview ID.');
        }

        return $this->baseDir . '/' . $id;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function writeMeta(string $id, array $meta): void
    {
        $metaPath = $this->sessionDir($id) . '/meta.json';
        file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    }

    private function cleanupDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = scandir($dir);
        if ($files !== false) {
            foreach ($files as $file) {
                if ($file !== '.' && $file !== '..') {
                    @unlink($dir . '/' . $file);
                }
            }
        }
        @rmdir($dir);
    }
}
