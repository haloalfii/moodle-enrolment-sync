<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Mcp\McpServer;
use EnrolmentSync\Preview\PreviewStore;

final class McpServerTest extends DatabaseTestCase
{
    public function testApplyImportRefusesWithoutValidPreviewTokenForSameFile(): void
    {
        $csv = $this->writeCsv('mcp.csv', implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'mcp@example.com,Mcp,User,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
        ]));

        $otherCsv = $this->writeCsv('other.csv', implode("\n", [
            'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at',
            'other@example.com,Other,User,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00',
        ]));

        $store = new PreviewStore($this->tempDir . '/mcp-previews');
        $server = new McpServer(
            stdin: fopen('php://memory', 'rb'),
            stdout: fopen('php://memory', 'wb'),
            pdoFactory: fn () => $this->pdo,
            previewStore: $store,
        );

        // 1. apply_import without preview token fails
        $noTokenResp = $server->handleRequest([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'apply_import',
                'arguments' => ['file_path' => $csv, 'preview_token' => 'bogus'],
            ],
        ]);
        self::assertTrue($noTokenResp['result']['isError']);

        // 2. preview_import issues a token
        $previewResp = $server->handleRequest([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => [
                'name' => 'preview_import',
                'arguments' => ['file_path' => $csv],
            ],
        ]);
        self::assertFalse($previewResp['result']['isError']);
        $previewPayload = json_decode((string) $previewResp['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        $token = (string) $previewPayload['preview_token'];
        self::assertNotEmpty($token);

        // 3. apply_import with token on a DIFFERENT file fails
        $wrongFileResp = $server->handleRequest([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'apply_import',
                'arguments' => ['file_path' => $otherCsv, 'preview_token' => $token],
            ],
        ]);
        self::assertTrue($wrongFileResp['result']['isError']);

        // 4. apply_import with token on the SAME file succeeds
        $applyResp = $server->handleRequest([
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => [
                'name' => 'apply_import',
                'arguments' => ['file_path' => $csv, 'preview_token' => $token],
            ],
        ]);
        self::assertFalse($applyResp['result']['isError']);

        $count = (int) $this->pdo->query("SELECT COUNT(*) FROM enrolments WHERE email = 'mcp@example.com'")->fetchColumn();
        self::assertSame(1, $count);
    }
}

