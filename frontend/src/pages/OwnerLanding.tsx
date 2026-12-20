import { useEffect, useState } from 'react'
import { api, type ApiError, type OwnerSummary } from '../api/client'
import UpgradeModal from '../components/UpgradeModal'

const emptySummary: OwnerSummary = {
  stores: 0,
  stock_items: 0,
  brands: 0,
  today_sales: '0.0000',
  today_expenses: '0.0000',
  store_limit: 1,
  store_count: 0,
  store_list: [],
}

export default function OwnerLanding() {
  const [summary, setSummary] = useState<OwnerSummary>(emptySummary)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [contactNumber, setContactNumber] = useState<string | null>(null)
  const [showUpgrade, setShowUpgrade] = useState(false)

  async function loadSummary() {
    try {
      setLoading(true)
      const data = await api<OwnerSummary>('/api/v1/owner/summary')
      setSummary(data)
      setError(null)
    } catch (err) {
      const message = err instanceof Error ? err.message : 'Could not load the dashboard.'
      setError(message)
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    void loadSummary()
  }, [])

  async function handleAddStore() {
    const name = window.prompt('Store name')
    if (!name) return

    try {
      await api('/api/v1/stores', {
        method: 'POST',
        body: JSON.stringify({ name }),
      })
      await loadSummary()
    } catch (err) {
      const data = (err as Error & { data?: ApiError }).data
      if (data?.code === 'STORE_LIMIT_REACHED') {
        setContactNumber(data.contact_number ?? null)
        setShowUpgrade(true)
        return
      }
      setError(data?.message || 'Could not create the store.')
    }
  }

  return (
    <main className="min-h-screen bg-background px-4 py-8">
      <div className="mx-auto max-w-6xl">
        <header className="mb-8">
          <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
              <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Owner Dashboard</p>
              <h1 className="mt-2 text-3xl font-bold text-ink-dark flex items-center gap-2">
                <svg className="w-10 h-10 text-brand-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                </svg>
                Laverkhata
              </h1>
              <p className="mt-2 text-text-muted max-w-2xl">
                Your shop, your stock, your sales — in one place.
              </p>
            </div>
            <button
              type="button"
              onClick={() => void handleAddStore()}
              className="inline-flex items-center justify-center rounded-xl bg-brand-primary text-white font-semibold px-5 py-3 text-sm shadow-brand hover:bg-brand-deep active:bg-brand-deep/90 transition-all disabled:opacity-50"
            >
              <svg className="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 4v16m8-8H4" />
              </svg>
              Add Store
            </button>
          </div>
        </header>

        {error ? (
          <div className="mb-6 rounded-xl border border-accent-coral/30 bg-accent-coral/10 px-4 py-3 text-sm text-accent-coral" role="alert">
            {error}
          </div>
        ) : null}

        <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5 mb-8">
          <StatCard label="Stores" value={String(summary.stores)} />
          <StatCard label="Stock Items" value={String(summary.stock_items)} />
          <StatCard label="Brands" value={String(summary.brands)} />
          <StatCard label="Today's Sales" value={summary.today_sales} />
          <StatCard label="Today's Expenses" value={summary.today_expenses} />
        </section>

        <section className="rounded-2xl border border-silver-muted bg-surface-light p-6 shadow-card">
          <div className="flex items-center justify-between gap-4 mb-6">
            <div>
              <h2 className="text-xl font-semibold text-ink-dark">Stores</h2>
              <p className="mt-1 text-sm text-text-muted">
                {summary.store_count} of {summary.store_limit} store slots used.
              </p>
            </div>
            {loading ? <span className="text-sm text-text-muted">Loading…</span> : null}
          </div>

          {summary.store_list.length === 0 ? (
            <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-background-alt px-6 py-12 text-center">
              <p className="text-lg font-medium text-ink-dark">No store yet</p>
              <p className="mt-2 text-sm text-text-muted">
                Your summary starts at zero. Add your first store to begin.
              </p>
            </div>
          ) : (
            <div className="overflow-x-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="text-text-muted">
                  <tr>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Name</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Status</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Managers</th>
                    <th className="pb-3 font-medium text-ink-dark">Slug</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted">
                  {summary.store_list.map((store) => (
                    <tr key={store.id} className="hover:bg-background-alt transition-colors">
                      <td className="py-3 pr-4 font-medium text-ink-dark">{store.name}</td>
                      <td className="py-3 pr-4 text-text-muted">{store.status}</td>
                      <td className="py-3 pr-4 text-text-muted">{store.manager_count}</td>
                      <td className="py-3 text-text-muted">{store.slug}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
      </div>

      {showUpgrade ? (
        <UpgradeModal contactNumber={contactNumber} onClose={() => setShowUpgrade(false)} />
      ) : null}
    </main>
  )
}

function StatCard({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-2xl border border-silver-muted bg-surface-light p-5 shadow-card">
      <p className="text-sm text-text-muted">{label}</p>
      <p className="mt-3 text-3xl font-semibold text-ink-dark">{value}</p>
    </div>
  )
}