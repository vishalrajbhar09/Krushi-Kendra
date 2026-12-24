import { useCallback, useEffect, useState } from 'react';
import { centralFetch } from '../api/central';

interface SyncHealthRow {
  shop_id: string;
  name: string;
  status: string;
  last_sync_at: string | null;
  events_ingested: number;
  conflicts: number;
}

interface ConflictRow {
  id: number;
  event_id: number;
  shop_id: string;
  shop_name: string;
  event_type: string;
  client_bill_id: string | null;
  conflict_reason: string;
  received_at: string;
}

export function SyncEventsPage() {
  const [health, setHealth] = useState<SyncHealthRow[]>([]);
  const [conflicts, setConflicts] = useState<ConflictRow[]>([]);
  const [loading, setLoading] = useState(true);
  const [resetting, setResetting] = useState(false);
  const [notice, setNotice] = useState('');
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const [h, c] = await Promise.all([
        centralFetch<{ items: SyncHealthRow[] }>('/v1/sync-health'),
        centralFetch<{ items: ConflictRow[] }>('/v1/conflicts'),
      ]);
      setHealth(h.items ?? []);
      setConflicts(c.items ?? []);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load sync telemetry');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  const handleResetDemo = async () => {
    setResetting(true);
    setNotice('');
    setError('');
    try {
      await centralFetch<{ status: string }>('/v1/auth/demo-reset', { method: 'POST', body: {} });
      setNotice('Demo network reset cleanly (3 simulated shops regenerated).');
      await load();
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Demo reset failed');
    } finally {
      setResetting(false);
    }
  };

  return (
    <div className="kk-stack">
      <div className="kk-head kk-row">
        <div>
          <div className="kk-eyebrow">IDEMPOTENT OUTBOX INGESTION</div>
          <h1 style={{ margin: '4px 0 0' }}>Sync Events &amp; Conflict Journal</h1>
        </div>
        <div className="top-actions">
          <button
            type="button"
            className="kk-btn"
            onClick={() => void handleResetDemo()}
            disabled={resetting}
          >
            {resetting ? 'Resetting…' : 'Reset Demo Data'}
          </button>
          <button
            type="button"
            className="kk-btn kk-btn--primary"
            onClick={() => void load()}
            disabled={loading}
          >
            {loading ? 'Refreshing…' : 'Refresh'}
          </button>
        </div>
      </div>

      {notice && <div className="kk-banner kk-banner--ok">{notice}</div>}
      {error && <div className="kk-banner kk-banner--danger">{error}</div>}

      <section className="kk-card">
        <div className="kk-eyebrow">PER-SHOP SYNC STATUS</div>
        <h2 style={{ margin: '2px 0 12px', fontSize: 18 }}>Ingestion Health</h2>
        <table className="kk-table">
          <thead>
            <tr>
              <th>Shop</th>
              <th>Status</th>
              <th className="num">Ingested Events</th>
              <th className="num">Flagged Conflicts</th>
              <th>Last Sync</th>
            </tr>
          </thead>
          <tbody>
            {health.map((h) => (
              <tr key={h.shop_id}>
                <td><strong>{h.name}</strong></td>
                <td><span className="kk-pill kk-pill--ok">{h.status}</span></td>
                <td className="num">{h.events_ingested}</td>
                <td className="num">{h.conflicts}</td>
                <td className="kk-muted" style={{ fontSize: 12 }}>{h.last_sync_at || 'Pending'}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>

      <section className="kk-card">
        <div className="kk-eyebrow">SHOP WINS · CENTRAL FLAGS</div>
        <h2 style={{ margin: '2px 0 12px', fontSize: 18 }}>Conflict Journal</h2>
        {conflicts.length === 0 ? (
          <p className="kk-muted">No sync conflicts recorded.</p>
        ) : (
          <table className="kk-table">
            <thead>
              <tr>
                <th>Shop</th>
                <th>Event</th>
                <th>Client Bill ID</th>
                <th>Reason</th>
                <th>Received At</th>
              </tr>
            </thead>
            <tbody>
              {conflicts.map((c) => (
                <tr key={c.id}>
                  <td><strong>{c.shop_name}</strong></td>
                  <td className="kk-mono">#{c.event_id} · {c.event_type}</td>
                  <td className="kk-mono">{c.client_bill_id || '—'}</td>
                  <td><span className="kk-pill kk-pill--warn">{c.conflict_reason}</span></td>
                  <td className="kk-muted" style={{ fontSize: 12 }}>{c.received_at}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </section>
    </div>
  );
}
