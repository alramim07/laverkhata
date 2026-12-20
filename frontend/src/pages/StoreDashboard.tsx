import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { api, type OwnerSummary } from '../api/client'

interface StoreDashboardData {
  store?: { id: string; name: string; slug?: string }
  today_sales?: string | number
  month_sales?: string | number
  net_profit?: string | number
  invoice_due?: string | number
  stock_count?: number
  low_stock_count?: number
}

export default function StoreDashboard() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [data, setData] = useState<StoreDashboardData>({})
  const [loading, setLoading] = useState(true)

  useEffect(() => {
    if (!storeSlug) return
    void (async () => {
      try {
        setLoading(true)
        const summary = await api<OwnerSummary>('/api/v1/owner/summary')
        const matched = summary.store_list.find((s) => s.slug === storeSlug)
        if (!matched) {
          setData({})
          return
        }
        const res = await api<StoreDashboardData>(
          `/api/v1/store/dashboard?store_id=${encodeURIComponent(matched.id)}`,
        )
        setData(res)
      } catch {
        setData({})
      } finally {
        setLoading(false)
      }
    })()
  }, [storeSlug])

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
            Store Dashboard
          </p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">
            {data.store?.name || 'Store Overview'}
          </h1>
        </div>
        <Link
          to="/"
          className="inline-flex items-center rounded-xl border border-white/80 bg-white/75 px-4 py-2 text-sm font-semibold text-brand-deep hover:bg-white transition"
        >
          ← Back to Owner Dashboard
        </Link>
      </div>

      {loading ? (
        <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-8 text-center text-sm text-text-muted">
          Loading store dashboard…
        </div>
      ) : (
        <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
          <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-5 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
            <p className="text-sm font-medium text-text-muted">Today's Sales</p>
            <p className="mt-3 text-3xl font-bold text-ink-dark">{data.today_sales ?? '0.00'}</p>
          </div>
          <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-5 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
            <p className="text-sm font-medium text-text-muted">This Month Sales</p>
            <p className="mt-3 text-3xl font-bold text-ink-dark">{data.month_sales ?? '0.00'}</p>
          </div>
          <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-5 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
            <p className="text-sm font-medium text-text-muted">Stock Items</p>
            <p className="mt-3 text-3xl font-bold text-ink-dark">{data.stock_count ?? 0}</p>
          </div>
          <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-5 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
            <p className="text-sm font-medium text-text-muted">Low Stock Alerts</p>
            <p className="mt-3 text-3xl font-bold text-accent-coral">{data.low_stock_count ?? 0}</p>
          </div>
        </section>
      )}
    </div>
  )
}
