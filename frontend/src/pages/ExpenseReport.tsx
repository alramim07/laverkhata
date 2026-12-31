import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId } from '../api/client'
import Pagination, { PAGE_SIZE } from '../components/Pagination'
import { useEscapeClose } from '../hooks/useEscapeClose'
import { GlassyMonthPicker, GlassySelect } from '../components/GlassyDatePicker'
import {
  PaymentAccountSelect,
  paymentMethodName,
  usePaymentAccounts,
} from '../components/PaymentAccounts'

type Tab = 'add' | 'list'
type Period = 'monthly' | 'yearly'
type ExportFormat = 'pdf' | 'excel'

interface ExpenseEntry {
  id: string | number
  cause: string
  amount: string | number
  expense_date?: string | null
  created_by_name?: string | null
}

interface YearlyRow {
  month: string | number
  month_name?: string | null
  amount: string | number
  count: number
}

interface ExpenseData {
  entries?: ExpenseEntry[]
  monthly_total?: string | number
  yearly?: YearlyRow[]
  yearly_total?: string | number
}

type ExportTarget =
  | { type: 'main' }
  | { type: 'month'; yearMonth: string; label: string }

interface ExportData {
  title: string
  subtitle: string
  headers: string[]
  rows: string[][]
  totalRow?: string[]
  filenameBase: string
}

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

function currentYearMonth(): string {
  const now = new Date()
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`
}

/** "2026-12" -> "December 2026" */
function monthLabel(yearMonth: string): string {
  const match = /^(\d{4})-(\d{1,2})$/.exec(yearMonth)
  if (!match) return yearMonth
  const date = new Date(Number(match[1]), Number(match[2]) - 1, 1)
  return date.toLocaleDateString([], { month: 'long', year: 'numeric' })
}

/**
 * Yearly rows may carry month as "2026-12", 12 or "12" depending on the
 * backend payload — normalize everything to "YYYY-MM" for the monthly
 * fetch (View Report / per-month export).
 */
function normalizeYearMonth(month: string | number, year: string): string {
  const text = String(month).trim()
  const full = /^(\d{4})-(\d{1,2})/.exec(text)
  if (full) return `${full[1]}-${full[2].padStart(2, '0')}`
  const numeric = Number(text)
  if (numeric >= 1 && numeric <= 12) return `${year}-${String(numeric).padStart(2, '0')}`
  return text
}

function formatDate(value?: string | null): string {
  if (!value) return '—'
  // Parse the date part as a local date so the day never shifts by timezone.
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value)
  const date = match
    ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
    : new Date(value)
  if (Number.isNaN(date.getTime())) return value
  return date.toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' })
}

function slugify(value: string): string {
  return value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'store'
}

export default function ExpenseReport() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [storeId, setStoreId] = useState('')
  const [tab, setTab] = useState<Tab>('list')
  const [period, setPeriod] = useState<Period>('monthly')
  const [month, setMonth] = useState(currentYearMonth())
  const [year, setYear] = useState(String(new Date().getFullYear()))

  const [entries, setEntries] = useState<ExpenseEntry[]>([])
  const [monthlyTotal, setMonthlyTotal] = useState(0)
  const [yearlyRows, setYearlyRows] = useState<YearlyRow[]>([])
  const [yearlyTotal, setYearlyTotal] = useState(0)
  const [loading, setLoading] = useState(true)
  const [message, setMessage] = useState<string | null>(null)
  const [page, setPage] = useState(1)

  const [cause, setCause] = useState('')
  const [amount, setAmount] = useState('')
  // Paid From: '' = store Cash (default), otherwise a payment account id.
  // Managers can change it for their own store; options are store-scoped.
  const [paidFrom, setPaidFrom] = useState('')
  const paymentAccounts = usePaymentAccounts(storeId)
  const [saving, setSaving] = useState(false)
  const [toast, setToast] = useState<string | null>(null)

  const [reportMonth, setReportMonth] = useState<{ yearMonth: string; label: string } | null>(null)
  const [reportEntries, setReportEntries] = useState<ExpenseEntry[]>([])
  const [reportTotal, setReportTotal] = useState(0)
  const [reportLoading, setReportLoading] = useState(false)
  const [reportError, setReportError] = useState<string | null>(null)
  const [reportPage, setReportPage] = useState(1)

  const [exportTarget, setExportTarget] = useState<ExportTarget | null>(null)
  const [exporting, setExporting] = useState(false)

  useEscapeClose(toast !== null, () => setToast(null))
  useEscapeClose(reportMonth !== null, () => setReportMonth(null))
  useEscapeClose(exportTarget !== null, () => {
    if (!exporting) setExportTarget(null)
  })

  useEffect(() => {
    if (!toast) return
    const timer = window.setTimeout(() => setToast(null), 4000)
    return () => window.clearTimeout(timer)
  }, [toast])

  const storeName =
    (storeSlug ? localStorage.getItem(`laverkhata.store_name.${storeSlug}`) : '') || storeSlug || 'Store'

  const fetchExpenses = useCallback(
    async (targetStoreId: string, targetPeriod: Period, targetMonth: string, targetYear: string) => {
      const params = new URLSearchParams({ store_id: targetStoreId, period: targetPeriod })
      if (targetPeriod === 'monthly') params.set('month', targetMonth)
      else params.set('year', targetYear)
      const data = await api<{ data?: ExpenseData } | ExpenseData>(`/api/v1/expenses?${params.toString()}`)
      return ('data' in data && data.data ? data.data : data) as ExpenseData
    },
    [],
  )

  const loadList = useCallback(
    async (targetStoreId: string, targetPeriod: Period, targetMonth: string, targetYear: string) => {
      if (!targetStoreId) return
      try {
        setLoading(true)
        setMessage(null)
        const data = await fetchExpenses(targetStoreId, targetPeriod, targetMonth, targetYear)
        if (targetPeriod === 'monthly') {
          const list = data.entries ?? []
          setEntries(list)
          setMonthlyTotal(
            data.monthly_total !== undefined && data.monthly_total !== null
              ? Number(data.monthly_total) || 0
              : list.reduce((sum, entry) => sum + (Number(entry.amount) || 0), 0),
          )
        } else {
          const rows = [...(data.yearly ?? [])].sort((a, b) =>
            normalizeYearMonth(a.month, targetYear).localeCompare(normalizeYearMonth(b.month, targetYear)),
          )
          setYearlyRows(rows)
          setYearlyTotal(
            data.yearly_total !== undefined && data.yearly_total !== null
              ? Number(data.yearly_total) || 0
              : rows.reduce((sum, row) => sum + (Number(row.amount) || 0), 0),
          )
        }
      } catch (err) {
        if (targetPeriod === 'monthly') {
          setEntries([])
          setMonthlyTotal(0)
        } else {
          setYearlyRows([])
          setYearlyTotal(0)
        }
        setMessage(err instanceof Error ? err.message : 'Could not load expense report.')
      } finally {
        setLoading(false)
      }
    },
    [fetchExpenses],
  )

  useEffect(() => {
    setPage(1)
    void (async () => {
      // Manager resolves to their own store; owner resolves by slug.
      const targetId = await resolveStoreId(storeSlug).catch(() => '')
      if (!targetId) {
        setLoading(false)
        setMessage('Could not find this store. Please reopen the store from the dashboard.')
        return
      }
      setStoreId(targetId)
      await loadList(targetId, 'monthly', currentYearMonth(), String(new Date().getFullYear()))
    })()
  }, [storeSlug, loadList])

  function changePeriod(next: Period) {
    setPeriod(next)
    setPage(1)
    void loadList(storeId, next, month, year)
  }

  function changeMonth(next: string) {
    if (!next) return
    setMonth(next)
    setPage(1)
    void loadList(storeId, 'monthly', next, year)
  }

  function changeYear(next: string) {
    setYear(next)
    setPage(1)
    void loadList(storeId, 'yearly', month, next)
  }

  async function handleAdd(e: FormEvent) {
    e.preventDefault()
    const value = Number(amount)
    if (!storeId || !cause.trim() || !Number.isFinite(value) || value <= 0 || saving) return
    try {
      setSaving(true)
      await api('/api/v1/expenses', {
        method: 'POST',
        body: JSON.stringify({
          store_id: storeId,
          cause: cause.trim(),
          amount: value,
          payment_account_id: paidFrom || null,
          method: paymentMethodName(paymentAccounts.options, paidFrom),
        }),
      })
      setToast(`Expense "${cause.trim()}" added successfully.`)
      setCause('')
      setAmount('')
      setPaidFrom('')
      // Show the new entry: switch to the list on the current month.
      const nowMonth = currentYearMonth()
      setTab('list')
      setPeriod('monthly')
      setMonth(nowMonth)
      setPage(1)
      await loadList(storeId, 'monthly', nowMonth, year)
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not add expense.')
    } finally {
      setSaving(false)
    }
  }

  async function fetchMonthEntries(yearMonth: string): Promise<{ list: ExpenseEntry[]; total: number }> {
    const data = await fetchExpenses(storeId, 'monthly', yearMonth, yearMonth.slice(0, 4))
    const list = data.entries ?? []
    const total =
      data.monthly_total !== undefined && data.monthly_total !== null
        ? Number(data.monthly_total) || 0
        : list.reduce((sum, entry) => sum + (Number(entry.amount) || 0), 0)
    return { list, total }
  }

  async function openViewReport(row: YearlyRow) {
    const yearMonth = normalizeYearMonth(row.month, year)
    setReportMonth({ yearMonth, label: monthLabel(yearMonth) })
    setReportPage(1)
    setReportEntries([])
    setReportTotal(0)
    setReportError(null)
    try {
      setReportLoading(true)
      const { list, total } = await fetchMonthEntries(yearMonth)
      setReportEntries(list)
      setReportTotal(total)
    } catch (err) {
      setReportError(err instanceof Error ? err.message : 'Could not load this month\'s expenses.')
    } finally {
      setReportLoading(false)
    }
  }

  function entriesExport(label: string, list: ExpenseEntry[], total: number, filenameBase: string): ExportData {
    return {
      title: 'Expense Report',
      subtitle: label,
      headers: ['Date', 'Expense Cause', 'Amount', 'Added By'],
      rows: list.map((entry) => [
        formatDate(entry.expense_date),
        entry.cause || '',
        money(entry.amount),
        entry.created_by_name || '',
      ]),
      totalRow: ['Total', '', total.toFixed(2), ''],
      filenameBase,
    }
  }

  function yearlyExport(): ExportData {
    return {
      title: 'Expense Report',
      subtitle: `Yearly — ${year}`,
      headers: ['Month', 'Total Amount', 'Entries'],
      rows: yearlyRows.map((row) => [
        row.month_name || monthLabel(normalizeYearMonth(row.month, year)),
        money(row.amount),
        String(row.count ?? 0),
      ]),
      totalRow: ['Total', yearlyTotal.toFixed(2), String(yearlyRows.reduce((sum, row) => sum + (Number(row.count) || 0), 0))],
      filenameBase: `expense-report-${year}`,
    }
  }

  function downloadExcel(data: ExportData) {
    const lines = [data.headers.map(csvCell).join(',')]
    for (const row of data.rows) lines.push(row.map(csvCell).join(','))
    if (data.totalRow) lines.push(data.totalRow.map(csvCell).join(','))
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `${data.filenameBase}-${slugify(storeName)}.csv`
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  }

  function writePdf(printWindow: Window, data: ExportData) {
    const numericHeaders = new Set(['Amount', 'Total Amount', 'Entries'])
    const headerCells = data.headers
      .map((header) => `<th${numericHeaders.has(header) ? ' class="num"' : ''}>${escapeHtml(header)}</th>`)
      .join('')
    const bodyRows = data.rows
      .map(
        (row) =>
          `<tr>${row
            .map((cell, index) => `<td${numericHeaders.has(data.headers[index]) ? ' class="num"' : ''}>${escapeHtml(cell)}</td>`)
            .join('')}</tr>`,
      )
      .join('')
    const totalRow = data.totalRow
      ? `<tfoot><tr>${data.totalRow
          .map((cell, index) => `<td${numericHeaders.has(data.headers[index]) ? ' class="num"' : ''}>${escapeHtml(cell)}</td>`)
          .join('')}</tr></tfoot>`
      : ''
    printWindow.document.write(`<!DOCTYPE html>
<html><head><title>${escapeHtml(data.title)}</title><style>
body{font-family:Arial,sans-serif;color:#111;padding:24px}
h1{margin:0 0 4px;font-size:22px} p{margin:2px 0;color:#444;font-size:13px}
table{width:100%;border-collapse:collapse;margin-top:16px;font-size:13px}
th,td{border:1px solid #ccc;padding:8px;text-align:left} th{background:#f0f6fc}
.num{text-align:right} tfoot td{font-weight:bold;background:#f0f6fc}
</style></head><body>
<h1>${escapeHtml(data.title)}</h1>
<p>Store: ${escapeHtml(storeName)}</p>
<p>${escapeHtml(data.subtitle)}</p>
<p>Date: ${escapeHtml(new Date().toLocaleString())}</p>
<table><thead><tr>${headerCells}</tr></thead>
<tbody>${bodyRows || `<tr><td colspan="${data.headers.length}">No expenses in this period.</td></tr>`}</tbody>
${totalRow}</table>
</body></html>`)
    printWindow.document.close()
    printWindow.focus()
    printWindow.print()
  }

  async function chooseExport(format: ExportFormat) {
    if (!exportTarget || exporting) return
    const target = exportTarget
    // Open the print window inside the click handler so popup blockers
    // allow it, even when a per-month export first has to fetch entries.
    const printWindow = format === 'pdf' ? window.open('', '_blank') : null
    if (format === 'pdf' && !printWindow) {
      setToast('Please allow popups to export PDF.')
      return
    }
    try {
      setExporting(true)
      let data: ExportData
      if (target.type === 'month') {
        const { list, total } = await fetchMonthEntries(target.yearMonth)
        data = entriesExport(target.label, list, total, `expense-report-${target.yearMonth}`)
      } else if (period === 'monthly') {
        // Export all rows of the month, not only the visible page.
        data = entriesExport(monthLabel(month), entries, monthlyTotal, `expense-report-${month}`)
      } else {
        data = yearlyExport()
      }
      if (format === 'excel') downloadExcel(data)
      else if (printWindow) writePdf(printWindow, data)
      setExportTarget(null)
    } catch (err) {
      printWindow?.close()
      setToast(err instanceof Error ? err.message : 'Could not export expense report.')
    } finally {
      setExporting(false)
    }
  }

  const totalPages = Math.max(1, Math.ceil(entries.length / PAGE_SIZE))
  const safePage = Math.min(Math.max(1, page), totalPages)
  const pagedEntries = entries.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)
  const safeReportPage = Math.min(reportPage, Math.max(1, Math.ceil(reportEntries.length / PAGE_SIZE)))
  const pagedReportEntries = reportEntries.slice((safeReportPage - 1) * PAGE_SIZE, safeReportPage * PAGE_SIZE)
  const currentYear = new Date().getFullYear()
  const yearOptions = Array.from({ length: 11 }, (_, i) => String(currentYear - i))
  if (!yearOptions.includes(year)) yearOptions.push(year)
  const exportLabel =
    exportTarget?.type === 'month'
      ? exportTarget.label
      : period === 'monthly'
        ? monthLabel(month)
        : `Yearly — ${year}`

  const tabButtonClass = (active: boolean) =>
    `rounded-xl px-5 py-2.5 text-sm font-bold transition-all ${
      active
        ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
        : 'border border-white/80 bg-white/70 text-ink-dark/80 hover:bg-white hover:text-brand-deep'
    }`

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Reports</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Expense Report</h1>
        <p className="mt-1 text-sm text-text-muted">
          Add daily expenses for this store and see monthly and yearly expense totals.
        </p>
      </div>

      {toast ? (
        <div className="fixed bottom-6 right-6 z-[70] flex items-center gap-3 rounded-2xl bg-ink-dark px-5 py-3.5 text-sm font-medium text-white shadow-2xl">
          <span>{toast}</span>
          <button type="button" onClick={() => setToast(null)} aria-label="Close" className="text-white/70 hover:text-white">
            ✕
          </button>
        </div>
      ) : null}

      <div className="flex gap-2">
        <button type="button" onClick={() => setTab('add')} className={tabButtonClass(tab === 'add')}>
          Add Expense
        </button>
        <button type="button" onClick={() => setTab('list')} className={tabButtonClass(tab === 'list')}>
          Expense List
        </button>
      </div>

      {tab === 'add' ? (
        <form
          onSubmit={(e) => void handleAdd(e)}
          className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4"
        >
          <h2 className="text-lg font-semibold text-ink-dark">Add Expense</h2>
          <div className="grid gap-4 sm:grid-cols-2">
            <div>
              <label htmlFor="expense-cause" className="block text-xs font-medium text-text-muted mb-1">
                Expense Cause
              </label>
              <input
                id="expense-cause"
                type="text"
                value={cause}
                onChange={(e) => setCause(e.target.value)}
                placeholder="e.g. Shop rent, electricity bill"
                required
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
              />
            </div>
            <div>
              <label htmlFor="expense-amount" className="block text-xs font-medium text-text-muted mb-1">
                Amount
              </label>
              <input
                id="expense-amount"
                type="number"
                value={amount}
                onChange={(e) => setAmount(e.target.value)}
                placeholder="e.g. 500"
                min="0.01"
                step="0.01"
                required
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-text-muted mb-1">
                Paid From
              </label>
              <PaymentAccountSelect
                value={paidFrom}
                onChange={setPaidFrom}
                options={paymentAccounts.options}
                loading={paymentAccounts.loading}
                cashLabel="Cash (default)"
              />
              {paymentAccounts.error ? (
                <p className="mt-1 text-xs font-medium text-accent-coral">
                  {paymentAccounts.error} Cash is still available.
                </p>
              ) : null}
            </div>
          </div>
          <div className="flex justify-end">
            <button
              type="submit"
              disabled={saving || !storeId}
              className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
            >
              {saving ? 'Adding…' : '+ Add Expense'}
            </button>
          </div>
        </form>
      ) : (
        <>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex flex-wrap items-center gap-2">
              <button type="button" onClick={() => changePeriod('monthly')} className={tabButtonClass(period === 'monthly')}>
                Monthly
              </button>
              <button type="button" onClick={() => changePeriod('yearly')} className={tabButtonClass(period === 'yearly')}>
                Yearly
              </button>
              {period === 'monthly' ? (
                <GlassyMonthPicker
                  value={month}
                  onChange={changeMonth}
                  placeholder="Select month"
                  allowClear={false}
                  className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
                />
              ) : (
                <GlassySelect
                  value={year}
                  onChange={changeYear}
                  options={yearOptions.map((option) => ({ value: option, label: option }))}
                  placeholder="Select year"
                  className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
                />
              )}
            </div>
            <button
              type="button"
              onClick={() => setExportTarget({ type: 'main' })}
              disabled={loading || (period === 'monthly' ? entries.length === 0 : yearlyRows.length === 0)}
              className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-4 py-2.5 text-sm font-bold text-white shadow-brand transition disabled:opacity-50"
            >
              Export
            </button>
          </div>

          {message ? (
            <div className="rounded-xl border border-brand-primary/30 bg-brand-primary/10 px-4 py-3 text-sm text-brand-deep">
              {message}
            </div>
          ) : null}

          <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-5 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
            <p className="text-xs font-bold uppercase tracking-wider text-text-muted">
              {period === 'monthly' ? 'Total Monthly Expense' : 'Total Yearly Expense'}
            </p>
            <p className="mt-2 text-3xl font-bold text-ink-dark">
              {loading ? '…' : (period === 'monthly' ? monthlyTotal : yearlyTotal).toFixed(2)}
            </p>
            <p className="mt-1 text-sm text-text-muted">
              {period === 'monthly'
                ? `${monthLabel(month)} · ${entries.length} ${entries.length === 1 ? 'entry' : 'entries'}`
                : `${year} · ${yearlyRows.reduce((sum, row) => sum + (Number(row.count) || 0), 0)} entries`}
            </p>
          </section>

          <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
            <h2 className="text-lg font-semibold text-ink-dark">
              {period === 'monthly' ? `Expenses — ${monthLabel(month)}` : `Monthly Expenses — ${year}`}
            </h2>
            {loading ? (
              <p className="py-8 text-center text-sm text-text-muted">Loading expense report…</p>
            ) : period === 'monthly' ? (
              entries.length === 0 ? (
                <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
                  <p className="text-base font-medium text-ink-dark">No expenses in this month</p>
                  <p className="mt-1 text-sm text-text-muted">Add an expense from the Add Expense tab, or try another month.</p>
                </div>
              ) : (
                <>
                <Pagination position="top" page={safePage} total={entries.length} onPageChange={setPage} />
                <div className="overflow-x-auto">
                  <table className="min-w-full text-left text-sm">
                    <thead className="border-b border-silver-muted/60 text-text-muted">
                      <tr>
                        <th className="pb-3 pr-4 font-medium text-ink-dark">Date</th>
                        <th className="pb-3 pr-4 font-medium text-ink-dark">Expense Cause</th>
                        <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Amount</th>
                        <th className="pb-3 font-medium text-ink-dark">Added By</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-silver-muted/40">
                      {pagedEntries.map((entry) => (
                        <tr key={entry.id} className="hover:bg-white/50 transition-colors">
                          <td className="py-3 pr-4 text-text-muted">{formatDate(entry.expense_date)}</td>
                          <td className="py-3 pr-4 font-medium text-ink-dark">{entry.cause}</td>
                          <td className="py-3 pr-4 text-right font-semibold text-ink-dark">{money(entry.amount)}</td>
                          <td className="py-3 text-text-muted">{entry.created_by_name || '—'}</td>
                        </tr>
                      ))}
                    </tbody>
                    <tfoot className="border-t border-silver-muted/60">
                      <tr className="font-bold text-ink-dark">
                        <td className="py-3 pr-4" colSpan={2}>Total Monthly Expense</td>
                        <td className="py-3 pr-4 text-right">{monthlyTotal.toFixed(2)}</td>
                        <td className="py-3" />
                      </tr>
                    </tfoot>
                  </table>
                  <Pagination page={safePage} total={entries.length} onPageChange={setPage} />
                </div>
                </>
              )
            ) : yearlyRows.length === 0 ? (
              <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
                <p className="text-base font-medium text-ink-dark">No expenses in this year</p>
                <p className="mt-1 text-sm text-text-muted">Try another year.</p>
              </div>
            ) : (
              <div className="overflow-x-auto">
                <table className="min-w-full text-left text-sm">
                  <thead className="border-b border-silver-muted/60 text-text-muted">
                    <tr>
                      <th className="pb-3 pr-4 font-medium text-ink-dark">Month</th>
                      <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Total Amount</th>
                      <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Entries</th>
                      <th className="pb-3 text-right font-medium text-ink-dark">Action</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-silver-muted/40">
                    {yearlyRows.map((row) => {
                      const yearMonth = normalizeYearMonth(row.month, year)
                      return (
                        <tr key={yearMonth} className="hover:bg-white/50 transition-colors">
                          <td className="py-3 pr-4 font-medium text-ink-dark">
                            {row.month_name || monthLabel(yearMonth)}
                          </td>
                          <td className="py-3 pr-4 text-right font-semibold text-ink-dark">{money(row.amount)}</td>
                          <td className="py-3 pr-4 text-right text-text-muted">{row.count ?? 0}</td>
                          <td className="py-3 text-right">
                            <div className="flex justify-end gap-2">
                              <button
                                type="button"
                                onClick={() => void openViewReport(row)}
                                className="rounded-lg bg-brand-primary/10 px-3 py-1.5 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20"
                              >
                                View Report
                              </button>
                              <button
                                type="button"
                                onClick={() =>
                                  setExportTarget({ type: 'month', yearMonth, label: monthLabel(yearMonth) })
                                }
                                className="rounded-lg border border-white/80 bg-white/80 px-3 py-1.5 text-xs font-semibold text-brand-deep hover:bg-white"
                              >
                                Export
                              </button>
                            </div>
                          </td>
                        </tr>
                      )
                    })}
                  </tbody>
                  <tfoot className="border-t border-silver-muted/60">
                    <tr className="font-bold text-ink-dark">
                      <td className="py-3 pr-4">Total Yearly Expense</td>
                      <td className="py-3 pr-4 text-right">{yearlyTotal.toFixed(2)}</td>
                      <td className="py-3 pr-4 text-right">
                        {yearlyRows.reduce((sum, row) => sum + (Number(row.count) || 0), 0)}
                      </td>
                      <td className="py-3" />
                    </tr>
                  </tfoot>
                </table>
              </div>
            )}
          </section>
        </>
      )}

      {reportMonth ? (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4"
          onClick={() => setReportMonth(null)}
        >
          <div
            className="w-full max-w-2xl max-h-[85vh] overflow-y-auto rounded-2xl border border-white/80 bg-white/90 backdrop-blur-xl p-6 shadow-2xl space-y-4"
            onClick={(e) => e.stopPropagation()}
            role="dialog"
            aria-modal="true"
            aria-label={`Expense report for ${reportMonth.label}`}
          >
            <div className="flex items-start justify-between gap-3">
              <div>
                <h3 className="text-lg font-bold text-ink-dark">Expense Report — {reportMonth.label}</h3>
                <p className="mt-1 text-sm text-text-muted">
                  Total Monthly Expense:{' '}
                  <span className="font-bold text-ink-dark">{reportLoading ? '…' : reportTotal.toFixed(2)}</span>
                </p>
              </div>
              <button
                type="button"
                onClick={() => setReportMonth(null)}
                aria-label="Close"
                className="rounded-lg border border-white/80 bg-white/80 px-2.5 py-1 text-sm font-semibold text-brand-deep hover:bg-white"
              >
                ✕
              </button>
            </div>
            {reportLoading ? (
              <p className="py-8 text-center text-sm text-text-muted">Loading expenses…</p>
            ) : reportError ? (
              <div className="rounded-xl border border-brand-primary/30 bg-brand-primary/10 px-4 py-3 text-sm text-brand-deep">
                {reportError}
              </div>
            ) : reportEntries.length === 0 ? (
              <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
                <p className="text-base font-medium text-ink-dark">No expenses in this month</p>
              </div>
            ) : (
              <div>
                <Pagination position="top" page={safeReportPage} total={reportEntries.length} onPageChange={setReportPage} />
                <div className="overflow-x-auto">
                <table className="min-w-full text-left text-sm">
                  <thead className="border-b border-silver-muted/60 text-text-muted">
                    <tr>
                      <th className="pb-3 pr-4 font-medium text-ink-dark">Date</th>
                      <th className="pb-3 pr-4 font-medium text-ink-dark">Expense Cause</th>
                      <th className="pb-3 pr-4 text-right font-medium text-ink-dark">Amount</th>
                      <th className="pb-3 font-medium text-ink-dark">Added By</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-silver-muted/40">
                    {pagedReportEntries.map((entry) => (
                      <tr key={entry.id} className="hover:bg-white/50 transition-colors">
                        <td className="py-3 pr-4 text-text-muted">{formatDate(entry.expense_date)}</td>
                        <td className="py-3 pr-4 font-medium text-ink-dark">{entry.cause}</td>
                        <td className="py-3 pr-4 text-right font-semibold text-ink-dark">{money(entry.amount)}</td>
                        <td className="py-3 text-text-muted">{entry.created_by_name || '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                  <tfoot className="border-t border-silver-muted/60">
                    <tr className="font-bold text-ink-dark">
                      <td className="py-3 pr-4" colSpan={2}>Total</td>
                      <td className="py-3 pr-4 text-right">{reportTotal.toFixed(2)}</td>
                      <td className="py-3" />
                    </tr>
                  </tfoot>
                </table>
                </div>
                <Pagination page={safeReportPage} total={reportEntries.length} onPageChange={setReportPage} />
              </div>
            )}
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() =>
                  setExportTarget({ type: 'month', yearMonth: reportMonth.yearMonth, label: reportMonth.label })
                }
                disabled={reportLoading || reportEntries.length === 0}
                className="rounded-xl border border-white/80 bg-white/80 px-4 py-2 text-sm font-semibold text-brand-deep hover:bg-white disabled:opacity-50"
              >
                Export
              </button>
              <button
                type="button"
                onClick={() => setReportMonth(null)}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand"
              >
                Close
              </button>
            </div>
          </div>
        </div>
      ) : null}

      {exportTarget ? (
        <div
          className="fixed inset-0 z-[60] flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4"
          onClick={() => {
            if (!exporting) setExportTarget(null)
          }}
        >
          <div
            className="w-full max-w-sm rounded-2xl border border-white/80 bg-white/90 backdrop-blur-xl p-6 shadow-2xl space-y-4"
            onClick={(e) => e.stopPropagation()}
            role="dialog"
            aria-modal="true"
            aria-label="Export expense report"
          >
            <div>
              <h3 className="text-lg font-bold text-ink-dark">Export Expense Report</h3>
              <p className="mt-1 text-sm text-text-muted">{exportLabel} — choose a format.</p>
            </div>
            <div className="grid grid-cols-2 gap-3">
              <button
                type="button"
                disabled={exporting}
                onClick={() => void chooseExport('pdf')}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-4 py-3 text-sm font-bold text-white shadow-brand disabled:opacity-60"
              >
                {exporting ? 'Exporting…' : 'Export PDF'}
              </button>
              <button
                type="button"
                disabled={exporting}
                onClick={() => void chooseExport('excel')}
                className="rounded-xl border border-white/80 bg-white/80 px-4 py-3 text-sm font-bold text-brand-deep shadow-sm hover:bg-white disabled:opacity-60"
              >
                {exporting ? 'Exporting…' : 'Export Excel'}
              </button>
            </div>
            <div className="flex justify-end">
              <button
                type="button"
                disabled={exporting}
                onClick={() => setExportTarget(null)}
                className="rounded-xl border border-silver-muted bg-white px-4 py-2 text-sm font-medium text-ink-dark hover:bg-background-alt disabled:opacity-60"
              >
                Cancel
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  )
}
