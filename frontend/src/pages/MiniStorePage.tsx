import { useCallback, useEffect, useState } from 'react';
import { apiFetch, pushToast } from '../api/client';

interface PublishedProduct {
  product_id: string;
  name: string;
  brand: string;
  sale_price: number;
  gst_rate: number;
  stock_qty: number;
  is_published: boolean;
}

interface MiniStoreOrder {
  order_id: string;
  farmer_name: string;
  farmer_mobile: string;
  total_amount: number;
  step: number;
  step_label: string;
}

export function MiniStorePage() {
  const [products, setProducts] = useState<PublishedProduct[]>([]);
  const [orders, setOrders] = useState<MiniStoreOrder[]>([]);

  const loadAll = useCallback(async () => {
    const [pRes, oRes] = await Promise.all([
      apiFetch<{ items: PublishedProduct[] }>('/v1/products?limit=20'),
      apiFetch<{ items: MiniStoreOrder[] }>('/v1/mini-store/orders'),
    ]);
    setProducts(pRes.items.filter((p) => p.is_published && p.stock_qty > 0));
    setOrders(oRes.items);
  }, []);

  useEffect(() => {
    void loadAll();
  }, [loadAll]);

  const createSampleOrder = async () => {
    const firstProd = products[0];
    await apiFetch('/v1/mini-store/orders', {
      method: 'POST',
      body: {
        farmer_name: 'Sita Devi',
        farmer_mobile: '9811122334',
        items: [
          {
            product_id: firstProd?.product_id ?? 'p_1',
            name: firstProd?.name ?? 'Urea 45 kg',
            qty: 2,
            price: firstProd?.sale_price ?? 265,
          },
        ],
      },
    });
    pushToast('ok', 'Mini-Store order created (Step 1: Order Received)');
    void loadAll();
  };

  const advanceStep = async (orderId: string) => {
    await apiFetch(`/v1/mini-store/orders/${orderId}`, {
      method: 'PATCH',
      body: {},
    });
    pushToast('ok', 'Order step advanced');
    void loadAll();
  };

  return (
    <section aria-label="Digital Mini-Store">
      <div className="kk-head kk-row" style={{ flexWrap: 'wrap' }}>
        <div>
          <div className="kk-eyebrow">FARMER STORE · 7-STEP FULFILMENT</div>
          <h1>Digital Mini-Store</h1>
        </div>
        <button type="button" className="kk-btn kk-btn--sm kk-btn--primary" onClick={() => void createSampleOrder()}>
          Create Sample Farmer Order
        </button>
      </div>

      <div className="prod-grid" style={{ maxWidth: 820, marginBottom: 20 }}>
        {products.slice(0, 4).map((p) => (
          <div key={p.product_id} className="kk-card kk-card--paper">
            <div className="kk-eyebrow">PUBLISHED · ₹{p.sale_price}</div>
            <div className="kk-display" style={{ fontSize: 22, margin: '6px 0' }}>
              {p.name}
            </div>
            <div style={{ fontSize: 12, color: 'var(--kk-earth)' }}>
              {p.brand} · {Math.round(p.gst_rate * 100)}% GST · {p.stock_qty} in stock
            </div>
          </div>
        ))}
      </div>

      <div className="kk-stack">
        {orders.map((o) => (
          <div className="kk-card" key={o.order_id}>
            <div className="kk-row">
              <div>
                <div className="kk-eyebrow">
                  {o.order_id.toUpperCase()} · {o.farmer_name.toUpperCase()}
                </div>
                <h3 style={{ marginTop: 4 }}>
                  {o.step_label} (Step {o.step}/7 · ₹{o.total_amount.toFixed(2)})
                </h3>
              </div>
              {o.step < 7 && (
                <button type="button" className="kk-btn kk-btn--sm kk-btn--primary" onClick={() => void advanceStep(o.order_id)}>
                  Advance step →
                </button>
              )}
            </div>

            <div className="stepper" style={{ marginTop: 14 }}>
              {[1, 2, 3, 4, 5, 6, 7].map((s) => (
                <span key={s} className={`s ${o.step >= s ? 'done' : ''}`}>
                  {s}
                </span>
              ))}
            </div>
            <div className="kk-eyebrow" style={{ marginTop: 10 }}>
              ORDER RECEIVED · REVIEW · ACCEPTED · PREPARED · PACKED · HANDOVER · COMPLETED
            </div>
            <div className="mini-note">Every step is owner-confirmed; no automatic advancement.</div>
          </div>
        ))}
      </div>
    </section>
  );
}
