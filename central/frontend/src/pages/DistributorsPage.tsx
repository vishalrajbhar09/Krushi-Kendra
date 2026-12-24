import { useCallback, useEffect, useState } from 'react';
import { centralFetch } from '../api/central';

interface DistributorRow {
  distributor_id: string;
  name: string;
  type: 'company_depot' | 'authorized_distributor';
  region: string;
  brands: string[];
}

export function DistributorsPage() {
  const [items, setItems] = useState<DistributorRow[]>([]);
  const [region, setRegion] = useState('');
  const [brandId, setBrandId] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async (r: string, b: string) => {
    setLoading(true);
    setError('');
    try {
      const params = new URLSearchParams();
      if (r) params.set('region', r);
      if (b) params.set('brand_id', b);
      const qs = params.toString();
      const res = await centralFetch<{ items: DistributorRow[] }>(
        `/v1/distributors${qs ? `?${qs}` : ''}`
      );
      setItems(res.items ?? []);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load distributors');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load(region, brandId);
  }, [region, brandId, load]);

  return (
    <div className="kk-stack">
      <div className="kk-head kk-row">
        <div>
          <div className="kk-eyebrow">SUPPLY &amp; FULFILMENT DIRECTORY</div>
          <h1 style={{ margin: '4px 0 0' }}>Depots &amp; Distributors</h1>
        </div>

        <div className="top-actions">
          <label className="kk-label" htmlFor="dist-region" style={{ margin: 0 }}>
            Region
          </label>
          <select
            id="dist-region"
            className="kk-input"
            style={{ width: 170 }}
            value={region}
            onChange={(e) => setRegion(e.target.value)}
          >
            <option value="">All Regions</option>
            <option value="Western India">Western India</option>
            <option value="Northern India">Northern India</option>
            <option value="Central India">Central India</option>
          </select>

          <label className="kk-label" htmlFor="dist-brand" style={{ margin: 0 }}>
            Brand
          </label>
          <select
            id="dist-brand"
            className="kk-input"
            style={{ width: 170 }}
            value={brandId}
            onChange={(e) => setBrandId(e.target.value)}
          >
            <option value="">All Brands</option>
            <option value="brand_krushi">Krushi Gold</option>
            <option value="brand_harit">Harit Crop</option>
            <option value="brand_comp">Bayer CropScience</option>
          </select>
        </div>
      </div>

      {error && <div className="kk-banner kk-banner--danger">{error}</div>}

      <section className="kk-card">
        <div className="kk-row" style={{ marginBottom: 12 }}>
          <h2 style={{ margin: 0, fontSize: 18 }}>Authorized Channel Partners</h2>
          <span className="kk-muted" style={{ fontSize: 12 }}>
            {loading ? 'Loading…' : `${items.length} matching partners`}
          </span>
        </div>

        <table className="kk-table">
          <thead>
            <tr>
              <th>Partner</th>
              <th>Type</th>
              <th>Region</th>
              <th>Brands Carried</th>
            </tr>
          </thead>
          <tbody>
            {items.map((d) => (
              <tr key={d.distributor_id}>
                <td><strong>{d.name}</strong></td>
                <td>
                  <span className={`kk-pill ${d.type === 'company_depot' ? 'kk-pill--ok' : ''}`}>
                    {d.type === 'company_depot' ? 'Company Depot' : 'Authorized Distributor'}
                  </span>
                </td>
                <td>{d.region}</td>
                <td className="kk-mono" style={{ fontSize: 12 }}>
                  {d.brands.join(', ')}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </div>
  );
}
