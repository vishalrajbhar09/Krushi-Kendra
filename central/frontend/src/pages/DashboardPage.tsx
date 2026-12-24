import { useCallback, useEffect, useState } from 'react';
import { centralFetch } from '../api/central';

interface OverviewData {
  net_sales: number;
  bills_count: number;
  udhaar_outstanding: number;
  active_shops: number;
  conflicts_open: number;
}

interface TrendPoint {
  day: string;
  gross: number;
  bills: number;
}

interface ShareItem {
  label: string;
  gross: number;
  pct: number;
}

interface ShopLeagueRow {
  shop_id: string;
  name: string;
  net_sales: number;
  bills: number;
  last_sync_at: string | null;
  status: string;
}

const fmtCurrency = (n: number) => `₹${Math.round(n).toLocaleString('en-IN')}`;

export function DashboardPage() {
  const [overview, setOverview] = useState<OverviewData | null>(null);
  const [trend, setTrend] = useState<TrendPoint[]>([]);
  const [categories, setCategories] = useState<ShareItem[]>([]);
  const [brands, setBrands] = useState<ShareItem[]>([]);
  const [league, setLeague] = useState<ShopLeagueRow[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const loadAll = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const [ov, tr, cat, br, lg] = await Promise.all([
        centralFetch<OverviewData>('/v1/dashboard/overview'),
        centralFetch<{ items: TrendPoint[] }>('/v1/dashboard/sales-trend'),
        centralFetch<{ items: ShareItem[] }>('/v1/dashboard/category-share'),
        centralFetch<{ items: ShareItem[] }>('/v1/dashboard/brand-share'),
        centralFetch<{ items: ShopLeagueRow[] }>('/v1/dashboard/shop-league'),
      ]);
      setOverview(ov);
      setTrend(tr.items ?? []);
      setCategories(cat.items ?? []);
      setBrands(br.items ?? []);
      setLeague(lg.items ?? []);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load dashboard telemetry');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadAll();
  }, [loadAll]);

  const maxGross = trend.reduce((m, p) => Math.max(m, p.gross), 1);

  return (
    <div className="kk-stack">
      <div className="kk-head kk-row">
        <div>
          <div className="kk-eyebrow">NETWORK OVERVIEW · 30-DAY WINDOW</div>
          <h1 style={{ margin: '4px 0 0' }}>Company Network Pulse</h1>
        </div>
        <button
          type="button"
          className="kk-btn"
          onClick={() => void loadAll()}
          disabled={loading}
        >
          {loading ? 'Refreshing…' : 'Refresh'}
        </button>
      </div>

      {error && <div className="kk-banner kk-banner--danger">{error}</div>}

      <div className="kpi-grid">
        <div className="kk-card kpi">
          <div className="kk-eyebrow">NETWORK NET SALES</div>
          <div className="kpi-val">{overview ? fmtCurrency(overview.net_sales) : '—'}</div>
          <div className="kpi-sub">
            {overview ? `${overview.bills_count} bills across ${overview.active_shops} active shops` : 'Loading…'}
          </div>
        </div>

        <div className="kk-card kpi">
          <div className="kk-eyebrow">UDHAAR OUTSTANDING</div>
          <div className="kpi-val">{overview ? fmtCurrency(overview.udhaar_outstanding) : '—'}</div>
          <div className="kpi-sub">Net credit minus repayments</div>
        </div>

        <div className="kk-card kpi">
          <div className="kk-eyebrow">ACTIVE SHOPS</div>
          <div className="kpi-val">{overview ? overview.active_shops : '—'}</div>
          <div className="kpi-sub">Live + SIMULATED demo shops</div>
        </div>

        <div className="kk-card kpi">
          <div className="kk-eyebrow">OPEN CONFLICTS</div>
          <div className="kpi-val">{overview ? overview.conflicts_open : '—'}</div>
          <div className="kpi-sub">Shop wins · flagged for audit</div>
        </div>
      </div>

      <div className="grid-12">
        <div className="col-8 kk-stack">
          <section className="kk-card">
            <div className="kk-row" style={{ marginBottom: 14 }}>
              <div>
                <div className="kk-eyebrow">DAILY GROSS REVENUE</div>
                <h2 style={{ margin: '2px 0 0', fontSize: 18 }}>30-Day Sales Trend</h2>
              </div>
              <span className="kk-muted" style={{ fontSize: 12 }}>
                {trend.length} active days
              </span>
            </div>

            {trend.length === 0 ? (
              <p className="kk-muted">No daily sales recorded yet.</p>
            ) : (
              <div className="trend-bars" role="img" aria-label="Daily gross sales bar chart">
                {trend.map((pt) => {
                  const h = Math.max(6, Math.round((pt.gross / maxGross) * 100));
                  return (
                    <div
                      key={pt.day}
                      className="trend-col"
                      title={`${pt.day}: ${fmtCurrency(pt.gross)} (${pt.bills} bills)`}
                    >
                      <div className="trend-bar" style={{ height: `${h}%` }} />
                      <div className="trend-lbl">{pt.day.slice(5)}</div>
                    </div>
                  );
                })}
              </div>
            )}
          </section>

          <section className="kk-card">
            <div className="kk-eyebrow">RETAILER PERFORMANCE</div>
            <h2 style={{ margin: '2px 0 14px', fontSize: 18 }}>Shop League Table</h2>
            <table className="kk-table">
              <thead>
                <tr>
                  <th>Shop</th>
                  <th>Status</th>
                  <th className="num">Bills</th>
                  <th className="num">Net Sales</th>
                  <th>Last Sync</th>
                </tr>
              </thead>
              <tbody>
                {league.map((row) => (
                  <tr key={row.shop_id}>
                    <td>
                      <strong>{row.name}</strong>
                      {row.shop_id.startsWith('shop_f') && (
                        <span className="kk-pill kk-pill--warn" style={{ marginLeft: 8 }}>
                          SIMULATED
                        </span>
                      )}
                    </td>
                    <td>
                      <span className={`kk-pill ${row.status === 'active' ? 'kk-pill--ok' : 'kk-pill--warn'}`}>
                        {row.status}
                      </span>
                    </td>
                    <td className="num">{row.bills}</td>
                    <td className="num">{fmtCurrency(row.net_sales)}</td>
                    <td className="kk-muted" style={{ fontSize: 12 }}>
                      {row.last_sync_at || 'Pending'}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </section>
        </div>

        <div className="col-4 kk-stack">
          <section className="kk-card">
            <div className="kk-eyebrow">PORTFOLIO MIX</div>
            <h2 style={{ margin: '2px 0 14px', fontSize: 18 }}>Category Share</h2>
            {categories.length === 0 ? (
              <p className="kk-muted">No category data yet.</p>
            ) : (
              <div className="kk-stack" style={{ gap: 12 }}>
                {categories.map((c) => (
                  <div key={c.label}>
                    <div className="kk-row" style={{ fontSize: 13, marginBottom: 4 }}>
                      <span>{c.label}</span>
                      <span>
                        {fmtCurrency(c.gross)} ({c.pct}%)
                      </span>
                    </div>
                    <div className="share-track">
                      <div className="share-fill" style={{ width: `${Math.min(100, c.pct)}%` }} />
                    </div>
                  </div>
                ))}
              </div>
            )}
          </section>

          <section className="kk-card">
            <div className="kk-eyebrow">MULTI-BRAND SHARE</div>
            <h2 style={{ margin: '2px 0 14px', fontSize: 18 }}>Brand Share</h2>
            {brands.length === 0 ? (
              <p className="kk-muted">No brand data yet.</p>
            ) : (
              <div className="kk-stack" style={{ gap: 12 }}>
                {brands.map((b) => (
                  <div key={b.label}>
                    <div className="kk-row" style={{ fontSize: 13, marginBottom: 4 }}>
                      <span>{b.label}</span>
                      <span>
                        {fmtCurrency(b.gross)} ({b.pct}%)
                      </span>
                    </div>
                    <div className="share-track">
                      <div className="share-fill share-fill--alt" style={{ width: `${Math.min(100, b.pct)}%` }} />
                    </div>
                  </div>
                ))}
              </div>
            )}
          </section>
        </div>
      </div>
    </div>
  );
}
