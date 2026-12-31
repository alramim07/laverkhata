import { useEffect, useState } from 'react'
import {
  Bar,
  BarChart,
  Cell,
  CartesianGrid,
  ResponsiveContainer,
  Tooltip,
  XAxis,
  YAxis,
} from 'recharts'
import { api } from '../api/client'

export interface StoreReportData {
  sales_last_30_days?: Array<{ label: string; total: number }>
  sales_current_year?: Array<{ label: string; total: number }>
  brand_sales_30_days?: Array<{ brand: string; total: number }>
  brand_sales_year?: Array<{ brand: string; total: number }>
  low_stock_alerts?: Array<{ id: string; name: string; sku?: string | null; stock: number }>
}

// One distinct, professional color per bar. Time charts cycle the
// palette by position. Brand colors are assigned from the union of
// both brand charts (first-appearance order), so every brand gets a
// different color — no hash collisions — and the same brand keeps
// the same color in both charts. Colors only repeat once there are
// more brands than palette entries.
const BAR_COLORS = [
  '#1689D8', '#14B8A6', '#F59E0B', '#8B5CF6', '#EC4899', '#22C55E',
  '#F97316', '#06B6D4', '#6366F1', '#84CC16', '#E11D48', '#0EA5E9',
]

function brandColorMap(
  ...datasets: Array<Array<{ brand: string }> | undefined>
): Record<string, string> {
  const colors: Record<string, string> = {}
  let next = 0
  for (const dataset of datasets) {
    for (const row of dataset ?? []) {
      const brand = String(row.brand ?? '').trim()
      if (!brand || brand in colors) continue
      colors[brand] = BAR_COLORS[next % BAR_COLORS.length]
      next += 1
    }
  }
  return colors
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

function ChartCard({
  title,
  data,
  dataKey,
  xKey,
  brandColors,
}: {
  title: string
  data: Array<Record<string, string | number>>
  dataKey: string
  xKey: string
  brandColors?: Record<string, string>
}) {
  const hasData = data.some((row) => Number(row[dataKey]) > 0)
  return (
    <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
      <h3 className="text-base font-semibold text-ink-dark mb-4">{title}</h3>
      {data.length === 0 || !hasData ? (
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
              <Tooltip cursor={{ fill: 'rgba(22,137,216,0.08)' }} />
              <Bar dataKey={dataKey} radius={[6, 6, 0, 0]}>
                {data.map((row, index) => (
                  <Cell
                    key={`${String(row[xKey])}-${index}`}
                    fill={
                      brandColors?.[String(row[xKey] ?? '').trim()]
                      ?? BAR_COLORS[index % BAR_COLORS.length]
                    }
                  />
                ))}
              </Bar>
            </BarChart>
          </ResponsiveContainer>
        </div>
      )}
    </div>
  )
}

/**
 * Sales charts + low-stock report for one store. Used on the store
 * dashboard and in the owner dashboard report section (store dropdown).
 * Pass `data` if the parent already fetched it, otherwise it fetches
 * by storeId itself.
 */
export default function StoreReports({
  storeId,
  data: providedData,
}: {
  storeId?: string
  data?: StoreReportData
}) {
  const [fetched, setFetched] = useState<StoreReportData>({})
  const [loading, setLoading] = useState(false)

  useEffect(() => {
    if (providedData || !storeId) return
    let cancelled = false
    void (async () => {
      try {
        setLoading(true)
        const res = await api<StoreReportData>(
          `/api/v1/store/dashboard?store_id=${encodeURIComponent(storeId)}`,
        )
        if (!cancelled) setFetched(res)
      } catch {
        if (!cancelled) setFetched({})
      } finally {
        if (!cancelled) setLoading(false)
      }
    })()
    return () => {
      cancelled = true
    }
  }, [storeId, providedData])

  const data = providedData ?? fetched
  const brandColors = brandColorMap(data.brand_sales_30_days, data.brand_sales_year)

  return (
    <div className={`space-y-6 transition-opacity ${loading ? 'opacity-60' : ''}`}>
      <section className="grid gap-6 lg:grid-cols-2">
        <ChartCard title="Sales Last 30 Days" data={data.sales_last_30_days ?? []} dataKey="total" xKey="label" />
        <ChartCard title="Sales Current Financial Year" data={data.sales_current_year ?? []} dataKey="total" xKey="label" />
        <ChartCard title="Last 30 Days Sales Graph (Brand)" data={data.brand_sales_30_days ?? []} dataKey="total" xKey="brand" brandColors={brandColors} />
        <ChartCard title="Current Year Sales Chart (Brand)" data={data.brand_sales_year ?? []} dataKey="total" xKey="brand" brandColors={brandColors} />
      </section>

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
    </div>
  )
}
