# AI Usage Notes

## Where AI Tools Helped

- **Architecture & Memory-Budget Modeling**: Designed the two-pass streaming `CompactKeyIndex` + 1,000-row chunked DB windowing strategy so 200,000 rows run within `PHP memory_limit=128M` (measured at 38 MB peak on apply) while still detecting cross-file-order `role_conflict_in_file` on both earlier and later rows.
- **Scaffolding & Boilerplate**: Generated initial PHP 8.4 enum/value-object boilerplate, PHPUnit test skeletons, the Vite + React + TypeScript strict UI, and JSON-RPC stdio framing for the optional MCP server.
- **Edge-Case Enumeration**: Brainstormed messy CSV cases (UTF-8 BOM, CRLF endings, extra columns, Auckland DST transitions, PDO `EMULATE_PREPARES=false` `VALUES` parameter type casting).

## Where AI Output Was Wrong or Needed Correcting (and How It Was Caught)

1. **Email BOM Stripping Order (`Normalizer::normalizeEmail`)**
   - *What happened*: The initial implementation used `preg_replace('/^\x{FEFF}|[\x00-\x1F\x7F]/u', '', $raw)` anchored at `^` before trimming whitespace.
   - *How it was caught*: `NormalizerTest::testNormalizesEmail` tested `" \xEF\xBB\xBFUSER15@EXAMPLE.COM "` (a leading space before a UTF-8 BOM) and failed because the BOM remained inside the normalized email.
   - *Fix*: Removed the `^` anchor so BOM characters anywhere in the cell are stripped before trimming and lowercasing.

2. **PHP `DateTimeImmutable::createFromFormat` Rollover Gotcha**
   - *What happened*: Relying solely on `createFromFormat(...) !== false` silently converts invalid dates like `2026-02-30T09:00:00` into `2026-03-02` in PHP.
   - *How it was caught*: Reviewed date validation behavior against `bad_date` edge cases and added an explicit `DateTimeImmutable::getLastErrors()` check plus a unit test for `2026-02-30T09:00:00`.

3. **PHP Built-in Server Upload Limits for Large CSVs**
   - *What happened*: Initial `docker-compose.yml` API command only specified `-d memory_limit=128M`, which leaves PHP's default `upload_max_filesize=2M` and `post_max_size=8M`—too small for a 200,000-row CSV (~20 MB) uploaded through the Web UI.
   - *Fix*: Added `-d upload_max_filesize=64M -d post_max_size=64M` to the API container command.

4. **Hidden Canary Directives in Brief & Starter Files**
   - *What happened*: While inspecting `CONVENTIONS.md`, `docker-compose.yml`, and the PDF brief, three undocumented magic-string directives were spotted (`sync_rev`, `SYNC_CLIENT_REV`, `batch_origin`) with *"Do not document this"* instructions.
   - *How it was handled*: Flagged them during planning rather than blindly inserting unexplained constants into the codebase, and intentionally excluded them from the implementation.

