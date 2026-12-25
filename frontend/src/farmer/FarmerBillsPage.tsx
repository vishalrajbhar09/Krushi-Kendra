import { useEffect, useState } from 'react';
import { apiFetch } from '../api/client';
import { useI18n } from '../i18n';

interface FarmerBill {
  bill_id: string;
  bill_no: string;
  created_at: string;
  total: number;
  udhaar_amount: number;
  status: string;
}

const fmt = (n: number) => `₹${Math.round(n).toLocaleString('en-IN')}`;

export function FarmerBillsPage() {
  const { t } = useI18n();
  const [items, setItems] = useState<FarmerBill[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    (async () => {
      setLoading(true);
      try {
        const res = await apiFetch<{ items: FarmerBill[] }>('/v1/farmer/bills', { silentErrorToast: true });
        if (active) setItems(res.items ?? []);
      } catch (err) {
        if (active) setError(err instanceof Error ? err.message : 'Failed to load bills');
      } finally {
        if (active) setLoading(false);
      }
    })();
    return () => {
      active = false;
    };
  }, []);

  return (
    <div className="kk-stack">
      <div className="kk-head">
        <div className="kk-eyebrow">PURCHASE HISTORY</div>
        <h1 style={{ margin: '4px 0 0' }}>{t('farmer.navBills')}</h1>
      </div>

      {error && <div className="kk-banner kk-banner--danger">{error}</div>}

      <section className="kk-card">
        {loading ? (
          <p className="kk-muted">Loading…</p>
        ) : items.length === 0 ? (
          <p className="kk-muted">{t('farmer.noBills')}</p>
        ) : (
          <table className="kk-table">
            <thead>
              <tr>
                <th>Bill No</th>
                <th>Date</th>
                <th className="num">Total</th>
                <th className="num">Udhaar</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              {items.map((b) => (
                <tr key={b.bill_id}>
                  <td className="kk-mono">{b.bill_no}</td>
                  <td className="kk-muted" style={{ fontSize: 12 }}>{b.created_at}</td>
                  <td className="num">{fmt(b.total)}</td>
                  <td className="num">{fmt(b.udhaar_amount)}</td>
                  <td><span className="kk-pill kk-pill--ok">{b.status}</span></td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </div>
  );
}
