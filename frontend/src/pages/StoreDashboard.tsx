import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import {
  Bar,
  BarChart,
  CartesianGrid,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from 'recharts'
import { api, type OwnerSummary } from '../api/client'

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
  sales_orders?: Array<{ id: string; invoice_no: string; customer: string; total: string | number; status: string }>
  pending_shipments?: Array<{ id: string; invoice_no: string; customer: string; status: string }>
}

function exportCsv(filename: string, headers: string[], rows: Array<Array<string | number>>) {
  const csv = [headers.join(','), ...rows.map((r) => r.map((v) => `"${String(v).replace(/"/g, '""')}"`).join(','))].join('\n')
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = filename
  link.click()
  URL.revokeObjectURL(url)
}

function ExportButtons({
  title,
  headers,
  rows,
}: {
  title: string
  headers: string[]
  rows: Array<Array<string | number>>
}) {
  return (
    <div className="flex flex-wrap gap-1.5">
      <button
        type="button"
        onClick={() => exportCsv(`${title.toLowerCase().replace(/\s+/g, '-')}.csv`, headers, rows)}
        className="rounded-lg border border-white/80 bg-white/80 px-2.5 py-1 text-xs font-semibold text-brand-deep hover:bg-white"
      >
        CSV
      </button>
      <button
        type="button"
        onClick={() => exportCsv(`${title.toLowerCase().replace(/\s+/g, '-')}.xls`, headers, rows)}
        className="rounded-lg border border-white/80 bg-white/80 px-2.5 py-1 text-xs font-semibold text-brand-deep hover:bg-white"
      >
        Excel
      </button>
      <button
        type="button"
        onClick={() => window.print()}
        className="rounded-lg border border-white/80 bg-white/80 px-2.5 py-1 text-xs font-semibold text-brand-deep hover:bg-white"
      >
        PDF
      </button>
      <button
        type="button"
        onClick={() => window.print()}
        className="rounded-lg border border-white/80 bg-white/80 px-2.5 py-1 text-xs font-semibold text-brand-deep hover:bg-white"
      >
        Print
      </button>
    </div>
  )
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

  const month = data.this_month ?? {}
  const year = data.this_year ?? {}

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
            1. Store Dashboard
          </p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">
            {data.store?.name || storeSlug || 'Store Overview'}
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
        <>
          {/* This Month */}
          <section className="space-y-3">
            <h2 className="text-sm font-semibold uppercase tracking-wider text-brand-deep">This Month</h2>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
              <MetricCard label="Total Sales" value={month.total_sales ?? '0.00'} />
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

          {/* 4 Charts */}
          <section className="grid gap-6 lg:grid-cols-2">
            <ChartCard title="Sales Last 30 Days" data={data.sales_last_30_days ?? []} dataKey="total" xKey="label" />
            <ChartCard title="Sales Current Financial Year" data={data.sales_current_year ?? []} dataKey="total" xKey="label" />
            <ChartCard title="Last 30 Days Sales Graph (Brand)" data={data.brand_sales_30_days ?? []} dataKey="total" xKey="brand" />
            <ChartCard title="Current Year Sales Chart (Brand)" data={data.brand_sales_year ?? []} dataKey="total" xKey="brand" />
          </section>

          {/* Product Stock Alert (Top 10) */}
          <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
              <h2 className="text-lg font-semibold text-ink-dark">Product Stock Alert (Top 10 Low Stock)</h2>
              <ExportButtons
                title="Product Stock Alert"
                headers={['Product', 'SKU', 'Stock']}
                rows={(data.low_stock_alerts ?? []).map((i) => [i.name, i.sku ?? '', i.stock])}
              />
            </div>
            {(data.low_stock_alerts ?? []).length === 0 ? (
              <p className="text-sm text-text-muted">No low stock alerts.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="min-w-full text-left text-sm">
                  <thead className="border-b border-silver-muted/60 text-text-muted">
                    <tr>
                      <th className="pb-2 pr-4">Product</th>
                      <th className="pb-2 pr-4">SKU</th>
                      <th className="pb-2">Stock</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-silver-muted/40">
                    {(data.low_stock_alerts ?? []).slice(0, 10).map((item) => (
                      <tr key={item.id}>
                        <td className="py-2.5 pr-4 font-medium text-ink-dark">{item.name}</td>
                        <td className="py-2.5 pr-4 text-text-muted">{item.sku || '—'}</td>
                        <td className="py-2.5 font-semibold text-accent-coral">{item.stock}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>

          {/* Sales Order & Pending Shipments */}
          <section className="grid gap-6 lg:grid-cols-2">
            <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-lg font-semibold text-ink-dark">Sales Order</h2>
                <ExportButtons
                  title="Sales Order"
                  headers={['Invoice', 'Customer', 'Total', 'Status']}
                  rows={(data.sales_orders ?? []).map((o) => [o.invoice_no, o.customer, o.total, o.status])}
                />
              </div>
              {(data.sales_orders ?? []).length === 0 ? (
                <p className="text-sm text-text-muted">No sales orders yet.</p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="min-w-full text-left text-sm">
                    <thead className="border-b border-silver-muted/60 text-text-muted">
                      <tr>
                        <th className="pb-2 pr-3">Invoice</th>
                        <th className="pb-2 pr-3">Customer</th>
                        <th className="pb-2 pr-3">Total</th>
                        <th className="pb-2">Status</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-silver-muted/40">
                      {(data.sales_orders ?? []).map((o) => (
                        <tr key={o.id}>
                          <td className="py-2 pr-3 font-medium text-ink-dark">{o.invoice_no}</td>
                          <td className="py-2 pr-3 text-text-muted">{o.customer}</td>
                          <td className="py-2 pr-3 text-ink-dark">{o.total}</td>
                          <td className="py-2 text-text-muted">{o.status}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>

            <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="text-lg font-semibold text-ink-dark">Pending Shipments</h2>
                <ExportButtons
                  title="Pending Shipments"
                  headers={['Invoice', 'Customer', 'Status']}
                  rows={(data.pending_shipments ?? []).map((s) => [s.invoice_no, s.customer, s.status])}
                />
              </div>
              {(data.pending_shipments ?? []).length === 0 ? (
                <p className="text-sm text-text-muted">No pending shipments.</p>
              ) : (
                <div className="overflow-x-auto">
                  <table className="min-w-full text-left text-sm">
                    <thead className="border-b border-silver-muted/60 text-text-muted">
                      <tr>
                        <th className="pb-2 pr-3">Invoice</th>
                        <th className="pb-2 pr-3">Customer</th>
                        <th className="pb-2">Status</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-silver-muted/40">
                      {(data.pending_shipments ?? []).map((s) => (
                        <tr key={s.id}>
                          <td className="py-2 pr-3 font-medium text-ink-dark">{s.invoice_no}</td>
                          <td className="py-2 pr-3 text-text-muted">{s.customer}</td>
                          <td className="py-2 text-text-muted">{s.status}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          </section>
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

function ChartCard({
  title,
  data,
  dataKey,
  xKey,
}: {
  title: string
  data: Array<Record<string, string | number>>
  dataKey: string
  xKey: string
}) {
  return (
    <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
      <h3 className="text-base font-semibold text-ink-dark mb-4">{title}</h3>
      {data.length === 0 ? (
        <div className="flex h-48 items-center justify-center text-sm text-text-muted">
          No chart data available yet.
        </div>
      ) : (
        <div className="h-56 w-full">
          <ResponsiveContainer width="100%" height="100%">
            <BarChart data={data}>
              <CartesianGrid strokeDasharray="3 3" stroke="#C8D0D8" opacity={0.4} />
              <XAxis dataKey={xKey} tick={{ fontSize: 11, fill: '#64748B' }} />
              <YAxis tick={{ fontSize: 11, fill: '#64748B' }} />
              <Tooltip />
              <Bar dataKey={dataKey} fill="#1689D8" radius={[6, 6, 0, 0]} />
            </BarChart>
          </ResponsiveContainer>
        </div>
      )}
    </div>
  )
}
