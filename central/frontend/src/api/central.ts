export interface CentralAdmin {
  admin_id: string;
  username: string;
  full_name: string;
  role: string;
}

export interface CentralSession {
  token: string;
  admin: CentralAdmin;
}

export class CentralApiError extends Error {
  code: string;
  status: number;
  requestId: string;
  retryable: boolean;

  constructor(code: string, message: string, status: number, requestId = '', retryable = false) {
    super(message);
    this.code = code;
    this.status = status;
    this.requestId = requestId;
    this.retryable = retryable;
  }
}

export const CENTRAL_SESSION_KEY = 'kk_central_admin';

export function getCentralSession(): CentralSession | null {
  try {
    const raw = localStorage.getItem(CENTRAL_SESSION_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as Partial<CentralSession>;
    if (typeof parsed.token === 'string' && parsed.admin && typeof parsed.admin.username === 'string') {
      return parsed as CentralSession;
    }
    return null;
  } catch {
    return null;
  }
}

export function saveCentralSession(session: CentralSession): void {
  localStorage.setItem(CENTRAL_SESSION_KEY, JSON.stringify(session));
}

export function clearCentralSession(): void {
  localStorage.removeItem(CENTRAL_SESSION_KEY);
}

export interface CentralFetchOptions {
  method?: string;
  body?: unknown;
  headers?: Record<string, string>;
}

export async function centralFetch<T>(path: string, options: CentralFetchOptions = {}): Promise<T> {
  const session = getCentralSession();
  const headers: Record<string, string> = {
    Accept: 'application/json',
    ...(options.headers ?? {}),
  };
  if (session?.token) {
    headers.Authorization = `Bearer ${session.token}`;
  }

  let bodyStr: string | undefined;
  if (options.body !== undefined) {
    headers['Content-Type'] = 'application/json';
    bodyStr = JSON.stringify(options.body);
  }

  const res = await fetch(path, {
    method: options.method ?? (bodyStr !== undefined ? 'POST' : 'GET'),
    headers,
    body: bodyStr,
  });

  const text = await res.text();
  let parsed: unknown = null;
  if (text) {
    try {
      parsed = JSON.parse(text);
    } catch {
      parsed = null;
    }
  }

  if (!res.ok) {
    if (res.status === 401 && path !== '/v1/auth/login') {
      clearCentralSession();
      window.dispatchEvent(new Event('kk:central-unauthorized'));
    }
    const errObj = (parsed && typeof parsed === 'object' && 'error' in parsed)
      ? (parsed as { error: { code?: string; message?: string; request_id?: string; retryable?: boolean } }).error
      : null;
    throw new CentralApiError(
      errObj?.code || `http_${res.status}`,
      errObj?.message || `Request failed (${res.status})`,
      res.status,
      errObj?.request_id || '',
      Boolean(errObj?.retryable)
    );
  }

  return parsed as T;
}
