import { useEffect, useState } from 'react';
import { apiFetch } from '../api/client';
import { useI18n } from '../i18n';

interface FarmerScheme {
  scheme_id: string;
  title: string;
  scheme_type: string;
  value: number;
  scope_type: string;
  scope_id: string;
  starts_on: string;
  ends_on: string;
}

export function FarmerSchemesPage() {
  const { t } = useI18n();
  const [items, setItems] = useState<FarmerScheme[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    (async () => {
      setLoading(true);
      try {
        const res = await apiFetch<{ items: FarmerScheme[] }>('/v1/farmer/schemes', { silentErrorToast: true });
        if (active) setItems(res.items ?? []);
      } catch (err) {
        if (active) setError(err instanceof Error ? err.message : 'Failed to load schemes');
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
        <div className="kk-eyebrow">SEASONAL OFFERS</div>
        <h1 style={{ margin: '4px 0 0' }}>{t('farmer.navSchemes')}</h1>
      </div>

      {error && <div className="kk-banner kk-banner--danger">{error}</div>}

      <section className="kk-card">
        {loading ? (
          <p className="kk-muted">Loading…</p>
        ) : items.length === 0 ? (
          <p className="kk-muted">{t('farmer.noSchemes')}</p>
        ) : (
          <div className="kk-stack" style={{ gap: 12 }}>
            {items.map((s) => (
              <div
                key={s.scheme_id}
                style={{
                  padding: 14,
                  border: '1px solid var(--kk-border)',
                  borderRadius: 10,
                  background: 'var(--kk-surface-subtle)',
                }}
              >
                <div className="kk-row">
                  <strong>{s.title}</strong>
                  <span className="kk-pill kk-pill--ok">{s.value}</span>
                </div>
                <div className="kk-muted" style={{ fontSize: 12, marginTop: 6 }}>
                  <span className="kk-mono">{s.scheme_type}</span> · {s.starts_on}–{s.ends_on}
                </div>
              </div>
            ))}
          </div>
        )}
      </section>
    </div>
  );
}
