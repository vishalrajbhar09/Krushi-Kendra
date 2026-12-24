import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ApiError, apiFetch, pushToast } from '../api/client';
import { PrintPreview, type PrintPayload } from '../components/PrintPreview';
import { WhatsappDraftButton } from '../components/WhatsappDraftButton';
import { OfflineBillQueue } from '../offline/queue';

interface ProductRow {
  product_id: string;
  name: string;
  brand: string;
  category: string;
  sku: string;
  barcode: string | null;
  unit: string;
  gst_rate: number;
  mrp: number;
  sale_price: number;
  stock_qty: number;
  expired_qty: number;
  nearest_expiry: string | null;
}

interface BatchRow {
  batch_id: string;
  product_id: string;
  batch_no: string;
  expiry_date: string;
  qty_on_hand: number;
  days_to_expiry: number;
  is_expired: boolean;
}

interface FarmerRow {
  farmer_id: string;
  name: string;
  mobile: string;
  village: string;
  credit_limit: number;
  udhaar_balance: number;
  credit_hold: number;
}

interface BillSummary {
  bill_id: string;
  bill_no: string;
  total: number;
  status: string;
  farmer_name: string | null;
  created_at: string;
}

interface CartLine {
  product: ProductRow;
  batch_id: string;
  qty: number;
  rate: number;
  gst_rate: number;
}

interface PosPageProps {
  isOffline: boolean;
  onRecordRepayment?: (farmerId?: string) => void;
}

const CATEGORIES = ['All', 'Seeds', 'Fertilizers', 'Pesticides', 'Bio-Stimulants'];
const CACHE_KEY = 'kk_pos_cache';

export function PosPage({ isOffline, onRecordRepayment }: PosPageProps) {
  const queueRef = useRef(new OfflineBillQueue());
  const searchInputRef = useRef<HTMLInputElement | null>(null);

  const [products, setProducts] = useState<ProductRow[]>([]);
  const [batches, setBatches] = useState<BatchRow[]>([]);
  const [farmers, setFarmers] = useState<FarmerRow[]>([]);
  const [recentBills, setRecentBills] = useState<BillSummary[]>([]);

  const [category, setCategory] = useState<string>('All');
  const [query, setQuery] = useState<string>('');
  const [cart, setCart] = useState<CartLine[]>([]);
  const [farmerId, setFarmerId] = useState<string>('');

  const [cashStr, setCashStr] = useState<string>('');
  const [upiStr, setUpiStr] = useState<string>('');
  const [upiRef, setUpiRef] = useState<string>('');
  const [cardStr, setCardStr] = useState<string>('');
  const [udhaarStr, setUdhaarStr] = useState<string>('');

  const [guardError, setGuardError] = useState<string>('');
  const [saving, setSaving] = useState<boolean>(false);
  const [queuedCount, setQueuedCount] = useState<number>(() => queueRef.current.count());
  const [printPayload, setPrintPayload] = useState<PrintPayload | null>(null);
  const [lastBillId, setLastBillId] = useState<string>('');

  // Quick Add Farmer modal
  const [quickFarmerOpen, setQuickFarmerOpen] = useState(false);
  const [qfName, setQfName] = useState('');
  const [qfMobile, setQfMobile] = useState('');
  const [qfVillage, setQfVillage] = useState('');
  const [qfLimit, setQfLimit] = useState('2000');

  const speechAvailable = typeof window !== 'undefined' &&
    Boolean((window as unknown as Record<string, unknown>).SpeechRecognition || (window as unknown as Record<string, unknown>).webkitSpeechRecognition);

  const loadData = useCallback(async () => {
    try {
      const [prodRes, batchRes, farmerRes, billRes] = await Promise.all([
        apiFetch<{ items: ProductRow[] }>('/v1/products?limit=100'),
        apiFetch<{ items: BatchRow[] }>('/v1/batches?unexpired=1'),
        apiFetch<{ items: FarmerRow[] }>('/v1/farmers?limit=100'),
        apiFetch<{ items: BillSummary[] }>('/v1/bills?limit=10'),
      ]);
      setProducts(prodRes.items);
      setBatches(batchRes.items);
      setFarmers(farmerRes.items);
      setRecentBills(billRes.items);
      localStorage.setItem(
        CACHE_KEY,
        JSON.stringify({ products: prodRes.items, batches: batchRes.items, farmers: farmerRes.items })
      );
    } catch {
      const cached = localStorage.getItem(CACHE_KEY);
      if (cached) {
        try {
          const parsed = JSON.parse(cached) as { products: ProductRow[]; batches: BatchRow[]; farmers: FarmerRow[] };
          setProducts(parsed.products ?? []);
          setBatches(parsed.batches ?? []);
          setFarmers(parsed.farmers ?? []);
        } catch {
          // Ignore corrupt cache
        }
      }
    }
  }, []);

  useEffect(() => {
    void loadData();
  }, [loadData]);

  const batchesByProduct = useMemo(() => {
    const map = new Map<string, BatchRow[]>();
    for (const b of batches) {
      if (b.is_expired || b.qty_on_hand <= 0) continue;
      const list = map.get(b.product_id) ?? [];
      list.push(b);
      map.set(b.product_id, list);
    }
    return map;
  }, [batches]);

  const filteredProducts = useMemo(() => {
    const q = query.trim().toLowerCase();
    return products.filter((p) => {
      if (category !== 'All' && p.category !== category) return false;
      if (!q) return true;
      return (
        p.name.toLowerCase().includes(q) ||
        p.sku.toLowerCase().includes(q) ||
        (p.barcode ?? '').toLowerCase().includes(q) ||
        p.brand.toLowerCase().includes(q)
      );
    });
  }, [products, category, query]);

  const totals = useMemo(() => {
    let subtotal = 0;
    let gst = 0;
    for (const line of cart) {
      const sub = Math.round(line.qty * line.rate * 100) / 100;
      const tax = Math.round(sub * line.gst_rate * 100) / 100;
      subtotal = Math.round((subtotal + sub) * 100) / 100;
      gst = Math.round((gst + tax) * 100) / 100;
    }
    const grand = Math.round((subtotal + gst) * 100) / 100;
    return { subtotal, gst, grand };
  }, [cart]);

  // Keep default cash field synced to grand total when user hasn't entered split amounts
  useEffect(() => {
    if (!upiStr && !cardStr && !udhaarStr) {
      setCashStr(totals.grand > 0 ? totals.grand.toFixed(2) : '');
    }
  }, [totals.grand, upiStr, cardStr, udhaarStr]);

  const addProductToCart = (p: ProductRow) => {
    const availBatches = batchesByProduct.get(p.product_id) ?? [];
    if (p.stock_qty <= 0 || availBatches.length === 0) {
      return;
    }
    const fefoBatch = availBatches[0];
    setCart((prev) => {
      const idx = prev.findIndex((l) => l.product.product_id === p.product_id && l.batch_id === fefoBatch.batch_id);
      if (idx >= 0) {
        return prev.map((l, i) => (i === idx ? { ...l, qty: l.qty + 1 } : l));
      }
      return [
        ...prev,
        {
          product: p,
          batch_id: fefoBatch.batch_id,
          qty: 1,
          rate: p.sale_price,
          gst_rate: p.gst_rate,
        },
      ];
    });
  };

  const handleSaveBill = useCallback(async () => {
    if (cart.length === 0 || saving) return;
    setGuardError('');
    setSaving(true);

    const cash = Number.parseFloat(cashStr || '0') || 0;
    const upi = Number.parseFloat(upiStr || '0') || 0;
    const card = isOffline ? 0 : Number.parseFloat(cardStr || '0') || 0;
    const udhaar = isOffline ? 0 : Number.parseFloat(udhaarStr || '0') || 0;

    const splits: Array<{ mode: string; amount: number; ref?: string }> = [];
    if (cash > 0) splits.push({ mode: 'cash', amount: cash });
    if (upi > 0) splits.push({ mode: 'upi', amount: upi, ...(upiRef ? { ref: upiRef } : {}) });
    if (card > 0) splits.push({ mode: 'card', amount: card });
    if (udhaar > 0) splits.push({ mode: 'udhaar', amount: udhaar });
    if (splits.length === 0) {
      splits.push({ mode: 'cash', amount: totals.grand });
    }

    const clientBillId = `c1-${crypto.randomUUID()}`;
    const body = {
      client_bill_id: clientBillId,
      counter_id: 'c1',
      farmer_id: farmerId || null,
      payment: { mode: 'split', splits },
      items: cart.map((l) => ({
        product_id: l.product.product_id,
        batch_id: l.batch_id,
        qty: l.qty,
        rate: l.rate,
        gst_rate: l.gst_rate,
      })),
    };

    if (isOffline) {
      queueRef.current.enqueue(body);
      setQueuedCount(queueRef.current.count());
      setCart([]);
      setCashStr('');
      setUpiStr('');
      setUpiRef('');
      setCardStr('');
      setUdhaarStr('');
      pushToast('info', `Offline Safe: bill ${clientBillId} queued for sync`);
      setSaving(false);
      return;
    }

    try {
      const res = await apiFetch<{
        bill_id: string;
        bill_no: string;
        print_payload: PrintPayload;
      }>('/v1/bills', {
        method: 'POST',
        body,
        idempotencyKey: `idem-${clientBillId}`,
      });
      setLastBillId(res.bill_id);
      setPrintPayload(res.print_payload);
      setCart([]);
      setCashStr('');
      setUpiStr('');
      setUpiRef('');
      setCardStr('');
      setUdhaarStr('');
      pushToast('ok', `Saved bill ${res.bill_no}`);
      void loadData();
    } catch (err) {
      if (err instanceof ApiError) {
        setGuardError(`${err.code}: ${err.message}`);
      }
    } finally {
      setSaving(false);
    }
  }, [cart, saving, cashStr, upiStr, upiRef, cardStr, udhaarStr, isOffline, totals.grand, farmerId, loadData]);

  const handleSyncQueue = async () => {
    const res = await queueRef.current.flushQueue();
    setQueuedCount(queueRef.current.count());
    if (res.sent.length > 0) {
      pushToast('ok', `Synced ${res.sent.length} offline bill(s)`);
      void loadData();
    }
    if (res.conflicts.length > 0) {
      setGuardError(`billing.conflict: ${res.conflicts.length} offline bill(s) flagged for review`);
    }
  };

  useEffect(() => {
    const onKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'F2') {
        e.preventDefault();
        searchInputRef.current?.focus();
      } else if (e.key === 'F9') {
        e.preventDefault();
        void handleSaveBill();
      }
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [handleSaveBill]);

  const handleCategoryKey = (e: React.KeyboardEvent, idx: number) => {
    if (e.key === 'ArrowRight') {
      setCategory(CATEGORIES[(idx + 1) % CATEGORIES.length]);
    } else if (e.key === 'ArrowLeft') {
      setCategory(CATEGORIES[(idx - 1 + CATEGORIES.length) % CATEGORIES.length]);
    }
  };

  const handleVoicePick = () => {
    const SR = (window as unknown as Record<string, new () => { lang: string; onresult: (ev: { results: ArrayLike<ArrayLike<{ transcript: string }>> }) => void; start: () => void }>).SpeechRecognition ||
      (window as unknown as Record<string, new () => { lang: string; onresult: (ev: { results: ArrayLike<ArrayLike<{ transcript: string }>> }) => void; start: () => void }>).webkitSpeechRecognition;
    if (!SR) return;
    const rec = new SR();
    rec.lang = 'en-IN';
    rec.onresult = (ev) => {
      const text = ev.results?.[0]?.[0]?.transcript ?? '';
      if (text) setQuery(text);
    };
    rec.start();
  };

  const handleQuickAddFarmer = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      const created = await apiFetch<FarmerRow>('/v1/farmers', {
        method: 'POST',
        body: {
          name: qfName,
          mobile: qfMobile,
          village: qfVillage,
          credit_limit: Number.parseFloat(qfLimit) || 0,
        },
      });
      setFarmers((prev) => [...prev, created]);
      setFarmerId(created.farmer_id);
      setQuickFarmerOpen(false);
      setQfName('');
      setQfMobile('');
      setQfVillage('');
      pushToast('ok', `Added farmer ${created.name}`);
    } catch {
      // Surfacing via apiFetch
    }
  };

  const handleReturnBill = async (billId: string) => {
    try {
      await apiFetch(`/v1/bills/${billId}/return`, {
        method: 'POST',
        body: {},
        idempotencyKey: `ret-${billId}-${Date.now()}`,
      });
      pushToast('ok', 'Bill returned and stock/Udhaar reversed');
      void loadData();
    } catch {
      // Surfacing via apiFetch
    }
  };

  const selectedFarmer = farmers.find((f) => f.farmer_id === farmerId) ?? null;

  return (
    <section aria-label="POS Billing">
      <div className="kk-head">
        <div className="kk-eyebrow">COUNTER · F9 QUICK BILL</div>
        <h1>POS Billing</h1>
      </div>

      {(isOffline || queuedCount > 0) && (
        <div className="kk-banner kk-banner--warn" style={{ marginBottom: 16 }}>
          <b>Offline Safe — Cash/UPI only.</b>
          <span>Udhaar &amp; Card disabled while offline. Bills queue with client_bill_id and replay once.</span>
          <span className="kk-pill kk-pill--warn" style={{ marginLeft: 'auto' }}>
            {queuedCount} queued
          </span>
          {!isOffline && queuedCount > 0 && (
            <button type="button" className="kk-btn kk-btn--sm kk-btn--primary" onClick={() => void handleSyncQueue()}>
              Retry sync
            </button>
          )}
        </div>
      )}

      <div className="kk-banner kk-banner--info" style={{ marginBottom: 16 }}>
        <b>GST invoice · FEFO enabled.</b>
        <span>Expired batches are blocked automatically. Near-expiry ≤45 days are prioritized first.</span>
      </div>

      {guardError && (
        <div className="kk-banner kk-banner--danger" style={{ marginBottom: 16 }}>
          <b>{guardError}</b>
          {guardError.startsWith('credit_hold') && onRecordRepayment && (
            <button
              type="button"
              className="kk-btn kk-btn--sm"
              style={{ marginLeft: 'auto' }}
              onClick={() => onRecordRepayment(farmerId || undefined)}
            >
              Record Repayment →
            </button>
          )}
        </div>
      )}

      <div className="pos-grid">
        {/* Left column: Products & Categories */}
        <div className="kk-card">
          <div className="kk-row">
            <div className="kk-eyebrow">PRODUCTS · F2 BARCODE</div>
            {speechAvailable && (
              <button type="button" className="kk-btn kk-btn--sm" onClick={handleVoicePick} title="Voice product filter">
                🎙
              </button>
            )}
          </div>
          <input
            ref={searchInputRef}
            className="kk-input"
            style={{ margin: '10px 0 14px' }}
            placeholder="Scan barcode or search…"
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            aria-label="Scan barcode or search"
          />

          <div className="pills-row" role="tablist" aria-label="Categories">
            {CATEGORIES.map((cat, idx) => (
              <button
                key={cat}
                type="button"
                className={`cat ${category === cat ? 'active' : ''}`}
                onClick={() => setCategory(cat)}
                onKeyDown={(e) => handleCategoryKey(e, idx)}
              >
                {cat}
              </button>
            ))}
          </div>

          <div className="prod-grid">
            {filteredProducts.map((p) => {
              const avail = batchesByProduct.get(p.product_id) ?? [];
              const expiredOnly = p.stock_qty <= 0 || avail.length === 0;
              const nearestDays = avail[0]?.days_to_expiry ?? 999;
              const nearExpiry = !expiredOnly && nearestDays <= 45;

              return (
                <button
                  key={p.product_id}
                  type="button"
                  className={`prod ${expiredOnly ? 'prod--disabled' : ''}`}
                  disabled={expiredOnly}
                  title={expiredOnly ? 'Expired or out of stock — blocked' : p.name}
                  onClick={() => addProductToCart(p)}
                >
                  <div style={{ fontWeight: 600, color: 'var(--kk-ink)', fontSize: 13 }}>{p.name}</div>
                  <div className="kk-row" style={{ marginTop: 6 }}>
                    <span className="kk-eyebrow">₹{p.sale_price}</span>
                    {expiredOnly ? (
                      <span className="kk-pill kk-pill--danger">
                        {p.expired_qty > 0 ? 'Expired · Blocked' : 'Out of stock'}
                      </span>
                    ) : nearExpiry ? (
                      <span className="kk-pill kk-pill--warn">{nearestDays}d FEFO</span>
                    ) : (
                      <span className="kk-pill kk-pill--ok">
                        {p.stock_qty} {p.unit}
                      </span>
                    )}
                  </div>
                </button>
              );
            })}
          </div>

          <button
            type="button"
            className="kk-btn kk-btn--sm"
            style={{ marginTop: 14, width: '100%' }}
            onClick={() => setQuickFarmerOpen(true)}
          >
            + Quick Add Farmer
          </button>
        </div>

        {/* Center column: Active Bill Table */}
        <div className="kk-card">
          <div className="kk-row">
            <div className="kk-eyebrow">CURRENT BILL · FEFO BATCH PICKER</div>
            <button type="button" className="kk-btn kk-btn--sm" onClick={() => setCart([])}>
              Clear
            </button>
          </div>

          <table className="kk-table" style={{ marginTop: 12 }}>
            <thead>
              <tr>
                <th>Product / Batch</th>
                <th>Qty</th>
                <th className="num">Rate</th>
                <th className="num">GST</th>
                <th className="num">Amount</th>
              </tr>
            </thead>
            <tbody>
              {cart.length === 0 ? (
                <tr>
                  <td colSpan={5} className="kk-muted" style={{ textAlign: 'center', padding: 24 }}>
                    Select products on the left or scan a barcode.
                  </td>
                </tr>
              ) : (
                cart.map((line, idx) => {
                  const prodBatches = batchesByProduct.get(line.product.product_id) ?? [];
                  const lineSub = line.qty * line.rate;
                  const lineAmt = lineSub * (1 + line.gst_rate);
                  return (
                    <tr key={`${line.product.product_id}-${line.batch_id}-${idx}`}>
                      <td>
                        <b>{line.product.name}</b>
                        <div className="kk-eyebrow" style={{ marginTop: 2 }}>
                          {prodBatches.find((b) => b.batch_id === line.batch_id)?.batch_no ?? line.batch_id} · FEFO
                        </div>
                        <div style={{ marginTop: 4 }}>
                          <select
                            className="kk-select"
                            style={{ minHeight: 32, fontSize: 12 }}
                            value={line.batch_id}
                            onChange={(e) =>
                              setCart((prev) =>
                                prev.map((c, i) => (i === idx ? { ...c, batch_id: e.target.value } : c))
                              )
                            }
                          >
                            {prodBatches.map((b) => (
                              <option key={b.batch_id} value={b.batch_id}>
                                {b.batch_no} · Exp {b.expiry_date} ({b.qty_on_hand} left)
                              </option>
                            ))}
                          </select>
                        </div>
                      </td>
                      <td>
                        <input
                          type="number"
                          min={1}
                          className="kk-input"
                          style={{ width: 64, minHeight: 34 }}
                          value={line.qty}
                          onChange={(e) => {
                            const nextQty = Math.max(1, Number.parseInt(e.target.value || '1', 10) || 1);
                            setCart((prev) => prev.map((c, i) => (i === idx ? { ...c, qty: nextQty } : c)));
                          }}
                        />
                      </td>
                      <td className="num">₹{line.rate.toFixed(2)}</td>
                      <td className="num">{Math.round(line.gst_rate * 100)}%</td>
                      <td className="num">₹{lineAmt.toFixed(2)}</td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>

          <div className="totals">
            <div className="totals-line">
              <span>Subtotal</span>
              <span>₹{totals.subtotal.toFixed(2)}</span>
            </div>
            <div className="totals-line">
              <span>GST Total</span>
              <span>₹{totals.gst.toFixed(2)}</span>
            </div>
            <div className="totals-line grand">
              <span>Total</span>
              <span>₹{totals.grand.toFixed(2)}</span>
            </div>
          </div>
        </div>

        {/* Right column: Split Payment */}
        <div className="kk-card">
          <div className="kk-eyebrow">SPLIT PAYMENT</div>

          <div className="field" style={{ marginTop: 10 }}>
            <label htmlFor="pos-farmer">Farmer (optional for Cash/UPI, required for Udhaar)</label>
            <select
              id="pos-farmer"
              className="kk-select"
              value={farmerId}
              onChange={(e) => setFarmerId(e.target.value)}
            >
              <option value="">Walk-in Farmer</option>
              {farmers.map((f) => (
                <option key={f.farmer_id} value={f.farmer_id}>
                  {f.name} ({f.village})
                </option>
              ))}
            </select>
          </div>

          {selectedFarmer && (
            <div style={{ fontSize: 12, marginBottom: 10 }} className="kk-muted">
              Limit ₹{selectedFarmer.credit_limit} · Balance ₹{selectedFarmer.udhaar_balance}{' '}
              {selectedFarmer.credit_hold === 1 && <span className="kk-pill kk-pill--danger">Credit Hold</span>}
            </div>
          )}

          <div className="split-row">
            <span className="kk-eyebrow">CASH</span>
            <input
              className="kk-input"
              aria-label="Cash amount"
              value={cashStr}
              onChange={(e) => setCashStr(e.target.value)}
              placeholder="0.00"
            />
          </div>
          <div className="split-row">
            <span className="kk-eyebrow">UPI</span>
            <input
              className="kk-input"
              aria-label="UPI amount"
              value={upiStr}
              onChange={(e) => setUpiStr(e.target.value)}
              placeholder="0.00"
            />
          </div>
          <div className="split-row">
            <span className="kk-eyebrow">UPI REF</span>
            <input
              className="kk-input"
              aria-label="UPI reference"
              value={upiRef}
              onChange={(e) => setUpiRef(e.target.value)}
              placeholder="UPI123456"
            />
          </div>
          <div className="split-row">
            <span className="kk-eyebrow">CARD</span>
            <input
              className="kk-input"
              aria-label="Card amount"
              value={cardStr}
              disabled={isOffline}
              onChange={(e) => setCardStr(e.target.value)}
              placeholder="0.00"
            />
          </div>
          <div className="split-row">
            <span className="kk-eyebrow">UDHAAR</span>
            <input
              className="kk-input"
              aria-label="Udhaar amount"
              value={udhaarStr}
              disabled={isOffline}
              onChange={(e) => setUdhaarStr(e.target.value)}
              placeholder="0.00"
            />
          </div>

          <button
            type="button"
            className="kk-btn kk-btn--primary"
            style={{ width: '100%', marginTop: 12 }}
            disabled={cart.length === 0 || saving}
            onClick={() => void handleSaveBill()}
          >
            {saving ? 'Saving…' : 'F9 · Save & Print'}
          </button>

          {lastBillId && (
            <div style={{ marginTop: 12, display: 'flex', flexDirection: 'column', gap: 8 }}>
              <button
                type="button"
                className="kk-btn kk-btn--sm"
                onClick={() => void apiFetch<PrintPayload>(`/v1/bills/${lastBillId}/print`).then(setPrintPayload)}
              >
                A4 + 80 mm Preview
              </button>
              <WhatsappDraftButton billId={lastBillId} />
            </div>
          )}
        </div>
      </div>

      {/* Recent Bills Strip */}
      <div className="kk-card" style={{ marginTop: 20 }}>
        <div className="kk-row" style={{ marginBottom: 10 }}>
          <div>
            <div className="kk-eyebrow">TODAY'S BILLS</div>
            <h3 style={{ marginTop: 4 }}>Recent counter bills</h3>
          </div>
          <button type="button" className="kk-btn kk-btn--sm" onClick={() => void loadData()}>
            Refresh
          </button>
        </div>

        <table className="kk-table">
          <thead>
            <tr>
              <th>Bill No</th>
              <th>Farmer</th>
              <th>Status</th>
              <th className="num">Total</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            {recentBills.map((b) => (
              <tr key={b.bill_id}>
                <td className="kk-eyebrow">{b.bill_no}</td>
                <td>{b.farmer_name ?? 'Walk-in'}</td>
                <td>
                  <span className={`kk-pill ${b.status === 'active' ? 'kk-pill--ok' : 'kk-pill--warn'}`}>
                    {b.status}
                  </span>
                </td>
                <td className="num">₹{b.total.toFixed(2)}</td>
                <td style={{ display: 'flex', gap: 6 }}>
                  <button
                    type="button"
                    className="kk-btn kk-btn--sm"
                    onClick={() => void apiFetch<PrintPayload>(`/v1/bills/${b.bill_id}/print`).then(setPrintPayload)}
                  >
                    Print
                  </button>
                  {b.status === 'active' && (
                    <button type="button" className="kk-btn kk-btn--sm" onClick={() => void handleReturnBill(b.bill_id)}>
                      Return
                    </button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      {quickFarmerOpen && (
        <div className="kk-modal-backdrop" role="dialog" aria-label="Quick Add Farmer">
          <form className="kk-modal" onSubmit={(e) => void handleQuickAddFarmer(e)}>
            <div className="kk-eyebrow">QUICK ADD FARMER</div>
            <h2 style={{ marginTop: 6, marginBottom: 14 }}>New farmer profile</h2>
            <div className="field">
              <label htmlFor="qf-name">Name</label>
              <input id="qf-name" className="kk-input" value={qfName} onChange={(e) => setQfName(e.target.value)} required />
            </div>
            <div className="field">
              <label htmlFor="qf-mobile">Mobile</label>
              <input id="qf-mobile" className="kk-input" value={qfMobile} onChange={(e) => setQfMobile(e.target.value)} />
            </div>
            <div className="field">
              <label htmlFor="qf-village">Village</label>
              <input id="qf-village" className="kk-input" value={qfVillage} onChange={(e) => setQfVillage(e.target.value)} />
            </div>
            <div className="field">
              <label htmlFor="qf-limit">Credit Limit (₹)</label>
              <input id="qf-limit" className="kk-input" type="number" value={qfLimit} onChange={(e) => setQfLimit(e.target.value)} />
            </div>
            <div className="kk-row">
              <button type="button" className="kk-btn" onClick={() => setQuickFarmerOpen(false)}>
                Cancel
              </button>
              <button type="submit" className="kk-btn kk-btn--primary">
                Save Farmer
              </button>
            </div>
          </form>
        </div>
      )}

      <PrintPreview payload={printPayload} onClose={() => setPrintPayload(null)} />
    </section>
  );
}
