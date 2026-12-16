import React, { useEffect, useState } from 'react';
import {
  applyPreview,
  fetchPreviewRows,
  getRejectsDownloadUrl,
  previewCsv,
} from './api/client';
import type {
  ApplyResponse,
  PaginatedRowsResponse,
  PreviewResponse,
  RowFilters,
  SyncAction,
  SyncReason,
} from './types/import';

const ACTIONS: SyncAction[] = ['create', 'update', 'unchanged', 'skip', 'conflict'];

const REASONS: SyncReason[] = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
];

export function App(): React.JSX.Element {
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [rowsPage, setRowsPage] = useState<PaginatedRowsResponse | null>(null);
  const [appliedResult, setAppliedResult] = useState<ApplyResponse | null>(null);
  const [filters, setFilters] = useState<RowFilters>({
    action: '',
    reason: '',
    search: '',
    page: 1,
    perPage: 50,
  });
  const [isLoadingPreview, setIsLoadingPreview] = useState(false);
  const [isLoadingRows, setIsLoadingRows] = useState(false);
  const [isApplying, setIsApplying] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!preview) {
      return;
    }

    let cancelled = false;
    setIsLoadingRows(true);

    fetchPreviewRows(preview.preview_id, filters)
      .then((data) => {
        if (!cancelled) {
          setRowsPage(data);
        }
      })
      .catch((err: unknown) => {
        if (!cancelled) {
          setError(err instanceof Error ? err.message : 'Failed to load preview rows.');
        }
      })
      .finally(() => {
        if (!cancelled) {
          setIsLoadingRows(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [preview, filters]);

  async function handlePreviewSubmit(event: React.FormEvent<HTMLFormElement>): Promise<void> {
    event.preventDefault();
    if (!selectedFile) {
      setError('Please choose a CSV file first.');
      return;
    }

    setError(null);
    setAppliedResult(null);
    setIsLoadingPreview(true);

    try {
      const response = await previewCsv(selectedFile);
      setPreview(response);
      setRowsPage(response.rows);
      setFilters({ action: '', reason: '', search: '', page: 1, perPage: 50 });
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Preview failed.');
    } finally {
      setIsLoadingPreview(false);
    }
  }

  async function handleApply(): Promise<void> {
    if (!preview) {
      return;
    }

    setError(null);
    setIsApplying(true);

    try {
      const result = await applyPreview(preview.preview_id, preview.token);
      setAppliedResult(result);
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Failed to apply import.');
    } finally {
      setIsApplying(false);
    }
  }

  function toggleActionCard(action: string): void {
    setFilters((prev) => ({
      ...prev,
      action: prev.action === action ? '' : action,
      page: 1,
    }));
  }

  const rejectCount = preview ? preview.summary.skip + preview.summary.conflict : 0;

  return (
    <div className="container">
      <header className="header">
        <div>
          <h1>Enrolment Sync</h1>
          <p className="subtitle">Upload SIS CSV exports, inspect diffs, and sync safely to PostgreSQL</p>
        </div>
      </header>

      <section className="card">
        <form onSubmit={handlePreviewSubmit} className="upload-row">
          <input
            type="file"
            accept=".csv,text/csv"
            aria-label="CSV file"
            onChange={(e) => {
              const file = e.target.files?.[0] ?? null;
              setSelectedFile(file);
            }}
          />
          <button type="submit" className="btn btn-primary" disabled={isLoadingPreview || !selectedFile}>
            {isLoadingPreview ? 'Analyzing CSV...' : 'Upload & Preview'}
          </button>
          {preview && (
            <span className="subtitle">
              Loaded: <strong>{preview.filename}</strong> ({preview.summary.duration_ms} ms)
            </span>
          )}
        </form>
      </section>

      {error && (
        <div className="alert alert-error" role="alert">
          {error}
        </div>
      )}

      {appliedResult && (
        <div className="alert alert-success" role="status">
          <strong>Import applied successfully</strong> for <code>{appliedResult.filename}</code>: Created{' '}
          {appliedResult.summary.create}, Updated {appliedResult.summary.update}, Unchanged{' '}
          {appliedResult.summary.unchanged}, Skipped {appliedResult.summary.skip}, Conflicts{' '}
          {appliedResult.summary.conflict} ({appliedResult.summary.duration_ms} ms).
        </div>
      )}

      {preview && (
        <>
          <section className="summary-grid" aria-label="Diff summary">
            <button
              type="button"
              className={`stat-card ${filters.action === '' ? 'active' : ''}`}
              onClick={() => toggleActionCard('')}
            >
              <div className="stat-label">Total Rows</div>
              <div className="stat-value">{preview.summary.total_rows}</div>
            </button>
            {ACTIONS.map((action) => (
              <button
                key={action}
                type="button"
                className={`stat-card ${filters.action === action ? 'active' : ''}`}
                onClick={() => toggleActionCard(action)}
              >
                <div className="stat-label">{action}</div>
                <div className="stat-value">{preview.summary[action]}</div>
              </button>
            ))}
          </section>

          <section className="card">
            <div className="toolbar">
              <div className="filters">
                <select
                  aria-label="Filter by action"
                  className="select"
                  value={filters.action}
                  onChange={(e) => setFilters((prev) => ({ ...prev, action: e.target.value, page: 1 }))}
                >
                  <option value="">All actions</option>
                  {ACTIONS.map((a) => (
                    <option key={a} value={a}>
                      {a}
                    </option>
                  ))}
                </select>

                <select
                  aria-label="Filter by reason"
                  className="select"
                  value={filters.reason}
                  onChange={(e) => setFilters((prev) => ({ ...prev, reason: e.target.value, page: 1 }))}
                >
                  <option value="">All reasons</option>
                  {REASONS.map((r) => (
                    <option key={r} value={r}>
                      {r}
                    </option>
                  ))}
                </select>

                <input
                  type="search"
                  className="input"
                  placeholder="Search email, name, course..."
                  aria-label="Search rows"
                  value={filters.search}
                  onChange={(e) => setFilters((prev) => ({ ...prev, search: e.target.value, page: 1 }))}
                />
              </div>

              <div className="filters">
                {rejectCount > 0 && (
                  <a
                    href={getRejectsDownloadUrl(preview.preview_id)}
                    className="btn btn-secondary"
                    download="rejects.csv"
                  >
                    Download rejects.csv ({rejectCount})
                  </a>
                )}

                <button
                  type="button"
                  className="btn btn-success"
                  disabled={isApplying || appliedResult !== null}
                  onClick={handleApply}
                >
                  {isApplying
                    ? 'Applying...'
                    : appliedResult !== null
                      ? 'Applied'
                      : 'Apply Import'}
                </button>
              </div>
            </div>

            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Line</th>
                    <th>Action</th>
                    <th>Reason</th>
                    <th>Email</th>
                    <th>Name</th>
                    <th>Course</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Message</th>
                  </tr>
                </thead>
                <tbody>
                  {isLoadingRows && (
                    <tr>
                      <td colSpan={9}>Loading rows...</td>
                    </tr>
                  )}
                  {!isLoadingRows && rowsPage && rowsPage.items.length === 0 && (
                    <tr>
                      <td colSpan={9}>No rows match the current filter.</td>
                    </tr>
                  )}
                  {!isLoadingRows &&
                    rowsPage?.items.map((row) => (
                      <tr key={row.line}>
                        <td>{row.line}</td>
                        <td>
                          <span className={`badge badge-${row.action}`}>{row.action}</span>
                        </td>
                        <td>
                          <code>{row.reason}</code>
                        </td>
                        <td>{row.email}</td>
                        <td>{`${row.first_name} ${row.last_name}`.trim()}</td>
                        <td>{row.course_code}</td>
                        <td>{row.role}</td>
                        <td>{row.status}</td>
                        <td className="message-col">{row.message}</td>
                      </tr>
                    ))}
                </tbody>
              </table>
            </div>

            {rowsPage && (
              <div className="pagination">
                <span>
                  Showing page {rowsPage.page} of {rowsPage.total_pages} ({rowsPage.total} matching rows)
                </span>
                <div className="pagination-controls">
                  <button
                    type="button"
                    className="btn btn-secondary"
                    disabled={rowsPage.page <= 1}
                    onClick={() => setFilters((prev) => ({ ...prev, page: prev.page - 1 }))}
                  >
                    Previous
                  </button>
                  <button
                    type="button"
                    className="btn btn-secondary"
                    disabled={rowsPage.page >= rowsPage.total_pages}
                    onClick={() => setFilters((prev) => ({ ...prev, page: prev.page + 1 }))}
                  >
                    Next
                  </button>
                </div>
              </div>
            )}
          </section>
        </>
      )}
    </div>
  );
}

export default App;
