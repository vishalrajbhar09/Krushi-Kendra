import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { vi } from 'vitest';
import App from '../App';

describe('Login & Dashboard shell', () => {
  beforeEach(() => {
    localStorage.clear();
    vi.restoreAllMocks();
  });

  test('login stores token and redirects to dashboard', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.endsWith('/v1/auth/login')) {
        return new Response(
          JSON.stringify({
            token: 'tok_test_123',
            shop_id: 'shop_1',
            user_id: 'u_owner_1',
            username: 'owner',
            full_name: 'Kavya',
            role: 'owner',
            demo_mode: true,
            shop: { shop_id: 'shop_1', name: 'Krushi Kendra', owner_name: 'Kavya', gstin: '27AABCK1234F1Z5', licences: {} },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url.startsWith('/v1/dashboard')) {
        return new Response(
          JSON.stringify({
            date: '2026-12-23',
            today_sales: 18450,
            today_bills: 37,
            cash_total: 11200,
            upi_total: 5400,
            card_total: 0,
            udhaar_total: 1850,
            expired_count: 1,
            near_expiry_count: 2,
            expiry_alerts_count: 3,
            outstanding_udhaar: 24600,
            credit_hold_count: 1,
            category_share: [{ category: 'Fertilizers', sales_total: 96400 }],
            near_expiry_batches: [],
            expired_batches: [],
            credit_hold_farmers: [],
            new_orders_count: 0,
            low_stock_count: 1,
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url.startsWith('/v1/alerts')) {
        return new Response(
          JSON.stringify({
            expired_batches: [],
            near_expiry_batches: [],
            low_stock: [],
            credit_hold_farmers: [],
            new_orders: [],
            billing_conflicts: [],
            total_count: 3,
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      return new Response('{}', { status: 404 });
    });

    vi.stubGlobal('fetch', fetchMock);

    render(<App />);

    expect(screen.getByText('Welcome back')).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText('Username'), { target: { value: 'owner' } });
    fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'secret' } });
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));

    await waitFor(() => {
      expect(localStorage.getItem('kk_token')).toBe('tok_test_123');
      expect(screen.getByText('Today at the counter')).toBeInTheDocument();
    });
  });
});
