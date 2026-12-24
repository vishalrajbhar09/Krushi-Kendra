import { useState } from 'react';

export function FuturePage() {
  const [responseJson, setResponseJson] = useState<string>('');
  const [loading, setLoading] = useState(false);

  const probeStub = async () => {
    setLoading(true);
    try {
      const res = await fetch('/api/orders/pool', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ region: 'Western India', distributor_id: 'dist_1', lines: [] }),
      });
      const data = await res.json();
      setResponseJson(JSON.stringify({ http_status: res.status, ...data }, null, 2));
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="kk-stack">
      <div className="kk-head">
        <div className="kk-eyebrow">DEFERRED PHASE 2 CAPABILITIES</div>
        <h1 style={{ margin: '4px 0 0' }}>Future Roadmap &amp; Contract Stubs</h1>
      </div>

      <section className="kk-card kk-stack">
        <div className="kk-row">
          <div>
            <div className="kk-eyebrow">CENTRAL ORDER POOLING</div>
            <h2 style={{ margin: '2px 0 0', fontSize: 18 }}>Collective Bulk PO Aggregation</h2>
          </div>
          <span className="kk-pill kk-pill--warn">501 · not_implemented</span>
        </div>

        <p className="kk-muted" style={{ margin: 0 }}>
          Coordinated multi-shop purchase pooling and depot dispatch allocation remain deliberately
          deferred from this ₹0 demo release. The documented <code>POST /api/orders/pool</code> endpoint
          returns HTTP 501 with its frozen JSON contract.
        </p>

        <div>
          <button
            type="button"
            className="kk-btn"
            onClick={() => void probeStub()}
            disabled={loading}
          >
            {loading ? 'Calling endpoint…' : 'Test 501 Contract'}
          </button>
        </div>

        {responseJson && (
          <pre
            className="kk-mono"
            style={{
              background: 'var(--kk-surface-subtle)',
              padding: 14,
              borderRadius: 10,
              fontSize: 12,
              overflowX: 'auto',
            }}
          >
            {responseJson}
          </pre>
        )}
      </section>
    </div>
  );
}
