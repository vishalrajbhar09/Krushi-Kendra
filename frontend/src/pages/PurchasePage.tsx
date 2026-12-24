import React, { useCallback, useEffect, useState } from 'react';
import { apiFetch, pushToast } from '../api/client';

interface Quote {
  quote_id: string;
  supplier_id: string;
  supplier_name: string;
  is_company_depot: boolean;
  brand: string;
  unit_price: number;
  moq: number;
  freight: number;
  landed_cost: number;
  delivery_days: number;
  scheme_note: string;
}

interface Suggestion {
  product_id: string;
  product_name: string;
  sku: string;
  stock_qty: number;
  reorder_level: number;
  suggested_qty: number;
  best_supplier: { supplier_id: string; supplier_name: string; unit_price: number; landed_cost: number } | null;
}

interface PoLine {
  po_line_id: string;
  product_id: string;
  product_name: string;
  ordered_qty: number;
  unit_price: number;
}

interface Po {
  po_id: string;
  supplier_id: string;
  supplier_name: string;
  is_company_depot: boolean;
  status: string;
  total_amount: number;
  lines: PoLine[];
}

interface ProductOpt {
  product_id: string;
  name: string;
}

export function PurchasePage() {
  const [tab, setTab] = useState<'compare' | 'pos'>('compare');
  const [products, setProducts] = useState<ProductOpt[]>([]);
  const [selectedProdId, setSelectedProdId] = useState('');
  const [quotes, setQuotes] = useState<Quote[]>([]);
  const [suggestions, setSuggestions] = useState<Suggestion[]>([]);
  const [pos, setPos] = useState<Po[]>([]);

  const [grnPo, setGrnPo] = useState<Po | null>(null);
  const [batchNo, setBatchNo] = useState('');
  const [expiryDate, setExpiryDate] = useState('2027-10-15');
  const [receivedQty, setReceivedQty] = useState('20');

  const loadData = useCallback(async () => {
    const [prodRes, sugRes, poRes] = await Promise.all([
      apiFetch<{ items: ProductOpt[] }>('/v1/products?limit=100'),
      apiFetch<{ items: Suggestion[] }>('/v1/suggestions/purchase'),
      apiFetch<{ items: Po[] }>('/v1/purchase-orders'),
    ]);
    setProducts(prodRes.items);
    setSuggestions(sugRes.items);
    setPos(poRes.items);

    const pid =
      selectedProdId ||
      sugRes.items.find((s) => s.best_supplier)?.product_id ||
      prodRes.items.find((p) => p.product_id === 'p_1')?.product_id ||
      prodRes.items[0]?.product_id ||
      '';
    if (pid) {
      setSelectedProdId(pid);
      const cmp = await apiFetch<{ items: Quote[] }>(`/v1/suppliers/compare?product_id=${encodeURIComponent(pid)}`);
      setQuotes(cmp.items);
    }
  }, [selectedProdId]);

  useEffect(() => {
    void loadData();
  }, [loadData]);

  const handleProductChange = async (pid: string) => {
    setSelectedProdId(pid);
    const cmp = await apiFetch<{ items: Quote[] }>(`/v1/suppliers/compare?product_id=${encodeURIComponent(pid)}`);
    setQuotes(cmp.items);
  };

  const handleCreateDraftPo = async (supplierId: string, productId: string, qty: number, unitPrice: number) => {
    await apiFetch('/v1/purchase-orders', {
      method: 'POST',
      body: {
        supplier_id: supplierId,
        status: 'draft',
        lines: [{ product_id: productId, ordered_qty: qty, unit_price: unitPrice }],
      },
    });
    pushToast('ok', 'Draft PO created (review & submit manually)');
    void loadData();
  };

  const handleSubmitPo = async (poId: string) => {
    await apiFetch(`/v1/purchase-orders/${poId}`, {
      method: 'PATCH',
      body: { status: 'submitted' },
    });
    pushToast('ok', 'PO marked submitted');
    void loadData();
  };

  const handleVerifyGrn = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!grnPo || grnPo.lines.length === 0) return;
    const firstLine = grnPo.lines[0];
    await apiFetch('/v1/grn', {
      method: 'POST',
      idempotencyKey: `grn-${grnPo.po_id}-${Date.now()}`,
      body: {
        po_id: grnPo.po_id,
        lines: [
          {
            product_id: firstLine.product_id,
            batch_no: batchNo,
            expiry_date: expiryDate,
            received_qty: Number.parseInt(receivedQty, 10) || 0,
            unit_cost: firstLine.unit_price,
          },
        ],
      },
    });
    pushToast('ok', 'GRN verified and batch stock added');
    setGrnPo(null);
    setBatchNo('');
    void loadData();
  };

  return (
    <section aria-label="Purchase & GRN">
      <div className="kk-head">
        <div className="kk-eyebrow">MULTI-BRAND B2B · GRN-GATED STOCK</div>
        <h1>Purchase &amp; GRN</h1>
      </div>

      <div className="tabs">
        <button type="button" className={tab === 'compare' ? 'active' : ''} onClick={() => setTab('compare')}>
          Compare Suppliers
        </button>
        <button type="button" className={tab === 'pos' ? 'active' : ''} onClick={() => setTab('pos')}>
          Purchase Orders
        </button>
      </div>

      {tab === 'compare' && (
        <div className="kk-stack">
          <div className="kk-card">
            <div className="kk-row" style={{ marginBottom: 12, flexWrap: 'wrap' }}>
              <div>
                <div className="kk-eyebrow">NEUTRAL SUPPLIER COMPARISON</div>
                <h3 style={{ marginTop: 4 }}>Lowest landed cost first · all brands visible</h3>
              </div>
              <select
                className="kk-select"
                style={{ maxWidth: 260 }}
                value={selectedProdId}
                onChange={(e) => void handleProductChange(e.target.value)}
              >
                {products.map((p) => (
                  <option key={p.product_id} value={p.product_id}>
                    {p.name}
                  </option>
                ))}
              </select>
            </div>

            <table className="kk-table">
              <thead>
                <tr>
                  <th>Supplier / Brand</th>
                  <th className="num">Price</th>
                  <th className="num">MOQ</th>
                  <th className="num">Freight</th>
                  <th className="num">Landed</th>
                  <th>Flag</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody>
                {quotes.map((q) => (
                  <tr key={q.quote_id}>
                    <td>
                      <b>{q.supplier_name}</b> · {q.brand}
                    </td>
                    <td className="num">₹{q.unit_price.toFixed(2)}</td>
                    <td className="num">{q.moq}</td>
                    <td className="num">₹{q.freight.toFixed(2)}</td>
                    <td className="num">₹{q.landed_cost.toFixed(2)}</td>
                    <td>
                      <span className={`kk-pill ${q.is_company_depot ? 'kk-pill--ok' : 'kk-pill--info'}`}>
                        {q.is_company_depot ? 'Company Depot' : 'Distributor'}
                      </span>
                    </td>
                    <td>
                      <button
                        type="button"
                        className="kk-btn kk-btn--sm"
                        onClick={() => void handleCreateDraftPo(q.supplier_id, selectedProdId, q.moq, q.unit_price)}
                      >
                        Draft PO
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          <div className="kk-card">
            <div className="kk-row" style={{ marginBottom: 10 }}>
              <div>
                <div className="kk-eyebrow">SMART SUGGESTIONS · READ-ONLY</div>
                <h3 style={{ marginTop: 4 }}>Low-stock reorder candidates (never auto-orders)</h3>
              </div>
              <span className="kk-pill kk-pill--info">Read-only</span>
            </div>
            {suggestions.map((s) => (
              <div key={s.product_id} className="share-row">
                <div>
                  <b>{s.product_name}</b> ({s.stock_qty} left · reorder ≤ {s.reorder_level})
                </div>
                {s.best_supplier && (
                  <button
                    type="button"
                    className="kk-btn kk-btn--sm"
                    onClick={() =>
                      void handleCreateDraftPo(
                        s.best_supplier!.supplier_id,
                        s.product_id,
                        s.suggested_qty,
                        s.best_supplier!.unit_price
                      )
                    }
                  >
                    Draft PO ({s.suggested_qty})
                  </button>
                )}
              </div>
            ))}
          </div>
        </div>
      )}

      {tab === 'pos' && (
        <div className="kk-card">
          <div className="kk-eyebrow" style={{ marginBottom: 10 }}>
            PURCHASE ORDERS &amp; GRN VERIFICATION
          </div>
          <table className="kk-table">
            <thead>
              <tr>
                <th>PO</th>
                <th>Supplier</th>
                <th>Status</th>
                <th className="num">Total</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              {pos.map((po) => (
                <tr key={po.po_id}>
                  <td className="kk-eyebrow">{po.po_id}</td>
                  <td>{po.supplier_name}</td>
                  <td>
                    <span className={`kk-pill ${po.status === 'received' ? 'kk-pill--ok' : 'kk-pill--warn'}`}>
                      {po.status}
                    </span>
                  </td>
                  <td className="num">₹{po.total_amount.toFixed(2)}</td>
                  <td style={{ display: 'flex', gap: 8 }}>
                    {po.status === 'draft' && (
                      <button type="button" className="kk-btn kk-btn--sm" onClick={() => void handleSubmitPo(po.po_id)}>
                        Submit
                      </button>
                    )}
                    {po.status !== 'received' && (
                      <button
                        type="button"
                        className="kk-btn kk-btn--sm kk-btn--primary"
                        onClick={() => {
                          setGrnPo(po);
                          setReceivedQty(String(po.lines[0]?.ordered_qty ?? 10));
                        }}
                      >
                        Verify GRN
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}

      {grnPo && (
        <div className="kk-modal-backdrop" role="dialog" aria-label="Receive GRN">
          <form className="kk-modal" onSubmit={(e) => void handleVerifyGrn(e)}>
            <div className="kk-eyebrow">GRN VERIFICATION · {grnPo.po_id}</div>
            <h2 style={{ marginTop: 6, marginBottom: 12 }}>{grnPo.lines[0]?.product_name ?? 'Verify batch & expiry'}</h2>
            <div className="field">
              <label htmlFor="grn-batch">Batch No</label>
              <input id="grn-batch" className="kk-input" value={batchNo} onChange={(e) => setBatchNo(e.target.value)} required />
            </div>
            <div className="field">
              <label htmlFor="grn-exp">Expiry Date</label>
              <input id="grn-exp" className="kk-input" type="date" value={expiryDate} onChange={(e) => setExpiryDate(e.target.value)} required />
            </div>
            <div className="field">
              <label htmlFor="grn-qty">Received Qty</label>
              <input
                id="grn-qty"
                className="kk-input"
                type="number"
                min={1}
                value={receivedQty}
                onChange={(e) => setReceivedQty(e.target.value)}
                required
              />
            </div>
            <div className="kk-row">
              <button type="button" className="kk-btn" onClick={() => setGrnPo(null)}>
                Cancel
              </button>
              <button type="submit" className="kk-btn kk-btn--primary">
                Confirm GRN
              </button>
            </div>
          </form>
        </div>
      )}
    </section>
  );
}
