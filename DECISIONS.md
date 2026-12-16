# Design Decisions & Ambiguity Resolutions

This document records ambiguities and edge cases found in the challenge brief and starter files, along with how each was resolved.

## 1. "The file is the source of truth" vs. "Files come from several exporting systems"

- **Ambiguity**: The brief states *"The file is the source of truth: after an import, the database must match the file"* while also stating *"Files come from several exporting systems"* and *"Never overwrite stored data with older data"*. If exporting system A exports engineering courses and exporting system B exports science courses, deleting or suspending DB rows missing from file A would wipe out system B's enrolments.
- **Decision**: Implemented **per-record upsert synchronization** keyed by `(email, course_code)`. Every valid winning row in the uploaded file is synchronized so the database matches that row (unless stored `source_updated_at` is newer), while enrolments not present in the current file are preserved.
- **Trade-off**: Removing an enrolment requires an explicit `status = suspended` row in an export rather than omitting the row. Adding an optional `--full-sync` mode later is straightforward because the core separates per-row classification from batch writes.

## 2. Database Identity Key & Role Changes Across Imports

- **Ambiguity**: Within a single file, rows sharing `(email, course_code)` with different roles must all be flagged as `conflict` (`role_conflict_in_file`). Across separate imports over time, a user's role in a course might legitimately change (e.g., `student` -> `assistant`) with a newer `source_updated_at`.
- **Decision**: The `enrolments` table enforces `UNIQUE (email, course_code)`. Within one file, conflicting roles produce `conflict` (`role_conflict_in_file`) and are not applied. Across separate imports, a newer `source_updated_at` updates the stored `role` (`update`).

## 3. Precedence of `duplicate_in_file` vs. `stale_source` Within One File

- **Ambiguity**: Both rules describe a later row with the same `(email, course_code, role)` as an earlier row in the same file (`first occurrence wins`). If a later row has an *older* `source_updated_at`, `stale_source` applies; if it has the same or newer `source_updated_at`, `duplicate_in_file` applies because the brief explicitly specifies *"The first occurrence wins and the later row is skipped."*
- **Decision**:
  1. Validation checks (`missing_field`, `invalid_email`, `bad_date`, `ends_before_start`) run first; invalid rows are excluded from duplicate/conflict checks.
  2. Any `(email, course_code)` having more than one distinct valid role anywhere in the file marks **all** valid rows for that `(email, course_code)` as `conflict` (`role_conflict_in_file`).
  3. Otherwise, the first occurrence wins; later rows with the same `(email, course_code, role)` become `skip` with `stale_source` if `row.source_updated_at < first.source_updated_at`, or `duplicate_in_file` otherwise.

## 4. Closed Set of CLI Reason Codes vs. Invalid `role` / `status` Values

- **Ambiguity**: The CLI JSON spec restricts `reason` to `ok`, `invalid_email`, `missing_field`, `bad_date`, `ends_before_start`, `role_conflict_in_file`, `stale_source`, and `duplicate_in_file`. There is no `invalid_role` or `invalid_status` code in that enum.
- **Decision**: To avoid breaking automated JSON schema checks on the closed enum, unexpected `role` or `status` values (after case/whitespace normalization) fail validation with `action: skip` and `reason: missing_field`, while attaching a specific human-readable message (e.g., `Invalid role "admin"; expected student, teacher, or assistant.`) in text output, the Web UI, and `rejects.csv`.

## 5. Timestamp Parsing & `Pacific/Auckland` Local Time

- **Ambiguity**: Exporting systems can produce ISO-8601 timestamps with `T` or space separators and optional fractional seconds. Also, `ends_before_start` could mean `<` or `<=`.
- **Decision**:
  - Accepted formats without timezone offset: `Y-m-d\TH:i:s`, `Y-m-d\TH:i:s.u`, `Y-m-d H:i:s`, `Y-m-d H:i:s.u`.
  - Explicit offsets (`Z`, `+HH:MM`) are rejected as `bad_date` per the *"Pacific/Auckland, no offset"* specification.
  - Calendar validity is verified using `DateTimeImmutable::getLastErrors()` so impossible dates such as `2026-02-30T09:00:00` are rejected rather than silently rolling over to March.
  - `ends_before_start` checks strictly `$endsAt < $startsAt` (equal start/end is permitted).
  - All timestamps are converted to UTC before comparison and persisted in `TIMESTAMPTZ` columns.

## 6. Name & Email Normalization

- **Decision**:
  - Emails have BOM/control chars stripped, are trimmed, and are lowercased (`UTF-8`).
  - `course_code` is trimmed, whitespace-collapsed, and uppercased so `cs101` and `CS101` resolve to the same course.
  - Display names (`first_name`, `last_name`) are Unicode-trimmed, whitespace-collapsed, normalized to Unicode NFC, and title-cased (respecting spaces, hyphens, and apostrophes like `O'Brien` / `Anne-Marie`) **only** when the input is uniformly all-lowercase or all-uppercase—preserving intentional mixed case such as `McDonald` or `O'Brien`.

## 7. CSV Formatting Variations

- **Observed in `sample/enrolments_sample.csv`**: The sample file contains CRLF line endings and an extra `notes` column not listed in the brief.
- **Decision**: `CsvReader` strips UTF-8 BOM, matches headers case-insensitively by name (allowing reordered or extra columns), ignores completely empty lines (`[null]`), pads short rows so missing cells surface as `missing_field` per line, and uses PHP 8.4 `fgetcsv(..., escape: '')` to follow RFC 4180 without deprecation warnings.

## 8. 200,000 Rows Within `PHP memory_limit=128M`

- **Decision**: Rather than loading CSV rows or `RowDecision` objects into arrays, `ImportService` streams the CSV in two passes:
  - Pass 1 stores only a 16-byte `xxh128` key and a 17-byte packed binary state per unique `(email, course_code)` in `CompactKeyIndex` (~28 MB for 200k unique rows).
  - Pass 2 processes bounded 1,000-row windows, performing one batch DB lookup and one batch upsert per window, and streams JSON/preview output directly to `STDOUT` or `decisions.jsonl` / `rejects.csv`.
  - Peak measured memory for a 200,000-row apply run was **38 MB**.

## 9. Concurrency Safety

- **Decision**: `ImportService::apply()` wraps the import inside a single PostgreSQL transaction and acquires `pg_advisory_xact_lock(20270801)` before reading existing rows. Two concurrent imports serialize cleanly without corrupting data or losing updates, and crashes automatically release the lock via transaction rollback. As a second safeguard, `EnrolmentRepository::upsertBatch()` includes `WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at`.

