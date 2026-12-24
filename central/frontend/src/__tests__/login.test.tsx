import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { App } from '../App';

describe('Central Login & ProtectedRoute shell', () => {
  beforeEach(() => {
    localStorage.clear();
    vi.restoreAllMocks();
  });

  it('renders Direction 02 warm-paper login hero, signs in, and enters Central Dashboard', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const url = String(input);
        if (url === '/v1/auth/login') {
          return new Response(
            JSON.stringify({
              token: 'central_admin_jwt',
              admin: { admin_id: 'admin_1', username: 'admin', full_name: 'Company Operations Lead', role: 'admin' },
            }),
            { status: 200, headers: { 'Content-Type': 'application/json' } }
          );
        }
        if (url === '/v1/dashboard/overview') {
          return new Response(
            JSON.stringify({ net_sales: 125000, bills_count: 140, udhaar_outstanding: 18500, active_shops: 3, conflicts_open: 1 }),
            { status: 200, headers: { 'Content-Type': 'application/json' } }
          );
        }
        if (url.startsWith('/v1/dashboard/sales-trend')) {
          return new Response(JSON.stringify({ items: [{ day: '2026-12-22', gross: 4500, bills: 4 }] }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
          });
        }
        if (url.startsWith('/v1/dashboard/category-share') || url.startsWith('/v1/dashboard/brand-share')) {
          return new Response(JSON.stringify({ items: [{ label: 'Fertilizers', gross: 4500, pct: 100 }] }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
          });
        }
        if (url === '/v1/dashboard/shop-league') {
          return new Response(JSON.stringify({ items: [] }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
          });
        }
        throw new Error(`Unexpected URL ${url}`);
      })
    );

    render(<App />);
    expect(screen.getByText(/COMPANY CENTRAL · MULTI-BRAND NETWORK/i)).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText(/username/i), { target: { value: 'admin' } });
    fireEvent.change(screen.getByLabelText(/password/i), { target: { value: 'secret' } });
    fireEvent.click(screen.getByRole('button', { name: /sign in/i }));

    await waitFor(() => {
      expect(screen.getByText(/Krushi Kendra Central/i)).toBeInTheDocument();
      expect(screen.getByText(/140 bills across 3 active shops/i)).toBeInTheDocument();
    });
    expect(localStorage.getItem('kk_central_admin')).toContain('central_admin_jwt');
  });
});
