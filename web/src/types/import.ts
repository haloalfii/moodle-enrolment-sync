export type SyncAction = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export type SyncReason =
  | 'ok'
  | 'invalid_email'
  | 'missing_field'
  | 'bad_date'
  | 'ends_before_start'
  | 'role_conflict_in_file'
  | 'stale_source'
  | 'duplicate_in_file';

export interface ImportSummary {
  total_rows: number;
  create: number;
  update: number;
  unchanged: number;
  skip: number;
  conflict: number;
  duration_ms: number;
}

export interface PreviewRow {
  line: number;
  action: SyncAction;
  reason: SyncReason;
  message: string;
  email: string;
  first_name: string;
  last_name: string;
  course_code: string;
  role: string;
  status: string;
  starts_at: string;
  ends_at: string;
  source_updated_at: string;
}

export interface PaginatedRowsResponse {
  items: PreviewRow[];
  page: number;
  per_page: number;
  total: number;
  total_pages: number;
}

export interface PreviewResponse {
  preview_id: string;
  token: string;
  filename: string;
  summary: ImportSummary;
  rows: PaginatedRowsResponse;
}

export interface ApplyResponse {
  preview_id: string;
  filename: string;
  summary: ImportSummary;
}

export interface RowFilters {
  action: string;
  reason: string;
  search: string;
  page: number;
  perPage: number;
}
