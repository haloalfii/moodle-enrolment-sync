# Enrolment Sync

A CSV-to-PostgreSQL enrolment synchronization tool built with a shared PHP 8.4 import core powering a CLI, an HTTP API, a React + TypeScript (Vite) Web UI, and an optional stdio MCP server.

## Architecture

- **Shared Import Core (`src/Import/`, `src/Domain/`, `src/Database/`)**
  - Two-pass streaming CSV reader (`CsvReader`), normalizer (`Normalizer`), validator (`RowValidator`), memory-compact in-file conflict/duplicate index (`CompactKeyIndex`), and chunked PostgreSQL repository (`EnrolmentRepository`).
  - Handles 200,000+ CSV rows comfortably inside `PHP memory_limit=128M` (~38 MB peak memory).
  - Serializes concurrent `apply` runs with a PostgreSQL transaction advisory lock (`pg_advisory_xact_lock`) and guards against stale writes both in PHP and at the SQL `ON CONFLICT ... WHERE` level.
- **CLI (`bin/sync`)**: `create-schema` and `import --file <csv> [--dry-run] [--format=json|text]`.
- **HTTP API (`public/index.php`, `src/Http/ApiRouter.php`)**: preview upload, server-side filtered/paginated preview rows, `rejects.csv` download, and token-verified apply.
- **Web UI (`web/`)**: React + TypeScript (Vite) interface for uploading CSVs, filtering diff previews, applying imports, and downloading `rejects.csv`.
- **MCP Server (`bin/mcp-server`, `src/Mcp/McpServer.php`)**: stdio JSON-RPC server exposing `preview_import` and `apply_import` (enforcing a preview token issued for the exact same file).

## Quick Start (Docker Compose)

Start PostgreSQL 16, the PHP 8.4 HTTP API, and the React Vite frontend:

```bash
docker compose up --build
```

- **Web UI**: http://localhost:5173
- **HTTP API**: http://localhost:8080/api/health
- **PostgreSQL 16**: `localhost:5432` (override host port via `DB_HOST_PORT` if 5432 is already in use, e.g. `DB_HOST_PORT=15432 docker compose up --build`)

## Configuration

All database and service settings are read from environment variables (never hard-coded):

| Variable | Default | Description |
| --- | --- | --- |
| `DB_HOST` | `127.0.0.1` (`db` in Docker) | PostgreSQL host |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | `sync` | PostgreSQL database name |
| `DB_USER` | `sync` | PostgreSQL user |
| `DB_PASSWORD` | `sync` | PostgreSQL password |
| `API_PORT` | `8080` | Host port mapped to the PHP API container |
| `WEB_PORT` | `5173` | Host port mapped to the Vite dev server |
| `PREVIEW_STORAGE_DIR` | System temp `/enrolment-sync-previews` | Directory for streamed preview files and `rejects.csv` |

## Running CLI Commands

Locally (ensure PHP 8.4+ with `pdo_pgsql`, `pgsql`, `intl`, `mbstring` and `composer install`):

```bash
php bin/sync create-schema
php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
php bin/sync import --file sample/enrolments_sample.csv --format=text
```

Inside the running `api` Docker container:

```bash
docker compose exec api php bin/sync create-schema
docker compose exec api php -d memory_limit=128M bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json
```

## Running the Web UI Locally (Without Docker for Node)

```bash
# Terminal 1: start PostgreSQL and create schema
DB_HOST_PORT=15432 docker compose up -d db
DB_HOST=127.0.0.1 DB_PORT=15432 php bin/sync create-schema

# Terminal 2: start PHP API
DB_HOST=127.0.0.1 DB_PORT=15432 php -d memory_limit=128M -d upload_max_filesize=64M -d post_max_size=64M -S 127.0.0.1:8080 -t public

# Terminal 3: start Vite frontend
cd web && npm install && npm run dev
```

## Running the MCP Server (stdio)

```bash
php bin/mcp-server
```

Tools exposed:
- `preview_import(file_path, action_filter?, limit?)`: runs a dry-run preview and returns a `preview_token` bound to that file's SHA-256 hash.
- `apply_import(file_path, preview_token)`: refuses to run unless `preview_token` was issued by `preview_import` for the exact same unmodified file.

## Running Tests

### Backend (PHPUnit)

Requires a reachable PostgreSQL 16 instance configured via `DB_*` env vars:

```bash
DB_HOST=127.0.0.1 DB_PORT=15432 ./vendor/bin/phpunit
```

### Frontend Typecheck & Build

```bash
cd web && npm run typecheck && npm run build
```
