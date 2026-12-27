import { useCallback, useEffect, useState } from 'react'
import { api } from '../api/client'

type Period = 'daily' | 'monthly' | 'yearly'

interface SupplierReportRow {
  label: string
  supplier_name?: string | null
  invoices?: number
  total_products?: number
  invoice_amount?: string | number
  paid_amount?: string | number
  due_amount?: string | number
}

interface SupplierReportData {
  period?: string
  supplier_name?: string | null
  summary?: {
    invoices?: number
    total_products?: number
    invoice_amount?: string | number
    paid_amount?: string | number
    due_amount?: string | number
  }
  rows?: SupplierReportRow[]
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

export default function SupplierReport() {
  const [suppliers, setSuppliers] = useState<string[]>([])
  const [supplier, setSupplier] = useState('all')
  const [period, setPeriod] = useState<Period>('daily')
  const [report, setReport] = useState<SupplierReportData | null>(null)
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [message, setMessage] = useState<string | null>(null)

  const load = useCallback(async (targetPeriod: Period, targetSupplier: string) => {
    try {
      setLoading(true)
      setMessage(null)
      const params = new URLSearchParams({ period: targetPeriod })
      if (targetSupplier && targetSupplier !== 'all') {
        params.set('supplier', targetSupplier)
      }
      const data = await api<{ data?: SupplierReportData } | SupplierReportData>(
        `/api/v1/supplier-report?${params.toString()}`,
      )
      setReport('data' in data && data.data ? data.data : (data as SupplierReportData))
    } catch (err) {
      setReport(null)
      setMessage(err instanceof Error ? err.message : 'Could not load supplier report.')
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    void (async () => {
      try {
        const res = await api<{ data?: { name: string }[] } | { name: string }[]>('/api/v1/suppliers')
        const list = Array.isArray(res) ? res : (res.data ?? [])
        setSuppliers([...new Set(list.map((s) => s.name).filter(Boolean))].sort((a, b) => a.localeCompare(b)))
      } catch {
        // supplier filter is optional
      }
      await load('daily', 'all')
    })()
  }, [load])

  const rows = report?.rows ?? []
  const ROWS_PER_PAGE = 25
  const totalPages = Math.max(1, Math.ceil(rows.length / ROWS_PER_PAGE))
  const currentPage = Math.min(page, totalPages)
  const pagedRows = rows.slice((currentPage - 1) * ROWS_PER_PAGE, currentPage * ROWS_PER_PAGE)
  const showSupplierColumn = supplier === 'all'
  const selectedSupplierName = supplier === 'all' ? 'All Suppliers' : supplier
  const periodLabel = PERIODS.find((p) => p.key === period)?.label ?? period

  // Summary cards are computed from the current rows so they always match
  // the visible report for the selected supplier/period.
  const totals = rows.reduce(
    (acc, row) => ({
      invoices: acc.invoices + (Number(row.invoices) || 0),
      products: acc.products + (Number(row.total_products) || 0),
      invoiceAmount: acc.invoiceAmount + (Number(row.invoice_amount) || 0),
      paid: acc.paid + (Number(row.paid_amount) || 0),
      due: acc.due + (Number(row.due_amount) || 0),
    }),
    { invoices: 0, products: 0, invoiceAmount: 0, paid: 0, due: 0 },
  )

  function exportExcel() {
    const header = showSupplierColumn
      ? ['Period', 'Supplier', 'Invoices', 'Products', 'Invoice Amount', 'Paid', 'Due']
      : ['Period', 'Invoices', 'Products', 'Invoice Amount', 'Paid', 'Due']
    const lines = [header.map(csvCell).join(',')]
    for (const row of rows) {
      const cells = showSupplierColumn
        ? [row.label, row.supplier_name || '', row.invoices ?? 0, row.total_products ?? 0, money(row.invoice_amount), money(row.paid_amount), money(row.due_amount)]
        : [row.label, row.invoices ?? 0, row.total_products ?? 0, money(row.invoice_amount), money(row.paid_amount), money(row.due_amount)]
      lines.push(cells.map(csvCell).join(','))
    }
    const totalCells = showSupplierColumn
      ? ['Total', '', totals.invoices, totals.products, totals.invoiceAmount.toFixed(2), totals.paid.toFixed(2), totals.due.toFixed(2)]
      : ['Total', totals.invoices, totals.products, totals.invoiceAmount.toFixed(2), totals.paid.toFixed(2), totals.due.toFixed(2)]
    lines.push(totalCells.map(csvCell).join(','))
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `supplier-report-${period}-${selectedSupplierName.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.csv`
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  }

  function exportPdf() {
    const printWindow = window.open('', '_blank')
    if (!printWindow) return
    const supplierHeader = showSupplierColumn ? '<th>Supplier</th>' : ''
    const bodyRows = rows
      .map(
        (row) => `<tr><td>${escapeHtml(row.label)}</td>${showSupplierColumn ? `<td>${escapeHtml(row.supplier_name || '')}</td>` : ''}<td class="num">${row.invoices ?? 0}</td><td class="num">${row.total_products ?? 0}</td><td class="num">${money(row.invoice_amount)}</td><td class="num">${money(row.paid_amount)}</td><td class="num">${money(row.due_amount)}</td></tr>`,
      )
      .join('')
    printWindow.document.write(`<!DOCTYPE html>
<html><head><title>Supplier Report</title><style>
body{font-family:Arial,sans-serif;color:#111;padding:24px}
h1{margin:0 0 4px;font-size:22px} p{margin:2px 0;color:#444;font-size:13px}
table{width:100%;border-collapse:collapse;margin-top:16px;font-size:13px}
th,td{border:1px solid #ccc;padding:8px;text-align:left} th{background:#f0f6fc}
.num{text-align:right} tfoot td{font-weight:bold;background:#f0f6fc}
.summary{margin-top:12px;font-size:14px}
</style></head><body>
<h1>Supplier Report</h1>
<p>Supplier: ${escapeHtml(selectedSupplierName)}</p>
<p>Period: ${escapeHtml(periodLabel)}</p>
<p>Date: ${escapeHtml(new Date().toLocaleString())}</p>
<p class="summary">Total Products: ${totals.products} &nbsp;|&nbsp; Invoice Amount: ${totals.invoiceAmount.toFixed(2)} &nbsp;|&nbsp; Paid Amount: ${totals.paid.toFixed(2)} &nbsp;|&nbsp; Due/Pending Amount: ${totals.due.toFixed(2)}</p>
<table><thead><tr><th>Period</th>${supplierHeader}<th class="num">Invoices</th><th class="num">Products</th><th class="num">Invoice Amount</th><th class="num">Paid</th><th class="num">Due</th></tr></thead>
<tbody>${bodyRows || `<tr><td colspan="${showSupplierColumn ? 7 : 6}">No supplier purchases in this period.</td></tr>`}</tbody>
<tfoot><tr><td>Total</td>${showSupplierColumn ? '<td></td>' : ''}<td class="num">${totals.invoices}</td><td class="num">${totals.products}</td><td class="num">${totals.invoiceAmount.toFixed(2)}</td><td class="num">${totals.paid.toFixed(2)}</td><td class="num">${totals.due.toFixed(2)}</td></tr></tfoot></table>
</body></html>`)
    printWindow.document.close()
    printWindow.focus()
    printWindow.print()
  }

  const cards = [
    { label: 'Total Products', value: String(totals.products) },
    { label: 'Invoice Amount', value: totals.invoiceAmount.toFixed(2) },
    { label: 'Paid Amount', value: totals.paid.toFixed(2) },
    { label: 'Due/Pending Amount', value: totals.due.toFixed(2) },
  ]

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Reports</p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">Supplier Report</h1>
          <p className="mt-1 text-sm text-text-muted">
            Daily, monthly and yearly purchases from each supplier, with paid and pending amounts.
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-3">
          <select
            value={supplier}
            onChange={(e) => {
              setSupplier(e.target.value)
              setPage(1)
              void load(period, e.target.value)
            }}
            aria-label="Filter by supplier"
            className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
          >
            <option value="all">All Suppliers</option>
            {suppliers.map((name) => (
              <option key={name} value={name}>
                {name}
              </option>
            ))}
          </select>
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
              void load(p.key, supplier)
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
          {periodLabel} Purchases — {selectedSupplierName}
        </h2>
        {loading ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading supplier report…</p>
        ) : rows.length === 0 ? (
          <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
            <p className="text-base font-medium text-ink-dark">No supplier purchases in this period</p>
            <p className="mt-1 text-sm text-text-muted">Try another period or supplier.</p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="border-b border-silver-muted/60 text-text-muted">
                <tr>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Period</th>
                  {showSupplierColumn ? <th className="pb-3 pr-4 font-medium text-ink-dark">Supplier</th> : null}
                  <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Invoices</th>
                  <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Products</th>
                  <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Invoice Amount</th>
                  <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Paid</th>
                  <th className="pb-3 text-right font-medium text-ink-dark">Due</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {pagedRows.map((row, index) => (
                  <tr key={`${row.label}-${row.supplier_name ?? ''}-${index}`} className="hover:bg-white/50 transition-colors">
                    <td className="py-3 pr-4 font-medium text-ink-dark">{row.label}</td>
                    {showSupplierColumn ? <td className="py-3 pr-4 text-text-muted">{row.supplier_name || '—'}</td> : null}
                    <td className="py-3 pr-4 text-right font-semibold text-ink-dark">{row.invoices ?? 0}</td>
                    <td className="py-3 pr-4 text-right font-semibold text-ink-dark">{row.total_products ?? 0}</td>
                    <td className="py-3 pr-4 text-right text-text-muted">{money(row.invoice_amount)}</td>
                    <td className="py-3 pr-4 text-right text-text-muted">{money(row.paid_amount)}</td>
                    <td className="py-3 text-right font-semibold text-accent-coral">{money(row.due_amount)}</td>
                  </tr>
                ))}
              </tbody>
              <tfoot className="border-t border-silver-muted/60">
                <tr className="font-bold text-ink-dark">
                  <td className="py-3 pr-4">Total</td>
                  {showSupplierColumn ? <td className="py-3 pr-4" /> : null}
                  <td className="py-3 pr-4 text-right">{totals.invoices}</td>
                  <td className="py-3 pr-4 text-right">{totals.products}</td>
                  <td className="py-3 pr-4 text-right">{totals.invoiceAmount.toFixed(2)}</td>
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
