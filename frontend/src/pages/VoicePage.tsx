import React, { useState } from 'react';
import { apiFetch } from '../api/client';
import { useI18n } from '../i18n';

interface EnquiryCard {
  type: 'stock' | 'price' | 'expiry' | 'udhaar';
  title?: string;
  name?: string;
  product_name?: string;
  batch_no?: string;
  expiry_date?: string;
  stock_qty?: number;
  sale_price?: number;
  udhaar_balance?: number;
  credit_limit?: number;
  days_to_expiry?: number;
  qty_on_hand?: number;
}

interface EnquiryResponse {
  cards: EnquiryCard[];
  reply_text: string;
  stale: boolean;
  available: boolean;
}

export function VoicePage() {
  const { lang } = useI18n();
  const [question, setQuestion] = useState('');
  const [result, setResult] = useState<EnquiryResponse | null>(null);
  const [loading, setLoading] = useState(false);

  const speechAvailable =
    typeof window !== 'undefined' &&
    Boolean(
      (window as unknown as Record<string, unknown>).SpeechRecognition ||
        (window as unknown as Record<string, unknown>).webkitSpeechRecognition
    );

  const ask = async (qText: string) => {
    setQuestion(qText);
    setLoading(true);
    try {
      const res = await apiFetch<EnquiryResponse>('/v1/assistant/query', {
        method: 'POST',
        body: { question: qText, lang },
      });
      setResult(res);
    } finally {
      setLoading(false);
    }
  };

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    void ask(question);
  };

  const startMic = () => {
    const SR =
      (window as unknown as Record<string, new () => { lang: string; onresult: (ev: { results: ArrayLike<ArrayLike<{ transcript: string }>> }) => void; start: () => void }>).SpeechRecognition ||
      (window as unknown as Record<string, new () => { lang: string; onresult: (ev: { results: ArrayLike<ArrayLike<{ transcript: string }>> }) => void; start: () => void }>).webkitSpeechRecognition;
    if (!SR) return;
    const rec = new SR();
    rec.lang = lang === 'hi' ? 'hi-IN' : 'en-IN';
    rec.onresult = (ev) => {
      const text = ev.results?.[0]?.[0]?.transcript ?? '';
      if (text) void ask(text);
    };
    rec.start();
  };

  return (
    <section aria-label="Voice Enquiry">
      <div className="kk-head">
        <div className="kk-eyebrow">EN / हिंदी · BROWSER WEB SPEECH + TEXT</div>
        <h1>Voice Enquiry</h1>
      </div>

      <div className="kk-card" style={{ maxWidth: 760 }}>
        <form onSubmit={handleSubmit} style={{ display: 'flex', gap: 10 }}>
          <input
            className="kk-input"
            value={question}
            onChange={(e) => setQuestion(e.target.value)}
            placeholder="Ask about stock, expiry, or farmer Udhaar…"
            aria-label="Enquiry question"
          />
          <button type="submit" className="kk-btn kk-btn--primary" disabled={loading}>
            {loading ? '…' : 'Ask'}
          </button>
          {speechAvailable && (
            <button type="button" className="kk-btn" onClick={startMic}>
              🎙 Mic
            </button>
          )}
        </form>

        {!speechAvailable && (
          <div className="mini-note">Voice search unavailable in this browser — type your query instead.</div>
        )}

        <div className="pills-row" style={{ marginTop: 14 }}>
          <button type="button" className="cat" onClick={() => void ask('Urea stock')}>
            Urea stock
          </button>
          <button type="button" className="cat" onClick={() => void ask('Near expiry')}>
            Near expiry
          </button>
          <button type="button" className="cat" onClick={() => void ask('Rameshwar udhaar')}>
            Rameshwar udhaar
          </button>
        </div>

        {result && (
          <div style={{ marginTop: 16, borderTop: '1px solid var(--kk-border)', paddingTop: 16 }}>
            <div style={{ marginBottom: 12, fontWeight: 600 }}>{result.reply_text}</div>
            {result.cards.map((c, idx) => (
              <div key={idx} className="kk-card" style={{ marginBottom: 10, padding: 14 }}>
                <span className="kk-pill kk-pill--ok">{c.type.toUpperCase()} CARD</span>
                <h3 style={{ marginTop: 8 }}>{c.name ?? c.title ?? c.product_name}</h3>
                {c.type === 'stock' || c.type === 'price' ? (
                  <div className="kk-muted" style={{ fontSize: 13 }}>
                    Stock: {c.stock_qty} · Rate: ₹{c.sale_price}
                  </div>
                ) : c.type === 'expiry' ? (
                  <div className="kk-muted" style={{ fontSize: 13 }}>
                    Batch {c.batch_no} · Expires {c.expiry_date} ({c.days_to_expiry}d) · {c.qty_on_hand} units
                  </div>
                ) : (
                  <div className="kk-muted" style={{ fontSize: 13 }}>
                    Udhaar ₹{c.udhaar_balance} / Limit ₹{c.credit_limit}
                  </div>
                )}
              </div>
            ))}
          </div>
        )}
      </div>
    </section>
  );
}
