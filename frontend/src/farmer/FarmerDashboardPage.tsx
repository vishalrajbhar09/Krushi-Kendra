import { useCallback, useEffect, useState } from 'react';
import { apiFetch } from '../api/client';
import { useI18n } from '../i18n';

interface DashboardResponse {
  farmer: {
    name: string;
    udhaar_balance: number;
    credit_limit: number;
    credit_hold: boolean | number;
  };
  shop: {
    name: string;
  };
  recent_bills: Array<{
    bill_id: string;
    bill_no: string;
    created_at: string;
    total: number;
    udhaar_amount: number;
  }>;
}

const fmt = (n: number) => `₹${Math.round(n).toLocaleString('en-IN')}`;

export function FarmerDashboardPage() {
  const { t } = useI18n();
  const [data, setData] = useState<DashboardResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const res = await apiFetch<DashboardResponse>('/v1/farmer/dashboard', { silentErrorToast: true });
      setData(res);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load dashboard');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const balance = data?.farmer.udhaar_balance ?? 0;
  const limit = data?.farmer.credit_limit ?? 0;
  const usagePct = limit > 0 ? Math.min(100, Math.round((balance / limit) * 100)) : 0;
  const hasHold = Boolean(data?.farmer.credit_hold);

  return (
    <div className="kk-stack">
      <div className="kk-head kk-row">
        <div>
          <div className="kk-eyebrow">{data?.shop.name.toUpperCase() || 'FARMER PORTAL'}</div>
          <h1 style={{ margin: '4px 0 0' }}>{data?.farmer.name || t('farmer.navDashboard')}</h1>
        </div>
        <button type="button" className="kk-btn" onClick={() => void load()} disabled={loading}>
          {t('dash.refresh')}
        </button>
      </div>

      {error && <div className="kk-banner kk-banner--danger">{error}</div>}
      {hasHold && <div className="kk-banner kk-banner--danger">{t('farmer.holdBanner')}</div>}

      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(240px, 1fr))', gap: 'var(--kk-gap)' }}>
        <div className="kk-card">
          <div className="kk-eyebrow">{t('farmer.balance')}</div>
          <div className="kk-num" style={{ marginTop: 8 }}>
            {loading && !data ? '—' : fmt(balance)}
          </div>
        </div>

        <div className="kk-card">
          <div className="kk-eyebrow">{t('farmer.creditLimit')}</div>
          <div className="kk-num" style={{ marginTop: 8 }}>
            {loading && !data ? '—' : fmt(limit)}
          </div>
          <div className="kk-muted" style={{ fontSize: 12, marginTop: 6 }}>
            {usagePct}% used ({fmt(balance)} / {fmt(limit)})
          </div>
          <div className="bar-track" style={{ marginTop: 8 }}>
            <div
              className="bar-fill"
              style={{
                width: `${usagePct}%`,
                background: hasHold ? 'var(--kk-danger-fg)' : 'var(--kk-brand)',
              }}
            />
          </div>
        </div>
      </div>

      <section className="kk-card">
        <div className="kk-eyebrow">{t('farmer.owed')}</div>
        <h2 style={{ margin: '2px 0 12px', fontSize: 18 }}>{t('farmer.owed')}</h2>
        {!data || data.recent_bills.length === 0 ? (
          <p className="kk-muted">{t('farmer.noBills')}</p>
        ) : (
          <table className="kk-table">
            <thead>
              <tr>
                <th>Bill No</th>
                <th>Date</th>
                <th className="num">Total</th>
                <th className="num">Udhaar</th>
              </tr>
            </thead>
            <tbody>
              {data.recent_bills.map((b) => (
                <tr key={b.bill_id}>
                  <td className="kk-mono">{b.bill_no}</td>
                  <td className="kk-muted" style={{ fontSize: 12 }}>{b.created_at}</td>
                  <td className="num">{fmt(b.total)}</td>
                  <td className="num">{fmt(b.udhaar_amount)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </div>
  );
}
