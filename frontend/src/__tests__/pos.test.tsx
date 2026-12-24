import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { vi } from 'vitest';
import { I18nProvider } from '../i18n';
import { PosPage } from '../pages/PosPage';
import { OfflineBillQueue } from '../offline/queue';

describe('POS Billing & Offline Queue', () => {
  beforeEach(() => {
    localStorage.clear();
    localStorage.setItem('kk_token', 'tok_pos_1');
    vi.restoreAllMocks();
  });

  test('expired batch is not selectable and F9 submits the bill', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.startsWith('/v1/products')) {
        return new Response(
          JSON.stringify({
            items: [
              {
                product_id: 'p_1',
                name: 'Urea 45 kg',
                brand: 'Krushi Urea',
                category: 'Fertilizers',
                sku: 'UREA45',
                barcode: '8901000000011',
                unit: 'bag',
                gst_rate: 0.05,
                mrp: 270,
                sale_price: 265,
                stock_qty: 20,
                expired_qty: 0,
                nearest_expiry: '2027-03-15',
              },
              {
                product_id: 'p_exp',
                name: 'DSW Adept',
                brand: 'AgroChem',
                category: 'Pesticides',
                sku: 'DSW500',
                barcode: '8901000000066',
                unit: 'bottle',
                gst_rate: 0.18,
                mrp: 450,
                sale_price: 420,
                stock_qty: 0,
                expired_qty: 6,
                nearest_expiry: null,
              },
            ],
            next_cursor: null,
            has_more: false,
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url.startsWith('/v1/batches')) {
        return new Response(
          JSON.stringify({
            items: [
              {
                batch_id: 'b_204',
                product_id: 'p_1',
                batch_no: 'B-204',
                expiry_date: '2027-03-15',
                qty_on_hand: 20,
                days_to_expiry: 80,
                is_expired: false,
              },
            ],
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url.startsWith('/v1/farmers')) {
        return new Response(JSON.stringify({ items: [], next_cursor: null, has_more: false }), { status: 200 });
      }
      if (url.startsWith('/v1/bills') && (!init?.method || init.method === 'GET')) {
        return new Response(JSON.stringify({ items: [], next_cursor: null, has_more: false }), { status: 200 });
      }
      if (url === '/v1/bills' && init?.method === 'POST') {
        const hdrs = init.headers as Record<string, string>;
        expect(hdrs['Idempotency-Key']).toBeTruthy();
        return new Response(
          JSON.stringify({
            bill_id: 'bill_1',
            bill_no: 'KK-2026-000001',
            total: 278.25,
            gst_total: 13.25,
            udhaar_added: 0,
            remaining_credit_limit: null,
            print_payload: {
              a4: {
                bill_id: 'bill_1',
                bill_no: 'KK-2026-000001',
                status: 'active',
                created_at: '2026-12-23 12:00:00',
                shop: { name: 'Krushi Kendra', owner_name: 'Kavya', gstin: '27AABCK1234F1Z5', licences: {}, address: '', phone: '' },
                farmer: null,
                items: [{ product_name: 'Urea 45 kg', batch_no: 'B-204', expiry_date: '2027-03-15', qty: 1, rate: 265, gst_rate: 0.05, gst_amount: 13.25, line_total: 278.25 }],
                subtotal: 265,
                gst_total: 13.25,
                total: 278.25,
                payment: { cash: 278.25, upi: 0, upi_ref: null, card: 0, udhaar: 0 },
              },
              thermal_80mm: {
                shop_name: 'Krushi Kendra',
                gstin: '27AABCK1234F1Z5',
                bill_no: 'KK-2026-000001',
                date: '2026-12-23 12:00:00',
                lines: ['Urea 45 kg x1 @265.00 = 278.25'],
                subtotal: 265,
                gst_total: 13.25,
                total: 278.25,
              },
            },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      return new Response('{}', { status: 404 });
    });

    vi.stubGlobal('fetch', fetchMock);

    render(
      <I18nProvider>
        <PosPage isOffline={false} />
      </I18nProvider>
    );

    await waitFor(() => {
      expect(screen.getByText('Urea 45 kg')).toBeInTheDocument();
    });

    const expiredBtn = screen.getByRole('button', { name: /DSW Adept/i });
    expect(expiredBtn).toBeDisabled();

    fireEvent.click(screen.getByRole('button', { name: /Urea 45 kg/i }));
    await waitFor(() => {
      expect(screen.getByText(/B-204 · FEFO/)).toBeInTheDocument();
    });

    fireEvent.keyDown(window, { key: 'F9' });

    await waitFor(() => {
      expect(screen.getByText(/KK-2026-000001/)).toBeInTheDocument();
    });
  });

  test('offline queue replays once with same client_bill_id', async () => {
    const queue = new OfflineBillQueue('kk_test_queue');
    const item = queue.enqueue({
      counter_id: 'c1',
      payment: { mode: 'cash', splits: [{ mode: 'cash', amount: 278.25 }] },
      items: [{ product_id: 'p_1', qty: 1, rate: 265, gst_rate: 0.05 }],
    });

    expect(queue.list()).toHaveLength(1);
    expect(item.client_bill_id).toBeTruthy();

    const sentIds: string[] = [];
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, init?: RequestInit) => {
      const body = JSON.parse(String(init?.body ?? '{}'));
      sentIds.push(body.client_bill_id);
      return new Response(JSON.stringify({ bill_id: 'bill_synced_1', bill_no: 'KK-2026-000009' }), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
    });
    vi.stubGlobal('fetch', fetchMock);

    const first = await queue.flushQueue(0);
    expect(first.sent).toEqual([item.client_bill_id]);
    expect(queue.list()).toHaveLength(0);

    const second = await queue.flushQueue(0);
    expect(second.sent).toEqual([]);
    expect(sentIds).toEqual([item.client_bill_id]);
  });

  test('credit_hold banner offers Record Repayment link to FarmersPage', async () => {
    const onRecordRepayment = vi.fn();
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url.startsWith('/v1/products')) {
        return new Response(
          JSON.stringify({
            items: [{ product_id: 'p_1', name: 'Urea 45 kg', brand: 'Krushi Urea', category: 'Fertilizers', sku: 'UREA45', barcode: null, unit: 'bag', gst_rate: 0.05, mrp: 270, sale_price: 265, stock_qty: 20, expired_qty: 0, nearest_expiry: '2027-03-15' }],
          }),
          { status: 200 }
        );
      }
      if (url.startsWith('/v1/batches')) {
        return new Response(
          JSON.stringify({
            items: [{ batch_id: 'b_204', product_id: 'p_1', batch_no: 'B-204', expiry_date: '2027-03-15', qty_on_hand: 20, days_to_expiry: 80, is_expired: false }],
          }),
          { status: 200 }
        );
      }
      if (url.startsWith('/v1/farmers')) {
        return new Response(
          JSON.stringify({
            items: [{ farmer_id: 'f_1', name: 'Rameshwar', mobile: '9876543210', village: 'Kheda', credit_limit: 1000, udhaar_balance: 1000, credit_hold: 1 }],
          }),
          { status: 200 }
        );
      }
      if (url.startsWith('/v1/bills') && (!init?.method || init.method === 'GET')) {
        return new Response(JSON.stringify({ items: [] }), { status: 200 });
      }
      if (url === '/v1/bills' && init?.method === 'POST') {
        return new Response(
          JSON.stringify({ error: { code: 'credit_hold', message: 'Farmer has reached credit limit', request_id: 'r1', retryable: false } }),
          { status: 409 }
        );
      }
      return new Response('{}', { status: 404 });
    });

    vi.stubGlobal('fetch', fetchMock);

    render(
      <I18nProvider>
        <PosPage isOffline={false} onRecordRepayment={onRecordRepayment} />
      </I18nProvider>
    );

    await waitFor(() => expect(screen.getByText('Urea 45 kg')).toBeInTheDocument());
    fireEvent.click(screen.getByRole('button', { name: /Urea 45 kg/i }));
    fireEvent.change(screen.getByLabelText(/Farmer/i), { target: { value: 'f_1' } });
    fireEvent.change(screen.getByLabelText('Cash amount'), { target: { value: '0' } });
    fireEvent.change(screen.getByLabelText('Udhaar amount'), { target: { value: '278.25' } });
    fireEvent.click(screen.getByRole('button', { name: /F9 · Save & Print/i }));

    await waitFor(() => expect(screen.getByRole('button', { name: /Record Repayment/i })).toBeInTheDocument());
    fireEvent.click(screen.getByRole('button', { name: /Record Repayment/i }));
    expect(onRecordRepayment).toHaveBeenCalledWith('f_1');
  });
});
