import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import { vi } from 'vitest';
import App from '../App';
import { FarmerApp } from '../farmer/FarmerApp';
import { I18nProvider } from '../i18n';
import { saveSession, type AuthSession } from '../api/client';

const FARMER_SESSION: AuthSession = {
  token: 'tok_farmer_2',
  shop_id: 'shop_1',
  user_id: 'f_2',
  username: '9811122334',
  full_name: 'Sita Devi',
  role: 'farmer',
  demo_mode: true,
  shop: {
    shop_id: 'shop_1',
    name: 'Krushi Kendra Agro Services',
    owner_name: 'Kavya',
    gstin: '27AABCK1234F1Z5',
    licences: {},
    address: 'Main Market Yard, Taluka Kheda',
  },
};

describe('Farmer Portal (FarmerApp)', () => {
  beforeEach(() => {
    localStorage.clear();
    vi.restoreAllMocks();
  });

  test('farmer session renders portal, not retailer shell', async () => {
    saveSession(FARMER_SESSION);
    vi.stubGlobal(
      'fetch',
      vi.fn(async () =>
        new Response(
          JSON.stringify({
            farmer: { name: 'Sita Devi', udhaar_balance: 2400, credit_limit: 5000, credit_hold: false },
            shop: { name: 'Krushi Kendra Agro Services' },
            recent_bills: [],
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        )
      )
    );

    render(<App />);

    expect(screen.getByRole('button', { name: 'Dashboard' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'My Bills' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Schemes' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Profile' })).toBeInTheDocument();

    expect(screen.queryByRole('button', { name: 'POS Billing' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Inventory' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Reports' })).not.toBeInTheDocument();

    await waitFor(() => {
      expect(screen.getByText(/Sita Devi/)).toBeInTheDocument();
    });
  });

  test('dashboard renders balance, hold banner, recent bills', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () =>
        new Response(
          JSON.stringify({
            farmer: { udhaar_balance: 2400, credit_limit: 5000, credit_hold: false, name: 'Sita Devi' },
            shop: { name: 'Krushi Kendra Agro Services' },
            recent_bills: [{ bill_id: 'b1', bill_no: 'INV-1', created_at: '2026-12-23', total: 500, udhaar_amount: 200 }],
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        )
      )
    );

    render(
      <I18nProvider>
        <FarmerApp session={FARMER_SESSION} onLogout={vi.fn()} />
      </I18nProvider>
    );

    await waitFor(() => {
      expect(screen.getByText('₹2,400')).toBeInTheDocument();
      expect(screen.getByText('INV-1')).toBeInTheDocument();
    });
  });

  test('hold banner shows when credit_hold is 1', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () =>
        new Response(
          JSON.stringify({
            farmer: { udhaar_balance: 1000, credit_limit: 1000, credit_hold: 1, name: 'Rameshwar Yadav' },
            shop: { name: 'Krushi Kendra Agro Services' },
            recent_bills: [],
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        )
      )
    );

    render(
      <I18nProvider>
        <FarmerApp session={FARMER_SESSION} onLogout={vi.fn()} />
      </I18nProvider>
    );

    await waitFor(() => {
      expect(screen.getByText(/credit limit reached|credit hold/i)).toBeInTheDocument();
    });
  });

  test('bills and schemes screens fetch their endpoints', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url === '/v1/farmer/dashboard') {
        return new Response(
          JSON.stringify({
            farmer: { udhaar_balance: 2400, credit_limit: 5000, credit_hold: false, name: 'Sita Devi' },
            shop: { name: 'Krushi Kendra Agro Services' },
            recent_bills: [],
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url.startsWith('/v1/farmer/bills')) {
        return new Response(
          JSON.stringify({
            items: [
              { bill_id: 'b_99', bill_no: 'KK-2026-000099', created_at: '2026-12-23', total: 850, udhaar_amount: 300, status: 'active' },
            ],
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      if (url === '/v1/farmer/schemes') {
        return new Response(
          JSON.stringify({
            items: [
              {
                scheme_id: 'sch_f_1',
                title: 'Kisan Combo — 10% off Urea + Pesticide',
                scheme_type: 'combo_discount_pct',
                value: 10,
                scope_type: 'brand',
                scope_id: 'Krushi Urea',
                starts_on: '2026-12-23',
                ends_on: '2027-01-23',
                audience: 'farmer',
              },
            ],
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } }
        );
      }
      throw new Error(`Unexpected URL ${url}`);
    });
    vi.stubGlobal('fetch', fetchMock);

    render(
      <I18nProvider>
        <FarmerApp session={FARMER_SESSION} onLogout={vi.fn()} />
      </I18nProvider>
    );

    fireEvent.click(screen.getByRole('button', { name: 'My Bills' }));
    await waitFor(() => {
      expect(screen.getByText('KK-2026-000099')).toBeInTheDocument();
    });
    expect(fetchMock.mock.calls.some(([u]) => String(u).startsWith('/v1/farmer/bills'))).toBe(true);

    fireEvent.click(screen.getByRole('button', { name: 'Schemes' }));
    await waitFor(() => {
      expect(screen.getByText('Kisan Combo — 10% off Urea + Pesticide')).toBeInTheDocument();
    });
    expect(fetchMock.mock.calls.some(([u]) => String(u) === '/v1/farmer/schemes')).toBe(true);
  });

  test('profile shows farmer and shop info with logout', async () => {
    const onLogout = vi.fn();
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        const url = String(input);
        if (url === '/v1/farmer/dashboard') {
          return new Response(
            JSON.stringify({
              farmer: { udhaar_balance: 2400, credit_limit: 5000, credit_hold: false, name: 'Sita Devi' },
              shop: { name: 'Krushi Kendra Agro Services' },
              recent_bills: [],
            }),
            { status: 200, headers: { 'Content-Type': 'application/json' } }
          );
        }
        if (url === '/v1/farmer/me') {
          return new Response(
            JSON.stringify({
              farmer: {
                farmer_id: 'f_2',
                name: 'Sita Devi',
                mobile: '9811122334',
                village: 'Pipalgaon',
                crops: 'Tomato, Onion',
                acreage: 2,
                preferred_language: 'hi',
                credit_limit: 5000,
                udhaar_balance: 2400,
                credit_hold: false,
              },
              shop: {
                shop_id: 'shop_1',
                name: 'Krushi Kendra Agro Services',
                address: 'Main Market Yard, Taluka Kheda',
              },
            }),
            { status: 200, headers: { 'Content-Type': 'application/json' } }
          );
        }
        throw new Error(`Unexpected URL ${url}`);
      })
    );

    render(
      <I18nProvider>
        <FarmerApp session={FARMER_SESSION} onLogout={onLogout} />
      </I18nProvider>
    );

    fireEvent.click(screen.getByRole('button', { name: 'Profile' }));
    await waitFor(() => {
      expect(screen.getByText('Pipalgaon')).toBeInTheDocument();
      expect(screen.getByText('Tomato, Onion')).toBeInTheDocument();
      expect(screen.getByText(/Main Market Yard/)).toBeInTheDocument();
    });

    fireEvent.click(screen.getByRole('button', { name: 'Logout' }));
    expect(onLogout).toHaveBeenCalledTimes(1);
  });
});
