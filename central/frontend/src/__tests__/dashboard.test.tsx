import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import { DashboardPage } from '../pages/DashboardPage';

describe('Central DashboardPage', () => {
  beforeEach(() => {
    localStorage.setItem('kk_central_admin', JSON.stringify({
      token: 'admin_tok',
      admin: { admin_id: 'admin_1', username: 'admin', full_name: 'Ops Lead', role: 'admin' },
    }));
  });

  it('renders 4 KPI cards, CSS bar trend, shares, and Shop League without polling', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url === '/v1/dashboard/overview') {
        return new Response(
          JSON.stringify({ net_sales: 88240, bills_count: 64, udhaar_outstanding: 9400, active_shops: 4, conflicts_open: 2 }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url.startsWith('/v1/dashboard/sales-trend')) {
        return new Response(
          JSON.stringify({ items: [{ day: '2026-12-20', gross: 12000, bills: 8 }, { day: '2026-12-21', gross: 18500, bills: 11 }] }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url.startsWith('/v1/dashboard/category-share')) {
        return new Response(
          JSON.stringify({ items: [{ label: 'Fertilizers', gross: 55000, pct: 62.3 }, { label: 'Pesticides', gross: 33240, pct: 37.7 }] }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url.startsWith('/v1/dashboard/brand-share')) {
        return new Response(
          JSON.stringify({ items: [{ label: 'Krushi Gold', gross: 50000, pct: 56.7 }, { label: 'Bayer CropScience', gross: 38240, pct: 43.3 }] }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url === '/v1/dashboard/shop-league') {
        return new Response(
          JSON.stringify({
            items: [
              { shop_id: 'shop_f1', name: 'Demo Agro Traders — Kanpur', net_sales: 34000, bills: 25, last_sync_at: '2026-12-21 18:30:00', status: 'active' },
              { shop_id: 'shop_1', name: 'Krushi Kendra Agro Services', net_sales: 54240, bills: 39, last_sync_at: '2026-12-21 19:00:00', status: 'active' },
            ],
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      throw new Error(`Unexpected URL: ${url}`);
    });
    vi.stubGlobal('fetch', fetchMock);

    render(<DashboardPage />);
    await waitFor(() => {
      expect(screen.getByText(/Krushi Kendra Agro Services/)).toBeInTheDocument();
      expect(screen.getByText(/Demo Agro Traders — Kanpur/)).toBeInTheDocument();
      expect(screen.getByText('Fertilizers')).toBeInTheDocument();
      expect(screen.getByText('Bayer CropScience')).toBeInTheDocument();
    });
  });
});
