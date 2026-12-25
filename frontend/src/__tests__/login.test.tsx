import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { vi } from 'vitest';
import App from '../App';
import { I18nProvider } from '../i18n';
import { LoginPage } from '../pages/LoginPage';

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

  test('staff mode is default', () => {
    render(
      <I18nProvider>
        <LoginPage onLoginSuccess={vi.fn()} />
      </I18nProvider>
    );

    expect(screen.getByRole('button', { name: 'Shop staff' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: 'Farmer' })).toHaveAttribute('aria-pressed', 'false');
    expect(screen.getByLabelText('Username')).toBeInTheDocument();
    expect(screen.queryByLabelText(/Mobile/i)).not.toBeInTheDocument();
  });

  test('farmer mode logs in via farmer endpoint', async () => {
    const onLoginSuccess = vi.fn();
    const fetchMock = vi.fn(async () =>
      new Response(
        JSON.stringify({
          token: 'tok_farmer_1',
          shop_id: 'shop_1',
          user_id: 'f_2',
          username: '9811122334',
          full_name: 'Sita Devi',
          role: 'farmer',
          demo_mode: true,
          shop: { shop_id: 'shop_1', name: 'Krushi Kendra', owner_name: 'Kavya', gstin: '27AABCK1234F1Z5', licences: {} },
        }),
        { status: 200, headers: { 'Content-Type': 'application/json' } }
      )
    );
    vi.stubGlobal('fetch', fetchMock);

    render(
      <I18nProvider>
        <LoginPage onLoginSuccess={onLoginSuccess} />
      </I18nProvider>
    );

    fireEvent.click(screen.getByRole('button', { name: 'Farmer' }));
    fireEvent.change(screen.getByLabelText(/Mobile/i), { target: { value: '9811122334' } });
    fireEvent.change(screen.getByLabelText(/^PIN$/i), { target: { value: '1234' } });
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));

    await waitFor(() => {
      expect(fetchMock).toHaveBeenCalledWith(
        '/v1/farmer/auth/login',
        expect.objectContaining({ method: 'POST' })
      );
      expect(onLoginSuccess).toHaveBeenCalledWith(
        expect.objectContaining({ role: 'farmer', user_id: 'f_2' })
      );
    });
  });

  test('first-login 422 invalid_pin reveals confirm field', async () => {
    const onLoginSuccess = vi.fn();
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            error: { code: 'invalid_pin', message: 'PIN must be 4 to 6 digits and confirmed', request_id: 'r1', retryable: false },
          }),
          { status: 422, headers: { 'Content-Type': 'application/json' } }
        )
      )
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            token: 'tok_farmer_new',
            shop_id: 'shop_1',
            user_id: 'f_3',
            username: '9822244556',
            full_name: 'Mahesh Patil',
            role: 'farmer',
            demo_mode: true,
            shop: { shop_id: 'shop_1', name: 'Krushi Kendra', owner_name: 'Kavya', gstin: '27AABCK1234F1Z5', licences: {} },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        )
      );
    vi.stubGlobal('fetch', fetchMock);

    render(
      <I18nProvider>
        <LoginPage onLoginSuccess={onLoginSuccess} />
      </I18nProvider>
    );

    fireEvent.click(screen.getByRole('button', { name: 'Farmer' }));
    fireEvent.change(screen.getByLabelText(/Mobile/i), { target: { value: '9822244556' } });
    fireEvent.change(screen.getByLabelText(/^PIN$/i), { target: { value: '5678' } });
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));

    await waitFor(() => {
      expect(screen.getByLabelText(/Confirm PIN/i)).toBeInTheDocument();
    });

    fireEvent.change(screen.getByLabelText(/Confirm PIN/i), { target: { value: '5678' } });
    fireEvent.click(screen.getByRole('button', { name: 'Sign in' }));

    await waitFor(() => {
      expect(fetchMock).toHaveBeenCalledTimes(2);
      const secondCallBody = JSON.parse(String((fetchMock.mock.calls[1][1] as RequestInit).body));
      expect(secondCallBody).toEqual({ mobile: '9822244556', pin: '5678', pin_confirm: '5678' });
      expect(onLoginSuccess).toHaveBeenCalledWith(expect.objectContaining({ role: 'farmer', user_id: 'f_3' }));
    });
  });
});
