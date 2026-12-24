import { useI18n } from '../i18n';
import type { ScreenId } from './NotificationBell';

interface TourStep {
  title: string;
  body: string;
  screen: ScreenId;
}

const TOUR_STEPS: TourStep[] = [
  {
    title: '1. Shop Navigation',
    body: 'Switch between Dashboard, POS Billing, Inventory, Farmers & Udhaar, Purchase & GRN, Reports, Automations, Voice Enquiry, Mini-Store, and Backup.',
    screen: 'dashboard',
  },
  {
    title: '2. POS Billing & F2/F9 Shortcuts',
    body: 'Press F2 to focus barcode/search, pick categories, and press F9 to save and print A4 GST or 80 mm thermal bills.',
    screen: 'pos',
  },
  {
    title: '3. FEFO Batch & Expiry Guard',
    body: 'Unexpired batches expiring within 45 days are prioritized first (FEFO). Expired batches are blocked automatically.',
    screen: 'inventory',
  },
  {
    title: '4. Split Payments & Offline Safe',
    body: 'Combine Cash, UPI Ref, Card, and Udhaar. When offline, Cash/UPI bills queue safely with client_bill_id and replay once on reconnect.',
    screen: 'pos',
  },
  {
    title: '5. Farmer Udhaar & Credit Hold',
    body: 'Owner-set credit limits block over-limit bills with 409 Credit Hold. Record Cash/UPI repayments and open consent-gated WhatsApp drafts.',
    screen: 'farmers',
  },
  {
    title: '6. Live Shop Alerts',
    body: 'Click the Notification Bell anytime to inspect expired batches, ≤45d near-expiry stock, Credit Hold farmers, and Mini-Store orders.',
    screen: 'dashboard',
  },
  {
    title: '7. Reports & Encrypted Backup',
    body: 'Track net sales, gross margin, expenses, operating profit, and export daily AES-256-GCM encrypted SQL backups.',
    screen: 'reports',
  },
];

interface GuideTourProps {
  open: boolean;
  step: number;
  onStepChange: (next: number) => void;
  onNavigate: (screen: ScreenId) => void;
  onClose: () => void;
}

export function GuideTour({ open, step, onStepChange, onNavigate, onClose }: GuideTourProps) {
  const { t } = useI18n();

  if (!open) return null;

  const current = TOUR_STEPS[step] ?? TOUR_STEPS[0];
  const isLast = step >= TOUR_STEPS.length - 1;

  const goStep = (idx: number) => {
    onStepChange(idx);
    onNavigate(TOUR_STEPS[idx].screen);
  };

  const finish = () => {
    localStorage.setItem('kk_tour_done', '1');
    onClose();
  };

  return (
    <div className="kk-tour-box kk-no-print" role="dialog" aria-label={t('tour.eyebrow')}>
      <div className="kk-row">
        <span className="kk-eyebrow">
          {t('tour.eyebrow')} · {step + 1}/{TOUR_STEPS.length}
        </span>
        <button type="button" className="kk-btn kk-btn--sm" onClick={finish}>
          {t('tour.skip')}
        </button>
      </div>
      <h3 style={{ marginTop: 8, color: 'var(--kk-olive)' }}>{current.title}</h3>
      <p style={{ fontSize: 13, color: 'var(--kk-earth)', margin: '8px 0 14px' }}>{current.body}</p>
      <div className="kk-row">
        <button
          type="button"
          className="kk-btn kk-btn--sm"
          disabled={step === 0}
          onClick={() => goStep(Math.max(0, step - 1))}
        >
          {t('tour.prev')}
        </button>
        {isLast ? (
          <button type="button" className="kk-btn kk-btn--sm kk-btn--primary" onClick={finish}>
            {t('tour.done')}
          </button>
        ) : (
          <button type="button" className="kk-btn kk-btn--sm kk-btn--primary" onClick={() => goStep(step + 1)}>
            {t('tour.next')}
          </button>
        )}
      </div>
    </div>
  );
}
