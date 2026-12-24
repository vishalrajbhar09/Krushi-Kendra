import { useCallback, useEffect, useState } from 'react';
import { centralFetch } from '../api/central';

interface ShopLeagueRow {
  shop_id: string;
  name: string;
  net_sales: number;
  bills: number;
  last_sync_at: string | null;
  status: string;
}

interface SyncHealthRow {
  shop_id: string;
  events_ingested: number;
  conflicts: number;
}

export function ShopsPage() {
  const [league, setLeague] = useState<ShopLeagueRow[]>([]);
  const [healthMap, setHealthMap] = useState<Record<string, SyncHealthRow>>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const [lg, sh] = await Promise.all([
        centralFetch<{ items: ShopLeagueRow[] }>('/v1/dashboard/shop-league'),
        centralFetch<{ items: SyncHealthRow[] }>('/v1/sync-health'),
      ]);
      setLeague(lg.items ?? []);
      const map: Record<string, SyncHealthRow> = {};
      for (const row of sh.items ?? []) {
        map[row.shop_id] = row;
      }
      setHealthMap(map);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load shops');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  return (
    <div className="kk-stack">
      <div className="kk-head kk-row">
        <div>
          <div className="kk-eyebrow">CONNECTED RETAILERS &amp; DEMO NODES</div>
          <h1 style={{ margin: '4px 0 0' }}>Network Shops</h1>
        </div>
        <div className="top-actions">
          <a
            href="http://localhost:8080"
            target="_blank"
            rel="noreferrer"
            className="kk-btn kk-btn--primary"
          >
            Open retailer app to sync →
          </a>
          <button type="button" className="kk-btn" onClick={() => void load()} disabled={loading}>
            {loading ? 'Refreshing…' : 'Refresh'}
          </button>
        </div>
      </div>

      {error && <div className="kk-banner kk-banner--danger">{error}</div>}

      <section className="kk-card">
        <table className="kk-table">
          <thead>
            <tr>
              <th>Shop ID</th>
              <th>Shop Name</th>
              <th>Status</th>
              <th className="num">Bills</th>
              <th className="num">Net Sales</th>
              <th className="num">Events</th>
              <th className="num">Conflicts</th>
              <th>Last Sync</th>
            </tr>
          </thead>
          <tbody>
            {league.map((s) => {
              const h = healthMap[s.shop_id];
              return (
                <tr key={s.shop_id}>
                  <td className="kk-mono">{s.shop_id}</td>
                  <td>
                    <strong>{s.name}</strong>
                    {s.shop_id.startsWith('shop_f') && (
                      <span className="kk-pill kk-pill--warn" style={{ marginLeft: 8 }}>
                        SIMULATED
                      </span>
                    )}
                  </td>
                  <td>
                    <span className={`kk-pill ${s.status === 'active' ? 'kk-pill--ok' : 'kk-pill--warn'}`}>
                      {s.status}
                    </span>
                  </td>
                  <td className="num">{s.bills}</td>
                  <td className="num">₹{Math.round(s.net_sales).toLocaleString('en-IN')}</td>
                  <td className="num">{h?.events_ingested ?? 0}</td>
                  <td className="num">{h?.conflicts ?? 0}</td>
                  <td className="kk-muted" style={{ fontSize: 12 }}>
                    {s.last_sync_at || 'Awaiting first sync'}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </section>
    </div>
  );
}
