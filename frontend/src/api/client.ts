export interface ShopInfo {
  shop_id: string;
  name: string;
  owner_name: string;
  gstin: string;
  licences: Record<string, string>;
  address?: string;
  phone?: string;
}

export interface AuthSession {
  token: string;
  shop_id: string;
  user_id: string;
  username: string;
  full_name: string;
  role: string;
  demo_mode?: boolean;
  shop: ShopInfo;
}

export class ApiError extends Error {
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

export interface ToastItem {
  id: string;
  kind: 'ok' | 'error' | 'info';
  message: string;
  persistent?: boolean;
}

type ToastListener = (toasts: ToastItem[]) => void;
let toasts: ToastItem[] = [];
const listeners = new Set<ToastListener>();

export function subscribeToasts(fn: ToastListener): () => void {
  listeners.add(fn);
  fn(toasts);
  return () => listeners.delete(fn);
}

export function dismissToast(id: string): void {
  toasts = toasts.filter((t) => t.id !== id);
  listeners.forEach((l) => l(toasts));
}

export function pushToast(kind: ToastItem['kind'], message: string, persistent = false): void {
  const id = `${Date.now()}-${Math.random().toString(16).slice(2, 8)}`;
  toasts = [...toasts, { id, kind, message, persistent }];
  listeners.forEach((l) => l(toasts));
  if (!persistent) {
    setTimeout(() => dismissToast(id), 4000);
  }
}

const TOKEN_KEY = 'kk_token';
const SESSION_KEY = 'kk_session';

export function getToken(): string | null {
  return localStorage.getItem(TOKEN_KEY);
}

export function getSavedSession(): AuthSession | null {
  const raw = localStorage.getItem(SESSION_KEY);
  if (!raw) return null;
  try {
    return JSON.parse(raw) as AuthSession;
  } catch {
    return null;
  }
}

export function saveSession(session: AuthSession): void {
  localStorage.setItem(TOKEN_KEY, session.token);
  localStorage.setItem(SESSION_KEY, JSON.stringify(session));
}

export function clearSession(): void {
  localStorage.removeItem(TOKEN_KEY);
  localStorage.removeItem(SESSION_KEY);
}

export interface ApiFetchOptions {
  method?: string;
  body?: unknown;
  idempotencyKey?: string;
  headers?: Record<string, string>;
  silentErrorToast?: boolean;
}

const PERSISTENT_CODES = new Set(['expired_batch', 'credit_hold', 'billing.conflict']);

export async function apiFetch<T>(path: string, options: ApiFetchOptions = {}): Promise<T> {
  const token = getToken();
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
    ...(options.headers ?? {}),
  };

  if (token) {
    headers['Authorization'] = `Bearer ${token}`;
  }
  if (options.idempotencyKey) {
    headers['Idempotency-Key'] = options.idempotencyKey;
  }

  const res = await fetch(path, {
    method: options.method ?? 'GET',
    headers,
    body: options.body !== undefined ? JSON.stringify(options.body) : undefined,
  });

  const text = await res.text();
  let parsed: Record<string, unknown> = {};
  if (text) {
    try {
      parsed = JSON.parse(text) as Record<string, unknown>;
    } catch {
      parsed = {};
    }
  }

  if (!res.ok) {
    const errObj = (parsed.error ?? {}) as Record<string, unknown>;
    const code = String(errObj.code ?? 'request_failed');
    const message = String(errObj.message ?? `Request failed (${res.status})`);
    const requestId = String(errObj.request_id ?? '');
    const retryable = Boolean(errObj.retryable ?? false);

    if (!options.silentErrorToast) {
      pushToast('error', `${code}: ${message}`, PERSISTENT_CODES.has(code));
    }

    throw new ApiError(code, message, res.status, requestId, retryable);
  }

  return parsed as T;
}
