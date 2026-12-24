import { useEffect, useState } from 'react';
import { WhatsappDraftButton } from './WhatsappDraftButton';

export interface PrintPayload {
  a4: {
    bill_id: string;
    bill_no: string;
    status: string;
    created_at: string;
    shop: {
      name: string;
      owner_name: string;
      gstin: string;
      licences: Record<string, string>;
      address?: string;
      phone?: string;
    };
    farmer: {
      farmer_id: string;
      name: string;
      mobile: string;
      village: string;
    } | null;
    items: Array<{
      product_name: string;
      batch_no: string;
      expiry_date: string;
      qty: number;
      rate: number;
      gst_rate: number;
      gst_amount: number;
      line_total: number;
    }>;
    subtotal: number;
    gst_total: number;
    total: number;
    payment: {
      cash: number;
      upi: number;
      upi_ref: string | null;
      card: number;
      udhaar: number;
    };
  };
  thermal_80mm: {
    shop_name: string;
    gstin: string;
    bill_no: string;
    date: string;
    lines: string[];
    subtotal: number;
    gst_total: number;
    total: number;
  };
}

interface PrintPreviewProps {
  payload: PrintPayload | null;
  onClose: () => void;
}

export function PrintPreview({ payload, onClose }: PrintPreviewProps) {
  const [mode, setMode] = useState<'a4' | '80mm'>('a4');

  useEffect(() => {
    if (!payload) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [payload, onClose]);

  if (!payload) return null;

  const { a4, thermal_80mm: slip } = payload;
  const licencesText = Object.entries(a4.shop.licences || {})
    .map(([k, v]) => `${k.toUpperCase()}: ${v}`)
    .join(' · ');

  return (
    <div className="kk-modal-backdrop" role="dialog" aria-label="Invoice Print Preview">
      <div className="kk-modal kk-modal--wide">
        <div className="kk-row kk-no-print" style={{ marginBottom: 14 }}>
          <div className="tabs" style={{ marginBottom: 0 }}>
            <button type="button" className={mode === 'a4' ? 'active' : ''} onClick={() => setMode('a4')}>
              A4 GST Tax Invoice
            </button>
            <button type="button" className={mode === '80mm' ? 'active' : ''} onClick={() => setMode('80mm')}>
              80 mm Thermal Slip
            </button>
          </div>
          <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
            <WhatsappDraftButton billId={a4.bill_id} />
            <button type="button" className="kk-btn kk-btn--sm kk-btn--primary" onClick={() => window.print()}>
              Print
            </button>
            <button type="button" className="kk-btn kk-btn--sm" onClick={onClose}>
              Close
            </button>
          </div>
        </div>

        {mode === 'a4' ? (
          <div
            className="kk-invoice"
            style={{
              background: 'var(--kk-paper-cream)',
              color: 'var(--kk-olive)',
              border: '1px solid #ded5c3',
              borderRadius: 10,
              padding: 24,
            }}
          >
            <div className="kk-eyebrow" style={{ color: 'var(--kk-earth)' }}>
              GST TAX INVOICE · A4
            </div>
            <div className="kk-row" style={{ alignItems: 'flex-start', marginTop: 8 }}>
              <div>
                <h2 className="kk-display" style={{ fontSize: 26, color: 'var(--kk-olive)' }}>
                  {a4.shop.name}
                </h2>
                <div className="kk-eyebrow" style={{ color: 'var(--kk-earth)', marginTop: 4 }}>
                  GSTIN: {a4.shop.gstin} {licencesText ? `· ${licencesText}` : ''}
                </div>
                {a4.shop.address && (
                  <div style={{ fontSize: 12, color: 'var(--kk-earth)', marginTop: 4 }}>{a4.shop.address}</div>
                )}
              </div>
              <div style={{ textAlign: 'right' }}>
                <div className="kk-eyebrow" style={{ color: 'var(--kk-earth)' }}>
                  BILL NO: {a4.bill_no}
                </div>
                <div style={{ fontSize: 12, color: 'var(--kk-earth)', marginTop: 4 }}>{a4.created_at}</div>
              </div>
            </div>

            <div style={{ marginTop: 14, fontSize: 13 }}>
              <strong>Party: </strong>
              {a4.farmer ? `${a4.farmer.name} (${a4.farmer.mobile}) · ${a4.farmer.village}` : 'Walk-in Counter Sale'}
            </div>

            <table className="kk-table" style={{ marginTop: 14 }}>
              <thead>
                <tr>
                  <th>Item / Batch</th>
                  <th>Expiry</th>
                  <th className="num">Qty</th>
                  <th className="num">Rate</th>
                  <th className="num">GST</th>
                  <th className="num">Tax</th>
                  <th className="num">Amount</th>
                </tr>
              </thead>
              <tbody>
                {a4.items.map((item, idx) => (
                  <tr key={idx}>
                    <td>
                      <b>{item.product_name}</b>
                      <div className="kk-eyebrow">{item.batch_no}</div>
                    </td>
                    <td>{item.expiry_date}</td>
                    <td className="num">{item.qty}</td>
                    <td className="num">₹{item.rate.toFixed(2)}</td>
                    <td className="num">{Math.round(item.gst_rate * 100)}%</td>
                    <td className="num">₹{item.gst_amount.toFixed(2)}</td>
                    <td className="num">₹{item.line_total.toFixed(2)}</td>
                  </tr>
                ))}
              </tbody>
            </table>

            <div className="kk-row" style={{ marginTop: 16, alignItems: 'flex-end' }}>
              <div style={{ fontSize: 12, color: 'var(--kk-earth)' }}>
                Cash ₹{a4.payment.cash.toFixed(2)} · UPI ₹{a4.payment.upi.toFixed(2)} · Card ₹{a4.payment.card.toFixed(2)} · Udhaar ₹{a4.payment.udhaar.toFixed(2)}
              </div>
              <div style={{ textAlign: 'right' }}>
                <div>Subtotal: ₹{a4.subtotal.toFixed(2)}</div>
                <div>GST Total: ₹{a4.gst_total.toFixed(2)}</div>
                <div className="kk-display" style={{ fontSize: 24, color: 'var(--kk-olive)', marginTop: 4 }}>
                  Total: ₹{a4.total.toFixed(2)}
                </div>
              </div>
            </div>
          </div>
        ) : (
          <div
            style={{
              width: '80mm',
              margin: '0 auto',
              padding: 12,
              border: '1px dashed var(--kk-border-strong)',
              fontFamily: 'var(--kk-font-mono)',
              fontSize: 12,
              background: '#fff',
              color: '#000',
            }}
          >
            <div style={{ textAlign: 'center', fontWeight: 700 }}>{slip.shop_name}</div>
            <div style={{ textAlign: 'center', fontSize: 10 }}>GSTIN: {slip.gstin}</div>
            <hr style={{ border: 0, borderTop: '1px dashed #000', margin: '8px 0' }} />
            <div>Bill: {slip.bill_no}</div>
            <div>Date: {slip.date}</div>
            <hr style={{ border: 0, borderTop: '1px dashed #000', margin: '8px 0' }} />
            {slip.lines.map((line, i) => (
              <div key={i} style={{ marginBottom: 4 }}>
                {line}
              </div>
            ))}
            <hr style={{ border: 0, borderTop: '1px dashed #000', margin: '8px 0' }} />
            <div>Subtotal: Rs {slip.subtotal.toFixed(2)}</div>
            <div>GST: Rs {slip.gst_total.toFixed(2)}</div>
            <div style={{ fontWeight: 700, marginTop: 4 }}>TOTAL: Rs {slip.total.toFixed(2)}</div>
          </div>
        )}
      </div>
    </div>
  );
}
