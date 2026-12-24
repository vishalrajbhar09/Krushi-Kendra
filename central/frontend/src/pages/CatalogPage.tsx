import { useCallback, useEffect, useState } from 'react';
import { centralFetch } from '../api/central';

interface CatalogProduct {
  product_id: string;
  name: string;
  brand_id: string;
  brand_name: string;
  category: string;
  gst_rate: number;
  mrp: number;
  sale_price: number;
  is_company_brand: boolean;
  highlighted: boolean;
}

interface SchemeRow {
  scheme_id: string;
  title: string;
  scope_type: string;
  scope_id: string;
  scheme_type: string;
  value: number;
  starts_on: string;
  ends_on: string;
  highlight_eligible: boolean;
  audience: 'shop' | 'farmer';
  is_active: boolean;
}

type SchemeAudience = 'shop' | 'farmer';

export function CatalogPage() {
  const [products, setProducts] = useState<CatalogProduct[]>([]);
  const [schemes, setSchemes] = useState<SchemeRow[]>([]);
  const [audience, setAudience] = useState<SchemeAudience>('shop');
  const [audienceSchemes, setAudienceSchemes] = useState<SchemeRow[]>([]);
  const [brandFilter, setBrandFilter] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async (brandId: string) => {
    setLoading(true);
    setError('');
    try {
      const q = brandId ? `?brand_id=${encodeURIComponent(brandId)}` : '';
      const [prodRes, schRes] = await Promise.all([
        centralFetch<{ items: CatalogProduct[] }>(`/v1/catalog/products${q}`),
        centralFetch<{ items: SchemeRow[] }>('/v1/catalog/schemes'),
      ]);
      setProducts(prodRes.items ?? []);
      setSchemes(schRes.items ?? []);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load catalog');
    } finally {
      setLoading(false);
    }
  }, []);

  const loadAudienceSchemes = useCallback(async (nextAudience: SchemeAudience) => {
    try {
      const res = await centralFetch<{ items: SchemeRow[] }>(
        `/v1/catalog/schemes?audience=${nextAudience}`
      );
      setAudienceSchemes(res.items ?? []);
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Failed to load audience schemes');
    }
  }, []);

  useEffect(() => {
    void load(brandFilter);
  }, [brandFilter, load]);

  useEffect(() => {
    void loadAudienceSchemes(audience);
  }, [audience, loadAudienceSchemes]);

  const activeAudienceSchemes = audienceSchemes.filter((s) => s.is_active);

  return (
    <div className="kk-stack">
      <div className="kk-head kk-row">
        <div>
          <div className="kk-eyebrow">MULTI-BRAND NEUTRAL CATALOG</div>
          <h1 style={{ margin: '4px 0 0' }}>Catalog &amp; Schemes</h1>
        </div>
        <div className="top-actions">
          <label className="kk-label" htmlFor="catalog-brand-filter" style={{ margin: 0 }}>
            Brand
          </label>
          <select
            id="catalog-brand-filter"
            className="kk-input"
            style={{ width: 200 }}
            value={brandFilter}
            onChange={(e) => setBrandFilter(e.target.value)}
          >
            <option value="">All Brands (Company + Competitor)</option>
            <option value="brand_krushi">Krushi Gold (Company)</option>
            <option value="brand_harit">Harit Crop (Company)</option>
            <option value="brand_comp">Bayer CropScience (Competitor)</option>
          </select>
        </div>
      </div>

      {error && <div className="kk-banner kk-banner--danger">{error}</div>}

      <section className="kk-card">
        <div className="kk-row" style={{ marginBottom: 12 }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
            <h2 style={{ margin: 0, fontSize: 18 }}>SKU Catalog</h2>
            <div className="seg-group" role="group" aria-label="Scheme audience">
              <button
                type="button"
                className={`cat${audience === 'shop' ? ' active' : ''}`}
                aria-pressed={audience === 'shop'}
                onClick={() => setAudience('shop')}
              >
                Shops
              </button>
              <button
                type="button"
                className={`cat${audience === 'farmer' ? ' active' : ''}`}
                aria-pressed={audience === 'farmer'}
                onClick={() => setAudience('farmer')}
              >
                Farmers
              </button>
            </div>
          </div>
          <span className="kk-muted" style={{ fontSize: 12 }}>
            {loading ? 'Loading…' : `${products.length} products · competitor SKUs always visible`}
          </span>
        </div>

        <table className="kk-table">
          <thead>
            <tr>
              <th>Product</th>
              <th>Brand</th>
              <th>Category</th>
              <th className="num">GST</th>
              <th className="num">MRP</th>
              <th className="num">Sale Price</th>
              <th>Scheme Status</th>
            </tr>
          </thead>
          <tbody>
            {products.map((p) => (
              <tr key={p.product_id}>
                <td>
                  <strong>{p.name}</strong>
                </td>
                <td>
                  {p.brand_name}{' '}
                  <span className={`kk-pill ${p.is_company_brand ? 'kk-pill--ok' : ''}`}>
                    {p.is_company_brand ? 'Company' : 'Competitor'}
                  </span>
                </td>
                <td>{p.category}</td>
                <td className="num">{Math.round(p.gst_rate * 100)}%</td>
                <td className="num">₹{p.mrp}</td>
                <td className="num">₹{p.sale_price}</td>
                <td>
                  {p.highlighted ? (
                    <span className="kk-pill kk-pill--ok">SCHEME ACTIVE</span>
                  ) : (
                    <span className="kk-muted" style={{ fontSize: 12 }}>Standard</span>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>

        <div className="schemes-strip">
          <div className="kk-row">
            <h3 style={{ margin: 0, fontSize: 14 }}>
              {audience === 'shop' ? 'Schemes for shops' : 'Schemes for farmers'}
            </h3>
            <span className="kk-muted" style={{ fontSize: 12 }}>
              {activeAudienceSchemes.length} active
            </span>
          </div>
          {activeAudienceSchemes.length === 0 ? (
            <p className="kk-muted" style={{ margin: '8px 0 0', fontSize: 12 }}>
              No active schemes for {audience === 'shop' ? 'shops' : 'farmers'}.
            </p>
          ) : (
            <div className="schemes-strip-list">
              {activeAudienceSchemes.map((s) => (
                <div key={s.scheme_id} className="scheme-chip">
                  <div style={{ fontWeight: 600, fontSize: 13 }}>{s.title}</div>
                  <div className="kk-muted" style={{ fontSize: 12, marginTop: 4 }}>
                    <span className="kk-mono">{s.scheme_type}</span> · {s.value} · {s.starts_on}–{s.ends_on}
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>
      </section>

      <section className="kk-card">
        <div className="kk-eyebrow">INCENTIVE RULES</div>
        <h2 style={{ margin: '2px 0 12px', fontSize: 18 }}>Promotional Schemes</h2>
        <table className="kk-table">
          <thead>
            <tr>
              <th>Scheme</th>
              <th>Audience</th>
              <th>Scope</th>
              <th>Type</th>
              <th className="num">Value</th>
              <th>Window</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            {schemes.map((s) => (
              <tr key={s.scheme_id}>
                <td><strong>{s.title}</strong></td>
                <td>
                  <span className={`kk-pill ${s.audience === 'farmer' ? 'kk-pill--info' : 'kk-pill--ok'}`}>
                    {s.audience}
                  </span>
                </td>
                <td className="kk-mono">{s.scope_type}: {s.scope_id}</td>
                <td>{s.scheme_type}</td>
                <td className="num">{s.value}</td>
                <td className="kk-muted" style={{ fontSize: 12 }}>{s.starts_on} → {s.ends_on}</td>
                <td>
                  <span className={`kk-pill ${s.is_active ? 'kk-pill--ok' : 'kk-pill--warn'}`}>
                    {s.is_active ? 'Active' : 'Inactive'}
                  </span>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </div>
  );
}
