import { useCallback, useEffect, useState } from 'react';
import { apiFetch, pushToast } from '../api/client';

interface AutomationSetting {
  key: string;
  enabled: boolean;
  locked: boolean;
  mode: string;
}

interface OutboxRow {
  event_id: number;
  event_type: string;
  status: string;
  attempts: number;
  payload: Record<string, unknown>;
  created_at: string;
}

const META: Record<string, { title: string; desc: string }> = {
  daily_closing_summary: {
    title: 'Daily Closing Summary',
    desc: 'Generated on request after counter activity · wa.me draft',
  },
  udhaar_reminders: {
    title: 'Auto Udhaar Reminders',
    desc: 'Consent-gated (consent_whatsapp = 1) farmers only',
  },
  expiry_fefo_guard: {
    title: 'Expiry / FEFO Guard',
    desc: 'Always active in billing transactions — cannot be disabled',
  },
  low_stock_draft_po: {
    title: 'Low-Stock Draft POs',
    desc: 'Creates status=draft only; never auto-submits',
  },
  crop_season_campaigns: {
    title: 'Crop-Season Campaigns',
    desc: 'Opted-in farmers matching crop tags only',
  },
};

export function AutomationsPage() {
  const [settings, setSettings] = useState<AutomationSetting[]>([]);
  const [outbox, setOutbox] = useState<OutboxRow[]>([]);
  const [lastRunSummary, setLastRunSummary] = useState<string>('');
  const [running, setRunning] = useState(false);

  const loadAll = useCallback(async () => {
    const [autoRes, outRes] = await Promise.all([
      apiFetch<{ settings: AutomationSetting[] }>('/v1/automations'),
      apiFetch<{ outbox: OutboxRow[] }>('/v1/outbox'),
    ]);
    setSettings(autoRes.settings);
    setOutbox(outRes.outbox);
  }, []);

  useEffect(() => {
    void loadAll();
  }, [loadAll]);

  const handleToggle = async (s: AutomationSetting) => {
    if (s.locked) return;
    await apiFetch(`/v1/automations/${s.key}`, {
      method: 'PATCH',
      body: { enabled: !s.enabled },
    });
    void loadAll();
  };

  const handleRunNow = async () => {
    setRunning(true);
    try {
      const res = await apiFetch<{ drained_jobs: number; closing_summary?: { text: string } }>('/v1/automations/run', {
        method: 'POST',
        body: {},
      });
      setLastRunSummary(res.closing_summary?.text ?? `Generated on request (${res.drained_jobs} drained)`);
      pushToast('ok', 'Generated on request');
      void loadAll();
    } finally {
      setRunning(false);
    }
  };

  return (
    <section aria-label="Automations">
      <div className="kk-head kk-row" style={{ flexWrap: 'wrap' }}>
        <div>
          <div className="kk-eyebrow">LAZY / ON REQUEST · NO CRON ON INFINITYFREE</div>
          <h1>Automations &amp; WhatsApp Drafts</h1>
        </div>
        <button type="button" className="kk-btn kk-btn--primary" onClick={() => void handleRunNow()} disabled={running}>
          {running ? 'Running…' : 'Run Lazy Drain Now'}
        </button>
      </div>

      <div className="kk-banner kk-banner--info" style={{ marginBottom: 18 }}>
        <b>Request-triggered drain.</b>
        <span>
          Drafts are generated when you open the app (≤10 items / ≤2 s, throttled ≥60 s). Owner taps Send in WhatsApp — nothing is marked &quot;sent&quot; automatically.
        </span>
      </div>

      {lastRunSummary && (
        <div className="kk-card kk-card--paper" style={{ marginBottom: 18 }}>
          <div className="kk-eyebrow">GENERATED ON REQUEST</div>
          <div style={{ marginTop: 6, fontSize: 13 }}>{lastRunSummary}</div>
        </div>
      )}

      <div className="kk-card">
        {settings.map((s) => {
          const m = META[s.key] ?? { title: s.key, desc: s.mode };
          return (
            <div className="automation" key={s.key}>
              <div>
                <div style={{ display: 'flex', gap: 8, alignItems: 'center' }}>
                  <b>{m.title}</b>
                  <span className="kk-pill kk-pill--info">{s.mode}</span>
                </div>
                <div className="kk-muted" style={{ fontSize: 12, marginTop: 4 }}>
                  {m.desc}
                </div>
              </div>
              <button
                type="button"
                aria-label={`Toggle ${m.title}`}
                className={`toggle ${s.enabled ? 'on' : ''}`}
                disabled={s.locked}
                onClick={() => void handleToggle(s)}
              />
            </div>
          );
        })}
      </div>

      <div className="kk-card" style={{ marginTop: 20 }}>
        <div className="kk-eyebrow">OUTBOX &amp; DLQ</div>
        <table className="kk-table" style={{ marginTop: 10 }}>
          <thead>
            <tr>
              <th>Event</th>
              <th>Status</th>
              <th className="num">Attempts</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
            {outbox.map((ev) => {
              const waUrl = typeof ev.payload.wa_url === 'string' ? ev.payload.wa_url : null;
              const text = typeof ev.payload.text === 'string' ? ev.payload.text : JSON.stringify(ev.payload);
              return (
                <tr key={ev.event_id}>
                  <td>{ev.event_type}</td>
                  <td>
                    <span className={`kk-pill ${ev.status === 'dlq' ? 'kk-pill--warn' : 'kk-pill--info'}`}>
                      {ev.status}
                    </span>
                  </td>
                  <td className="num">{ev.attempts}</td>
                  <td>
                    {waUrl ? (
                      <a className="kk-btn kk-btn--sm" href={waUrl} target="_blank" rel="noreferrer">
                        Open wa.me draft ↗
                      </a>
                    ) : (
                      <button
                        type="button"
                        className="kk-btn kk-btn--sm"
                        onClick={() => {
                          void navigator.clipboard?.writeText(text);
                          pushToast('ok', 'Draft text copied');
                        }}
                      >
                        Copy text
                      </button>
                    )}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </section>
  );
}
