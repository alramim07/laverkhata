import { useCallback, useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId, type OwnerSummary } from '../api/client'

type Period = 'daily' | 'monthly' | 'yearly'

interface SellReportRow {
  label: string
  store_name?: string | null
  invoices?: number
  total_sales?: string | number
  total_paid?: string | number
  total_due?: string | number
}

interface SellReportData {
  period?: string
  store_name?: string | null
  summary?: {
    total_invoices?: number
    total_sales?: string | number
    total_paid?: string | number
    total_due?: string | number
    total_discount?: string | number
  }
  rows?: SellReportRow[]
}

const PERIODS: { key: Period; label: string }[] = [
  { key: 'daily', label: 'Daily' },
  { key: 'monthly', label: 'Monthly' },
  { key: 'yearly', label: 'Yearly' },
]

function money(value: string | number | undefined | null): string {
  return (Number(value) || 0).toFixed(2)
}

function escapeHtml(value: string): string {
  return value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
}

function csvCell(value: string | number): string {
  const text = String(value)
  return /[",\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text
}

export default function SellReport() {
  const { storeSlug } = useParams<{ storeSlug?: string }>()
  const isOwnerView = !storeSlug
  const [stores, setStores] = useState<OwnerSummary['store_list']>([])
  const [storeId, setStoreId] = useState('all')
  const [period, setPeriod] = useState<Period>('daily')
  const [report, setReport] = useState<SellReportData | null>(null)
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [message, setMessage] = useState<string | null>(null)

  const load = useCallback(
    async (targetPeriod: Period, targetStoreId: string) => {
      try {
        setLoading(true)
        setMessage(null)
        const params = new URLSearchParams({ period: targetPeriod })
        if (targetStoreId && targetStoreId !== 'all') {
          params.set('store_id', targetStoreId)
        }
        const data = await api<{ data?: SellReportData } | SellReportData>(
          `/api/v1/sell-report?${params.toString()}`,
        )
        setReport('data' in data && data.data ? data.data : (data as SellReportData))
      } catch (err) {
        setReport(null)
        setMessage(err instanceof Error ? err.message : 'Could not load sell report.')
      } finally {
        setLoading(false)
      }
    },
    [],
  )

  useEffect(() => {
    void (async () => {
      if (storeSlug) {
        const targetId = await resolveStoreId(storeSlug).catch(() => '')
        setStoreId(targetId || 'all')
        await load('daily', targetId || 'all')
        return
      }
      try {
        const summary = await api<OwnerSummary>('/api/v1/owner/summary')
        setStores(summary.store_list)
      } catch {
        // store filter is optional
      }
      await load('daily', 'all')
    })()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [storeSlug])

  const rows = report?.rows ?? []
  const ROWS_PER_PAGE = 30
  const totalPages = Math.max(1, Math.ceil(rows.length / ROWS_PER_PAGE))
  const currentPage = Math.min(page, totalPages)
  const pagedRows = rows.slice((currentPage - 1) * ROWS_PER_PAGE, currentPage * ROWS_PER_PAGE)
  const showStoreColumn = isOwnerView && storeId === 'all'
  const selectedStoreName =
    report?.store_name ||
    (storeId === 'all' ? 'All Stores' : stores.find((s) => s.id === storeId)?.name || 'Store')
  const periodLabel = PERIODS.find((p) => p.key === period)?.label ?? period

  const totals = rows.reduce(
    (acc, row) => ({
      invoices: acc.invoices + (Number(row.invoices) || 0),
      sales: acc.sales + (Number(row.total_sales) || 0),
      paid: acc.paid + (Number(row.total_paid) || 0),
      due: acc.due + (Number(row.total_due) || 0),
    }),
    { invoices: 0, sales: 0, paid: 0, due: 0 },
  )

  function exportExcel() {
    const header = showStoreColumn
      ? ['Period', 'Store', 'Invoices', 'Total Sales', 'Paid', 'Due']
      : ['Period', 'Invoices', 'Total Sales', 'Paid', 'Due']
    const lines = [header.map(csvCell).join(',')]
    for (const row of rows) {
      const cells = showStoreColumn
        ? [row.label, row.store_name || '', row.invoices ?? 0, money(row.total_sales), money(row.total_paid), money(row.total_due)]
        : [row.label, row.invoices ?? 0, money(row.total_sales), money(row.total_paid), money(row.total_due)]
      lines.push(cells.map(csvCell).join(','))
    }
    const totalCells = showStoreColumn
      ? ['Total', '', totals.invoices, totals.sales.toFixed(2), totals.paid.toFixed(2), totals.due.toFixed(2)]
      : ['Total', totals.invoices, totals.sales.toFixed(2), totals.paid.toFixed(2), totals.due.toFixed(2)]
    lines.push(totalCells.map(csvCell).join(','))
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `sell-report-${period}-${selectedStoreName.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.csv`
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  }

  function exportPdf() {
    const printWindow = window.open('', '_blank')
    if (!printWindow) return
    const storeHeader = showStoreColumn ? '<th>Store</th>' : ''
    const bodyRows = rows
      .map(
        (row) => `<tr><td>${escapeHtml(row.label)}</td>${showStoreColumn ? `<td>${escapeHtml(row.store_name || '')}</td>` : ''}<td class="num">${row.invoices ?? 0}</td><td class="num">${money(row.total_sales)}</td><td class="num">${money(row.total_paid)}</td><td class="num">${money(row.total_due)}</td></tr>`,
      )
      .join('')
    printWindow.document.write(`<!DOCTYPE html>
<html><head><title>Sell Report</title><style>
body{font-family:Arial,sans-serif;color:#111;padding:24px}
h1{margin:0 0 4px;font-size:22px} p{margin:2px 0;color:#444;font-size:13px}
table{width:100%;border-collapse:collapse;margin-top:16px;font-size:13px}
th,td{border:1px solid #ccc;padding:8px;text-align:left} th{background:#f0f6fc}
.num{text-align:right} tfoot td{font-weight:bold;background:#f0f6fc}
.summary{margin-top:12px;font-size:14px}
</style></head><body>
<h1>Sell Report</h1>
<p>Store: ${escapeHtml(selectedStoreName)}</p>
<p>Period: ${escapeHtml(periodLabel)}</p>
<p>Date: ${escapeHtml(new Date().toLocaleString())}</p>
<p class="summary">Total Invoices: ${totals.invoices} &nbsp;|&nbsp; Total Sales: ${totals.sales.toFixed(2)} &nbsp;|&nbsp; Total Paid: ${totals.paid.toFixed(2)} &nbsp;|&nbsp; Total Due: ${totals.due.toFixed(2)}</p>
<table><thead><tr><th>Period</th>${storeHeader}<th class="num">Invoices</th><th class="num">Total Sales</th><th class="num">Paid</th><th class="num">Due</th></tr></thead>
<tbody>${bodyRows || `<tr><td colspan="${showStoreColumn ? 6 : 5}">No sales in this period.</td></tr>`}</tbody>
<tfoot><tr><td>Total</td>${showStoreColumn ? '<td></td>' : ''}<td class="num">${totals.invoices}</td><td class="num">${totals.sales.toFixed(2)}</td><td class="num">${totals.paid.toFixed(2)}</td><td class="num">${totals.due.toFixed(2)}</td></tr></tfoot></table>
</body></html>`)
    printWindow.document.close()
    printWindow.focus()
    printWindow.print()
  }

  // Summary cards are computed from the current rows so they always match
  // the visible report for the selected store/period.
  const cards = [
    { label: 'Total Invoices', value: String(totals.invoices) },
    { label: 'Total Sales', value: totals.sales.toFixed(2) },
    { label: 'Total Paid', value: totals.paid.toFixed(2) },
    { label: 'Total Due', value: totals.due.toFixed(2) },
  ]

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Reports</p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">Sell Report</h1>
          <p className="mt-1 text-sm text-text-muted">
            {isOwnerView
              ? 'Daily, monthly and yearly sales for each store, or all stores together.'
              : 'Daily, monthly and yearly sales for this store.'}
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-3">
          {isOwnerView && stores.length > 0 ? (
            <select
              value={storeId}
              onChange={(e) => {
                setStoreId(e.target.value)
                setPage(1)
                void load(period, e.target.value)
              }}
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
            >
              <option value="all">All Stores</option>
              {stores.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </select>
          ) : null}
          <button
            type="button"
            onClick={exportExcel}
            disabled={loading || rows.length === 0}
            className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-bold text-brand-deep shadow-sm transition hover:bg-white disabled:opacity-50"
          >
            Export Excel
          </button>
          <button
            type="button"
            onClick={exportPdf}
            disabled={loading || rows.length === 0}
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-4 py-2.5 text-sm font-bold text-white shadow-brand transition disabled:opacity-50"
          >
            Export PDF
          </button>
        </div>
      </div>

      <div className="flex gap-2">
        {PERIODS.map((p) => (
          <button
            key={p.key}
            type="button"
            onClick={() => {
              setPeriod(p.key)
              setPage(1)
              void load(p.key, storeId)
            }}
            className={`rounded-xl px-5 py-2.5 text-sm font-bold transition-all ${
              period === p.key
                ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                : 'border border-white/80 bg-white/70 text-ink-dark/80 hover:bg-white hover:text-brand-deep'
            }`}
          >
            {p.label}
          </button>
        ))}
      </div>

      {message ? (
        <div className="rounded-xl border border-brand-primary/30 bg-brand-primary/10 px-4 py-3 text-sm text-brand-deep">
          {message}
        </div>
      ) : null}

      <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        {cards.map((card) => (
          <section
            key={card.label}
            className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-5 shadow-[0_8px_32px_rgba(22,137,216,0.08)]"
          >
            <p className="text-xs font-bold uppercase tracking-wider text-text-muted">{card.label}</p>
            <p className="mt-2 text-2xl font-bold text-ink-dark">{loading ? '…' : card.value}</p>
          </section>
        ))}
      </div>

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
        <h2 className="text-lg font-semibold text-ink-dark">
          {periodLabel} Sales — {selectedStoreName}
        </h2>
        {loading ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading sell report…</p>
        ) : rows.length === 0 ? (
          <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
            <p className="text-base font-medium text-ink-dark">No sales in this period</p>
            <p className="mt-1 text-sm text-text-muted">Try another period or store.</p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="border-b border-silver-muted/60 text-text-muted">
                <tr>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Period</th>
                  {showStoreColumn ? <th className="pb-3 pr-4 font-medium text-ink-dark">Store</th> : null}
                  <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Invoices</th>
                  <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Total Sales</th>
                  <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Paid</th>
                  <th className="pb-3 text-right font-medium text-ink-dark">Due</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {pagedRows.map((row, index) => (
                  <tr key={`${row.label}-${row.store_name ?? ''}-${index}`} className="hover:bg-white/50 transition-colors">
                    <td className="py-3 pr-4 font-medium text-ink-dark">{row.label}</td>
                    {showStoreColumn ? <td className="py-3 pr-4 text-text-muted">{row.store_name || '—'}</td> : null}
                    <td className="py-3 pr-4 text-right font-semibold text-ink-dark">{row.invoices ?? 0}</td>
                    <td className="py-3 pr-4 text-right text-text-muted">{money(row.total_sales)}</td>
                    <td className="py-3 pr-4 text-right text-text-muted">{money(row.total_paid)}</td>
                    <td className="py-3 text-right font-semibold text-accent-coral">{money(row.total_due)}</td>
                  </tr>
                ))}
              </tbody>
              <tfoot className="border-t border-silver-muted/60">
                <tr className="font-bold text-ink-dark">
                  <td className="py-3 pr-4">Total</td>
                  {showStoreColumn ? <td className="py-3 pr-4" /> : null}
                  <td className="py-3 pr-4 text-right">{totals.invoices}</td>
                  <td className="py-3 pr-4 text-right">{totals.sales.toFixed(2)}</td>
                  <td className="py-3 pr-4 text-right">{totals.paid.toFixed(2)}</td>
                  <td className="py-3 text-right text-accent-coral">{totals.due.toFixed(2)}</td>
                </tr>
              </tfoot>
            </table>
            <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
              <p className="text-sm text-text-muted">
                Showing {(currentPage - 1) * ROWS_PER_PAGE + 1}–{Math.min(currentPage * ROWS_PER_PAGE, rows.length)} of {rows.length} rows
              </p>
              {totalPages > 1 ? (
                <div className="flex items-center gap-2">
                  <button type="button" disabled={currentPage <= 1} onClick={() => setPage(currentPage - 1)} className="rounded-xl border border-white/80 bg-white/80 px-4 py-2 text-sm font-bold text-brand-deep disabled:opacity-50">Previous</button>
                  {Array.from({ length: totalPages }, (_, i) => i + 1)
                    .filter((p) => p === 1 || p === totalPages || Math.abs(p - currentPage) <= 1)
                    .map((p, i, arr) => (
                      <span key={p} className="flex items-center gap-2">
                        {i > 0 && arr[i - 1] < p - 1 ? <span className="text-text-muted">…</span> : null}
                        <button type="button" onClick={() => setPage(p)} className={`rounded-xl px-3.5 py-2 text-sm font-bold ${p === currentPage ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand' : 'border border-white/80 bg-white/80 text-ink-dark'}`}>{p}</button>
                      </span>
                    ))}
                  <button type="button" disabled={currentPage >= totalPages} onClick={() => setPage(currentPage + 1)} className="rounded-xl border border-white/80 bg-white/80 px-4 py-2 text-sm font-bold text-brand-deep disabled:opacity-50">Next</button>
                </div>
              ) : null}
            </div>
          </div>
        )}
      </section>
    </div>
  )
}
