import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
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

  const [storeTitle, setStoreTitle] = useState<string>(() => {
    try {
      const raw = localStorage.getItem('laverkhata.settings')
      const parsed = raw ? (JSON.parse(raw) as { storeName?: string }) : {}
      return parsed.storeName?.trim() || 'Laverkhata'
    } catch {
      return 'Laverkhata'
    }
  })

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
    const syncTitle = () => {
      try {
        const raw = localStorage.getItem('laverkhata.settings')
        const parsed = raw ? (JSON.parse(raw) as { storeName?: string }) : {}
        setStoreTitle(parsed.storeName?.trim() || 'Laverkhata')
      } catch {
        setStoreTitle('Laverkhata')
      }
    }
    window.addEventListener('laverkhata:settings-updated', syncTitle)
    return () => window.removeEventListener('laverkhata:settings-updated', syncTitle)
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
    <div>
      <div className="mb-8 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Owner Dashboard</p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">{storeTitle}</h1>
          <p className="mt-1 text-text-muted max-w-2xl">
            Your shop, your stock, your sales — in one place.
          </p>
        </div>
        <button
          type="button"
          onClick={() => void handleAddStore()}
          className="inline-flex items-center justify-center rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white font-semibold px-5 py-3 text-sm shadow-brand hover:opacity-95 transition-all disabled:opacity-50"
        >
          <svg className="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 4v16m8-8H4" />
          </svg>
          Add Store
        </button>
      </div>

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

        <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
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
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Slug</th>
                    <th className="pb-3 font-medium text-ink-dark text-right">Dashboard</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted">
                  {summary.store_list.map((store) => (
                    <tr key={store.id} className="hover:bg-background-alt transition-colors">
                      <td className="py-3 pr-4 font-medium text-ink-dark">{store.name}</td>
                      <td className="py-3 pr-4 text-text-muted">{store.status}</td>
                      <td className="py-3 pr-4 text-text-muted">{store.manager_count}</td>
                      <td className="py-3 pr-4 text-text-muted">{store.slug}</td>
                      <td className="py-3 text-right">
                        <Link
                          to={`/${store.slug}/dashboard`}
                          className="inline-flex items-center rounded-lg bg-brand-primary/10 px-3 py-1.5 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20 transition"
                        >
                          Open Dashboard →
                        </Link>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>
      {showUpgrade ? (
        <UpgradeModal contactNumber={contactNumber} onClose={() => setShowUpgrade(false)} />
      ) : null}
    </div>
  )
}

function StatCard({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-5 shadow-[0_8px_32px_rgba(22,137,216,0.08)] transition-transform hover:-translate-y-0.5">
      <p className="text-sm font-medium text-text-muted">{label}</p>
      <p className="mt-3 text-3xl font-bold text-ink-dark">{value}</p>
    </div>
  )
}