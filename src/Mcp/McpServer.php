<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use Closure;
use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Preview\PreviewStore;
use PDO;
use Throwable;

final class McpServer
{
    /** @var Closure(): PDO */
    private readonly Closure $pdoFactory;

    /**
     * @param resource $stdin
     * @param resource $stdout
     * @param null|callable(): PDO $pdoFactory
     */
    public function __construct(
        private $stdin = STDIN,
        private $stdout = STDOUT,
        ?callable $pdoFactory = null,
        private readonly PreviewStore $previewStore = new PreviewStore(),
    ) {
        $this->pdoFactory = $pdoFactory !== null
            ? Closure::fromCallable($pdoFactory)
            : static function (): PDO {
                $pdo = ConnectionFactory::create(DatabaseConfig::fromEnv());
                (new SchemaManager($pdo))->createSchema();
                return $pdo;
            };
    }

    public function run(): void
    {
        while (($line = fgets($this->stdin)) !== false) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $request = json_decode($trimmed, true);
            if (!is_array($request)) {
                $this->writeResponse([
                    'jsonrpc' => '2.0',
                    'id' => null,
                    'error' => [
                        'code' => -32700,
                        'message' => 'Parse error: invalid JSON.',
                    ],
                ]);
                continue;
            }

            $response = $this->handleRequest($request);
            if ($response !== null) {
                $this->writeResponse($response);
            }
        }
    }

    /**
     * @param array<string, mixed> $request
     * @return null|array<string, mixed>
     */
    public function handleRequest(array $request): ?array
    {
        $hasId = array_key_exists('id', $request);
        $id = $request['id'] ?? null;
        $method = (string) ($request['method'] ?? '');
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        // Notifications (no id) must not receive a response.
        if (!$hasId) {
            return null;
        }

        return match ($method) {
            'initialize' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'protocolVersion' => '2024-11-05',
                    'capabilities' => [
                        'tools' => new \stdClass(),
                    ],
                    'serverInfo' => [
                        'name' => 'enrolment-sync-mcp',
                        'version' => '1.0.0',
                    ],
                ],
            ],
            'ping' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => new \stdClass(),
            ],
            'tools/list' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => [
                    'tools' => $this->toolDefinitions(),
                ],
            ],
            'tools/call' => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'result' => $this->callTool($params),
            ],
            default => [
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => [
                    'code' => -32601,
                    'message' => sprintf('Method not found: %s', $method),
                ],
            ],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function toolDefinitions(): array
    {
        return [
            [
                'name' => 'preview_import',
                'description' => 'Dry-run an enrolment CSV import without modifying the database and issue a preview_token required by apply_import.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file_path' => [
                            'type' => 'string',
                            'description' => 'Path to the CSV file to preview.',
                        ],
                        'action_filter' => [
                            'type' => 'string',
                            'enum' => ['create', 'update', 'unchanged', 'skip', 'conflict'],
                            'description' => 'Optional action filter for returned sample rows.',
                        ],
                        'limit' => [
                            'type' => 'integer',
                            'minimum' => 1,
                            'maximum' => 200,
                            'description' => 'Maximum number of preview rows to return (default 50).',
                        ],
                    ],
                    'required' => ['file_path'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply an enrolment CSV import to PostgreSQL. Refuses to run without a valid preview_token issued by preview_import for the same file.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'file_path' => [
                            'type' => 'string',
                            'description' => 'Path to the CSV file to apply.',
                        ],
                        'preview_token' => [
                            'type' => 'string',
                            'description' => 'Token previously issued by preview_import for the exact same file.',
                        ],
                    ],
                    'required' => ['file_path', 'preview_token'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        try {
            $payload = match ($name) {
                'preview_import' => $this->toolPreviewImport($args),
                'apply_import' => $this->toolApplyImport($args),
                default => throw new \InvalidArgumentException(sprintf('Unknown tool: %s', $name)),
            };

            return [
                'content' => [
                    [
                        'type' => 'text',
                        'text' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
                    ],
                ],
                'isError' => false,
            ];
        } catch (Throwable $e) {
            return [
                'content' => [
                    [
                        'type' => 'text',
                        'text' => $e->getMessage(),
                    ],
                ],
                'isError' => true,
            ];
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function toolPreviewImport(array $args): array
    {
        $filePath = trim((string) ($args['file_path'] ?? ''));
        if ($filePath === '') {
            throw new \InvalidArgumentException('file_path is required.');
        }

        $actionFilter = isset($args['action_filter']) ? (string) $args['action_filter'] : null;
        $limit = isset($args['limit']) ? max(1, min(200, (int) $args['limit'])) : 50;

        $pdo = ($this->pdoFactory)();
        $service = new ImportService($pdo);
        $meta = $this->previewStore->createFromFile($service, $filePath, basename($filePath), copyFile: false);
        $rows = $this->previewStore->queryRows((string) $meta['id'], action: $actionFilter, page: 1, perPage: $limit);

        return [
            'preview_id' => $meta['id'],
            'preview_token' => $meta['token'],
            'file_path' => $filePath,
            'file_sha256' => $meta['file_sha256'],
            'summary' => $meta['summary'],
            'rows' => $rows['items'],
            'matching_rows_total' => $rows['total'],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function toolApplyImport(array $args): array
    {
        $filePath = trim((string) ($args['file_path'] ?? ''));
        $token = trim((string) ($args['preview_token'] ?? ''));

        if ($filePath === '') {
            throw new \InvalidArgumentException('file_path is required.');
        }

        $meta = $this->previewStore->verifyTokenForFile($filePath, $token);
        if (($meta['applied'] ?? false) === true) {
            throw new \RuntimeException('This preview_token has already been applied. Run preview_import again if needed.');
        }

        $pdo = ($this->pdoFactory)();
        $service = new ImportService($pdo);
        $summary = $service->apply($filePath, basename($filePath));
        $this->previewStore->markApplied((string) $meta['id'], $summary);

        return [
            'preview_id' => $meta['id'],
            'file_path' => $filePath,
            'applied' => true,
            'summary' => $summary->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $response
     */
    private function writeResponse(array $response): void
    {
        fwrite($this->stdout, json_encode($response, JSON_THROW_ON_ERROR) . "\n");
        fflush($this->stdout);
    }
}
