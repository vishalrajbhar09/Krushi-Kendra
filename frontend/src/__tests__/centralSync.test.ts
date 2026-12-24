import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { syncToCentral, CENTRAL_CREDS_KEY } from '../api/centralSync';
import { saveSession } from '../api/client';

describe('centralSync browser-mediated sync client', () => {
  beforeEach(() => {
    localStorage.clear();
    saveSession({
      token: 'retail-tok',
      shop_id: 'shop_1',
      user_id: 'u_1',
      username: 'owner',
      full_name: 'Owner',
      role: 'owner',
      shop: {
        shop_id: 'shop_1',
        name: 'Shree Krushi Kendra',
        owner_name: 'Owner',
        gstin: '27AABCK1234F1Z5',
        licences: {},
        phone: '9876543210',
      },
    });
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('registers shop once via /v1/auth/me + central register-shop, sends outbox batch, and acks', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url === '/v1/auth/me') {
        return new Response(JSON.stringify({
          shop_id: 'shop_1',
          shop: {
            shop_id: 'shop_1',
            name: 'Shree Krushi Kendra',
            gstin: '27AABCK1234F1Z5',
            phone: '9876543210',
          },
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url.endsWith('/api/auth/register-shop')) {
        const body = JSON.parse(String(init?.body));
        expect(body).toEqual({
          shop_name: 'Shree Krushi Kendra',
          gstin: '27AABCK1234F1Z5',
          owner_phone: '9876543210',
        });
        return new Response(JSON.stringify({
          shop_id: 'shop_1',
          central_token: 'ctok_live_1',
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url === '/v1/outbox') {
        return new Response(JSON.stringify({
          outbox: [
            {
              event_id: 11,
              event_type: 'bill.created',
              payload: { bill_id: 'b_11', total: 500 },
              status: 'pending',
              created_at: '2026-12-23T10:00:00Z',
            },
            {
              event_id: 10,
              event_type: 'bill.created',
              payload: { bill_id: 'b_10', total: 200 },
              status: 'done',
              created_at: '2026-12-23T09:00:00Z',
            },
          ],
          jobs_dlq: [],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url.endsWith('/api/sync/handshake')) {
        expect((init?.headers as Record<string, string>)?.Authorization).toBe('Bearer ctok_live_1');
        const body = JSON.parse(String(init?.body));
        expect(body.shop_id).toBe('shop_1');
        expect(body.outbox_batch).toHaveLength(1);
        expect(body.outbox_batch[0].event_id).toBe(11);
        expect(typeof body.outbox_batch[0].payload_json).toBe('string');
        return new Response(JSON.stringify({
          acked_event_ids: [11],
          central_cursor: 11,
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url === '/v1/outbox/ack') {
        const body = JSON.parse(String(init?.body));
        expect(body).toEqual({ event_ids: [11] });
        return new Response(JSON.stringify({ acked: 1 }), {
          status: 200,
          headers: { 'Content-Type': 'application/json' },
        });
      }
      throw new Error(`Unexpected URL: ${url}`);
    });
    vi.stubGlobal('fetch', fetchMock);

    const first = await syncToCentral();
    expect(first).toEqual({ pushed: 1, acked: 1, cursor: 11 });
    expect(JSON.parse(localStorage.getItem(CENTRAL_CREDS_KEY) || '{}')).toEqual({
      shop_id: 'shop_1',
      central_token: 'ctok_live_1',
    });

    // Second run must reuse cached credentials without calling register-shop again
    await syncToCentral();
    const registerCalls = fetchMock.mock.calls.filter(([u]) => String(u).endsWith('/api/auth/register-shop'));
    expect(registerCalls).toHaveLength(1);
  });

  it('returns zero counts cleanly without calling handshake when nothing is pending', async () => {
    localStorage.setItem(CENTRAL_CREDS_KEY, JSON.stringify({ shop_id: 'shop_1', central_token: 'ctok_1' }));
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      if (String(input) === '/v1/outbox') {
        return new Response(JSON.stringify({ outbox: [], jobs_dlq: [] }), {
          status: 200,
          headers: { 'Content-Type': 'application/json' },
        });
      }
      throw new Error(`Unexpected call: ${String(input)}`);
    });
    vi.stubGlobal('fetch', fetchMock);

    const res = await syncToCentral();
    expect(res).toEqual({ pushed: 0, acked: 0, cursor: 0 });
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });
});
