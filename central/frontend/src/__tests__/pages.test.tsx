import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { ShopsPage } from '../pages/ShopsPage';
import { CatalogPage } from '../pages/CatalogPage';
import { DistributorsPage } from '../pages/DistributorsPage';
import { SyncEventsPage } from '../pages/SyncEventsPage';
import { FuturePage } from '../pages/FuturePage';

describe('Central remaining pages (Task 10)', () => {
  beforeEach(() => {
    localStorage.setItem('kk_central_admin', JSON.stringify({
      token: 'admin_tok',
      admin: { admin_id: 'admin_1', username: 'admin', full_name: 'Ops Lead', role: 'admin' },
    }));
    vi.restoreAllMocks();
  });

  it('ShopsPage marks simulated shops and exposes link to retailer app', async () => {
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url === '/v1/dashboard/shop-league') {
        return new Response(JSON.stringify({
          items: [
            { shop_id: 'shop_1', name: 'Krushi Kendra Agro Services', net_sales: 556.5, bills: 1, last_sync_at: '2026-12-23 12:00:00', status: 'active' },
            { shop_id: 'shop_f1', name: 'Demo Agro Traders — Kanpur', net_sales: 32000, bills: 20, last_sync_at: '2026-12-23 12:00:00', status: 'active' },
          ],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url === '/v1/sync-health') {
        return new Response(JSON.stringify({
          items: [
            { shop_id: 'shop_1', name: 'Krushi Kendra Agro Services', status: 'active', last_sync_at: '2026-12-23 12:00:00', events_ingested: 1, conflicts: 0 },
            { shop_id: 'shop_f1', name: 'Demo Agro Traders — Kanpur', status: 'active', last_sync_at: '2026-12-23 12:00:00', events_ingested: 65, conflicts: 0 },
          ],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      throw new Error(`Unexpected URL ${url}`);
    }));

    render(<ShopsPage />);
    await waitFor(() => {
      expect(screen.getByText('SIMULATED')).toBeInTheDocument();
      const link = screen.getByRole('link', { name: /Open retailer app to sync/i });
      expect(link).toHaveAttribute('href', 'http://localhost:8080');
    });
  });

  it('CatalogPage renders company + competitor brands and SCHEME ACTIVE highlight badge', async () => {
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url === '/v1/catalog/products') {
        return new Response(JSON.stringify({
          items: [
            { product_id: 'cp_1', name: 'Krushi Gold Urea', brand_id: 'brand_krushi', brand_name: 'Krushi Gold', category: 'Fertilizers', gst_rate: 0.05, mrp: 290, sale_price: 270, is_company_brand: true, highlighted: true },
            { product_id: 'cp_5', name: 'Bayer Confidor', brand_id: 'brand_comp', brand_name: 'Bayer CropScience', category: 'Pesticides', gst_rate: 0.18, mrp: 420, sale_price: 395, is_company_brand: false, highlighted: false },
          ],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url === '/v1/catalog/schemes' || url.startsWith('/v1/catalog/schemes?audience=')) {
        return new Response(JSON.stringify({
          items: [
            { scheme_id: 'sch_1', title: 'Rabi Bulk Urea Rebate 5%', scope_type: 'brand', scope_id: 'brand_krushi', scheme_type: 'margin_rebate_pct', value: 5, starts_on: '2026-01-01', ends_on: '2027-12-31', highlight_eligible: true, is_active: true, audience: 'shop' },
          ],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      throw new Error(`Unexpected URL ${url}`);
    }));

    render(<CatalogPage />);
    await waitFor(() => {
      expect(screen.getByText('Krushi Gold Urea')).toBeInTheDocument();
      expect(screen.getByText('Bayer Confidor')).toBeInTheDocument();
      expect(screen.getByText('SCHEME ACTIVE')).toBeInTheDocument();
    });
  });

  it('CatalogPage renders audience segmented control defaulting to Shops and refetches when switching to Farmers', async () => {
    const shopSchemes = [
      { scheme_id: 'sch_1', title: 'Rabi Bulk Urea Rebate 5%', scope_type: 'brand', scope_id: 'brand_krushi', scheme_type: 'margin_rebate_pct', value: 5, starts_on: '2026-01-01', ends_on: '2027-12-31', highlight_eligible: true, is_active: true, audience: 'shop' },
    ];
    const farmerSchemes = [
      { scheme_id: 'sch_3', title: 'Kisan Combo — 10% off Urea + Pesticide', scope_type: 'brand', scope_id: 'brand_krushi', scheme_type: 'combo_discount_pct', value: 10, starts_on: '2026-01-01', ends_on: '2027-12-31', highlight_eligible: true, is_active: true, audience: 'farmer' },
    ];

    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url === '/v1/catalog/products') {
        return new Response(JSON.stringify({
          items: [
            { product_id: 'cp_1', name: 'Krushi Gold Urea', brand_id: 'brand_krushi', brand_name: 'Krushi Gold', category: 'Fertilizers', gst_rate: 0.05, mrp: 290, sale_price: 270, is_company_brand: true, highlighted: true },
            { product_id: 'cp_5', name: 'Bayer Confidor', brand_id: 'brand_comp', brand_name: 'Bayer CropScience', category: 'Pesticides', gst_rate: 0.18, mrp: 420, sale_price: 395, is_company_brand: false, highlighted: false },
          ],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url === '/v1/catalog/schemes?audience=shop') {
        return new Response(JSON.stringify({ items: shopSchemes }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url === '/v1/catalog/schemes?audience=farmer') {
        return new Response(JSON.stringify({ items: farmerSchemes }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url === '/v1/catalog/schemes') {
        return new Response(JSON.stringify({ items: shopSchemes }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      throw new Error(`Unexpected URL ${url}`);
    });
    vi.stubGlobal('fetch', fetchMock);

    render(<CatalogPage />);

    const shopsBtn = screen.getByRole('button', { name: 'Shops' });
    const farmersBtn = screen.getByRole('button', { name: 'Farmers' });
    expect(shopsBtn).toHaveAttribute('aria-pressed', 'true');
    expect(farmersBtn).toHaveAttribute('aria-pressed', 'false');

    await waitFor(() => {
      expect(screen.getByText('Schemes for shops')).toBeInTheDocument();
      expect(screen.queryByText('Kisan Combo — 10% off Urea + Pesticide')).not.toBeInTheDocument();
    });
    expect(fetchMock.mock.calls.some(([u]) => String(u) === '/v1/catalog/schemes?audience=shop')).toBe(true);

    fireEvent.click(farmersBtn);

    await waitFor(() => {
      expect(farmersBtn).toHaveAttribute('aria-pressed', 'true');
      expect(shopsBtn).toHaveAttribute('aria-pressed', 'false');
      expect(screen.getByText('Schemes for farmers')).toBeInTheDocument();
      expect(screen.getByText('Kisan Combo — 10% off Urea + Pesticide')).toBeInTheDocument();
    });
    expect(fetchMock.mock.calls.some(([u]) => String(u) === '/v1/catalog/schemes?audience=farmer')).toBe(true);
  });

  it('DistributorsPage filters by region via /v1/distributors', async () => {
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url === '/v1/distributors') {
        return new Response(JSON.stringify({
          items: [
            { distributor_id: 'dist_1', name: 'Krushi Central Nashik Depot', type: 'company_depot', region: 'Western India', brands: ['brand_krushi'] },
            { distributor_id: 'dist_2', name: 'Ganga Agro Kanpur', type: 'authorized_distributor', region: 'Northern India', brands: ['brand_comp'] },
          ],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url.includes('region=Western')) {
        return new Response(JSON.stringify({
          items: [{ distributor_id: 'dist_1', name: 'Krushi Central Nashik Depot', type: 'company_depot', region: 'Western India', brands: ['brand_krushi'] }],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      throw new Error(`Unexpected URL ${url}`);
    }));

    render(<DistributorsPage />);
    await waitFor(() => expect(screen.getByText('Ganga Agro Kanpur')).toBeInTheDocument());

    fireEvent.change(screen.getByLabelText(/Region/i), { target: { value: 'Western India' } });
    await waitFor(() => {
      expect(screen.queryByText('Ganga Agro Kanpur')).not.toBeInTheDocument();
      expect(screen.getByText('Krushi Central Nashik Depot')).toBeInTheDocument();
    });
  });

  it('SyncEventsPage displays conflict journal and triggers demo-reset', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input);
      if (url === '/v1/sync-health') {
        return new Response(JSON.stringify({ items: [] }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url === '/v1/conflicts') {
        return new Response(JSON.stringify({
          items: [{ id: 1, event_id: 5, shop_id: 'shop_f2', shop_name: 'Demo Farm Supply — Nashik', event_type: 'bill.created', client_bill_id: 'cb_99', conflict_reason: 'credit_limit_breach', received_at: '2026-12-23 12:00:00', payload: {} }],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      if (url === '/v1/auth/demo-reset' && init?.method === 'POST') {
        return new Response(JSON.stringify({ status: 'ok' }), { status: 200, headers: { 'Content-Type': 'application/json' } });
      }
      throw new Error(`Unexpected URL ${url}`);
    });
    vi.stubGlobal('fetch', fetchMock);

    render(<SyncEventsPage />);
    await waitFor(() => expect(screen.getByText('credit_limit_breach')).toBeInTheDocument());

    fireEvent.click(screen.getByRole('button', { name: /Reset Demo Data/i }));
    await waitFor(() => {
      expect(fetchMock.mock.calls.some(([u]) => String(u) === '/v1/auth/demo-reset')).toBe(true);
    });
  });

  it('FuturePage documents 501 not_implemented order pooling contract', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({
      error: { code: 'not_implemented', message: 'Reserved for Phase 2', request_id: 'req1', retryable: false },
      contract: { endpoint: '/api/orders/pool', method: 'POST', request: {}, response: {} },
    }), { status: 501, headers: { 'Content-Type': 'application/json' } })));

    render(<FuturePage />);
    expect(screen.getByText(/501 · not_implemented/i)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: /Test 501 Contract/i }));
    await waitFor(() => expect(screen.getByText(/\/api\/orders\/pool/)).toBeInTheDocument());
  });
});
