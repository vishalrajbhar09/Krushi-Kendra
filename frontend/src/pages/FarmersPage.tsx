import React, { useCallback, useEffect, useState } from 'react';
import { apiFetch, pushToast } from '../api/client';

interface Farmer {
  farmer_id: string;
  name: string;
  mobile: string;
  village: string;
  preferred_language: 'en' | 'hi';
  crops: string;
  consent_whatsapp: number;
  credit_limit: number;
  udhaar_balance: number;
  credit_hold: number;
}

interface LedgerEntry {
  entry_id: string;
  type: string;
  mode: string;
  amount: number;
  balance_after: number;
  note: string;
  created_at: string;
}

interface FarmersPageProps {
  initialRepayFarmerId?: string | null;
  onRepayHandled?: () => void;
}

export function FarmersPage({ initialRepayFarmerId, onRepayHandled }: FarmersPageProps) {
  const [farmers, setFarmers] = useState<Farmer[]>([]);
  const [selected, setSelected] = useState<(Farmer & { ledger?: LedgerEntry[] }) | null>(null);
  const [repayOpen, setRepayOpen] = useState(false);
  const [repayAmount, setRepayAmount] = useState('');
  const [repayMode, setRepayMode] = useState<'cash' | 'upi'>('cash');
  const [reminderDraft, setReminderDraft] = useState<{ text: string; wa_url: string } | null>(null);

  const loadFarmers = useCallback(async () => {
    try {
      const res = await apiFetch<{ items: Farmer[] }>('/v1/farmers?limit=100');
      setFarmers(res.items);
      const targetId = initialRepayFarmerId || (!selected && res.items.length > 0 ? res.items[0].farmer_id : '');
      if (targetId) {
        const detail = await apiFetch<Farmer & { ledger: LedgerEntry[] }>(`/v1/farmers/${targetId}`);
        setSelected(detail);
        if (initialRepayFarmerId) {
          setRepayOpen(true);
          onRepayHandled?.();
        }
      }
    } catch {
      // Surfacing via apiFetch
    }
  }, [selected, initialRepayFarmerId, onRepayHandled]);

  useEffect(() => {
    void loadFarmers();
  }, [loadFarmers]);

  const selectFarmer = async (farmerId: string) => {
    setReminderDraft(null);
    const detail = await apiFetch<Farmer & { ledger: LedgerEntry[] }>(`/v1/farmers/${farmerId}`);
    setSelected(detail);
  };

  const toggleConsent = async () => {
    if (!selected) return;
    const next = selected.consent_whatsapp === 1 ? 0 : 1;
    await apiFetch(`/v1/farmers/${selected.farmer_id}`, {
      method: 'PATCH',
      body: { consent_whatsapp: next },
    });
    pushToast('ok', next === 1 ? 'WhatsApp consent enabled' : 'WhatsApp consent disabled');
    await selectFarmer(selected.farmer_id);
    void loadFarmers();
  };

  const handleRepayment = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!selected) return;
    await apiFetch(`/v1/udhaar/${selected.farmer_id}/repayment`, {
      method: 'POST',
      body: { amount: Number.parseFloat(repayAmount) || 0, mode: repayMode },
    });
    pushToast('ok', 'Repayment recorded');
    setRepayOpen(false);
    setRepayAmount('');
    await selectFarmer(selected.farmer_id);
    const list = await apiFetch<{ items: Farmer[] }>('/v1/farmers?limit=100');
    setFarmers(list.items);
  };

  const handleReminder = async () => {
    if (!selected) return;
    const draft = await apiFetch<{ text: string; wa_url: string }>(`/v1/udhaar/${selected.farmer_id}/reminder`, {
      method: 'POST',
      body: {},
    });
    setReminderDraft(draft);
  };

  const totalUdhaar = farmers.reduce((s, f) => s + f.udhaar_balance, 0);
  const holdCount = farmers.filter((f) => f.credit_hold === 1).length;

  return (
    <section aria-label="Farmers & Udhaar">
      <div className="kk-head">
        <div className="kk-eyebrow">CRM · UDHAAR LEDGER</div>
        <h1>Farmers &amp; Udhaar</h1>
      </div>

      <div className="kk-grid-main">
        <div className="kk-stack">
          <div className="kk-card" style={{ padding: 0, overflow: 'hidden' }}>
            <table className="kk-table">
              <thead>
                <tr>
                  <th>Farmer</th>
                  <th>Village</th>
                  <th className="num">Udhaar</th>
                  <th className="num">Limit</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                {farmers.map((f) => (
                  <tr
                    key={f.farmer_id}
                    onClick={() => void selectFarmer(f.farmer_id)}
                    style={{
                      cursor: 'pointer',
                      background: selected?.farmer_id === f.farmer_id ? 'var(--kk-brand-soft)' : undefined,
                    }}
                  >
                    <td>
                      <b>{f.name}</b>
                      <div className="kk-muted" style={{ fontSize: 12 }}>
                        {f.mobile}
                      </div>
                    </td>
                    <td>{f.village}</td>
                    <td className="num">₹{f.udhaar_balance.toFixed(2)}</td>
                    <td className="num">₹{f.credit_limit.toFixed(2)}</td>
                    <td>
                      {f.credit_hold === 1 ? (
                        <span className="kk-pill kk-pill--danger">Credit Hold</span>
                      ) : (
                        <span className="kk-pill kk-pill--ok">Active</span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {selected && (
            <div className="kk-card">
              <div className="kk-row" style={{ flexWrap: 'wrap' }}>
                <div>
                  <div className="kk-eyebrow">LEDGER · {selected.name.toUpperCase()}</div>
                  <div className="kk-num" style={{ fontSize: 28, marginTop: 4 }}>
                    Udhaar ₹{selected.udhaar_balance.toFixed(2)}
                  </div>
                  <div className="kk-muted" style={{ fontSize: 12 }}>
                    Credit Limit ₹{selected.credit_limit.toFixed(2)} · Crops: {selected.crops || '—'}
                  </div>
                </div>
                <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                  <button type="button" className="kk-btn kk-btn--sm" onClick={() => void toggleConsent()}>
                    WA Consent: {selected.consent_whatsapp === 1 ? 'On' : 'Off'}
                  </button>
                  <button type="button" className="kk-btn kk-btn--sm kk-btn--primary" onClick={() => setRepayOpen(true)}>
                    + Repayment
                  </button>
                </div>
              </div>

              <table className="kk-table" style={{ marginTop: 14 }}>
                <thead>
                  <tr>
                    <th>Date</th>
                    <th>Ref / Note</th>
                    <th className="num">Debit</th>
                    <th className="num">Credit</th>
                    <th className="num">Balance</th>
                  </tr>
                </thead>
                <tbody>
                  {(selected.ledger ?? []).map((e) => (
                    <tr key={e.entry_id}>
                      <td>{e.created_at}</td>
                      <td>{e.note || e.mode}</td>
                      <td className="num">{e.type === 'charge' ? `₹${e.amount.toFixed(2)}` : '—'}</td>
                      <td className="num">{e.type !== 'charge' ? `₹${e.amount.toFixed(2)}` : '—'}</td>
                      <td className="num">₹{e.balance_after.toFixed(2)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>

        <div className="kk-stack">
          <div className="kk-card">
            <div className="kk-eyebrow">OUTSTANDING UDHAAR</div>
            <div className="kk-num">₹{totalUdhaar.toFixed(2)}</div>
            <div className="kk-muted" style={{ fontSize: 12, marginTop: 6 }}>
              {farmers.length} farmers · {holdCount} Credit Hold
            </div>
          </div>

          <div className="kk-card">
            <div className="kk-eyebrow">CONSENT-GATED REMINDER</div>
            <h3 style={{ margin: '6px 0' }}>WhatsApp draft</h3>
            <p className="kk-muted" style={{ fontSize: 12 }}>
              Owner taps Send in WhatsApp — no server-to-server messages on InfinityFree.
            </p>
            <button
              type="button"
              className="kk-btn kk-btn--sm"
              disabled={!selected || selected.consent_whatsapp !== 1 || selected.udhaar_balance <= 0}
              onClick={() => void handleReminder()}
            >
              Open wa.me draft ↗
            </button>
            {reminderDraft && (
              <div style={{ marginTop: 12, fontSize: 12 }}>
                <div className="kk-muted" style={{ marginBottom: 6 }}>
                  {reminderDraft.text}
                </div>
                <a className="kk-btn kk-btn--sm kk-btn--primary" href={reminderDraft.wa_url} target="_blank" rel="noreferrer">
                  Launch WhatsApp ↗
                </a>
              </div>
            )}
          </div>
        </div>
      </div>

      {repayOpen && selected && (
        <div className="kk-modal-backdrop" role="dialog" aria-label="Record Repayment">
          <form className="kk-modal" onSubmit={(e) => void handleRepayment(e)}>
            <div className="kk-eyebrow">UDHAAR REPAYMENT · {selected.name}</div>
            <h2 style={{ marginTop: 6, marginBottom: 14 }}>Record Cash / UPI Repayment</h2>
            <div className="field">
              <label htmlFor="rep-amount">Repayment Amount (₹)</label>
              <input
                id="rep-amount"
                className="kk-input"
                type="number"
                step="0.01"
                min="1"
                value={repayAmount}
                onChange={(e) => setRepayAmount(e.target.value)}
                required
              />
            </div>
            <div className="field">
              <label htmlFor="rep-mode">Payment Mode</label>
              <select
                id="rep-mode"
                className="kk-select"
                value={repayMode}
                onChange={(e) => setRepayMode(e.target.value as 'cash' | 'upi')}
              >
                <option value="cash">Cash</option>
                <option value="upi">UPI</option>
              </select>
            </div>
            <div className="kk-row">
              <button type="button" className="kk-btn" onClick={() => setRepayOpen(false)}>
                Cancel
              </button>
              <button type="submit" className="kk-btn kk-btn--primary">
                Save Repayment
              </button>
            </div>
          </form>
        </div>
      )}
    </section>
  );
}
