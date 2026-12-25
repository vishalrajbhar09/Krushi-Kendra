import { useEffect, useState } from 'react';
import { apiFetch } from '../api/client';
import { useI18n } from '../i18n';

interface MeResponse {
  farmer: {
    farmer_id: string;
    name: string;
    mobile: string;
    village: string;
    crops: string;
    acreage: number;
    preferred_language: string;
    credit_limit: number;
    udhaar_balance: number;
    credit_hold: boolean;
  };
  shop: {
    shop_id: string;
    name: string;
    address: string;
  };
}

export function FarmerProfilePage() {
  const { t } = useI18n();
  const [data, setData] = useState<MeResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    (async () => {
      setLoading(true);
      try {
        const res = await apiFetch<MeResponse>('/v1/farmer/me', { silentErrorToast: true });
        if (active) setData(res);
      } catch (err) {
        if (active) setError(err instanceof Error ? err.message : 'Failed to load profile');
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
        <div className="kk-eyebrow">ACCOUNT &amp; SHOP DETAILS</div>
        <h1 style={{ margin: '4px 0 0' }}>{t('farmer.navProfile')}</h1>
      </div>

      {error && <div className="kk-banner kk-banner--danger">{error}</div>}

      <section className="kk-card kk-stack" style={{ gap: 10 }}>
        {loading && !data ? (
          <p className="kk-muted">Loading…</p>
        ) : (
          data && (
            <>
              <div className="kk-row">
                <span className="kk-muted">Name</span>
                <strong>{data.farmer.name}</strong>
              </div>
              <div className="kk-row">
                <span className="kk-muted">Mobile</span>
                <span className="kk-mono">{data.farmer.mobile}</span>
              </div>
              <div className="kk-row">
                <span className="kk-muted">Village</span>
                <span>{data.farmer.village || '—'}</span>
              </div>
              <div className="kk-row">
                <span className="kk-muted">Crops</span>
                <span>{data.farmer.crops || '—'}</span>
              </div>
              <div className="kk-row">
                <span className="kk-muted">Language</span>
                <span>{data.farmer.preferred_language}</span>
              </div>
              <hr style={{ border: 0, borderTop: '1px solid var(--kk-border)', width: '100%' }} />
              <div className="kk-row">
                <span className="kk-muted">Shop</span>
                <strong>{data.shop.name}</strong>
              </div>
              <div className="kk-row">
                <span className="kk-muted">Address</span>
                <span>{data.shop.address || '—'}</span>
              </div>
            </>
          )
        )}
      </section>
    </div>
  );
}
