import { useCallback, useEffect, useRef, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId, type OwnerSummary } from '../api/client'
import Pagination from '../components/Pagination'
import { GlassyDatePicker, GlassyMonthPicker, GlassySelect } from '../components/GlassyDatePicker'

// Sell Report list shows 30 rows per page (other lists keep the standard 25).
const SELL_REPORT_PAGE_SIZE = 30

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

interface SellReportRow {
  label: string
  store_name?: string | null
  invoices?: number
  total_sales?: string | number
  total_paid?: string | number
  total_due?: string | number
}

interface PaymentBreakdownRow {
  method: string
  amount?: string | number
  share_percent?: string | number
  transactions?: number
  invoices?: number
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
  payment_breakdown?: PaymentBreakdownRow[]
  payment_breakdown_total?: string | number
  payment_breakdown_invoices?: number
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

export default function SellReport() {
  const { storeSlug } = useParams<{ storeSlug?: string }>()
  const isOwnerView = !storeSlug
  const [stores, setStores] = useState<OwnerSummary['store_list']>([])
  const [storeId, setStoreId] = useState('all')
  const [period, setPeriod] = useState<Period>('daily')
  const [filters, setFilters] = useState<CalendarFilters>(defaultFilters)
  const [report, setReport] = useState<SellReportData | null>(null)
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [message, setMessage] = useState<string | null>(null)

  const requestSeq = useRef(0)

  const load = useCallback(
    async (targetPeriod: Period, targetStoreId: string, targetFilters: CalendarFilters) => {
      const seq = ++requestSeq.current
      try {
        setLoading(true)
        setMessage(null)
        const params = new URLSearchParams({ period: targetPeriod })
        if (targetStoreId && targetStoreId !== 'all') {
          params.set('store_id', targetStoreId)
        }
        // Calendar filter for the active tab. Summary cards, payment
        // breakdown and exports are built from this same response, so
        // they always follow the filter exactly.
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
        const data = await api<{ data?: SellReportData } | SellReportData>(
          `/api/v1/sell-report?${params.toString()}`,
        )
        if (seq !== requestSeq.current) return
        setReport('data' in data && data.data ? data.data : (data as SellReportData))
      } catch (err) {
        if (seq !== requestSeq.current) return
        setReport(null)
        setMessage(err instanceof Error ? err.message : 'Could not load sell report.')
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
    void load(period, storeId, next)
  }

  function resetFilters() {
    const next = defaultFilters()
    setFilters(next)
    setPage(1)
    void load(period, storeId, next)
  }

  useEffect(() => {
    void (async () => {
      if (storeSlug) {
        const targetId = await resolveStoreId(storeSlug).catch(() => '')
        setStoreId(targetId || 'all')
        await load('daily', targetId || 'all', defaultFilters())
        return
      }
      try {
        const summary = await api<OwnerSummary>('/api/v1/owner/summary')
        setStores(summary.store_list)
      } catch {
        // store filter is optional
      }
      await load('daily', 'all', defaultFilters())
    })()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [storeSlug])

  const rows = report?.rows ?? []
  const totalPages = Math.max(1, Math.ceil(rows.length / SELL_REPORT_PAGE_SIZE))
  const currentPage = Math.min(Math.max(1, page), totalPages)
  const pagedRows = rows.slice(
    (currentPage - 1) * SELL_REPORT_PAGE_SIZE,
    currentPage * SELL_REPORT_PAGE_SIZE,
  )
  const showStoreColumn = isOwnerView && storeId === 'all'
  const selectedStoreName =
    report?.store_name ||
    (storeId === 'all' ? 'All Stores' : stores.find((s) => s.id === storeId)?.name || 'Store')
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
      return `${monthLabel(filters.yearlyMonth)} sales grouped by year (all years)`
    }
    return filters.yearlyYear ? filters.yearlyYear : 'All years'
  })()

  const filterHelper =
    period === 'daily'
      ? 'Filter by a single date, a whole month, or a whole year. Summary, payment breakdown and exports use this filter.'
      : period === 'monthly'
        ? 'Choose a year, and optionally one month. Summary, payment breakdown and exports use this filter.'
        : 'Choose a year and/or a month. With a month selected, each row shows that month\u2019s sales for one year. Summary, payment breakdown and exports use this filter.'

  const totals = rows.reduce(
    (acc, row) => ({
      invoices: acc.invoices + (Number(row.invoices) || 0),
      sales: acc.sales + (Number(row.total_sales) || 0),
      paid: acc.paid + (Number(row.total_paid) || 0),
      due: acc.due + (Number(row.total_due) || 0),
    }),
    { invoices: 0, sales: 0, paid: 0, due: 0 },
  )

  // Payment method breakdown for the selected period/store. The backend
  // aggregates it from the same invoices as the rows; share is recomputed
  // here from the amounts so the bars always add up to the total paid.
  const paymentBreakdown = [...(report?.payment_breakdown ?? [])]
    .map((row) => ({
      method: row.method || 'Unknown',
      amount: Number(row.amount) || 0,
      transactions: Number(row.transactions) || 0,
      invoices: Number(row.invoices) || 0,
    }))
    .sort((a, b) => b.amount - a.amount || a.method.localeCompare(b.method))
  const paymentBreakdownTotal =
    Number(report?.payment_breakdown_total) ||
    paymentBreakdown.reduce((sum, row) => sum + row.amount, 0)
  const paymentBreakdownInvoices =
    Number(report?.payment_breakdown_invoices) ||
    paymentBreakdown.reduce((sum, row) => sum + row.invoices, 0)
  const shareOf = (amount: number) =>
    paymentBreakdownTotal > 0 ? (amount / paymentBreakdownTotal) * 100 : 0

  function exportExcel() {
    const header = showStoreColumn
      ? ['Period', 'Store', 'Invoices', 'Total Sales', 'Paid', 'Due']
      : ['Period', 'Invoices', 'Total Sales', 'Paid', 'Due']
    const lines = [
      ['Sell Report'].map(csvCell).join(','),
      ['Store', selectedStoreName].map(csvCell).join(','),
      ['Filter', `${periodLabel} - ${filterLabel}`].map(csvCell).join(','),
      '',
      header.map(csvCell).join(','),
    ]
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
    lines.push('')
    lines.push(csvCell('Payment Method Breakdown'))
    if (paymentBreakdown.length === 0) {
      lines.push(csvCell('No payments in this period.'))
    } else {
      lines.push(['Payment Method', 'Amount', 'Share %', 'Transactions', 'Invoices'].map(csvCell).join(','))
      for (const row of paymentBreakdown) {
        lines.push(
          [row.method, row.amount.toFixed(2), shareOf(row.amount).toFixed(1), row.transactions, row.invoices]
            .map(csvCell)
            .join(','),
        )
      }
      lines.push(
        [
          'Total Paid',
          paymentBreakdownTotal.toFixed(2),
          paymentBreakdownTotal > 0 ? '100.0' : '0.0',
          paymentBreakdown.reduce((sum, row) => sum + row.transactions, 0),
          paymentBreakdownInvoices,
        ]
          .map(csvCell)
          .join(','),
      )
    }
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `sell-report-${period}-${filterLabel.toLowerCase().replace(/[^a-z0-9]+/g, '-')}-${selectedStoreName.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.csv`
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
    const paymentRows = paymentBreakdown
      .map(
        (row) => `<tr><td>${escapeHtml(row.method)}</td><td class="num">${row.amount.toFixed(2)}</td><td class="num">${shareOf(row.amount).toFixed(1)}%</td><td class="num">${row.transactions}</td><td class="num">${row.invoices}</td></tr>`,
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
h2{margin:24px 0 0;font-size:16px}
</style></head><body>
<h1>Sell Report</h1>
<p>Store: ${escapeHtml(selectedStoreName)}</p>
<p>Filter: ${escapeHtml(periodLabel)} - ${escapeHtml(filterLabel)}</p>
<p>Date: ${escapeHtml(new Date().toLocaleString())}</p>
<p class="summary">Total Invoices: ${totals.invoices} &nbsp;|&nbsp; Total Sales: ${totals.sales.toFixed(2)} &nbsp;|&nbsp; Total Paid: ${totals.paid.toFixed(2)} &nbsp;|&nbsp; Total Due: ${totals.due.toFixed(2)}</p>
<table><thead><tr><th>Period</th>${storeHeader}<th class="num">Invoices</th><th class="num">Total Sales</th><th class="num">Paid</th><th class="num">Due</th></tr></thead>
<tbody>${bodyRows || `<tr><td colspan="${showStoreColumn ? 6 : 5}">No sales in this period.</td></tr>`}</tbody>
<tfoot><tr><td>Total</td>${showStoreColumn ? '<td></td>' : ''}<td class="num">${totals.invoices}</td><td class="num">${totals.sales.toFixed(2)}</td><td class="num">${totals.paid.toFixed(2)}</td><td class="num">${totals.due.toFixed(2)}</td></tr></tfoot></table>
<h2>Payment Method Breakdown</h2>
<table><thead><tr><th>Payment Method</th><th class="num">Amount</th><th class="num">Share</th><th class="num">Transactions</th><th class="num">Invoices</th></tr></thead>
<tbody>${paymentRows || '<tr><td colspan="5">No payments in this period.</td></tr>'}</tbody>
<tfoot><tr><td>Total Paid</td><td class="num">${paymentBreakdownTotal.toFixed(2)}</td><td class="num">${paymentBreakdownTotal > 0 ? '100.0' : '0.0'}%</td><td class="num">${paymentBreakdown.reduce((sum, row) => sum + row.transactions, 0)}</td><td class="num">${paymentBreakdownInvoices}</td></tr></tfoot></table>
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
            <GlassySelect
              value={storeId}
              onChange={(value) => {
                setStoreId(value)
                setPage(1)
                void load(period, value, filters)
              }}
              options={[
                { value: 'all', label: 'All Stores' },
                ...stores.map((s) => ({ value: s.id, label: s.name })),
              ]}
              className="min-w-[180px]"
            />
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
              void load(p.key, storeId, filters)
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
        <div className="flex flex-wrap items-end justify-between gap-2">
          <div>
            <h2 className="text-lg font-semibold text-ink-dark">Payment Method Breakdown</h2>
            <p className="mt-1 text-sm text-text-muted">
              How customers paid — {filterLabel}, {selectedStoreName}.
            </p>
          </div>
          <p className="text-sm text-text-muted">
            Total Paid:{' '}
            <span className="font-bold text-ink-dark">
              {loading ? '…' : paymentBreakdownTotal.toFixed(2)}
            </span>
          </p>
        </div>
        {loading ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading payment breakdown…</p>
        ) : paymentBreakdown.length === 0 ? (
          <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
            <p className="text-base font-medium text-ink-dark">No payments in this period</p>
            <p className="mt-1 text-sm text-text-muted">
              Cash, bank and mobile banking payments will appear here once sales are paid.
            </p>
          </div>
        ) : (
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            {paymentBreakdown.map((row) => {
              const share = shareOf(row.amount)
              return (
                <article
                  key={row.method}
                  className="rounded-2xl border border-white/80 bg-white/70 p-5 shadow-sm"
                >
                  <div className="flex items-start justify-between gap-3">
                    <h3 className="font-bold text-ink-dark">{row.method}</h3>
                    <span className="rounded-full bg-brand-primary/10 px-2.5 py-1 text-xs font-bold text-brand-deep">
                      {share.toFixed(1)}%
                    </span>
                  </div>
                  <p className="mt-2 text-2xl font-bold text-ink-dark">{row.amount.toFixed(2)}</p>
                  <p className="mt-1 text-xs text-text-muted">
                    {row.transactions} {row.transactions === 1 ? 'transaction' : 'transactions'}
                    {' · '}
                    {row.invoices} {row.invoices === 1 ? 'invoice' : 'invoices'}
                  </p>
                  <div
                    className="mt-3 h-2 overflow-hidden rounded-full bg-silver-muted/40"
                    role="progressbar"
                    aria-label={`${row.method} share of total paid`}
                    aria-valuenow={Math.round(share)}
                    aria-valuemin={0}
                    aria-valuemax={100}
                  >
                    <div
                      className="h-full rounded-full bg-gradient-to-r from-[#1689D8] to-[#52B6F2] transition-all"
                      style={{ width: `${Math.min(100, Math.max(0, share))}%` }}
                    />
                  </div>
                </article>
              )
            })}
          </div>
        )}
      </section>

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
        <div>
          <h2 className="text-lg font-semibold text-ink-dark">
            {periodLabel} Sales — {selectedStoreName}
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
          <p className="py-8 text-center text-sm text-text-muted">Loading sell report…</p>
        ) : rows.length === 0 ? (
          <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
            <p className="text-base font-medium text-ink-dark">No sales in this period</p>
            <p className="mt-1 text-sm text-text-muted">Try another date filter or store.</p>
          </div>
        ) : (
          <div>
            <Pagination position="top" page={currentPage} total={rows.length} pageSize={SELL_REPORT_PAGE_SIZE} onPageChange={setPage} />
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
            </div>
            <Pagination page={currentPage} total={rows.length} pageSize={SELL_REPORT_PAGE_SIZE} onPageChange={setPage} />
          </div>
        )}
      </section>
    </div>
  )
}
