import { ApiError, apiFetch, pushToast } from '../api/client';

export interface QueuedBillItem {
  client_bill_id: string;
  idempotency_key: string;
  offline_created_at: string;
  payload: Record<string, unknown>;
}

export interface FlushResult {
  sent: string[];
  conflicts: string[];
  failed: string[];
}

export class OfflineBillQueue {
  private readonly storageKey: string;

  constructor(storageKey = 'kk_offline_bills') {
    this.storageKey = storageKey;
  }

  list(): QueuedBillItem[] {
    const raw = localStorage.getItem(this.storageKey);
    if (!raw) return [];
    try {
      const parsed = JSON.parse(raw);
      return Array.isArray(parsed) ? (parsed as QueuedBillItem[]) : [];
    } catch {
      return [];
    }
  }

  count(): number {
    return this.list().length;
  }

  enqueue(payload: Record<string, unknown>): QueuedBillItem {
    const clientBillId =
      typeof payload.client_bill_id === 'string' && payload.client_bill_id
        ? payload.client_bill_id
        : `off-${crypto.randomUUID()}`;

    const offlineAt =
      typeof payload.offline_created_at === 'string' && payload.offline_created_at
        ? payload.offline_created_at
        : new Date().toISOString();

    const item: QueuedBillItem = {
      client_bill_id: clientBillId,
      idempotency_key: `idem-${clientBillId}`,
      offline_created_at: offlineAt,
      payload: {
        ...payload,
        client_bill_id: clientBillId,
        offline_created_at: offlineAt,
      },
    };

    const next = [...this.list().filter((x) => x.client_bill_id !== clientBillId), item];
    localStorage.setItem(this.storageKey, JSON.stringify(next));
    return item;
  }

  remove(clientBillId: string): void {
    const next = this.list().filter((x) => x.client_bill_id !== clientBillId);
    localStorage.setItem(this.storageKey, JSON.stringify(next));
  }

  async flushQueue(jitterMs = 150): Promise<FlushResult> {
    const result: FlushResult = { sent: [], conflicts: [], failed: [] };
    const batch = this.list().slice(0, 10);

    for (const item of batch) {
      if (jitterMs > 0) {
        await new Promise((r) => setTimeout(r, Math.floor(Math.random() * jitterMs)));
      }
      try {
        await apiFetch('/v1/bills/replay', {
          method: 'POST',
          body: item.payload,
          idempotencyKey: item.idempotency_key,
          silentErrorToast: true,
        });
        this.remove(item.client_bill_id);
        result.sent.push(item.client_bill_id);
      } catch (err) {
        if (err instanceof ApiError && (err.status === 409 || err.status === 422)) {
          this.remove(item.client_bill_id);
          result.conflicts.push(item.client_bill_id);
          pushToast(
            'error',
            `billing.conflict (${err.code}): offline bill ${item.client_bill_id} requires operator review`,
            true
          );
        } else {
          result.failed.push(item.client_bill_id);
        }
      }
    }

    return result;
  }
}

const defaultQueue = new OfflineBillQueue();

export function flushQueue(jitterMs = 150): Promise<FlushResult> {
  return defaultQueue.flushQueue(jitterMs);
}
