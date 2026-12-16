import type {
  ApplyResponse,
  PaginatedRowsResponse,
  PreviewResponse,
  RowFilters,
} from '../types/import';

interface ApiErrorPayload {
  error?: string;
}

async function parseJsonOrThrow<T>(response: Response): Promise<T> {
  const text = await response.text();
  let parsed: unknown = null;
  try {
    parsed = text !== '' ? JSON.parse(text) : null;
  } catch {
    throw new Error(`Server returned invalid response (${response.status}).`);
  }

  if (!response.ok) {
    const errObj = parsed as ApiErrorPayload | null;
    throw new Error(errObj?.error ?? `Request failed with status ${response.status}.`);
  }

  return parsed as T;
}

export async function previewCsv(file: File): Promise<PreviewResponse> {
  const formData = new FormData();
  formData.append('file', file);

  const response = await fetch('/api/imports/preview', {
    method: 'POST',
    body: formData,
  });

  return parseJsonOrThrow<PreviewResponse>(response);
}

export async function fetchPreviewRows(
  previewId: string,
  filters: RowFilters
): Promise<PaginatedRowsResponse> {
  const params = new URLSearchParams({
    page: String(filters.page),
    per_page: String(filters.perPage),
  });

  if (filters.action !== '') {
    params.set('action', filters.action);
  }
  if (filters.reason !== '') {
    params.set('reason', filters.reason);
  }
  if (filters.search.trim() !== '') {
    params.set('search', filters.search.trim());
  }

  const response = await fetch(`/api/imports/${previewId}/rows?${params.toString()}`);
  return parseJsonOrThrow<PaginatedRowsResponse>(response);
}

export async function applyPreview(previewId: string, token: string): Promise<ApplyResponse> {
  const response = await fetch(`/api/imports/${previewId}/apply`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ token }),
  });

  return parseJsonOrThrow<ApplyResponse>(response);
}

export function getRejectsDownloadUrl(previewId: string): string {
  return `/api/imports/${previewId}/rejects.csv`;
}
