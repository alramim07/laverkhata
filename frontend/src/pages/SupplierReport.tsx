import { useCallback, useEffect, useRef, useState } from 'react'
import { api } from '../api/client'
import Pagination, { PAGE_SIZE } from '../components/Pagination'
import { GlassyDatePicker, GlassyMonthPicker, GlassySelect } from '../components/GlassyDatePicker'

type Period = 'daily' | 'monthly' | 'yearly'
type DailyMode = 'date' | 'month' | 'year'

interface CalendarFilters {
  dailyMode: DailyMode
  dailyDate: string
  dailyMonth: string
  dailyYear: number
  monthlyYear: number
  monthlyMonth: string
  yearlyYear: string
  yearlyMonth: string
}

const MONTH_NAMES = [
  'January', 'February', 'March', 'April', 'May', 'June',
  'July', 'August', 'September', 'October', 'November', 'December',
]

function pad2(value: number): string {
  return String(value).padStart(2, '0')
}

function todayValue(): string {
  const now = new Date()
  return `${now.getFullYear()}-${pad2(now.getMonth() + 1)}-${pad2(now.getDate())}`
}

function currentMonthValue(): string {
  const now = new Date()
  return `${now.getFullYear()}-${pad2(now.getMonth() + 1)}`
}

function defaultFilters(): CalendarFilters {
  const year = new Date().getFullYear()
  return {
    dailyMode: 'month',
    dailyDate: todayValue(),
    dailyMonth: currentMonthValue(),
    dailyYear: year,
    monthlyYear: year,
    monthlyMonth: '',
    yearlyYear: '',
    yearlyMonth: '',
  }
}

function monthLabel(month: string): string {
  return MONTH_NAMES[Number(month) - 1] ?? ''
}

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
  available_years?: number[]
  filter?: {
    daily_mode?: string | null
    date?: string | null
    year?: number | null
    month?: number | null
  }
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
  const [filters, setFilters] = useState<CalendarFilters>(defaultFilters)
  const [report, setReport] = useState<SupplierReportData | null>(null)
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [message, setMessage] = useState<string | null>(null)

  const requestSeq = useRef(0)

  const load = useCallback(
    async (targetPeriod: Period, targetSupplier: string, targetFilters: CalendarFilters) => {
      const seq = ++requestSeq.current
      try {
        setLoading(true)
        setMessage(null)
        const params = new URLSearchParams({ period: targetPeriod })
        if (targetSupplier && targetSupplier !== 'all') {
          params.set('supplier', targetSupplier)
        }
        // Calendar filter for the active tab (same parameter names as the
        // Sell Report). Summary cards, totals and exports are built from
        // this same response, so they always follow the filter exactly.
        if (targetPeriod === 'daily') {
          params.set('daily_mode', targetFilters.dailyMode)
          if (targetFilters.dailyMode === 'date') {
            params.set('date', targetFilters.dailyDate || todayValue())
          } else if (targetFilters.dailyMode === 'month') {
            const [year, month] = (targetFilters.dailyMonth || currentMonthValue()).split('-')
            params.set('year', year)
            params.set('month', String(Number(month)))
          } else {
            params.set('year', String(targetFilters.dailyYear))
          }
        } else if (targetPeriod === 'monthly') {
          params.set('year', String(targetFilters.monthlyYear))
          if (targetFilters.monthlyMonth) {
            params.set('month', targetFilters.monthlyMonth)
          }
        } else {
          if (targetFilters.yearlyYear) {
            params.set('year', targetFilters.yearlyYear)
          }
          if (targetFilters.yearlyMonth) {
            params.set('month', targetFilters.yearlyMonth)
          }
        }
        const data = await api<{ data?: SupplierReportData } | SupplierReportData>(
          `/api/v1/supplier-report?${params.toString()}`,
        )
        if (seq !== requestSeq.current) return
        setReport('data' in data && data.data ? data.data : (data as SupplierReportData))
      } catch (err) {
        if (seq !== requestSeq.current) return
        setReport(null)
        setMessage(err instanceof Error ? err.message : 'Could not load supplier report.')
      } finally {
        if (seq === requestSeq.current) {
          setLoading(false)
        }
      }
    },
    [],
  )

  function updateFilters(patch: Partial<CalendarFilters>) {
    const next = { ...filters, ...patch }
    setFilters(next)
    setPage(1)
    void load(period, supplier, next)
  }

  function resetFilters() {
    const next = defaultFilters()
    setFilters(next)
    setPage(1)
    void load(period, supplier, next)
  }

  useEffect(() => {
    void (async () => {
      try {
        const res = await api<{ data?: { name: string }[] } | { name: string }[]>('/api/v1/suppliers')
        const list = Array.isArray(res) ? res : (res.data ?? [])
        setSuppliers([...new Set(list.map((s) => s.name).filter(Boolean))].sort((a, b) => a.localeCompare(b)))
      } catch {
        // supplier filter is optional
      }
      await load('daily', 'all', defaultFilters())
    })()
  }, [load])

  const rows = report?.rows ?? []
  const totalPages = Math.max(1, Math.ceil(rows.length / PAGE_SIZE))
  const currentPage = Math.min(Math.max(1, page), totalPages)
  const pagedRows = rows.slice((currentPage - 1) * PAGE_SIZE, currentPage * PAGE_SIZE)
  const showSupplierColumn = supplier === 'all'
  const selectedSupplierName = supplier === 'all' ? 'All Suppliers' : supplier
  const periodLabel = PERIODS.find((p) => p.key === period)?.label ?? period

  const yearOptions = Array.from(
    new Set([
      new Date().getFullYear(),
      ...(report?.available_years ?? []),
      filters.dailyYear,
      filters.monthlyYear,
      ...(filters.yearlyYear ? [Number(filters.yearlyYear)] : []),
    ]),
  )
    .filter((year) => Number.isFinite(year) && year > 0)
    .sort((a, b) => b - a)

  const filterLabel = (() => {
    if (period === 'daily') {
      if (filters.dailyMode === 'date') {
        const [year, month, day] = filters.dailyDate.split('-')
        return `${Number(day)} ${monthLabel(month)} ${year}`
      }
      if (filters.dailyMode === 'month') {
        const [year, month] = filters.dailyMonth.split('-')
        return `${monthLabel(month)} ${year} (daily)`
      }
      return `${filters.dailyYear} (daily)`
    }
    if (period === 'monthly') {
      return filters.monthlyMonth
        ? `${monthLabel(filters.monthlyMonth)} ${filters.monthlyYear}`
        : `${filters.monthlyYear} (all months)`
    }
    if (filters.yearlyYear && filters.yearlyMonth) {
      return `${monthLabel(filters.yearlyMonth)} ${filters.yearlyYear}`
    }
    if (filters.yearlyMonth) {
      return `${monthLabel(filters.yearlyMonth)} purchases grouped by year (all years)`
    }
    return filters.yearlyYear ? filters.yearlyYear : 'All years'
  })()

  const filterHelper =
    period === 'daily'
      ? 'Filter by a single date, a whole month, or a whole year. Summary, totals and exports use this filter.'
      : period === 'monthly'
        ? 'Choose a year, and optionally one month. Summary, totals and exports use this filter.'
        : 'Choose a year and/or a month. With a month selected, each row shows that month\u2019s purchases for one year. Summary, totals and exports use this filter.'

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
    const lines = [
      ['Supplier Report'].map(csvCell).join(','),
      ['Supplier', selectedSupplierName].map(csvCell).join(','),
      ['Filter', `${periodLabel} - ${filterLabel}`].map(csvCell).join(','),
      '',
      header.map(csvCell).join(','),
    ]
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
    link.download = `supplier-report-${period}-${filterLabel.toLowerCase().replace(/[^a-z0-9]+/g, '-')}-${selectedSupplierName.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.csv`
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
<p>Filter: ${escapeHtml(periodLabel)} - ${escapeHtml(filterLabel)}</p>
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
          <GlassySelect
            value={supplier}
            onChange={(value) => {
              setSupplier(value)
              setPage(1)
              void load(period, value, filters)
            }}
            options={[
              { value: 'all', label: 'All Suppliers' },
              ...suppliers.map((name) => ({ value: name, label: name })),
            ]}
            className="min-w-[180px]"
          />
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
              void load(p.key, supplier, filters)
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
        <div>
          <h2 className="text-lg font-semibold text-ink-dark">
            {periodLabel} Purchases — {selectedSupplierName}
          </h2>
          <p className="mt-1 text-sm text-text-muted">{filterLabel}</p>
        </div>

        <div className="rounded-2xl border border-white/80 bg-white/50 p-4">
          <div className="flex flex-wrap items-end gap-3">
            {period === 'daily' ? (
              <>
                <div>
                  <p className="mb-1.5 text-xs font-bold uppercase tracking-wider text-text-muted">Filter by</p>
                  <div className="flex gap-2">
                    {(
                      [
                        { key: 'date', label: 'Date' },
                        { key: 'month', label: 'Month' },
                        { key: 'year', label: 'Year' },
                      ] as { key: DailyMode; label: string }[]
                    ).map((mode) => (
                      <button
                        key={mode.key}
                        type="button"
                        onClick={() => updateFilters({ dailyMode: mode.key })}
                        className={`rounded-xl px-4 py-2.5 text-sm font-bold transition-all ${
                          filters.dailyMode === mode.key
                            ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                            : 'border border-white/80 bg-white/70 text-ink-dark/80 hover:bg-white hover:text-brand-deep'
                        }`}
                      >
                        {mode.label}
                      </button>
                    ))}
                  </div>
                </div>
                {filters.dailyMode === 'date' ? (
                  <div className="block">
                    <span className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-text-muted">Date</span>
                    <GlassyDatePicker
                      value={filters.dailyDate}
                      onChange={(value) => {
                        if (value) updateFilters({ dailyDate: value })
                      }}
                      className="min-w-[190px]"
                    />
                  </div>
                ) : filters.dailyMode === 'month' ? (
                  <div className="block">
                    <span className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-text-muted">Month</span>
                    <GlassyMonthPicker
                      value={filters.dailyMonth}
                      onChange={(value) => {
                        if (value) updateFilters({ dailyMonth: value })
                      }}
                      className="min-w-[190px]"
                    />
                  </div>
                ) : (
                  <div className="block">
                    <span className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-text-muted">Year</span>
                    <GlassySelect
                      value={String(filters.dailyYear)}
                      onChange={(value) => updateFilters({ dailyYear: Number(value) })}
                      options={yearOptions.map((year) => ({ value: String(year), label: String(year) }))}
                      className="min-w-[140px]"
                    />
                  </div>
                )}
              </>
            ) : period === 'monthly' ? (
              <>
                <div className="block">
                  <span className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-text-muted">Year</span>
                  <GlassySelect
                    value={String(filters.monthlyYear)}
                    onChange={(value) => updateFilters({ monthlyYear: Number(value) })}
                    options={yearOptions.map((year) => ({ value: String(year), label: String(year) }))}
                    className="min-w-[140px]"
                  />
                </div>
                <div className="block">
                  <span className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-text-muted">Month</span>
                  <GlassySelect
                    value={filters.monthlyMonth}
                    onChange={(value) => updateFilters({ monthlyMonth: value })}
                    options={[
                      { value: '', label: 'All Months' },
                      ...MONTH_NAMES.map((name, index) => ({ value: String(index + 1), label: name })),
                    ]}
                    className="min-w-[170px]"
                  />
                </div>
              </>
            ) : (
              <>
                <div className="block">
                  <span className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-text-muted">Year</span>
                  <GlassySelect
                    value={filters.yearlyYear}
                    onChange={(value) => updateFilters({ yearlyYear: value })}
                    options={[
                      { value: '', label: 'All Years' },
                      ...yearOptions.map((year) => ({ value: String(year), label: String(year) })),
                    ]}
                    className="min-w-[150px]"
                  />
                </div>
                <div className="block">
                  <span className="mb-1.5 block text-xs font-bold uppercase tracking-wider text-text-muted">Month</span>
                  <GlassySelect
                    value={filters.yearlyMonth}
                    onChange={(value) => updateFilters({ yearlyMonth: value })}
                    options={[
                      { value: '', label: 'All Months' },
                      ...MONTH_NAMES.map((name, index) => ({ value: String(index + 1), label: name })),
                    ]}
                    className="min-w-[170px]"
                  />
                </div>
              </>
            )}
            <button
              type="button"
              onClick={resetFilters}
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-bold text-brand-deep shadow-sm transition hover:bg-white"
            >
              Reset
            </button>
          </div>
          <p className="mt-3 text-xs text-text-muted">{filterHelper}</p>
        </div>
        {loading ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading supplier report…</p>
        ) : rows.length === 0 ? (
          <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
            <p className="text-base font-medium text-ink-dark">No supplier purchases in this period</p>
            <p className="mt-1 text-sm text-text-muted">Try another date filter or supplier.</p>
          </div>
        ) : (
          <>
          <Pagination position="top" page={currentPage} total={rows.length} onPageChange={setPage} />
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
            <Pagination page={currentPage} total={rows.length} onPageChange={setPage} />
          </div>
          </>
        )}
      </section>
    </div>
  )
}
