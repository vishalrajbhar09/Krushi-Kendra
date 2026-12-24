import { apiFetch } from './client';

export const CENTRAL_CREDS_KEY = 'kk_central_creds';
export const CENTRAL_LAST_SYNC_KEY = 'kk_central_last_sync';

export interface CentralCreds {
  shop_id: string;
  central_token: string;
}

export interface CentralSyncResult {
  pushed: number;
  acked: number;
  cursor: number;
}

export function getCentralUrl(): string {
  const fromStorage = typeof localStorage !== 'undefined' ? localStorage.getItem('kk_central_url') : null;
  if (fromStorage) return fromStorage.replace(/\/+$/, '');
  const envUrl = (import.meta as unknown as { env?: Record<string, string | undefined> }).env?.VITE_CENTRAL_URL;
  return (envUrl || 'http://127.0.0.1:8081').replace(/\/+$/, '');
}

export function getCentralCreds(): CentralCreds | null {
  try {
    const raw = localStorage.getItem(CENTRAL_CREDS_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as Partial<CentralCreds>;
    if (typeof parsed.shop_id === 'string' && typeof parsed.central_token === 'string') {
      return { shop_id: parsed.shop_id, central_token: parsed.central_token };
    }
    return null;
  } catch {
    return null;
  }
}

export async function ensureRegistered(): Promise<CentralCreds> {
  const existing = getCentralCreds();
  if (existing) return existing;

  const me = await apiFetch<{
    shop_id: string;
    shop: { shop_id: string; name: string; gstin: string; phone?: string };
  }>('/v1/auth/me');

  const res = await fetch(`${getCentralUrl()}/api/auth/register-shop`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      shop_name: me.shop.name,
      gstin: me.shop.gstin,
      owner_phone: me.shop.phone || '',
    }),
  });

  const data = (await res.json().catch(() => ({}))) as {
    shop_id?: string;
    central_token?: string;
    error?: { message?: string };
  };
  if (!res.ok || !data.shop_id || !data.central_token) {
    throw new Error(data.error?.message || `Central registration failed (HTTP ${res.status})`);
  }

  const creds: CentralCreds = {
    shop_id: data.shop_id,
    central_token: data.central_token,
  };
  localStorage.setItem(CENTRAL_CREDS_KEY, JSON.stringify(creds));
  return creds;
}

export async function syncToCentral(): Promise<CentralSyncResult> {
  const creds = await ensureRegistered();

  const outboxRes = await apiFetch<{
    outbox: Array<{
      event_id: number;
      event_type: string;
      payload: unknown;
      status: string;
      created_at: string;
    }>;
  }>('/v1/outbox');

  const pending = (outboxRes.outbox ?? [])
    .filter((e) => e.status !== 'done')
    .slice(0, 100);

  if (pending.length === 0) {
    return { pushed: 0, acked: 0, cursor: 0 };
  }

  const outbox_batch = pending.map((e) => ({
    event_id: e.event_id,
    event_type: e.event_type,
    payload_json: typeof e.payload === 'string' ? e.payload : JSON.stringify(e.payload ?? {}),
    created_at: e.created_at,
  }));

  const handshakeRes = await fetch(`${getCentralUrl()}/api/sync/handshake`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Authorization: `Bearer ${creds.central_token}`,
    },
    body: JSON.stringify({
      shop_id: creds.shop_id,
      last_event_id: 0,
      outbox_batch,
    }),
  });

  if (handshakeRes.status === 401) {
    localStorage.removeItem(CENTRAL_CREDS_KEY);
    throw new Error('Central token rejected — credentials cleared; retry sync.');
  }

  const handshakeData = (await handshakeRes.json().catch(() => ({}))) as {
    acked_event_ids?: number[];
    central_cursor?: number;
    error?: { message?: string };
  };

  if (!handshakeRes.ok) {
    throw new Error(handshakeData.error?.message || `Central handshake failed (HTTP ${handshakeRes.status})`);
  }

  const ackedIds = Array.isArray(handshakeData.acked_event_ids) ? handshakeData.acked_event_ids : [];
  if (ackedIds.length > 0) {
    await apiFetch<{ acked: number }>('/v1/outbox/ack', {
      method: 'POST',
      body: { event_ids: ackedIds },
    });
  }

  localStorage.setItem(CENTRAL_LAST_SYNC_KEY, new Date().toISOString());

  return {
    pushed: outbox_batch.length,
    acked: ackedIds.length,
    cursor: typeof handshakeData.central_cursor === 'number' ? handshakeData.central_cursor : 0,
  };
}
