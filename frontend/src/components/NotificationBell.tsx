import { useState } from 'react';
import { apiFetch } from '../api/client';
import { useI18n } from '../i18n';

export type ScreenId =
  | 'dashboard'
  | 'pos'
  | 'inventory'
  | 'farmers'
  | 'purchase'
  | 'reports'
  | 'automations'
  | 'voice'
  | 'ministore'
  | 'backup';

export interface AlertsData {
  expired_batches: Array<{ batch_id: string; product_name: string; batch_no: string; expiry_date: string }>;
  near_expiry_batches: Array<{ batch_id: string; product_name: string; batch_no: string; days_to_expiry: number; qty_on_hand: number }>;
  low_stock: Array<{ product_id: string; name: string; stock_qty: number }>;
  credit_hold_farmers: Array<{ farmer_id: string; name: string; udhaar_balance: number; credit_limit: number }>;
  new_orders: Array<{ order_id: string; farmer_name: string; total_amount: number }>;
  billing_conflicts: Array<{ event_id: number; created_at: string }>;
  total_count: number;
}

interface NotificationBellProps {
  alerts: AlertsData | null;
  onAlertsLoaded: (next: AlertsData) => void;
  onNavigate: (screen: ScreenId) => void;
}

export function NotificationBell({ alerts, onAlertsLoaded, onNavigate }: NotificationBellProps) {
  const { t } = useI18n();
  const [open, setOpen] = useState(false);
  const [loading, setLoading] = useState(false);

  const toggle = async () => {
    const nextOpen = !open;
    setOpen(nextOpen);
    if (nextOpen && !loading) {
      setLoading(true);
      try {
        const res = await apiFetch<AlertsData>('/v1/alerts', { silentErrorToast: true });
        onAlertsLoaded(res);
      } catch {
        // Keep previously loaded alerts if offline
      } finally {
        setLoading(false);
      }
    }
  };

  const count = alerts?.total_count ?? 0;

  return (
    <div className="bell-wrap">
      <button
        type="button"
        className="bell"
        onClick={toggle}
        aria-label={t('alerts.title')}
        title={t('alerts.title')}
      >
        <svg width="18" height="18" viewBox="0 0 20 20" fill="none" stroke="currentColor" strokeWidth="1.6">
          <path d="M5 8a5 5 0 0110 0c0 4 2 5 2 5H3s2-1 2-5M8 16a2 2 0 004 0" />
        </svg>
        {count > 0 && <span className="dot">{count}</span>}
      </button>

      {open && (
        <div className="popover" role="dialog" aria-label={t('alerts.title')}>
          <div className="kk-row" style={{ marginBottom: 10 }}>
            <div>
              <div className="kk-eyebrow">{t('alerts.title')}</div>
            </div>
            <button type="button" className="kk-btn kk-btn--sm" onClick={() => setOpen(false)}>
              ×
            </button>
          </div>

          {loading && <div className="kk-muted">Loading…</div>}

          {!loading && count === 0 && <div className="kk-muted">{t('alerts.empty')}</div>}

          {alerts && alerts.expired_batches.length > 0 && (
            <div style={{ marginBottom: 10 }}>
              <div className="kk-eyebrow" style={{ color: 'var(--kk-danger-fg)', marginBottom: 4 }}>
                EXPIRED ({alerts.expired_batches.length})
              </div>
              {alerts.expired_batches.slice(0, 3).map((b) => (
                <button
                  key={b.batch_id}
                  type="button"
                  className="kk-btn kk-btn--ghost"
                  style={{ width: '100%', justifyContent: 'space-between', padding: '4px 6px', minHeight: 34 }}
                  onClick={() => {
                    setOpen(false);
                    onNavigate('inventory');
                  }}
                >
                  <span>{b.product_name} ({b.batch_no})</span>
                  <span className="kk-pill kk-pill--danger">Blocked</span>
                </button>
              ))}
            </div>
          )}

          {alerts && alerts.near_expiry_batches.length > 0 && (
            <div style={{ marginBottom: 10 }}>
              <div className="kk-eyebrow" style={{ color: 'var(--kk-warn-fg)', marginBottom: 4 }}>
                NEAR EXPIRY ≤45D ({alerts.near_expiry_batches.length})
              </div>
              {alerts.near_expiry_batches.slice(0, 3).map((b) => (
                <button
                  key={b.batch_id}
                  type="button"
                  className="kk-btn kk-btn--ghost"
                  style={{ width: '100%', justifyContent: 'space-between', padding: '4px 6px', minHeight: 34 }}
                  onClick={() => {
                    setOpen(false);
                    onNavigate('inventory');
                  }}
                >
                  <span>{b.product_name}</span>
                  <span className="kk-pill kk-pill--warn">{b.days_to_expiry}d</span>
                </button>
              ))}
            </div>
          )}

          {alerts && alerts.credit_hold_farmers.length > 0 && (
            <div style={{ marginBottom: 10 }}>
              <div className="kk-eyebrow" style={{ color: 'var(--kk-danger-fg)', marginBottom: 4 }}>
                CREDIT HOLD ({alerts.credit_hold_farmers.length})
              </div>
              {alerts.credit_hold_farmers.slice(0, 3).map((f) => (
                <button
                  key={f.farmer_id}
                  type="button"
                  className="kk-btn kk-btn--ghost"
                  style={{ width: '100%', justifyContent: 'space-between', padding: '4px 6px', minHeight: 34 }}
                  onClick={() => {
                    setOpen(false);
                    onNavigate('farmers');
                  }}
                >
                  <span>{f.name}</span>
                  <span className="kk-pill kk-pill--danger">₹{f.udhaar_balance}</span>
                </button>
              ))}
            </div>
          )}

          {alerts && alerts.low_stock.length > 0 && (
            <div>
              <div className="kk-eyebrow" style={{ marginBottom: 4 }}>
                LOW STOCK ({alerts.low_stock.length})
              </div>
              {alerts.low_stock.slice(0, 3).map((p) => (
                <button
                  key={p.product_id}
                  type="button"
                  className="kk-btn kk-btn--ghost"
                  style={{ width: '100%', justifyContent: 'space-between', padding: '4px 6px', minHeight: 34 }}
                  onClick={() => {
                    setOpen(false);
                    onNavigate('purchase');
                  }}
                >
                  <span>{p.name}</span>
                  <span className="kk-pill kk-pill--info">{p.stock_qty} left</span>
                </button>
              ))}
            </div>
          )}
        </div>
      )}
    </div>
  );
}
