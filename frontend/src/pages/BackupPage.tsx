import React, { useCallback, useEffect, useState } from 'react';
import { apiFetch, getToken, pushToast } from '../api/client';

interface BackupStatus {
  last_backup_at: string | null;
  db_bytes: number;
  disk_limit_bytes: number;
}

export function BackupPage() {
  const [status, setStatus] = useState<BackupStatus | null>(null);
  const [passphrase, setPassphrase] = useState('');
  const [downloading, setDownloading] = useState(false);

  const loadStatus = useCallback(async () => {
    const res = await apiFetch<BackupStatus>('/v1/backup/status');
    setStatus(res);
  }, []);

  useEffect(() => {
    void loadStatus();
  }, [loadStatus]);

  const handleDownload = async (e: React.FormEvent) => {
    e.preventDefault();
    if (passphrase.length < 6) {
      pushToast('error', 'Passphrase must be at least 6 characters');
      return;
    }
    setDownloading(true);
    try {
      const res = await fetch('/v1/backup/export', {
        method: 'GET',
        headers: {
          Authorization: `Bearer ${getToken() ?? ''}`,
          'X-Backup-Passphrase': passphrase,
        },
      });
      if (!res.ok) {
        pushToast('error', 'Encrypted backup export failed');
        return;
      }
      const blob = await res.blob();
      const disp = res.headers.get('Content-Disposition') ?? '';
      const match = disp.match(/filename="([^"]+)"/);
      const filename = match ? match[1] : `krushi-kendra-${new Date().toISOString().slice(0, 10)}.kkbak`;

      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      a.click();
      URL.revokeObjectURL(url);

      pushToast('ok', 'Encrypted backup downloaded');
      void loadStatus();
    } finally {
      setDownloading(false);
    }
  };

  const usedMb = ((status?.db_bytes ?? 0) / (1024 * 1024)).toFixed(2);
  const pct = Math.min(100, Math.max(2, Math.round(((status?.db_bytes ?? 0) / (status?.disk_limit_bytes || 1)) * 100)));

  return (
    <section aria-label="Backup">
      <div className="kk-head">
        <div className="kk-eyebrow">DISASTER RECOVERY · MANUAL EXPORT</div>
        <h1>Backup</h1>
      </div>

      <form className="kk-card kk-card--paper" style={{ maxWidth: 760 }} onSubmit={(e) => void handleDownload(e)}>
        <div className="kk-display" style={{ fontSize: 28 }}>
          Export your shop, encrypted.
        </div>
        <p style={{ color: 'var(--kk-earth)', fontSize: 13, maxWidth: 580 }}>
          No cron or offsite agent on InfinityFree. Download an AES-256-GCM encrypted SQL dump daily and store it offsite. RPO = your last export; restore via phpMyAdmin (RTO ≤ 2 h).
        </p>
        <div style={{ display: 'flex', gap: 10, alignItems: 'flex-end', maxWidth: 480, flexWrap: 'wrap' }}>
          <div style={{ flex: 1, minWidth: 220 }}>
            <label htmlFor="bk-pass" style={{ display: 'block', fontSize: 12, fontWeight: 600, marginBottom: 6 }}>
              Backup passphrase
            </label>
            <input
              id="bk-pass"
              className="kk-input"
              type="password"
              value={passphrase}
              onChange={(e) => setPassphrase(e.target.value)}
              placeholder="Min 6 characters"
              minLength={6}
              required
            />
          </div>
          <button type="submit" className="kk-btn kk-btn--primary" disabled={downloading}>
            {downloading ? 'Encrypting…' : 'Download Encrypted Backup'}
          </button>
        </div>

        <div className="kk-eyebrow" style={{ marginTop: 18 }}>
          LAST EXPORT · {status?.last_backup_at ?? 'NEVER'} · {usedMb} MB / 5 GB DISK
        </div>
        <div className="bar-track" style={{ marginTop: 8 }}>
          <div className="bar-fill" style={{ width: `${pct}%` }} />
        </div>
      </form>
    </section>
  );
}
