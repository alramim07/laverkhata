import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { api, type OwnerSummary } from '../api/client'
import StoreReports from '../components/StoreReports'

interface StoreDashboardData {
  store?: { id: string; name: string; slug?: string }
  this_month?: {
    total_sales?: string | number
    net_profit?: string | number
    invoice_due?: string | number
    total_sell_return?: string | number
  }
  this_year?: {
    invoice_due?: string | number
    total_purchase?: string | number
    purchase_due?: string | number
    total_purchase_return?: string | number
    expense?: string | number
  }
  sales_last_30_days?: Array<{ label: string; total: number }>
  sales_current_year?: Array<{ label: string; total: number }>
  brand_sales_30_days?: Array<{ brand: string; total: number }>
  brand_sales_year?: Array<{ brand: string; total: number }>
  low_stock_alerts?: Array<{ id: string; name: string; sku?: string; stock: number }>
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
        let targetStoreId = localStorage.getItem('laverkhata.manager_store_id') || ''
        if (!targetStoreId) {
          const summary = await api<OwnerSummary>('/api/v1/owner/summary')
          const matched = summary.store_list.find((s) => s.slug === storeSlug)
          targetStoreId = matched?.id ?? ''
        }
        if (!targetStoreId) {
          setData({})
          return
        }
        const res = await api<StoreDashboardData>(
          `/api/v1/store/dashboard?store_id=${encodeURIComponent(targetStoreId)}`,
        )
        setData(res)
      } catch {
        setData({})
      } finally {
        setLoading(false)
      }
    })()
  }, [storeSlug])

  const isManager = localStorage.getItem('laverkhata.role') === 'manager'
  const month = data.this_month ?? {}
  const year = data.this_year ?? {}

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
            Store Dashboard
          </p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">
            {data.store?.name || storeSlug || 'Store Overview'}
          </h1>
        </div>
        {!isManager && (
          <Link
            to="/"
            className="inline-flex items-center rounded-xl border border-white/80 bg-white/75 px-4 py-2 text-sm font-semibold text-brand-deep hover:bg-white transition"
          >
            ← Back to Owner Dashboard
          </Link>
        )}
      </div>

      {loading ? (
        <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-8 text-center text-sm text-text-muted">
          Loading store dashboard…
        </div>
      ) : (
        <>
          {/* This Month */}
          <section className="space-y-3">
            <h2 className="text-sm font-semibold uppercase tracking-wider text-brand-deep">This Month</h2>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
              <MetricCard label="Total Sales" value={month.total_sales ?? '0.00'} />
              {/* Net Profit is shown to owner and manager alike. */}
              <MetricCard label="Net Profit" value={month.net_profit ?? '0.00'} />
              <MetricCard label="Invoice Due" value={month.invoice_due ?? '0.00'} />
              <MetricCard label="Total Sell Return" value={month.total_sell_return ?? '0.00'} />
            </div>
          </section>

          {/* This Year */}
          <section className="space-y-3">
            <h2 className="text-sm font-semibold uppercase tracking-wider text-brand-deep">This Year</h2>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
              <MetricCard label="Invoice Due" value={year.invoice_due ?? '0.00'} />
              <MetricCard label="Total Purchase" value={year.total_purchase ?? '0.00'} />
              <MetricCard label="Purchase Due" value={year.purchase_due ?? '0.00'} />
              <MetricCard label="Total Purchase Return" value={year.total_purchase_return ?? '0.00'} />
              <MetricCard label="Expense" value={year.expense ?? '0.00'} />
            </div>
          </section>

          <StoreReports data={data} />
        </>
      )}
    </div>
  )
}

function MetricCard({ label, value }: { label: string; value: string | number }) {
  return (
    <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-5 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
      <p className="text-xs font-medium text-text-muted">{label}</p>
      <p className="mt-2 text-2xl font-bold text-ink-dark">{value}</p>
    </div>
  )
}
