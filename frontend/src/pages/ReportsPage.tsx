import React, { useCallback, useEffect, useState } from 'react';
import { apiFetch, pushToast } from '../api/client';

interface ReportData {
  from: string;
  to: string;
  net_sales: number;
  estimated_gross_margin: number;
  operating_expenses: number;
  operating_profit: number;
  outstanding_udhaar: number;
  cash_collected: number;
  upi_collected: number;
  card_collected: number;
  udhaar_issued: number;
  brand_sales: Array<{ brand: string; sales_total: number }>;
  expenses: Array<{ expense_id: string; category: string; description: string; amount: number; expense_date: string }>;
}

export function ReportsPage() {
  const today = new Date().toISOString().slice(0, 10);
  const monthStart = `${today.slice(0, 7)}-01`;
  const [from, setFrom] = useState(monthStart);
  const [to, setTo] = useState(today);
  const [report, setReport] = useState<ReportData | null>(null);

  const [expOpen, setExpOpen] = useState(false);
  const [expCat, setExpCat] = useState('Transport');
  const [expDesc, setExpDesc] = useState('');
  const [expAmt, setExpAmt] = useState('');

  const loadReport = useCallback(async () => {
    const res = await apiFetch<ReportData>(`/v1/reports?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`);
    setReport(res);
  }, [from, to]);

  useEffect(() => {
    void loadReport();
  }, [loadReport]);

  const handleExportCsv = async () => {
    const res = await apiFetch<{ filename: string; csv: string }>(
      `/v1/reports/export?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`
    );
    const blob = new Blob([res.csv], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = res.filename;
    a.click();
    URL.revokeObjectURL(url);
  };

  const handleAddExpense = async (e: React.FormEvent) => {
    e.preventDefault();
    await apiFetch('/v1/expenses', {
      method: 'POST',
      body: {
        category: expCat,
        description: expDesc,
        amount: Number.parseFloat(expAmt) || 0,
        expense_date: to,
      },
    });
    pushToast('ok', 'Expense recorded');
    setExpOpen(false);
    setExpDesc('');
    setExpAmt('');
    void loadReport();
  };

  return (
    <section aria-label="Reports">
      <div className="kk-head kk-row" style={{ flexWrap: 'wrap' }}>
        <div>
          <div className="kk-eyebrow">FINANCIALS · {from} → {to}</div>
          <h1>Reports</h1>
        </div>
        <div style={{ display: 'flex', gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
          <input className="kk-input" style={{ width: 150 }} type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
          <input className="kk-input" style={{ width: 150 }} type="date" value={to} onChange={(e) => setTo(e.target.value)} />
          <button type="button" className="kk-btn kk-btn--sm" onClick={() => void loadReport()}>
            Apply
          </button>
          <button type="button" className="kk-btn kk-btn--sm kk-btn--primary" onClick={() => void handleExportCsv()}>
            Export CSV
          </button>
        </div>
      </div>

      <div className="kk-grid-kpi">
        <div className="kk-card">
          <div className="kk-eyebrow">NET SALES</div>
          <div className="kk-num">₹{(report?.net_sales ?? 0).toFixed(0)}</div>
        </div>
        <div className="kk-card">
          <div className="kk-eyebrow">EST. GROSS MARGIN</div>
          <div className="kk-num">₹{(report?.estimated_gross_margin ?? 0).toFixed(0)}</div>
        </div>
        <div className="kk-card">
          <div className="kk-eyebrow">OPERATING PROFIT</div>
          <div className="kk-num">₹{(report?.operating_profit ?? 0).toFixed(0)}</div>
          <div className="kk-muted" style={{ fontSize: 12, marginTop: 6 }}>
            After ₹{(report?.operating_expenses ?? 0).toFixed(0)} expenses
          </div>
        </div>
        <div className="kk-card">
          <div className="kk-eyebrow">OUTSTANDING UDHAAR</div>
          <div className="kk-num">₹{(report?.outstanding_udhaar ?? 0).toFixed(0)}</div>
        </div>
      </div>

      <div className="kk-grid-main" style={{ marginTop: 20 }}>
        <div className="kk-stack">
          <div className="kk-card">
            <div className="kk-eyebrow">BRAND-WISE SALES</div>
            <div style={{ marginTop: 12 }}>
              {(report?.brand_sales ?? []).map((b) => (
                <div key={b.brand} className="share-row">
                  <span>{b.brand}</span>
                  <span className="num">₹{b.sales_total.toFixed(2)}</span>
                </div>
              ))}
            </div>
          </div>

          <div className="kk-card">
            <div className="kk-row" style={{ marginBottom: 10 }}>
              <div className="kk-eyebrow">OPERATING EXPENSES</div>
              <button type="button" className="kk-btn kk-btn--sm" onClick={() => setExpOpen(true)}>
                + Add Expense
              </button>
            </div>
            <table className="kk-table">
              <thead>
                <tr>
                  <th>Date</th>
                  <th>Category</th>
                  <th>Description</th>
                  <th className="num">Amount</th>
                </tr>
              </thead>
              <tbody>
                {(report?.expenses ?? []).map((ex) => (
                  <tr key={ex.expense_id}>
                    <td>{ex.expense_date}</td>
                    <td>{ex.category}</td>
                    <td>{ex.description}</td>
                    <td className="num">₹{ex.amount.toFixed(2)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>

        <div className="kk-card kk-card--paper">
          <div className="kk-eyebrow">CASH &amp; DIGITAL COLLECTED</div>
          <div className="kk-display" style={{ fontSize: 32, margin: '8px 0' }}>
            ₹{((report?.cash_collected ?? 0) + (report?.upi_collected ?? 0) + (report?.card_collected ?? 0)).toFixed(2)}
          </div>
          <div style={{ fontSize: 12, color: 'var(--kk-earth)' }}>
            Cash ₹{(report?.cash_collected ?? 0).toFixed(2)} · UPI ₹{(report?.upi_collected ?? 0).toFixed(2)} · Card ₹{(report?.card_collected ?? 0).toFixed(2)}
          </div>
        </div>
      </div>

      {expOpen && (
        <div className="kk-modal-backdrop" role="dialog" aria-label="Add Expense">
          <form className="kk-modal" onSubmit={(e) => void handleAddExpense(e)}>
            <div className="kk-eyebrow">NEW EXPENSE</div>
            <h2 style={{ marginTop: 6, marginBottom: 12 }}>Record shop expense</h2>
            <div className="field">
              <label htmlFor="ex-cat">Category</label>
              <input id="ex-cat" className="kk-input" value={expCat} onChange={(e) => setExpCat(e.target.value)} required />
            </div>
            <div className="field">
              <label htmlFor="ex-desc">Description</label>
              <input id="ex-desc" className="kk-input" value={expDesc} onChange={(e) => setExpDesc(e.target.value)} />
            </div>
            <div className="field">
              <label htmlFor="ex-amt">Amount (₹)</label>
              <input id="ex-amt" className="kk-input" type="number" min="1" value={expAmt} onChange={(e) => setExpAmt(e.target.value)} required />
            </div>
            <div className="kk-row">
              <button type="button" className="kk-btn" onClick={() => setExpOpen(false)}>
                Cancel
              </button>
              <button type="submit" className="kk-btn kk-btn--primary">
                Save Expense
              </button>
            </div>
          </form>
        </div>
      )}
    </section>
  );
}
