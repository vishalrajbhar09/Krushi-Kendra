import { useCallback, useEffect, useState } from 'react';
import { apiFetch } from '../api/client';
import type { AlertsData, ScreenId } from '../components/NotificationBell';
import { useI18n } from '../i18n';

interface DashboardData {
  date: string;
  today_sales: number;
  today_bills: number;
  cash_total: number;
  upi_total: number;
  card_total: number;
  udhaar_total: number;
  expired_count: number;
  near_expiry_count: number;
  expiry_alerts_count: number;
  outstanding_udhaar: number;
  credit_hold_count: number;
  category_share: Array<{ category: string; sales_total: number }>;
  near_expiry_batches: Array<{ batch_id: string; product_name: string; batch_no: string; days_to_expiry: number; qty_on_hand: number }>;
  expired_batches: Array<{ batch_id: string; product_name: string; batch_no: string }>;
  credit_hold_farmers: Array<{ farmer_id: string; name: string; udhaar_balance: number; credit_limit: number }>;
  new_orders_count: number;
  low_stock_count: number;
}

interface DashboardPageProps {
  onNavigate: (screen: ScreenId) => void;
  onAlertsLoaded: (alerts: AlertsData) => void;
}

function fmtInr(n: number): string {
  return `₹${n.toLocaleString('en-IN', { maximumFractionDigits: 2 })}`;
}

export function DashboardPage({ onNavigate, onAlertsLoaded }: DashboardPageProps) {
  const { t } = useI18n();
  const [data, setData] = useState<DashboardData | null>(null);
  const [loading, setLoading] = useState(true);

  const loadDashboard = useCallback(async () => {
    setLoading(true);
    try {
      const [dash, alerts] = await Promise.all([
        apiFetch<DashboardData>('/v1/dashboard'),
        apiFetch<AlertsData>('/v1/alerts', { silentErrorToast: true }),
      ]);
      setData(dash);
      onAlertsLoaded(alerts);
    } catch {
      // Errors surfaced by apiFetch toast
    } finally {
      setLoading(false);
    }
  }, [onAlertsLoaded]);

  useEffect(() => {
    void loadDashboard();
  }, [loadDashboard]);

  const totalMix = Math.max(1, (data?.cash_total ?? 0) + (data?.upi_total ?? 0) + (data?.udhaar_total ?? 0));
  const cashPct = Math.round(((data?.cash_total ?? 0) / totalMix) * 100);
  const upiPct = Math.round(((data?.upi_total ?? 0) / totalMix) * 100);
  const udhaarPct = Math.round(((data?.udhaar_total ?? 0) / totalMix) * 100);

  const totalCatSales = Math.max(1, (data?.category_share ?? []).reduce((s, c) => s + c.sales_total, 0));

  return (
    <section aria-label={t('nav.dashboard')}>
      <div className="kk-head kk-row">
        <div>
          <div className="kk-eyebrow">{t('dash.overview')}</div>
          <h1>{t('dash.title')}</h1>
        </div>
        <button type="button" className="kk-btn kk-btn--sm" onClick={() => void loadDashboard()} disabled={loading}>
          {loading ? '…' : t('dash.refresh')}
        </button>
      </div>

      <div className="kk-grid-kpi">
        <div className="kk-card">
          <div className="kk-eyebrow">{t('dash.kpi.sales')}</div>
          <div className="kk-num">{fmtInr(data?.today_sales ?? 0)}</div>
          <div className="kk-muted" style={{ fontSize: 12, marginTop: 6 }}>
            {data?.today_bills ?? 0} bills today
          </div>
        </div>

        <div className="kk-card">
          <div className="kk-eyebrow">{t('dash.kpi.mix')}</div>
          <div className="kk-num">{fmtInr(data?.cash_total ?? 0)}</div>
          <div className="kk-muted" style={{ fontSize: 12, marginTop: 6 }}>
            UPI {fmtInr(data?.upi_total ?? 0)} · Udhaar {fmtInr(data?.udhaar_total ?? 0)}
          </div>
        </div>

        <div className="kk-card">
          <div className="kk-eyebrow">{t('dash.kpi.expiry')}</div>
          <div className="kk-num">{data?.expiry_alerts_count ?? 0}</div>
          <div className="kk-muted" style={{ fontSize: 12, marginTop: 6 }}>
            {data?.expired_count ?? 0} expired · {data?.near_expiry_count ?? 0} ≤45 days
          </div>
        </div>

        <div className="kk-card">
          <div className="kk-eyebrow">{t('dash.kpi.udhaar')}</div>
          <div className="kk-num">{fmtInr(data?.outstanding_udhaar ?? 0)}</div>
          <div className="kk-muted" style={{ fontSize: 12, marginTop: 6 }}>
            {data?.credit_hold_count ?? 0} farmer(s) on Credit Hold
          </div>
        </div>
      </div>

      <div className="kk-grid-main" style={{ marginTop: 20 }}>
        <div className="kk-stack">
          <div className="kk-card">
            <div className="kk-row">
              <div>
                <div className="kk-eyebrow">PAYMENT MIX · TODAY</div>
                <h3 style={{ marginTop: 4 }}>{t('dash.paymentMix')}</h3>
              </div>
              <span className="kk-eyebrow">{data?.today_bills ?? 0} BILLS</span>
            </div>
            <div style={{ marginTop: 16 }}>
              <div className="bar-row">
                <span>Cash</span>
                <div className="bar-track">
                  <div className="bar-fill" style={{ width: `${cashPct}%` }} />
                </div>
                <b className="num">{fmtInr(data?.cash_total ?? 0)}</b>
              </div>
              <div className="bar-row">
                <span>UPI</span>
                <div className="bar-track">
                  <div className="bar-fill upi" style={{ width: `${upiPct}%` }} />
                </div>
                <b className="num">{fmtInr(data?.upi_total ?? 0)}</b>
              </div>
              <div className="bar-row">
                <span>Udhaar</span>
                <div className="bar-track">
                  <div className="bar-fill udhaar" style={{ width: `${udhaarPct}%` }} />
                </div>
                <b className="num">{fmtInr(data?.udhaar_total ?? 0)}</b>
              </div>
            </div>
          </div>

          <div className="kk-card">
            <div className="kk-row">
              <div>
                <div className="kk-eyebrow">THIS MONTH</div>
                <h3 style={{ marginTop: 4 }}>{t('dash.categoryShare')}</h3>
              </div>
              <button type="button" className="kk-btn kk-btn--sm" onClick={() => onNavigate('reports')}>
                {t('dash.viewReport')}
              </button>
            </div>
            <div style={{ marginTop: 10 }}>
              {(data?.category_share ?? []).length === 0 ? (
                <div className="kk-muted" style={{ padding: '10px 0' }}>
                  No billed categories yet this month.
                </div>
              ) : (
                data?.category_share.map((cat) => (
                  <div className="share-row" key={cat.category}>
                    <span>{cat.category}</span>
                    <span className="num">
                      {Math.round((cat.sales_total / totalCatSales) * 100)}% · {fmtInr(cat.sales_total)}
                    </span>
                  </div>
                ))
              )}
            </div>
          </div>

          <div className="kk-card">
            <div className="kk-row">
              <div>
                <div className="kk-eyebrow">{t('dash.tasksSubtitle')}</div>
                <h3 style={{ marginTop: 4 }}>{t('dash.tasks')}</h3>
              </div>
              <button type="button" className="kk-btn kk-btn--sm" onClick={() => onNavigate('automations')}>
                {t('nav.automations')}
              </button>
            </div>
            <div style={{ marginTop: 6 }}>
              <div className="task">
                <div>
                  <b>{data?.new_orders_count ?? 0} Mini-Store orders awaiting handover</b>
                  <div className="kk-muted" style={{ fontSize: 12 }}>
                    Owner-confirmed 7-step fulfilment
                  </div>
                </div>
              </div>
              <div className="task">
                <div>
                  <b>{data?.low_stock_count ?? 0} low-stock product(s)</b>
                  <div className="kk-muted" style={{ fontSize: 12 }}>
                    Review supplier landed costs and create draft POs
                  </div>
                </div>
              </div>
              <div className="task">
                <div>
                  <b>{data?.credit_hold_count ?? 0} farmer(s) on Credit Hold</b>
                  <div className="kk-muted" style={{ fontSize: 12 }}>
                    Record Cash/UPI repayments to restore limits
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div className="kk-stack">
          <div className="kk-card kk-card--paper">
            <div className="kk-eyebrow">{t('dash.marketSeason')}</div>
            <div className="kk-display" style={{ fontSize: 28, marginTop: 8 }}>
              Rabi Peak
            </div>
            <div style={{ fontSize: 12, color: 'var(--kk-earth)' }}>
              FEFO active · ≤45d batches prioritized
            </div>
            <svg className="season-line" viewBox="0 0 260 50" fill="none" stroke="#a8a173" strokeWidth="1.5">
              <path d="M0 42 C40 38 60 12 100 22 S170 44 210 20 S245 10 260 14" />
            </svg>
            <div className="kk-eyebrow" style={{ marginTop: 6 }}>
              STANDING ADVISORY · KEEP DAILY BACKUP
            </div>
          </div>

          <div className="kk-card">
            <div className="kk-row">
              <div className="kk-eyebrow">{t('dash.nearExpiry')}</div>
              <button type="button" className="kk-btn kk-btn--sm" onClick={() => onNavigate('inventory')}>
                {t('dash.viewAll')}
              </button>
            </div>
            <div style={{ marginTop: 12, display: 'flex', flexDirection: 'column', gap: 10, fontSize: 12 }}>
              {(data?.near_expiry_batches ?? []).slice(0, 4).map((b) => (
                <div className="kk-row" key={b.batch_id}>
                  <span>
                    <b>{b.product_name}</b>
                    <br />
                    <span className="kk-muted">
                      {b.batch_no} · {b.days_to_expiry} days
                    </span>
                  </span>
                  <span className="kk-pill kk-pill--warn">{b.qty_on_hand} units</span>
                </div>
              ))}
              {(data?.expired_batches ?? []).slice(0, 2).map((b) => (
                <div className="kk-row" key={b.batch_id}>
                  <span>
                    <b>{b.product_name}</b>
                    <br />
                    <span className="kk-muted">{b.batch_no} · EXPIRED</span>
                  </span>
                  <span className="kk-pill kk-pill--danger">Blocked</span>
                </div>
              ))}
              {(data?.near_expiry_batches ?? []).length === 0 && (data?.expired_batches ?? []).length === 0 && (
                <div className="kk-muted">No expiry alerts right now.</div>
              )}
            </div>
          </div>

          <div className="kk-card">
            <div className="kk-eyebrow">{t('dash.creditHold')}</div>
            <div className="kk-display" style={{ fontSize: 24, margin: '8px 0' }}>
              {data?.credit_hold_count ?? 0} farmer(s)
            </div>
            {(data?.credit_hold_farmers ?? []).slice(0, 2).map((f) => (
              <div key={f.farmer_id} style={{ fontSize: 12, marginBottom: 4 }}>
                {f.name} · {fmtInr(f.udhaar_balance)} / {fmtInr(f.credit_limit)}
              </div>
            ))}
            <button type="button" className="kk-btn kk-btn--sm" style={{ marginTop: 10 }} onClick={() => onNavigate('farmers')}>
              {t('dash.openLedger')}
            </button>
          </div>
        </div>
      </div>
    </section>
  );
}
