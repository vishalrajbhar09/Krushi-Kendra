import React, { useCallback, useEffect, useState } from 'react';
import { apiFetch, pushToast } from '../api/client';

interface ProductItem {
  product_id: string;
  name: string;
  brand: string;
  category: string;
  sku: string;
  barcode: string | null;
  unit: string;
  gst_rate: number;
  sale_price: number;
  stock_qty: number;
  expired_qty: number;
  nearest_expiry: string | null;
}

interface BatchItem {
  batch_id: string;
  product_id: string;
  product_name: string;
  sku: string;
  batch_no: string;
  expiry_date: string;
  qty_on_hand: number;
  days_to_expiry: number;
  is_expired: boolean;
}

interface MovementItem {
  movement_id: string;
  product_name: string;
  batch_no: string;
  type: string;
  qty_delta: number;
  reason: string | null;
  created_at: string;
}

export function InventoryPage() {
  const [tab, setTab] = useState<'products' | 'batches' | 'movements'>('batches');
  const [products, setProducts] = useState<ProductItem[]>([]);
  const [batches, setBatches] = useState<BatchItem[]>([]);
  const [movements, setMovements] = useState<MovementItem[]>([]);
  const [search, setSearch] = useState('');

  // Opening Stock modal
  const [openModal, setOpenModal] = useState(false);
  const [opProdId, setOpProdId] = useState('');
  const [opName, setOpName] = useState('');
  const [opCategory, setOpCategory] = useState('Fertilizers');
  const [opSku, setOpSku] = useState('');
  const [opBatchNo, setOpBatchNo] = useState('');
  const [opExpiry, setOpExpiry] = useState('2027-09-30');
  const [opQty, setOpQty] = useState('20');
  const [opMrp, setOpMrp] = useState('300');
  const [opRate, setOpRate] = useState('240');

  // Adjust modal
  const [adjustBatch, setAdjustBatch] = useState<BatchItem | null>(null);
  const [adjDelta, setAdjDelta] = useState('-1');
  const [adjReason, setAdjReason] = useState('');

  // CSV modal
  const [csvOpen, setCsvOpen] = useState(false);
  const [csvText, setCsvText] = useState('');
  const [csvErrors, setCsvErrors] = useState<Array<{ line: number; error: string }>>([]);

  const loadAll = useCallback(async () => {
    try {
      const [pRes, bRes, mRes] = await Promise.all([
        apiFetch<{ items: ProductItem[] }>('/v1/products?limit=100'),
        apiFetch<{ items: BatchItem[] }>('/v1/batches'),
        apiFetch<{ items: MovementItem[] }>('/v1/stock/movements?limit=50'),
      ]);
      setProducts(pRes.items);
      setBatches(bRes.items);
      setMovements(mRes.items);
    } catch {
      // Surfacing via apiFetch
    }
  }, []);

  useEffect(() => {
    void loadAll();
  }, [loadAll]);

  const nearExpiryCount = batches.filter((b) => !b.is_expired && b.days_to_expiry <= 45 && b.qty_on_hand > 0).length;
  const expiredCount = batches.filter((b) => b.is_expired && b.qty_on_hand > 0).length;

  const handleDownloadTemplate = async () => {
    const res = await apiFetch<{ filename: string; csv: string }>('/v1/stock/template');
    const blob = new Blob([res.csv], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = res.filename;
    a.click();
    URL.revokeObjectURL(url);
  };

  const handleImportCsv = async (e: React.FormEvent) => {
    e.preventDefault();
    setCsvErrors([]);
    try {
      const res = await apiFetch<{ inserted: number; failed_rows: Array<{ line: number; error: string }> }>(
        '/v1/stock/import-csv',
        { method: 'POST', body: { csv: csvText }, silentErrorToast: true }
      );
      pushToast('ok', `Imported ${res.inserted} batch(es)`);
      setCsvOpen(false);
      setCsvText('');
      void loadAll();
    } catch (err: unknown) {
      // On 422 staged CSV validation failure, try parsing response directly
      const res = await fetch('/v1/stock/import-csv', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Authorization: `Bearer ${localStorage.getItem('kk_token') ?? ''}`,
        },
        body: JSON.stringify({ csv: csvText }),
      });
      const json = (await res.json()) as { failed_rows?: Array<{ line: number; error: string }> };
      if (json.failed_rows) {
        setCsvErrors(json.failed_rows);
      } else if (err instanceof Error) {
        pushToast('error', err.message);
      }
    }
  };

  const handleOpeningSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      await apiFetch('/v1/stock/opening', {
        method: 'POST',
        body: {
          ...(opProdId ? { product_id: opProdId } : { name: opName, category: opCategory, sku: opSku }),
          batch_no: opBatchNo,
          expiry_date: opExpiry,
          qty: Number.parseInt(opQty, 10) || 0,
          mrp: Number.parseFloat(opMrp) || 0,
          purchase_rate: Number.parseFloat(opRate) || 0,
        },
      });
      pushToast('ok', 'Opening stock saved');
      setOpenModal(false);
      void loadAll();
    } catch {
      // Handled via apiFetch
    }
  };

  const handleAdjustSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!adjustBatch) return;
    try {
      await apiFetch('/v1/stock/adjust', {
        method: 'POST',
        body: {
          batch_id: adjustBatch.batch_id,
          delta_qty: Number.parseInt(adjDelta, 10) || 0,
          reason: adjReason,
        },
      });
      pushToast('ok', 'Stock adjusted & audited');
      setAdjustBatch(null);
      setAdjReason('');
      void loadAll();
    } catch {
      // Handled via apiFetch
    }
  };

  const q = search.trim().toLowerCase();
  const visibleBatches = batches.filter(
    (b) => !q || b.product_name.toLowerCase().includes(q) || b.batch_no.toLowerCase().includes(q) || b.sku.toLowerCase().includes(q)
  );
  const visibleProducts = products.filter(
    (p) => !q || p.name.toLowerCase().includes(q) || p.sku.toLowerCase().includes(q)
  );

  return (
    <section aria-label="Inventory">
      <div className="kk-head">
        <div className="kk-eyebrow">STOCK · BATCH · FEFO</div>
        <h1>Inventory</h1>
      </div>

      <div className="tabs">
        <button type="button" className={tab === 'products' ? 'active' : ''} onClick={() => setTab('products')}>
          Products
        </button>
        <button type="button" className={tab === 'batches' ? 'active' : ''} onClick={() => setTab('batches')}>
          Batches
        </button>
        <button type="button" className={tab === 'movements' ? 'active' : ''} onClick={() => setTab('movements')}>
          Movements
        </button>
      </div>

      <div className="kk-grid-kpi" style={{ marginBottom: 20 }}>
        <div className="kk-card">
          <div className="kk-eyebrow">PRODUCTS</div>
          <div className="kk-num">{products.length}</div>
        </div>
        <div className="kk-card">
          <div className="kk-eyebrow">ACTIVE BATCHES</div>
          <div className="kk-num">{batches.filter((b) => !b.is_expired).length}</div>
        </div>
        <div className="kk-card">
          <div className="kk-eyebrow">NEAR EXPIRY ≤45D</div>
          <div className="kk-num">{nearExpiryCount}</div>
        </div>
        <div className="kk-card">
          <div className="kk-eyebrow">EXPIRED · BLOCKED</div>
          <div className="kk-num" style={{ color: 'var(--kk-danger-fg)' }}>
            {expiredCount}
          </div>
        </div>
      </div>

      <div className="kk-card">
        <div className="kk-row" style={{ marginBottom: 14, flexWrap: 'wrap' }}>
          <input
            className="kk-input"
            style={{ maxWidth: 280 }}
            placeholder="Filter by product, SKU or batch…"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <button type="button" className="kk-btn kk-btn--sm" onClick={() => setCsvOpen(true)}>
              Import CSV
            </button>
            <button type="button" className="kk-btn kk-btn--sm" onClick={() => void handleDownloadTemplate()}>
              Download Template
            </button>
            <button type="button" className="kk-btn kk-btn--sm kk-btn--primary" onClick={() => setOpenModal(true)}>
              + Opening Stock
            </button>
          </div>
        </div>

        {tab === 'batches' && (
          <table className="kk-table">
            <thead>
              <tr>
                <th>Product</th>
                <th>Batch No</th>
                <th>Expiry</th>
                <th className="num">Qty</th>
                <th>Status</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              {visibleBatches.map((b) => (
                <tr key={b.batch_id}>
                  <td>
                    <b>{b.product_name}</b> · <span className="kk-eyebrow">{b.sku}</span>
                  </td>
                  <td className="kk-eyebrow">{b.batch_no}</td>
                  <td>{b.expiry_date}</td>
                  <td className="num">{b.qty_on_hand}</td>
                  <td>
                    {b.is_expired ? (
                      <span className="kk-pill kk-pill--danger">Expired · Blocked</span>
                    ) : b.days_to_expiry <= 45 ? (
                      <span className="kk-pill kk-pill--warn">Near expiry {b.days_to_expiry}d</span>
                    ) : (
                      <span className="kk-pill kk-pill--ok">Healthy</span>
                    )}
                  </td>
                  <td>
                    <button type="button" className="kk-btn kk-btn--sm" onClick={() => setAdjustBatch(b)}>
                      Adjust (reason)
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}

        {tab === 'products' && (
          <table className="kk-table">
            <thead>
              <tr>
                <th>Product</th>
                <th>Category</th>
                <th>SKU / Barcode</th>
                <th className="num">Rate</th>
                <th className="num">Stock</th>
              </tr>
            </thead>
            <tbody>
              {visibleProducts.map((p) => (
                <tr key={p.product_id}>
                  <td>
                    <b>{p.name}</b>
                    <div className="kk-muted" style={{ fontSize: 12 }}>
                      {p.brand}
                    </div>
                  </td>
                  <td>{p.category}</td>
                  <td className="kk-eyebrow">
                    {p.sku} {p.barcode ? `· ${p.barcode}` : ''}
                  </td>
                  <td className="num">₹{p.sale_price.toFixed(2)}</td>
                  <td className="num">
                    {p.stock_qty} {p.unit}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}

        {tab === 'movements' && (
          <table className="kk-table">
            <thead>
              <tr>
                <th>Date</th>
                <th>Product / Batch</th>
                <th>Type</th>
                <th className="num">Delta</th>
                <th>Reason</th>
              </tr>
            </thead>
            <tbody>
              {movements.map((m) => (
                <tr key={m.movement_id}>
                  <td>{m.created_at}</td>
                  <td>
                    <b>{m.product_name}</b> · <span className="kk-eyebrow">{m.batch_no}</span>
                  </td>
                  <td>
                    <span className="kk-pill kk-pill--info">{m.type}</span>
                  </td>
                  <td className="num">{m.qty_delta > 0 ? `+${m.qty_delta}` : m.qty_delta}</td>
                  <td>{m.reason ?? '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      {adjustBatch && (
        <div className="kk-modal-backdrop" role="dialog" aria-label="Adjust Stock">
          <form className="kk-modal" onSubmit={(e) => void handleAdjustSubmit(e)}>
            <div className="kk-eyebrow">AUDITED ADJUSTMENT · {adjustBatch.batch_no}</div>
            <h2 style={{ marginTop: 6, marginBottom: 14 }}>{adjustBatch.product_name}</h2>
            <div className="field">
              <label htmlFor="adj-delta">Delta Quantity (e.g. -2 or +5)</label>
              <input id="adj-delta" className="kk-input" type="number" value={adjDelta} onChange={(e) => setAdjDelta(e.target.value)} required />
            </div>
            <div className="field">
              <label htmlFor="adj-reason">Written Reason (min 5 chars)</label>
              <input
                id="adj-reason"
                className="kk-input"
                value={adjReason}
                onChange={(e) => setAdjReason(e.target.value)}
                minLength={5}
                required
              />
            </div>
            <div className="kk-row">
              <button type="button" className="kk-btn" onClick={() => setAdjustBatch(null)}>
                Cancel
              </button>
              <button type="submit" className="kk-btn kk-btn--primary">
                Save Adjustment
              </button>
            </div>
          </form>
        </div>
      )}

      {csvOpen && (
        <div className="kk-modal-backdrop" role="dialog" aria-label="Import Stock CSV">
          <form className="kk-modal" onSubmit={(e) => void handleImportCsv(e)}>
            <div className="kk-eyebrow">ALL-OR-NOTHING CSV IMPORT</div>
            <h2 style={{ marginTop: 6, marginBottom: 10 }}>Import stock batches</h2>
            <div className="field">
              <label htmlFor="csv-data">CSV Data</label>
              <textarea
                id="csv-data"
                className="kk-input"
                style={{ minHeight: 140, padding: 10, fontFamily: 'var(--kk-font-mono)', fontSize: 12 }}
                value={csvText}
                onChange={(e) => setCsvText(e.target.value)}
                placeholder="name,category,sku,barcode,gst_rate,batch_no,expiry_date,qty,mrp,purchase_rate"
                required
              />
            </div>
            {csvErrors.length > 0 && (
              <div className="kk-banner kk-banner--danger" style={{ flexDirection: 'column', alignItems: 'flex-start' }}>
                {csvErrors.map((er, i) => (
                  <div key={i}>
                    Line {er.line}: {er.error}
                  </div>
                ))}
              </div>
            )}
            <div className="kk-row">
              <button type="button" className="kk-btn" onClick={() => setCsvOpen(false)}>
                Cancel
              </button>
              <button type="submit" className="kk-btn kk-btn--primary">
                Upload &amp; Validate
              </button>
            </div>
          </form>
        </div>
      )}

      {openModal && (
        <div className="kk-modal-backdrop" role="dialog" aria-label="Opening Stock">
          <form className="kk-modal" onSubmit={(e) => void handleOpeningSubmit(e)}>
            <div className="kk-eyebrow">OPENING STOCK ENTRY</div>
            <h2 style={{ marginTop: 6, marginBottom: 12 }}>Add batch</h2>
            <div className="field">
              <label htmlFor="op-prod">Existing Product (optional)</label>
              <select id="op-prod" className="kk-select" value={opProdId} onChange={(e) => setOpProdId(e.target.value)}>
                <option value="">Create new product…</option>
                {products.map((p) => (
                  <option key={p.product_id} value={p.product_id}>
                    {p.name} ({p.sku})
                  </option>
                ))}
              </select>
            </div>
            {!opProdId && (
              <>
                <div className="field">
                  <label htmlFor="op-name">Product Name</label>
                  <input id="op-name" className="kk-input" value={opName} onChange={(e) => setOpName(e.target.value)} required />
                </div>
                <div className="field">
                  <label htmlFor="op-cat">Category</label>
                  <select id="op-cat" className="kk-select" value={opCategory} onChange={(e) => setOpCategory(e.target.value)}>
                    <option>Seeds</option>
                    <option>Fertilizers</option>
                    <option>Pesticides</option>
                    <option>Bio-Stimulants</option>
                  </select>
                </div>
                <div className="field">
                  <label htmlFor="op-sku">SKU</label>
                  <input id="op-sku" className="kk-input" value={opSku} onChange={(e) => setOpSku(e.target.value)} required />
                </div>
              </>
            )}
            <div className="field">
              <label htmlFor="op-batch">Batch No</label>
              <input id="op-batch" className="kk-input" value={opBatchNo} onChange={(e) => setOpBatchNo(e.target.value)} required />
            </div>
            <div className="field">
              <label htmlFor="op-exp">Expiry Date</label>
              <input id="op-exp" className="kk-input" type="date" value={opExpiry} onChange={(e) => setOpExpiry(e.target.value)} required />
            </div>
            <div className="field">
              <label htmlFor="op-qty">Quantity</label>
              <input id="op-qty" className="kk-input" type="number" min={1} value={opQty} onChange={(e) => setOpQty(e.target.value)} required />
            </div>
            <div className="kk-row" style={{ marginBottom: 14 }}>
              <div style={{ flex: 1 }}>
                <label htmlFor="op-mrp" style={{ fontSize: 12, fontWeight: 600 }}>MRP</label>
                <input id="op-mrp" className="kk-input" type="number" value={opMrp} onChange={(e) => setOpMrp(e.target.value)} />
              </div>
              <div style={{ flex: 1 }}>
                <label htmlFor="op-rate" style={{ fontSize: 12, fontWeight: 600 }}>Purchase Rate</label>
                <input id="op-rate" className="kk-input" type="number" value={opRate} onChange={(e) => setOpRate(e.target.value)} />
              </div>
            </div>
            <div className="kk-row">
              <button type="button" className="kk-btn" onClick={() => setOpenModal(false)}>
                Cancel
              </button>
              <button type="submit" className="kk-btn kk-btn--primary">
                Save Batch
              </button>
            </div>
          </form>
        </div>
      )}
    </section>
  );
}
