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
    <main className="min-h-screen bg-navy px-4 py-8 text-white sm:px-6 lg:px-8">
      <div className="mx-auto max-w-6xl">
        <header className="flex flex-col gap-4 rounded-3xl border border-white/10 bg-white/5 p-6 backdrop-blur-xl sm:flex-row sm:items-end sm:justify-between">
          <div>
            <p className="text-xs font-semibold uppercase tracking-[0.25em] text-accent">Owner dashboard</p>
            <h1 className="mt-2 text-4xl font-semibold">Laverkhata</h1>
            <p className="mt-2 max-w-2xl text-sm text-white/70">
              Your shop, your stock, your sales — in one place.
            </p>
          </div>
          <button
            type="button"
            onClick={() => void handleAddStore()}
            className="inline-flex items-center justify-center rounded-xl bg-primary px-5 py-3 text-sm font-semibold text-white shadow-lg shadow-primary/20 transition hover:bg-primary/90"
          >
            Add Store
          </button>
        </header>

        {error ? (
          <div className="mt-6 rounded-2xl border border-red-400/30 bg-red-500/10 px-4 py-3 text-sm text-red-100">
            {error}
          </div>
        ) : null}

        <section className="mt-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
          <StatCard label="Stores" value={String(summary.stores)} />
          <StatCard label="Stock items" value={String(summary.stock_items)} />
          <StatCard label="Brands" value={String(summary.brands)} />
          <StatCard label="Today's sales" value={summary.today_sales} />
          <StatCard label="Today's expenses" value={summary.today_expenses} />
        </section>

        <section className="mt-8 rounded-3xl border border-white/10 bg-white/5 p-6 backdrop-blur-xl">
          <div className="flex items-center justify-between gap-4">
            <div>
              <h2 className="text-xl font-semibold">Stores</h2>
              <p className="mt-1 text-sm text-white/60">
                {summary.store_count} of {summary.store_limit} store slots used.
              </p>
            </div>
            {loading ? <span className="text-sm text-white/50">Loading…</span> : null}
          </div>

          {summary.store_list.length === 0 ? (
            <div className="mt-6 rounded-2xl border border-dashed border-white/15 bg-navy/40 px-6 py-10 text-center">
              <p className="text-lg font-medium">No store yet</p>
              <p className="mt-2 text-sm text-white/60">
                Your summary starts at zero. Add your first store to begin.
              </p>
            </div>
          ) : (
            <div className="mt-6 overflow-x-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="text-white/50">
                  <tr>
                    <th className="pb-3 pr-4 font-medium">Name</th>
                    <th className="pb-3 pr-4 font-medium">Status</th>
                    <th className="pb-3 pr-4 font-medium">Managers</th>
                    <th className="pb-3 font-medium">Slug</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-white/10">
                  {summary.store_list.map((store) => (
                    <tr key={store.id}>
                      <td className="py-3 pr-4 font-medium text-white">{store.name}</td>
                      <td className="py-3 pr-4 text-white/70">{store.status}</td>
                      <td className="py-3 pr-4 text-white/70">{store.manager_count}</td>
                      <td className="py-3 text-white/50">{store.slug}</td>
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
    <div className="rounded-2xl border border-white/10 bg-white/5 p-5 backdrop-blur-xl">
      <p className="text-sm text-white/60">{label}</p>
      <p className="mt-3 text-3xl font-semibold text-white">{value}</p>
    </div>
  )
}
