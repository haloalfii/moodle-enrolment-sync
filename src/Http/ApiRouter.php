<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Database\SchemaManager;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Preview\PreviewStore;
use PDO;
use PDOException;
use Throwable;

final class ApiRouter
{
    public function __construct(
        private readonly PreviewStore $previewStore = new PreviewStore(),
    ) {
    }

    public function dispatch(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-Preview-Token');

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method === 'OPTIONS') {
            http_response_code(204);
            return;
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) ? rtrim($path, '/') : '/';
        if ($path === '') {
            $path = '/';
        }

        try {
            if ($method === 'GET' && $path === '/api/health') {
                $this->handleHealth();
                return;
            }

            if ($method === 'GET' && $path === '/api/enrolments/stats') {
                $this->handleStats();
                return;
            }

            if ($method === 'POST' && $path === '/api/imports/preview') {
                $this->handlePreview();
                return;
            }

            if ($method === 'GET' && preg_match('#^/api/imports/([a-f0-9]{24})/rows$#', $path, $matches) === 1) {
                $this->handleRows($matches[1]);
                return;
            }

            if ($method === 'GET' && preg_match('#^/api/imports/([a-f0-9]{24})/rejects\.csv$#', $path, $matches) === 1) {
                $this->handleRejectsDownload($matches[1]);
                return;
            }

            if ($method === 'POST' && preg_match('#^/api/imports/([a-f0-9]{24})/apply$#', $path, $matches) === 1) {
                $this->handleApply($matches[1]);
                return;
            }

            $this->jsonResponse(404, ['error' => 'Endpoint not found.', 'code' => 'not_found']);
        } catch (ImportException $e) {
            $status = str_contains(strtolower($e->getMessage()), 'token') ? 403 : 422;
            if (str_contains(strtolower($e->getMessage()), 'not found')) {
                $status = 404;
            }
            $this->jsonResponse($status, ['error' => $e->getMessage(), 'code' => 'import_error']);
        } catch (PDOException $e) {
            $this->jsonResponse(500, ['error' => 'Database error: ' . $e->getMessage(), 'code' => 'database_error']);
        } catch (Throwable $e) {
            $this->jsonResponse(500, ['error' => 'Internal server error: ' . $e->getMessage(), 'code' => 'internal_error']);
        }
    }

    private function handleHealth(): void
    {
        $pdo = $this->connectDb();
        $pdo->query('SELECT 1');

        $this->jsonResponse(200, [
            'status' => 'ok',
            'database' => 'connected',
        ]);
    }

    private function handleStats(): void
    {
        $pdo = $this->connectDb();
        $total = (int) $pdo->query('SELECT COUNT(*) FROM enrolments')->fetchColumn();
        $runsStmt = $pdo->query(
            'SELECT id, source_name, total_rows, created_count, updated_count, '
            . 'unchanged_count, skipped_count, conflict_count, applied_at '
            . 'FROM import_runs ORDER BY id DESC LIMIT 10'
        );
        $runs = $runsStmt !== false ? $runsStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $this->jsonResponse(200, [
            'total_enrolments' => $total,
            'recent_runs' => $runs,
        ]);
    }

    private function handlePreview(): void
    {
        if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
            $this->jsonResponse(400, ['error' => 'No CSV file uploaded under field "file".', 'code' => 'missing_file']);
            return;
        }

        $upload = $_FILES['file'];
        $uploadError = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            $this->jsonResponse(400, [
                'error' => $this->uploadErrorMessage($uploadError),
                'code' => 'upload_error',
            ]);
            return;
        }

        $tmpPath = (string) ($upload['tmp_name'] ?? '');
        $originalName = basename((string) ($upload['name'] ?? 'enrolments.csv'));

        $pdo = $this->connectDb();
        $importService = new ImportService($pdo);
        $meta = $this->previewStore->createFromFile($importService, $tmpPath, $originalName, copyFile: true);
        $initialRows = $this->previewStore->queryRows((string) $meta['id'], page: 1, perPage: 50);

        $this->jsonResponse(200, [
            'preview_id' => $meta['id'],
            'token' => $meta['token'],
            'filename' => $meta['filename'],
            'summary' => $meta['summary'],
            'rows' => $initialRows,
        ]);
    }

    private function handleRows(string $previewId): void
    {
        $action = isset($_GET['action']) ? (string) $_GET['action'] : null;
        $reason = isset($_GET['reason']) ? (string) $_GET['reason'] : null;
        $search = isset($_GET['search']) ? (string) $_GET['search'] : null;
        $page = isset($_GET['page']) ? (int) $_GET['page'] : 1;
        $perPage = isset($_GET['per_page']) ? (int) $_GET['per_page'] : 50;

        $result = $this->previewStore->queryRows($previewId, $action, $reason, $search, $page, $perPage);
        $this->jsonResponse(200, $result);
    }

    private function handleRejectsDownload(string $previewId): void
    {
        $rejectsPath = $this->previewStore->rejectsPath($previewId);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rejects.csv"');
        header('Content-Length: ' . (string) filesize($rejectsPath));
        readfile($rejectsPath);
    }

    private function handleApply(string $previewId): void
    {
        $rawBody = file_get_contents('php://input');
        $payload = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : [];
        $token = '';
        if (is_array($payload) && isset($payload['token'])) {
            $token = (string) $payload['token'];
        } elseif (isset($_SERVER['HTTP_X_PREVIEW_TOKEN'])) {
            $token = (string) $_SERVER['HTTP_X_PREVIEW_TOKEN'];
        }

        $meta = $this->previewStore->verifyTokenById($previewId, $token);
        if (($meta['applied'] ?? false) === true) {
            $this->jsonResponse(409, [
                'error' => 'This preview has already been applied. Upload/preview again if you want to re-run.',
                'code' => 'already_applied',
            ]);
            return;
        }

        $pdo = $this->connectDb();
        $importService = new ImportService($pdo);
        $summary = $importService->apply(
            (string) $meta['source_path'],
            (string) $meta['filename']
        );

        $this->previewStore->markApplied($previewId, $summary);

        $this->jsonResponse(200, [
            'preview_id' => $previewId,
            'filename' => $meta['filename'],
            'summary' => $summary->toArray(),
        ]);
    }

    private function connectDb(): PDO
    {
        $pdo = ConnectionFactory::create(DatabaseConfig::fromEnv());
        (new SchemaManager($pdo))->createSchema();

        return $pdo;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonResponse(int $status, array $data): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_THROW_ON_ERROR);
    }

    private function uploadErrorMessage(int $errorCode): string
    {
        return match ($errorCode) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Uploaded CSV exceeds server upload size limit.',
            UPLOAD_ERR_PARTIAL => 'File upload was interrupted and only partially received.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            default => sprintf('File upload failed with error code %d.', $errorCode),
        };
    }
}
