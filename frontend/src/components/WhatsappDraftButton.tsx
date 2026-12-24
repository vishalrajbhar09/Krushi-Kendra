import { useState } from 'react';
import { apiFetch, pushToast } from '../api/client';

interface WhatsappDraftButtonProps {
  billId?: string;
  initialText?: string;
  initialWaUrl?: string;
}

export function WhatsappDraftButton({ billId, initialText, initialWaUrl }: WhatsappDraftButtonProps) {
  const [loading, setLoading] = useState(false);

  const loadDraft = async (): Promise<{ text: string; wa_url: string } | null> => {
    if (initialText && initialWaUrl) {
      return { text: initialText, wa_url: initialWaUrl };
    }
    if (!billId) return null;
    setLoading(true);
    try {
      const draft = await apiFetch<{ text: string; wa_url: string }>(`/v1/bills/${billId}/whatsapp-draft`);
      return draft;
    } catch {
      return null;
    } finally {
      setLoading(false);
    }
  };

  const openDraft = async () => {
    const draft = await loadDraft();
    if (!draft) return;
    window.open(draft.wa_url, '_blank', 'noopener,noreferrer');
  };

  const copyDraft = async () => {
    const draft = await loadDraft();
    if (!draft) return;
    try {
      await navigator.clipboard.writeText(draft.text);
      pushToast('ok', 'Bill draft copied — paste in WhatsApp');
    } catch {
      pushToast('info', draft.text);
    }
  };

  return (
    <div style={{ display: 'flex', gap: 8 }}>
      <button type="button" className="kk-btn kk-btn--sm" onClick={() => void openDraft()} disabled={loading}>
        Open WhatsApp draft ↗
      </button>
      <button type="button" className="kk-btn kk-btn--sm" onClick={() => void copyDraft()} disabled={loading}>
        Copy bill text
      </button>
    </div>
  );
}
