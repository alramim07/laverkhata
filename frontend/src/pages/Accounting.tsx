import { Fragment, useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { api, type OwnerSummary } from '../api/client'
import { GlassyDatePicker, GlassySelect } from '../components/GlassyDatePicker'
import Pagination, { PAGE_SIZE } from '../components/Pagination'
import { useEscapeClose } from '../hooks/useEscapeClose'
import { todayValue } from '../components/PaymentAccounts'

/**
 * Accounting (Journal Phase 1) — owner only.
 *
 * The route sits behind PrivateRoute in App.tsx, which already sends
 * managers to their own store, and the sidebar entry only exists in the
 * owner AppShell, so managers never see this page. The backend is the
 * real guard (manager tokens get 403 on /accounting/*).
 *
 * API contract (all under /api/v1; money fields are 2dp strings):
 *   GET    /accounting/accounts
 *          -> { data: [{ id, code, name, type, store_id, store_name,
 *               is_system, is_active, system_key, payment_account_id,
 *               debit_total, credit_total, balance }] }
 *             (balance is debit-positive)
 *   POST   /accounting/accounts            { code?, name, type, store_id? }
 *   PATCH  /accounting/accounts/{id}       { name?, code?, is_active? }
 *   GET    /accounting/journal?date_from&date_to&store_id&source_type&search&page&per_page
 *          -> { data: [entry], meta: { ..., totals: { debit, credit, count } },
 *               totals: { debit, credit, count } }
 *   POST   /accounting/journal/manual      { entry_date, narration, store_id, lines[] }
 *   POST   /accounting/journal/{id}/reverse { narration? }
 *   GET    /accounting/ledger?account_id&date_from&date_to&store_id&page
 *          -> { data: { account, entries: [{ entry_no, entry_date, narration,
 *               debit, credit, running_balance }] }, meta,
 *               totals: { opening_balance, debit, credit, closing_balance } }
 *   GET    /accounting/cash-book?account_id?&date_from&date_to&store_id&page
 *          -> { data: { summary: [{ account_id, code, name, store_name,
 *               opening_balance, total_in, total_out, closing_balance }],
 *               entries: [{ entry_no, entry_date, narration, account_name,
 *               money_in, money_out, running_balance }] }, meta,
 *               totals: { total_in, total_out } }
 *             (account_id omitted = every cash/bank/payment account)
 *   GET    /accounting/trial-balance?date_to&store_id
 *          -> { data: { rows, total_debit, total_credit, balanced } }
 *   GET    /accounting/profit-loss?date_from&date_to&store_id
 *          -> { data: { income: [{ name, amount }] (return/discount negative),
 *               expenses: [{ name, amount }],
 *               summary: { sales, sales_return, discount, net_sales, cogs,
 *               gross_profit, total_income, total_expense, net_profit } } }
 *   GET    /accounting/opening/suggest
 *          -> { data: { already_posted, entry, suggested_date, lines,
 *               totals: { debit, credit }, notes: [string] } }
 *   POST   /accounting/opening             { entry_date (must be the 1st), lines[] }
 *          -> { data: { already_posted, entry } }
 */

type TabKey =
  | 'journal'
  | 'ledger'
  | 'cash-book'
  | 'trial-balance'
  | 'profit-loss'
  | 'accounts'
  | 'opening'

const TABS: Array<{ key: TabKey; label: string }> = [
  { key: 'journal', label: 'Journal' },
  { key: 'ledger', label: 'Ledger' },
  { key: 'cash-book', label: 'Cash Book' },
  { key: 'trial-balance', label: 'Trial Balance' },
  { key: 'profit-loss', label: 'Profit & Loss' },
  { key: 'accounts', label: 'Chart of Accounts' },
  { key: 'opening', label: 'Opening Balance' },
]

const ACCOUNT_TYPES = ['asset', 'liability', 'equity', 'income', 'expense'] as const

const SOURCE_TYPES = [
  'sale_invoice',
  'owner_purchase',
  'distribution',
  'expense',
  'return',
  'customer_payment',
  'supplier_payment',
  'manual',
  'opening',
  'reversal',
  'cash_session',
  'stock_adjustment',
  'store_purchase',
  'payment_account_opening',
] as const

interface Account {
  id: string
  code: string
  name: string
  type: string
  store_id?: string | null
  store_name?: string | null
  parent_id?: string | null
  is_system?: boolean
  is_active?: boolean
  system_key?: string | null
  payment_account_id?: string | null
  debit_total?: string | number
  credit_total?: string | number
  /** Debit-positive signed balance. */
  balance?: string | number
}

interface JournalLine {
  id?: string
  account_id: string
  account_name?: string | null
  account_code?: string | null
  debit: string | number
  credit: string | number
  memo?: string | null
}

interface JournalEntry {
  id: string
  entry_no: string
  entry_date: string
  source_type: string
  source_id?: string | null
  narration?: string | null
  status: string
  store_id?: string | null
  total_debit: string | number
  total_credit: string | number
  lines?: JournalLine[]
}

interface LedgerRow {
  line_id?: string
  entry_id?: string
  entry_no?: string
  entry_date: string
  source_type?: string
  narration?: string | null
  memo?: string | null
  store_name?: string | null
  debit: string | number
  credit: string | number
  running_balance: string | number
}

interface CashBookRow {
  line_id?: string
  entry_id?: string
  entry_no?: string
  entry_date: string
  source_type?: string
  narration?: string | null
  memo?: string | null
  account_id?: string
  account_name?: string | null
  store_name?: string | null
  money_in: string | number
  money_out: string | number
  running_balance: string | number
}

interface CashSummaryRow {
  account_id: string
  code: string
  name: string
  store_id?: string | null
  store_name?: string | null
  opening_balance: string | number
  total_in: string | number
  total_out: string | number
  closing_balance: string | number
}

interface TrialRow {
  account_id: string
  code: string
  name: string
  type: string
  store_id?: string | null
  store_name?: string | null
  debit: string | number
  credit: string | number
}

interface PageMeta {
  current_page?: number
  last_page?: number
  total?: number
  from?: number | null
  to?: number | null
}

interface StoreOption {
  id: string
  name: string
}

// ---------------------------------------------------------------- helpers

function num(value: string | number | null | undefined): number {
  const parsed = Number(value)
  return Number.isFinite(parsed) ? parsed : 0
}

function money(value: string | number | null | undefined): string {
  return num(value).toLocaleString('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })
}

/** Debit/credit cell: blank for zero, like a printed ledger. */
function dc(value: string | number | null | undefined): string {
  return num(value) === 0 ? '—' : money(value)
}

function formatDate(value?: string | null): string {
  if (!value) return '—'
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value)
  const date = match
    ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
    : new Date(value)
  if (Number.isNaN(date.getTime())) return value
  return date.toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' })
}

function monthStartValue(): string {
  const now = new Date()
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-01`
}

function titleCase(value: string): string {
  return value
    .replace(/[_-]+/g, ' ')
    .replace(/\b\w/g, (letter) => letter.toUpperCase())
}

/** { data: [...] } | [...] -> [...] */
function unwrapList<T>(res: { data?: T[] } | T[] | null | undefined): T[] {
  if (!res) return []
  if (Array.isArray(res)) return res
  return Array.isArray(res.data) ? res.data : []
}

function buildQuery(params: Record<string, string | number | undefined>): string {
  const query = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) {
    if (value !== undefined && value !== '') query.set(key, String(value))
  }
  const text = query.toString()
  return text ? `?${text}` : ''
}

const cardClass =
  'rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]'
const inputClass =
  'w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary'
const labelClass = 'mb-1 block text-xs font-bold text-text-muted'
const primaryBtnClass =
  'rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-50'
const ghostBtnClass =
  'rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-semibold text-brand-deep hover:bg-white disabled:opacity-50'
const smallBtnClass =
  'rounded-lg border border-white/80 bg-white/80 px-3 py-1.5 text-xs font-semibold text-brand-deep hover:bg-white disabled:opacity-50'
const thClass = 'pb-2 pr-4 font-medium'
const tdClass = 'py-2.5 pr-4'

function ErrorBox({ message, onRetry }: { message: string; onRetry?: () => void }) {
  return (
    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-accent-coral/30 bg-accent-coral/10 px-4 py-3 text-sm font-medium text-accent-coral">
      <span>{message}</span>
      {onRetry ? (
        <button type="button" onClick={onRetry} className={smallBtnClass}>
          Retry
        </button>
      ) : null}
    </div>
  )
}

function Modal({
  title,
  onClose,
  children,
  wide = false,
}: {
  title: string
  onClose: () => void
  children: React.ReactNode
  wide?: boolean
}) {
  useEscapeClose(true, onClose)
  return (
    <div className="fixed inset-0 z-[60] flex items-start justify-center overflow-y-auto bg-ink-dark/40 p-4 backdrop-blur-sm">
      <div
        role="dialog"
        aria-modal="true"
        aria-label={title}
        className={`my-8 w-full ${wide ? 'max-w-3xl' : 'max-w-lg'} rounded-3xl border border-white/80 bg-white/90 p-6 shadow-2xl backdrop-blur-xl`}
      >
        <div className="mb-4 flex items-center justify-between gap-3">
          <h3 className="text-lg font-bold text-ink-dark">{title}</h3>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close"
            className="rounded-lg border border-white/80 bg-white/80 px-2.5 py-1 text-sm font-bold text-text-muted hover:text-ink-dark"
          >
            ✕
          </button>
        </div>
        {children}
      </div>
    </div>
  )
}

function StoreFilter({
  value,
  onChange,
  stores,
  className = 'w-52',
}: {
  value: string
  onChange: (storeId: string) => void
  stores: StoreOption[]
  className?: string
}) {
  if (stores.length === 0) return null
  return (
    <div className={className}>
      <label className={labelClass}>Store</label>
      <GlassySelect
        value={value}
        onChange={onChange}
        options={[
          { value: '', label: 'All Stores' },
          ...stores.map((store) => ({ value: store.id, label: store.name })),
        ]}
      />
    </div>
  )
}

function DateRange({
  dateFrom,
  dateTo,
  onFrom,
  onTo,
}: {
  dateFrom: string
  dateTo: string
  onFrom: (value: string) => void
  onTo: (value: string) => void
}) {
  return (
    <>
      <div className="w-44">
        <label className={labelClass}>Date From</label>
        <GlassyDatePicker value={dateFrom} onChange={onFrom} allowClear placeholder="From date" />
      </div>
      <div className="w-44">
        <label className={labelClass}>Date To</label>
        <GlassyDatePicker value={dateTo} onChange={onTo} allowClear placeholder="To date" />
      </div>
    </>
  )
}

interface SharedProps {
  accounts: Account[]
  stores: StoreOption[]
  storeName: (storeId?: string | null) => string
  showToast: (message: string) => void
  reloadAccounts: () => Promise<void>
}

// ---------------------------------------------------------------- journal

interface DraftLine {
  key: number
  account_id: string
  debit: string
  credit: string
  memo: string
}

let draftKeySeq = 0
function emptyDraftLine(): DraftLine {
  draftKeySeq += 1
  return { key: draftKeySeq, account_id: '', debit: '', credit: '', memo: '' }
}

function JournalTab({ accounts, stores, storeName, showToast }: SharedProps) {
  const [entries, setEntries] = useState<JournalEntry[]>([])
  const [meta, setMeta] = useState<PageMeta>({})
  const [totals, setTotals] = useState<{ debit: number; credit: number } | null>(null)
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [dateFrom, setDateFrom] = useState(monthStartValue())
  const [dateTo, setDateTo] = useState(todayValue())
  const [storeId, setStoreId] = useState('')
  const [sourceType, setSourceType] = useState('')
  const [search, setSearch] = useState('')
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [expandedId, setExpandedId] = useState<string | null>(null)
  const [manualOpen, setManualOpen] = useState(false)
  const [reverseTarget, setReverseTarget] = useState<JournalEntry | null>(null)

  useEffect(() => {
    const timer = window.setTimeout(() => setDebouncedSearch(search.trim()), 300)
    return () => window.clearTimeout(timer)
  }, [search])

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      const query = buildQuery({
        date_from: dateFrom,
        date_to: dateTo,
        store_id: storeId,
        source_type: sourceType,
        search: debouncedSearch,
        page,
        per_page: PAGE_SIZE,
      })
      const res = await api<{
        data?: JournalEntry[]
        meta?: PageMeta & { totals?: { debit?: string | number; credit?: string | number } }
        totals?: { debit?: string | number; credit?: string | number; total_debit?: string | number; total_credit?: string | number }
      } | JournalEntry[]>(`/api/v1/accounting/journal${query}`)
      if (Array.isArray(res)) {
        setEntries(res)
        setMeta({ total: res.length, current_page: 1, last_page: 1 })
        setTotals(null)
      } else {
        setEntries(unwrapList(res))
        setMeta(res.meta ?? { total: (res.data ?? []).length })
        const rawTotals = (res.totals ?? res.meta?.totals) as
          | {
              debit?: string | number
              credit?: string | number
              total_debit?: string | number
              total_credit?: string | number
            }
          | undefined
        setTotals(
          rawTotals
            ? {
                debit: num(rawTotals.debit ?? rawTotals.total_debit),
                credit: num(rawTotals.credit ?? rawTotals.total_credit),
              }
            : null,
        )
      }
    } catch (err) {
      setEntries([])
      setError(err instanceof Error ? err.message : 'Could not load journal entries.')
    } finally {
      setLoading(false)
    }
  }, [dateFrom, dateTo, storeId, sourceType, debouncedSearch, page])

  useEffect(() => {
    void load()
  }, [load])

  const total = meta.total ?? entries.length
  const pageDebit = entries.reduce((sum, entry) => sum + num(entry.total_debit), 0)
  const pageCredit = entries.reduce((sum, entry) => sum + num(entry.total_credit), 0)

  function resetPage<T>(setter: (value: T) => void) {
    return (value: T) => {
      setter(value)
      setPage(1)
    }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <DateRange
          dateFrom={dateFrom}
          dateTo={dateTo}
          onFrom={resetPage(setDateFrom)}
          onTo={resetPage(setDateTo)}
        />
        <StoreFilter value={storeId} onChange={resetPage(setStoreId)} stores={stores} />
        <div className="w-52">
          <label className={labelClass}>Source</label>
          <GlassySelect
            value={sourceType}
            onChange={resetPage(setSourceType)}
            options={[
              { value: '', label: 'All Sources' },
              ...SOURCE_TYPES.map((source) => ({ value: source, label: titleCase(source) })),
            ]}
          />
        </div>
        <div className="min-w-[200px] flex-1">
          <label className={labelClass}>Search</label>
          <input
            type="search"
            value={search}
            onChange={(event) => {
              setSearch(event.target.value)
              setPage(1)
            }}
            placeholder="Entry no or narration..."
            aria-label="Search journal entries"
            className={inputClass}
          />
        </div>
        <button type="button" onClick={() => setManualOpen(true)} className={primaryBtnClass}>
          + Manual Journal
        </button>
      </div>

      {error ? <ErrorBox message={error} onRetry={() => void load()} /> : null}

      <Pagination position="top" page={page} total={total} onPageChange={setPage} />
      <div className={`overflow-x-auto ${loading ? 'opacity-60' : ''}`} aria-busy={loading}>
        <table className="min-w-full text-left text-sm">
          <thead className="border-b border-silver-muted/60 text-text-muted">
            <tr>
              <th className={thClass}>Entry No</th>
              <th className={thClass}>Date</th>
              <th className={thClass}>Source</th>
              <th className={thClass}>Narration</th>
              <th className={thClass}>Store</th>
              <th className={`${thClass} text-right`}>Debit</th>
              <th className={`${thClass} text-right`}>Credit</th>
              <th className={thClass}>Status</th>
              <th className="pb-2">Action</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-silver-muted/40">
            {entries.length === 0 ? (
              <tr>
                <td colSpan={9} className="py-8 text-center text-text-muted">
                  {loading ? 'Loading journal entries…' : 'No journal entries found for this filter.'}
                </td>
              </tr>
            ) : null}
            {entries.map((entry) => (
              <Fragment key={entry.id}>
                <tr className={entry.status === 'reversed' ? 'opacity-60' : ''}>
                  <td className={`${tdClass} font-semibold text-brand-deep`}>
                    <button
                      type="button"
                      onClick={() => setExpandedId(expandedId === entry.id ? null : entry.id)}
                      className="underline decoration-brand-primary/40 underline-offset-2 hover:text-brand-primary"
                      title="Show entry lines"
                    >
                      {entry.entry_no}
                    </button>
                  </td>
                  <td className={`${tdClass} whitespace-nowrap text-text-muted`}>
                    {formatDate(entry.entry_date)}
                  </td>
                  <td className={`${tdClass} whitespace-nowrap text-text-muted`}>
                    {titleCase(entry.source_type)}
                  </td>
                  <td className={`${tdClass} max-w-[280px] text-ink-dark`}>
                    <span className="line-clamp-2">{entry.narration || '—'}</span>
                  </td>
                  <td className={`${tdClass} whitespace-nowrap text-text-muted`}>
                    {entry.store_id ? storeName(entry.store_id) : 'Company'}
                  </td>
                  <td className={`${tdClass} text-right font-medium text-ink-dark`}>
                    {money(entry.total_debit)}
                  </td>
                  <td className={`${tdClass} text-right font-medium text-ink-dark`}>
                    {money(entry.total_credit)}
                  </td>
                  <td className={tdClass}>
                    <span
                      className={`rounded-full px-2.5 py-1 text-xs font-bold ${
                        entry.status === 'reversed'
                          ? 'bg-accent-coral/15 text-accent-coral'
                          : 'bg-emerald-500/15 text-emerald-700'
                      }`}
                    >
                      {titleCase(entry.status)}
                    </span>
                  </td>
                  <td className="py-2.5">
                    <div className="flex gap-1.5">
                      <button
                        type="button"
                        onClick={() => setExpandedId(expandedId === entry.id ? null : entry.id)}
                        className={smallBtnClass}
                      >
                        {expandedId === entry.id ? 'Hide' : 'Lines'}
                      </button>
                      {entry.status !== 'reversed' ? (
                        <button
                          type="button"
                          onClick={() => setReverseTarget(entry)}
                          className="rounded-lg border border-accent-coral/40 bg-white/80 px-3 py-1.5 text-xs font-semibold text-accent-coral hover:bg-accent-coral hover:text-white"
                        >
                          Reverse
                        </button>
                      ) : null}
                    </div>
                  </td>
                </tr>
                {expandedId === entry.id ? (
                  <tr key={`${entry.id}-lines`}>
                    <td colSpan={9} className="bg-white/50 px-4 py-3">
                      {(entry.lines ?? []).length === 0 ? (
                        <p className="text-xs text-text-muted">No lines returned for this entry.</p>
                      ) : (
                        <table className="min-w-full text-left text-sm">
                          <thead className="text-xs text-text-muted">
                            <tr>
                              <th className={thClass}>Account</th>
                              <th className={`${thClass} text-right`}>Debit</th>
                              <th className={`${thClass} text-right`}>Credit</th>
                              <th className="pb-2">Memo</th>
                            </tr>
                          </thead>
                          <tbody className="divide-y divide-silver-muted/30">
                            {(entry.lines ?? []).map((line, index) => (
                              <tr key={line.id ?? index}>
                                <td className={`${tdClass} ${num(line.credit) > 0 ? 'pl-8' : ''} text-ink-dark`}>
                                  {line.account_code ? `${line.account_code} — ` : ''}
                                  {line.account_name || line.account_id}
                                </td>
                                <td className={`${tdClass} text-right`}>{dc(line.debit)}</td>
                                <td className={`${tdClass} text-right`}>{dc(line.credit)}</td>
                                <td className="py-2.5 text-text-muted">{line.memo || '—'}</td>
                              </tr>
                            ))}
                          </tbody>
                        </table>
                      )}
                    </td>
                  </tr>
                ) : null}
              </Fragment>
            ))}
          </tbody>
          {entries.length > 0 ? (
            <tfoot className="border-t-2 border-silver-muted/60 font-bold text-ink-dark">
              <tr>
                <td colSpan={5} className="py-2.5 pr-4 text-right">
                  {totals ? 'Total (all filtered)' : 'Page Total'}
                </td>
                <td className="py-2.5 pr-4 text-right">{money(totals ? totals.debit : pageDebit)}</td>
                <td className="py-2.5 pr-4 text-right">{money(totals ? totals.credit : pageCredit)}</td>
                <td colSpan={2} />
              </tr>
            </tfoot>
          ) : null}
        </table>
      </div>
      <Pagination page={page} total={total} onPageChange={setPage} />

      {manualOpen ? (
        <ManualJournalModal
          accounts={accounts}
          stores={stores}
          onClose={() => setManualOpen(false)}
          onSaved={() => {
            setManualOpen(false)
            showToast('Manual journal entry posted.')
            void load()
          }}
        />
      ) : null}
      {reverseTarget ? (
        <ReverseModal
          entry={reverseTarget}
          onClose={() => setReverseTarget(null)}
          onSaved={() => {
            setReverseTarget(null)
            showToast(`Entry ${reverseTarget.entry_no} reversed.`)
            void load()
          }}
        />
      ) : null}
    </div>
  )
}

function ManualJournalModal({
  accounts,
  stores,
  onClose,
  onSaved,
}: {
  accounts: Account[]
  stores: StoreOption[]
  onClose: () => void
  onSaved: () => void
}) {
  const [entryDate, setEntryDate] = useState(todayValue())
  const [narration, setNarration] = useState('')
  const [storeId, setStoreId] = useState('')
  const [lines, setLines] = useState<DraftLine[]>([emptyDraftLine(), emptyDraftLine()])
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const activeAccounts = accounts.filter((account) => account.is_active !== false)
  const totalDebit = lines.reduce((sum, line) => sum + num(line.debit), 0)
  const totalCredit = lines.reduce((sum, line) => sum + num(line.credit), 0)
  const difference = Math.round((totalDebit - totalCredit) * 100) / 100
  const balanced = totalDebit > 0 && difference === 0
  const linesValid =
    lines.length >= 2 &&
    lines.every(
      (line) =>
        line.account_id !== '' &&
        ((num(line.debit) > 0 && num(line.credit) === 0) ||
          (num(line.credit) > 0 && num(line.debit) === 0)),
    )
  const canSave = balanced && linesValid && entryDate !== '' && !saving

  function updateLine(key: number, patch: Partial<DraftLine>) {
    setLines((prev) => prev.map((line) => (line.key === key ? { ...line, ...patch } : line)))
  }

  async function handleSave(event: React.FormEvent) {
    event.preventDefault()
    if (!canSave) return
    setSaving(true)
    setError(null)
    try {
      await api('/api/v1/accounting/journal/manual', {
        method: 'POST',
        body: JSON.stringify({
          entry_date: entryDate,
          narration: narration.trim(),
          store_id: storeId || null,
          lines: lines.map((line) => ({
            account_id: line.account_id,
            debit: num(line.debit),
            credit: num(line.credit),
            memo: line.memo.trim() || null,
          })),
        }),
      })
      onSaved()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not post the journal entry.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal title="Manual Journal Entry" onClose={onClose} wide>
      <form onSubmit={(event) => void handleSave(event)} className="space-y-4">
        <div className="grid gap-3 sm:grid-cols-3">
          <div>
            <label className={labelClass}>Entry Date *</label>
            <GlassyDatePicker value={entryDate} onChange={setEntryDate} />
          </div>
          <div>
            <label className={labelClass}>Store</label>
            <GlassySelect
              value={storeId}
              onChange={setStoreId}
              options={[
                { value: '', label: 'Company (no store)' },
                ...stores.map((store) => ({ value: store.id, label: store.name })),
              ]}
            />
          </div>
          <div>
            <label className={labelClass}>Narration</label>
            <input
              type="text"
              value={narration}
              onChange={(event) => setNarration(event.target.value)}
              placeholder="Why is this entry posted?"
              className={inputClass}
            />
          </div>
        </div>

        <div className="space-y-2">
          <div className="grid grid-cols-[1fr_120px_120px_1fr_36px] gap-2 text-xs font-bold text-text-muted">
            <span>Account *</span>
            <span>Debit</span>
            <span>Credit</span>
            <span>Memo</span>
            <span />
          </div>
          {lines.map((line) => (
            <div key={line.key} className="grid grid-cols-[1fr_120px_120px_1fr_36px] items-center gap-2">
              <GlassySelect
                value={line.account_id}
                onChange={(value) => updateLine(line.key, { account_id: value })}
                placeholder="Select account"
                options={activeAccounts.map((account) => ({
                  value: account.id,
                  label: `${account.code} — ${account.name}`,
                }))}
              />
              <input
                type="number"
                min={0}
                step="0.01"
                value={line.debit}
                onChange={(event) =>
                  updateLine(line.key, {
                    debit: event.target.value,
                    credit: num(event.target.value) > 0 ? '' : line.credit,
                  })
                }
                placeholder="0.00"
                aria-label="Debit amount"
                className={inputClass}
              />
              <input
                type="number"
                min={0}
                step="0.01"
                value={line.credit}
                onChange={(event) =>
                  updateLine(line.key, {
                    credit: event.target.value,
                    debit: num(event.target.value) > 0 ? '' : line.debit,
                  })
                }
                placeholder="0.00"
                aria-label="Credit amount"
                className={inputClass}
              />
              <input
                type="text"
                value={line.memo}
                onChange={(event) => updateLine(line.key, { memo: event.target.value })}
                placeholder="Memo"
                aria-label="Line memo"
                className={inputClass}
              />
              <button
                type="button"
                disabled={lines.length <= 2}
                onClick={() => setLines((prev) => prev.filter((item) => item.key !== line.key))}
                aria-label="Remove line"
                className="rounded-lg border border-white/80 bg-white/80 py-2 text-sm font-bold text-accent-coral disabled:opacity-40"
              >
                ✕
              </button>
            </div>
          ))}
          <button
            type="button"
            onClick={() => setLines((prev) => [...prev, emptyDraftLine()])}
            className={smallBtnClass}
          >
            + Add Line
          </button>
        </div>

        <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white/70 px-4 py-3 text-sm">
          <span className="font-medium text-text-muted">
            Total Debit <strong className="text-ink-dark">{money(totalDebit)}</strong>
            {'  ·  '}
            Total Credit <strong className="text-ink-dark">{money(totalCredit)}</strong>
          </span>
          {balanced ? (
            <span className="rounded-full bg-emerald-500/15 px-3 py-1 text-xs font-bold text-emerald-700">
              Balanced
            </span>
          ) : (
            <span className="rounded-full bg-accent-coral/15 px-3 py-1 text-xs font-bold text-accent-coral">
              {totalDebit === 0 && totalCredit === 0
                ? 'Enter debit and credit amounts'
                : `Difference ${money(Math.abs(difference))} — debit and credit must match`}
            </span>
          )}
        </div>
        {!linesValid && (totalDebit > 0 || totalCredit > 0) ? (
          <p className="text-xs font-medium text-accent-coral">
            Every line needs an account and either a debit or a credit amount (not both).
          </p>
        ) : null}
        {error ? <ErrorBox message={error} /> : null}

        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={ghostBtnClass}>
            Cancel
          </button>
          <button type="submit" disabled={!canSave} className={primaryBtnClass}>
            {saving ? 'Posting…' : 'Post Entry'}
          </button>
        </div>
      </form>
    </Modal>
  )
}

function ReverseModal({
  entry,
  onClose,
  onSaved,
}: {
  entry: JournalEntry
  onClose: () => void
  onSaved: () => void
}) {
  const [narration, setNarration] = useState('')
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function handleReverse() {
    if (saving) return
    setSaving(true)
    setError(null)
    try {
      await api(`/api/v1/accounting/journal/${entry.id}/reverse`, {
        method: 'POST',
        body: JSON.stringify({ narration: narration.trim() || undefined }),
      })
      onSaved()
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not reverse this entry.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal title={`Reverse Entry ${entry.entry_no}`} onClose={onClose}>
      <div className="space-y-4">
        <p className="text-sm text-text-muted">
          A reversal entry with the opposite debit/credit will be posted and linked to this
          entry. The original entry stays in the journal — entries are never edited or deleted.
        </p>
        <div className="rounded-xl bg-white/70 px-4 py-3 text-sm">
          <p className="font-semibold text-ink-dark">
            {formatDate(entry.entry_date)} · {titleCase(entry.source_type)} ·{' '}
            {money(entry.total_debit)}
          </p>
          <p className="mt-1 text-text-muted">{entry.narration || '—'}</p>
        </div>
        <div>
          <label className={labelClass}>Reversal Narration (optional)</label>
          <input
            type="text"
            value={narration}
            onChange={(event) => setNarration(event.target.value)}
            placeholder={`Reversal of ${entry.entry_no}`}
            className={inputClass}
          />
        </div>
        {error ? <ErrorBox message={error} /> : null}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={ghostBtnClass}>
            Cancel
          </button>
          <button
            type="button"
            disabled={saving}
            onClick={() => void handleReverse()}
            className="rounded-xl bg-gradient-to-r from-accent-coral to-destructive-hover px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-50"
          >
            {saving ? 'Reversing…' : 'Reverse Entry'}
          </button>
        </div>
      </div>
    </Modal>
  )
}

// ------------------------------------------------------- ledger / cash book

function isCashBookAccount(account: Account): boolean {
  const key = account.system_key ?? ''
  return key.startsWith('cash_') || key === 'bank' || key.startsWith('payment_account:')
}

function LedgerTab({
  accounts,
  stores,
  mode,
}: SharedProps & { mode: 'ledger' | 'cash-book' }) {
  const isCashBook = mode === 'cash-book'
  const selectableAccounts = useMemo(() => {
    // History views include deactivated accounts; only posting pickers
    // (manual journal / opening lines) restrict to active accounts.
    if (!isCashBook) return accounts
    // Backend cash book = store/company cash, bank and every payment
    // account chart account (system_key cash_* / bank / payment_account:*).
    const cashLike = accounts.filter(isCashBookAccount)
    if (cashLike.length > 0) return cashLike
    // Fallback only if system_key is absent from the payload.
    return accounts.filter(
      (account) =>
        account.type === 'asset' &&
        /cash|bank|bkash|nagad|rocket|mobile|wallet/i.test(`${account.code} ${account.name}`),
    )
  }, [accounts, isCashBook])

  const [accountId, setAccountId] = useState('')
  const [dateFrom, setDateFrom] = useState(monthStartValue())
  const [dateTo, setDateTo] = useState(todayValue())
  const [storeId, setStoreId] = useState('')
  const [page, setPage] = useState(1)
  const [ledgerRows, setLedgerRows] = useState<LedgerRow[]>([])
  const [ledgerAccount, setLedgerAccount] = useState<Account | null>(null)
  const [ledgerTotals, setLedgerTotals] = useState<{
    opening: number
    debit: number
    credit: number
    closing: number
  } | null>(null)
  const [cashRows, setCashRows] = useState<CashBookRow[]>([])
  const [cashSummary, setCashSummary] = useState<CashSummaryRow[]>([])
  const [cashTotals, setCashTotals] = useState<{ totalIn: number; totalOut: number } | null>(null)
  const [meta, setMeta] = useState<PageMeta>({})
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)

  // Ledger needs one account; cash book defaults to all cash/bank accounts.
  useEffect(() => {
    if (!isCashBook && !accountId && selectableAccounts.length > 0) {
      setAccountId(selectableAccounts[0].id)
    }
  }, [isCashBook, accountId, selectableAccounts])

  const load = useCallback(async () => {
    if (!isCashBook && !accountId) {
      setLedgerRows([])
      setLedgerAccount(null)
      setLedgerTotals(null)
      setMeta({})
      return
    }
    setLoading(true)
    setError(null)
    try {
      const query = buildQuery({
        account_id: accountId,
        date_from: dateFrom,
        date_to: dateTo,
        store_id: storeId,
        page,
        per_page: PAGE_SIZE,
      })
      if (isCashBook) {
        const res = await api<{
          data?: { summary?: CashSummaryRow[]; entries?: CashBookRow[] }
          meta?: PageMeta & { totals?: { total_in?: string | number; total_out?: string | number } }
          totals?: { total_in?: string | number; total_out?: string | number }
        }>(`/api/v1/accounting/cash-book${query}`)
        const entries = res.data?.entries ?? []
        setCashRows(entries)
        setCashSummary(res.data?.summary ?? [])
        setMeta(res.meta ?? { total: entries.length })
        const totals = res.totals ?? res.meta?.totals
        setCashTotals(
          totals
            ? { totalIn: num(totals.total_in), totalOut: num(totals.total_out) }
            : null,
        )
      } else {
        const res = await api<{
          data?: { account?: Account; entries?: LedgerRow[] }
          meta?: PageMeta & {
            totals?: {
              opening_balance?: string | number
              debit?: string | number
              credit?: string | number
              closing_balance?: string | number
            }
          }
          totals?: {
            opening_balance?: string | number
            debit?: string | number
            credit?: string | number
            closing_balance?: string | number
          }
        }>(`/api/v1/accounting/ledger${query}`)
        const entries = res.data?.entries ?? []
        setLedgerRows(entries)
        setLedgerAccount(
          res.data?.account
            ? { ...res.data.account, id: String(res.data.account.id) }
            : null,
        )
        setMeta(res.meta ?? { total: entries.length })
        const totals = res.totals ?? res.meta?.totals
        setLedgerTotals(
          totals
            ? {
                opening: num(totals.opening_balance),
                debit: num(totals.debit),
                credit: num(totals.credit),
                closing: num(totals.closing_balance),
              }
            : null,
        )
      }
    } catch (err) {
      setLedgerRows([])
      setCashRows([])
      setCashSummary([])
      setError(
        err instanceof Error
          ? err.message
          : `Could not load the ${isCashBook ? 'cash book' : 'ledger'}.`,
      )
    } finally {
      setLoading(false)
    }
  }, [accountId, dateFrom, dateTo, storeId, page, isCashBook])

  useEffect(() => {
    void load()
  }, [load])

  const total = meta.total ?? (isCashBook ? cashRows.length : ledgerRows.length)

  function resetPage<T>(setter: (value: T) => void) {
    return (value: T) => {
      setter(value)
      setPage(1)
    }
  }

  function selectCashAccount(nextId: string) {
    setAccountId(nextId)
    setPage(1)
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <div className="min-w-[260px] flex-1 sm:max-w-sm">
          <label className={labelClass}>{isCashBook ? 'Cash / Bank Account' : 'Account'} *</label>
          <GlassySelect
            value={accountId}
            onChange={resetPage(setAccountId)}
            placeholder={
              selectableAccounts.length === 0
                ? 'No accounts loaded'
                : isCashBook
                  ? 'All Cash / Bank Accounts'
                  : 'Select account'
            }
            options={[
              ...(isCashBook ? [{ value: '', label: 'All Cash / Bank Accounts' }] : []),
              ...selectableAccounts.map((account) => ({
                value: account.id,
                label: `${account.code} — ${account.name}${account.store_name ? ` (${account.store_name})` : ''}${account.is_active === false ? ' (Inactive)' : ''}`,
              })),
            ]}
          />
        </div>
        <DateRange
          dateFrom={dateFrom}
          dateTo={dateTo}
          onFrom={resetPage(setDateFrom)}
          onTo={resetPage(setDateTo)}
        />
        <StoreFilter value={storeId} onChange={resetPage(setStoreId)} stores={stores} />
      </div>

      {error ? <ErrorBox message={error} onRetry={() => void load()} /> : null}

      {isCashBook ? (
        <>
          {cashTotals ? (
            <div className="grid gap-3 sm:grid-cols-3">
              <div className="rounded-2xl border border-white/80 bg-emerald-500/10 p-4">
                <p className="text-xs font-bold uppercase tracking-wider text-emerald-700">Total Money In</p>
                <p className="mt-1 text-xl font-bold text-ink-dark">{money(cashTotals.totalIn)}</p>
              </div>
              <div className="rounded-2xl border border-white/80 bg-accent-coral/10 p-4">
                <p className="text-xs font-bold uppercase tracking-wider text-accent-coral">Total Money Out</p>
                <p className="mt-1 text-xl font-bold text-ink-dark">{money(cashTotals.totalOut)}</p>
              </div>
              <div className="rounded-2xl border border-white/80 bg-brand-primary/10 p-4">
                <p className="text-xs font-bold uppercase tracking-wider text-brand-deep">Net Movement</p>
                <p className={`mt-1 text-xl font-bold ${cashTotals.totalIn - cashTotals.totalOut < 0 ? 'text-accent-coral' : 'text-ink-dark'}`}>
                  {money(cashTotals.totalIn - cashTotals.totalOut)}
                </p>
              </div>
            </div>
          ) : null}

          {cashSummary.length > 0 ? (
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
              {cashSummary.map((row) => {
                const selected = accountId === String(row.account_id)
                const closing = num(row.closing_balance)
                return (
                  <button
                    key={String(row.account_id)}
                    type="button"
                    onClick={() => selectCashAccount(selected ? '' : String(row.account_id))}
                    title={selected ? 'Show all cash / bank accounts' : `Show only ${row.name}`}
                    className={`rounded-2xl border p-4 text-left transition ${
                      selected
                        ? 'border-brand-primary bg-brand-primary/10 ring-2 ring-brand-primary/30'
                        : 'border-white/80 bg-white/55 hover:bg-white/80'
                    }`}
                  >
                    <span className="block truncate text-sm font-bold text-ink-dark" title={row.name}>
                      {row.name}
                    </span>
                    <span className="mt-0.5 block text-xs text-text-muted">
                      {row.code}
                      {row.store_name ? ` · ${row.store_name}` : ' · Company'}
                    </span>
                    <span className="mt-3 grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                      <span className="text-text-muted">Opening</span>
                      <span className="text-right font-medium text-ink-dark">{money(row.opening_balance)}</span>
                      <span className="text-text-muted">Money In</span>
                      <span className="text-right font-medium text-emerald-700">{money(row.total_in)}</span>
                      <span className="text-text-muted">Money Out</span>
                      <span className="text-right font-medium text-accent-coral">{money(row.total_out)}</span>
                      <span className="font-bold text-ink-dark">Closing</span>
                      <span className={`text-right font-bold ${closing < 0 ? 'text-accent-coral' : 'text-ink-dark'}`}>
                        {money(closing)}
                      </span>
                    </span>
                  </button>
                )
              })}
            </div>
          ) : null}

          <Pagination position="top" page={page} total={total} onPageChange={setPage} />
          <div className={`overflow-x-auto ${loading ? 'opacity-60' : ''}`} aria-busy={loading}>
            <table className="min-w-full text-left text-sm">
              <thead className="border-b border-silver-muted/60 text-text-muted">
                <tr>
                  <th className={thClass}>Date</th>
                  <th className={thClass}>Entry No</th>
                  <th className={thClass}>Account</th>
                  <th className={thClass}>Narration</th>
                  <th className={`${thClass} text-right`}>Money In</th>
                  <th className={`${thClass} text-right`}>Money Out</th>
                  <th className="pb-2 text-right font-medium">Running Balance</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {cashRows.length === 0 ? (
                  <tr>
                    <td colSpan={7} className="py-8 text-center text-text-muted">
                      {loading ? 'Loading cash book…' : 'No cash / bank entries in this period.'}
                    </td>
                  </tr>
                ) : null}
                {cashRows.map((row, index) => (
                  <tr key={row.line_id ?? `${row.entry_no ?? 'row'}-${index}`}>
                    <td className={`${tdClass} whitespace-nowrap text-text-muted`}>
                      {formatDate(row.entry_date)}
                    </td>
                    <td className={`${tdClass} font-medium text-brand-deep`}>{row.entry_no || '—'}</td>
                    <td className={`${tdClass} whitespace-nowrap text-ink-dark`}>
                      {row.account_name || '—'}
                      {row.store_name ? (
                        <span className="block text-xs text-text-muted">{row.store_name}</span>
                      ) : null}
                    </td>
                    <td className={`${tdClass} max-w-[300px] text-ink-dark`}>
                      <span className="line-clamp-2">{row.narration || row.memo || '—'}</span>
                    </td>
                    <td className={`${tdClass} text-right font-medium text-emerald-700`}>{dc(row.money_in)}</td>
                    <td className={`${tdClass} text-right font-medium text-accent-coral`}>{dc(row.money_out)}</td>
                    <td
                      className={`py-2.5 text-right font-semibold ${
                        num(row.running_balance) < 0 ? 'text-accent-coral' : 'text-ink-dark'
                      }`}
                    >
                      {money(row.running_balance)}
                    </td>
                  </tr>
                ))}
              </tbody>
              {cashRows.length > 0 && cashTotals ? (
                <tfoot className="border-t-2 border-silver-muted/60 font-bold text-ink-dark">
                  <tr>
                    <td colSpan={4} className="py-2.5 pr-4 text-right">
                      Total (all filtered)
                    </td>
                    <td className="py-2.5 pr-4 text-right">{money(cashTotals.totalIn)}</td>
                    <td className="py-2.5 pr-4 text-right">{money(cashTotals.totalOut)}</td>
                    <td className="py-2.5" />
                  </tr>
                </tfoot>
              ) : null}
            </table>
          </div>
          <p className="text-xs text-text-muted">
            Running balance is per account. Click a summary card to see only that account;
            click it again to see all accounts.
          </p>
          <Pagination page={page} total={total} onPageChange={setPage} />
        </>
      ) : !accountId && !loading ? (
        <p className="py-6 text-center text-sm text-text-muted">
          Select an account to see its ledger.
        </p>
      ) : (
        <>
          {ledgerAccount ? (
            <p className="text-sm text-text-muted">
              <strong className="text-ink-dark">
                {ledgerAccount.code} — {ledgerAccount.name}
              </strong>
              {' · '}
              {titleCase(ledgerAccount.type)}
              {' · '}
              {ledgerAccount.store_name || 'Company'}
            </p>
          ) : null}
          {ledgerTotals ? (
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
              {[
                { label: 'Opening Balance', value: ledgerTotals.opening },
                { label: 'Total Debit', value: ledgerTotals.debit },
                { label: 'Total Credit', value: ledgerTotals.credit },
                { label: 'Closing Balance', value: ledgerTotals.closing },
              ].map((card) => (
                <div key={card.label} className="rounded-2xl border border-white/80 bg-white/55 p-4">
                  <p className="text-xs font-bold uppercase tracking-wider text-text-muted">{card.label}</p>
                  <p className={`mt-1 text-xl font-bold ${card.value < 0 ? 'text-accent-coral' : 'text-ink-dark'}`}>
                    {money(card.value)}
                  </p>
                </div>
              ))}
            </div>
          ) : null}

          <Pagination position="top" page={page} total={total} onPageChange={setPage} />
          <div className={`overflow-x-auto ${loading ? 'opacity-60' : ''}`} aria-busy={loading}>
            <table className="min-w-full text-left text-sm">
              <thead className="border-b border-silver-muted/60 text-text-muted">
                <tr>
                  <th className={thClass}>Date</th>
                  <th className={thClass}>Entry No</th>
                  <th className={thClass}>Narration</th>
                  <th className={`${thClass} text-right`}>Debit</th>
                  <th className={`${thClass} text-right`}>Credit</th>
                  <th className="pb-2 text-right font-medium">Running Balance</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {ledgerTotals && page === 1 ? (
                  <tr className="bg-white/50 font-semibold text-ink-dark">
                    <td className={tdClass}>{dateFrom ? formatDate(dateFrom) : '—'}</td>
                    <td className={tdClass}>—</td>
                    <td className={tdClass}>Opening Balance</td>
                    <td className={`${tdClass} text-right`}>—</td>
                    <td className={`${tdClass} text-right`}>—</td>
                    <td className="py-2.5 text-right">{money(ledgerTotals.opening)}</td>
                  </tr>
                ) : null}
                {ledgerRows.length === 0 ? (
                  <tr>
                    <td colSpan={6} className="py-8 text-center text-text-muted">
                      {loading ? 'Loading ledger…' : 'No entries for this account in this period.'}
                    </td>
                  </tr>
                ) : null}
                {ledgerRows.map((row, index) => (
                  <tr key={row.line_id ?? `${row.entry_no ?? 'row'}-${index}`}>
                    <td className={`${tdClass} whitespace-nowrap text-text-muted`}>
                      {formatDate(row.entry_date)}
                    </td>
                    <td className={`${tdClass} font-medium text-brand-deep`}>{row.entry_no || '—'}</td>
                    <td className={`${tdClass} max-w-[340px] text-ink-dark`}>
                      <span className="line-clamp-2">{row.narration || row.memo || '—'}</span>
                      {row.store_name ? (
                        <span className="block text-xs text-text-muted">{row.store_name}</span>
                      ) : null}
                    </td>
                    <td className={`${tdClass} text-right`}>{dc(row.debit)}</td>
                    <td className={`${tdClass} text-right`}>{dc(row.credit)}</td>
                    <td
                      className={`py-2.5 text-right font-semibold ${
                        num(row.running_balance) < 0 ? 'text-accent-coral' : 'text-ink-dark'
                      }`}
                    >
                      {money(row.running_balance)}
                    </td>
                  </tr>
                ))}
              </tbody>
              {ledgerRows.length > 0 && ledgerTotals ? (
                <tfoot className="border-t-2 border-silver-muted/60 font-bold text-ink-dark">
                  <tr>
                    <td colSpan={3} className="py-2.5 pr-4 text-right">
                      Total (all filtered)
                    </td>
                    <td className="py-2.5 pr-4 text-right">{money(ledgerTotals.debit)}</td>
                    <td className="py-2.5 pr-4 text-right">{money(ledgerTotals.credit)}</td>
                    <td className="py-2.5 text-right">{money(ledgerTotals.closing)}</td>
                  </tr>
                </tfoot>
              ) : null}
            </table>
          </div>
          <Pagination page={page} total={total} onPageChange={setPage} />
        </>
      )}
    </div>
  )
}

// ---------------------------------------------------------- trial balance

function TrialBalanceTab({ stores }: SharedProps) {
  const [dateTo, setDateTo] = useState(todayValue())
  const [storeId, setStoreId] = useState('')
  const [rows, setRows] = useState<TrialRow[]>([])
  const [totals, setTotals] = useState<{ debit: number; credit: number; balanced: boolean } | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      const query = buildQuery({ date_to: dateTo, store_id: storeId })
      const res = await api<{
        data?: {
          rows?: TrialRow[]
          total_debit?: string | number
          total_credit?: string | number
          balanced?: boolean
        }
      }>(`/api/v1/accounting/trial-balance${query}`)
      const list = res.data?.rows ?? []
      setRows(list)
      setTotals(
        res.data && (res.data.total_debit !== undefined || res.data.total_credit !== undefined)
          ? {
              debit: num(res.data.total_debit),
              credit: num(res.data.total_credit),
              balanced:
                res.data.balanced ??
                Math.round((num(res.data.total_debit) - num(res.data.total_credit)) * 100) === 0,
            }
          : null,
      )
    } catch (err) {
      setRows([])
      setTotals(null)
      setError(err instanceof Error ? err.message : 'Could not load the trial balance.')
    } finally {
      setLoading(false)
    }
  }, [dateTo, storeId])

  useEffect(() => {
    void load()
  }, [load])

  const sortedRows = [...rows].sort((a, b) => String(a.code).localeCompare(String(b.code)))
  const totalDebit = totals?.debit ?? rows.reduce((sum, row) => sum + num(row.debit), 0)
  const totalCredit = totals?.credit ?? rows.reduce((sum, row) => sum + num(row.credit), 0)
  const balanced = totals?.balanced ?? Math.round((totalDebit - totalCredit) * 100) === 0

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <div className="w-44">
          <label className={labelClass}>Balance As Of</label>
          <GlassyDatePicker value={dateTo} onChange={setDateTo} allowClear placeholder="To date" />
        </div>
        <StoreFilter value={storeId} onChange={setStoreId} stores={stores} />
        <span
          className={`mb-1 rounded-full px-3 py-1.5 text-xs font-bold ${
            balanced
              ? 'bg-emerald-500/15 text-emerald-700'
              : 'bg-accent-coral/15 text-accent-coral'
          }`}
        >
          {balanced
            ? 'Balanced — total debit equals total credit'
            : `Not balanced — difference ${money(Math.abs(totalDebit - totalCredit))}`}
        </span>
      </div>

      {error ? <ErrorBox message={error} onRetry={() => void load()} /> : null}

      <div className={`overflow-x-auto ${loading ? 'opacity-60' : ''}`} aria-busy={loading}>
        <table className="min-w-full text-left text-sm">
          <thead className="border-b border-silver-muted/60 text-text-muted">
            <tr>
              <th className={thClass}>Code</th>
              <th className={thClass}>Account</th>
              <th className={thClass}>Type</th>
              <th className={`${thClass} text-right`}>Debit</th>
              <th className="pb-2 text-right font-medium">Credit</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-silver-muted/40">
            {sortedRows.length === 0 ? (
              <tr>
                <td colSpan={5} className="py-8 text-center text-text-muted">
                  {loading ? 'Loading trial balance…' : 'No account balances yet.'}
                </td>
              </tr>
            ) : null}
            {sortedRows.map((row) => (
              <tr key={row.account_id}>
                <td className={`${tdClass} font-medium text-brand-deep`}>{row.code}</td>
                <td className={`${tdClass} text-ink-dark`}>
                  {row.name}
                  {row.store_name ? (
                    <span className="block text-xs text-text-muted">{row.store_name}</span>
                  ) : null}
                </td>
                <td className={`${tdClass} text-text-muted`}>{titleCase(row.type)}</td>
                <td className={`${tdClass} text-right`}>{dc(row.debit)}</td>
                <td className="py-2.5 text-right">{dc(row.credit)}</td>
              </tr>
            ))}
          </tbody>
          {sortedRows.length > 0 ? (
            <tfoot className="border-t-2 border-silver-muted/60 font-bold text-ink-dark">
              <tr>
                <td colSpan={3} className="py-2.5 pr-4 text-right">
                  Total
                </td>
                <td className="py-2.5 pr-4 text-right">{money(totalDebit)}</td>
                <td className="py-2.5 text-right">{money(totalCredit)}</td>
              </tr>
            </tfoot>
          ) : null}
        </table>
      </div>
    </div>
  )
}

// ----------------------------------------------------------- profit & loss

interface ProfitLossLine {
  account_id?: string
  code?: string
  name: string
  amount: number
}

interface ProfitLossSummary {
  sales: number
  salesReturn: number
  discount: number
  netSales: number
  cogs: number
  grossProfit: number
  totalIncome: number
  totalExpense: number
  netProfit: number
}

interface ProfitLossData {
  income: ProfitLossLine[]
  expenses: ProfitLossLine[]
  summary: ProfitLossSummary
}

function ProfitLossTab({ stores }: SharedProps) {
  const [dateFrom, setDateFrom] = useState(monthStartValue())
  const [dateTo, setDateTo] = useState(todayValue())
  const [storeId, setStoreId] = useState('')
  const [data, setData] = useState<ProfitLossData | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const load = useCallback(async () => {
    setLoading(true)
    setError(null)
    try {
      const query = buildQuery({ date_from: dateFrom, date_to: dateTo, store_id: storeId })
      const res = await api<{
        data?: {
          income?: Array<{ account_id?: string; code?: string; name: string; amount: string | number }>
          expenses?: Array<{ account_id?: string; code?: string; name: string; amount: string | number }>
          summary?: {
            sales?: string | number
            sales_return?: string | number
            discount?: string | number
            net_sales?: string | number
            cogs?: string | number
            gross_profit?: string | number
            total_income?: string | number
            total_expense?: string | number
            net_profit?: string | number
          }
        }
      }>(`/api/v1/accounting/profit-loss${query}`)
      const raw = res.data ?? {}
      const toLines = (
        lines: Array<{ account_id?: string; code?: string; name: string; amount: string | number }> | undefined,
      ): ProfitLossLine[] =>
        (lines ?? []).map((line) => ({
          account_id: line.account_id,
          code: line.code,
          name: line.name,
          // Return / discount income lines arrive negative — keep the sign.
          amount: num(line.amount),
        }))
      const income = toLines(raw.income)
      const expenses = toLines(raw.expenses)
      const summary = raw.summary ?? {}
      const totalIncome =
        summary.total_income !== undefined
          ? num(summary.total_income)
          : income.reduce((sum, line) => sum + line.amount, 0)
      const totalExpense =
        summary.total_expense !== undefined
          ? num(summary.total_expense)
          : expenses.reduce((sum, line) => sum + line.amount, 0)
      setData({
        income,
        expenses,
        summary: {
          sales: num(summary.sales),
          salesReturn: num(summary.sales_return),
          discount: num(summary.discount),
          netSales: num(summary.net_sales),
          cogs: num(summary.cogs),
          grossProfit: num(summary.gross_profit),
          totalIncome,
          totalExpense,
          netProfit:
            summary.net_profit !== undefined
              ? num(summary.net_profit)
              : totalIncome - totalExpense,
        },
      })
    } catch (err) {
      setData(null)
      setError(err instanceof Error ? err.message : 'Could not load profit & loss.')
    } finally {
      setLoading(false)
    }
  }, [dateFrom, dateTo, storeId])

  useEffect(() => {
    void load()
  }, [load])

  function renderColumn(title: string, lines: ProfitLossLine[], total: number, totalLabel: string) {
    return (
      <div className="rounded-2xl border border-white/80 bg-white/55 p-5">
        <h3 className="mb-3 text-sm font-bold uppercase tracking-wider text-brand-primary">
          {title}
        </h3>
        {lines.length === 0 ? (
          <p className="py-4 text-sm text-text-muted">No {title.toLowerCase()} in this period.</p>
        ) : (
          <table className="min-w-full text-left text-sm">
            <tbody className="divide-y divide-silver-muted/40">
              {lines.map((line, index) => (
                <tr key={line.account_id ?? `${line.name}-${index}`}>
                  <td className={`${tdClass} text-ink-dark`}>
                    {line.code ? <span className="text-text-muted">{line.code} — </span> : null}
                    {line.name}
                  </td>
                  <td
                    className={`py-2.5 text-right font-medium ${
                      line.amount < 0 ? 'text-accent-coral' : 'text-ink-dark'
                    }`}
                  >
                    {money(line.amount)}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        <div className="mt-3 flex items-center justify-between border-t-2 border-silver-muted/60 pt-3 font-bold text-ink-dark">
          <span>{totalLabel}</span>
          <span>{money(total)}</span>
        </div>
      </div>
    )
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <DateRange dateFrom={dateFrom} dateTo={dateTo} onFrom={setDateFrom} onTo={setDateTo} />
        <StoreFilter value={storeId} onChange={setStoreId} stores={stores} />
      </div>

      {error ? <ErrorBox message={error} onRetry={() => void load()} /> : null}

      <div className={loading ? 'opacity-60' : ''} aria-busy={loading}>
        {data ? (
          <div className="space-y-4">
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
              {[
                { label: 'Sales', value: data.summary.sales },
                { label: 'Sales Return', value: data.summary.salesReturn === 0 ? 0 : -data.summary.salesReturn },
                { label: 'Discount', value: data.summary.discount === 0 ? 0 : -data.summary.discount },
                { label: 'Net Sales', value: data.summary.netSales },
                { label: 'COGS', value: data.summary.cogs },
                { label: 'Gross Profit', value: data.summary.grossProfit },
                { label: 'Total Income', value: data.summary.totalIncome },
                { label: 'Total Expense', value: data.summary.totalExpense },
              ].map((card) => (
                <div key={card.label} className="rounded-2xl border border-white/80 bg-white/55 p-4">
                  <p className="text-xs font-bold uppercase tracking-wider text-text-muted">{card.label}</p>
                  <p className={`mt-1 text-xl font-bold ${card.value < 0 ? 'text-accent-coral' : 'text-ink-dark'}`}>
                    {money(card.value)}
                  </p>
                </div>
              ))}
            </div>
            <div className="grid gap-4 lg:grid-cols-2">
              {renderColumn('Income', data.income, data.summary.totalIncome, 'Total Income')}
              {renderColumn('Expenses', data.expenses, data.summary.totalExpense, 'Total Expense')}
            </div>
            <p className="text-xs text-text-muted">
              Sales Return and Discount are deductions: they appear as negative income lines
              above, and Net Sales = Sales − Sales Return − Discount. COGS is included in
              Total Expense.
            </p>
            <div
              className={`flex flex-wrap items-center justify-between gap-3 rounded-2xl px-6 py-5 text-white shadow-brand ${
                data.summary.netProfit >= 0
                  ? 'bg-gradient-to-r from-emerald-600 to-emerald-500'
                  : 'bg-gradient-to-r from-accent-coral to-destructive-hover'
              }`}
            >
              <span className="text-sm font-bold uppercase tracking-wider">
                {data.summary.netProfit >= 0 ? 'Net Profit' : 'Net Loss'}
              </span>
              <span className="text-2xl font-bold">{money(data.summary.netProfit)}</span>
            </div>
            <p className="text-xs text-text-muted">
              Profit &amp; Loss comes from journal entries. Returns are recorded on the return
              date, so a period can differ slightly from the Sell Report.
            </p>
          </div>
        ) : (
          <p className="py-8 text-center text-sm text-text-muted">
            {loading ? 'Loading profit & loss…' : 'No profit & loss data for this period.'}
          </p>
        )}
      </div>
    </div>
  )
}

// ------------------------------------------------------- chart of accounts

function AccountsTab({ accounts, stores, storeName, showToast, reloadAccounts }: SharedProps) {
  const [search, setSearch] = useState('')
  const [page, setPage] = useState(1)
  const [formOpen, setFormOpen] = useState(false)
  const [editing, setEditing] = useState<Account | null>(null)
  const [togglingId, setTogglingId] = useState<string | null>(null)

  const filtered = accounts
    .filter((account) => {
      const term = search.trim().toLowerCase()
      if (!term) return true
      return (
        account.code.toLowerCase().includes(term) ||
        account.name.toLowerCase().includes(term) ||
        account.type.toLowerCase().includes(term) ||
        (account.store_name ?? '').toLowerCase().includes(term)
      )
    })
    .sort((a, b) => String(a.code).localeCompare(String(b.code)))
  const safePage = Math.min(page, Math.max(1, Math.ceil(filtered.length / PAGE_SIZE)))
  const paged = filtered.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)

  async function toggleActive(account: Account) {
    if (togglingId) return
    const nextActive = account.is_active === false
    setTogglingId(account.id)
    try {
      await api(`/api/v1/accounting/accounts/${account.id}`, {
        method: 'PATCH',
        body: JSON.stringify({ is_active: nextActive }),
      })
      showToast(
        nextActive
          ? `Account "${account.name}" activated.`
          : `Account "${account.name}" deactivated. Past entries stay untouched.`,
      )
      await reloadAccounts()
    } catch (err) {
      showToast(err instanceof Error ? err.message : 'Could not update the account.')
    } finally {
      setTogglingId(null)
    }
  }

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-end gap-3">
        <div className="min-w-[220px] flex-1 sm:max-w-md">
          <label className={labelClass}>Search Accounts</label>
          <input
            type="search"
            value={search}
            onChange={(event) => {
              setSearch(event.target.value)
              setPage(1)
            }}
            placeholder="Code, name or type..."
            aria-label="Search accounts"
            className={inputClass}
          />
        </div>
        <button
          type="button"
          onClick={() => {
            setEditing(null)
            setFormOpen(true)
          }}
          className={primaryBtnClass}
        >
          + Add Account
        </button>
      </div>

      <Pagination position="top" page={safePage} total={filtered.length} onPageChange={setPage} />
      <div className="overflow-x-auto">
        <table className="min-w-full text-left text-sm">
          <thead className="border-b border-silver-muted/60 text-text-muted">
            <tr>
              <th className={thClass}>Code</th>
              <th className={thClass}>Account Name</th>
              <th className={thClass}>Type</th>
              <th className={thClass}>Store</th>
              <th className={`${thClass} text-right`}>Balance</th>
              <th className={thClass}>Status</th>
              <th className="pb-2">Action</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-silver-muted/40">
            {paged.length === 0 ? (
              <tr>
                <td colSpan={7} className="py-8 text-center text-text-muted">
                  {accounts.length === 0
                    ? 'No accounts yet. The chart of accounts is created with the accounting setup.'
                    : 'No accounts match this search.'}
                </td>
              </tr>
            ) : null}
            {paged.map((account) => {
              const inactive = account.is_active === false
              return (
                <tr key={account.id} className={inactive ? 'opacity-55' : ''}>
                  <td className={`${tdClass} font-semibold text-brand-deep`}>{account.code}</td>
                  <td className={`${tdClass} font-medium text-ink-dark`}>
                    {account.name}
                    {account.is_system ? (
                      <span className="ml-2 rounded-full bg-brand-primary/15 px-2 py-0.5 text-[11px] font-bold text-brand-deep">
                        System
                      </span>
                    ) : null}
                  </td>
                  <td className={`${tdClass} text-text-muted`}>{titleCase(account.type)}</td>
                  <td className={`${tdClass} text-text-muted`}>
                    {account.store_name || (account.store_id ? storeName(account.store_id) : 'Company')}
                  </td>
                  <td
                    className={`${tdClass} text-right font-semibold ${
                      num(account.balance) < 0 ? 'text-accent-coral' : 'text-ink-dark'
                    }`}
                    title={
                      account.debit_total !== undefined || account.credit_total !== undefined
                        ? `Debit total ${money(account.debit_total)} · Credit total ${money(account.credit_total)}`
                        : undefined
                    }
                  >
                    {account.balance === undefined ? '—' : money(Math.abs(num(account.balance)))}
                    {num(account.balance) !== 0 ? (
                      <span className="ml-1 text-[11px] font-bold text-text-muted">
                        {num(account.balance) > 0 ? 'Dr' : 'Cr'}
                      </span>
                    ) : null}
                  </td>
                  <td className={tdClass}>
                    <span
                      className={`rounded-full px-2.5 py-1 text-xs font-bold ${
                        inactive
                          ? 'bg-accent-coral/15 text-accent-coral'
                          : 'bg-emerald-500/15 text-emerald-700'
                      }`}
                    >
                      {inactive ? 'Inactive' : 'Active'}
                    </span>
                  </td>
                  <td className="py-2.5">
                    {account.is_system ? (
                      <span className="text-xs text-text-muted" title="System accounts cannot be renamed or deactivated">
                        Protected
                      </span>
                    ) : (
                      <div className="flex gap-1.5">
                        <button
                          type="button"
                          onClick={() => {
                            setEditing(account)
                            setFormOpen(true)
                          }}
                          className={smallBtnClass}
                        >
                          Rename
                        </button>
                        <button
                          type="button"
                          disabled={togglingId === account.id}
                          onClick={() => void toggleActive(account)}
                          className={
                            inactive
                              ? smallBtnClass
                              : 'rounded-lg border border-accent-coral/40 bg-white/80 px-3 py-1.5 text-xs font-semibold text-accent-coral hover:bg-accent-coral hover:text-white disabled:opacity-50'
                          }
                        >
                          {togglingId === account.id
                            ? 'Saving…'
                            : inactive
                              ? 'Activate'
                              : 'Deactivate'}
                        </button>
                      </div>
                    )}
                  </td>
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>
      <Pagination page={safePage} total={filtered.length} onPageChange={setPage} />

      {formOpen ? (
        <AccountFormModal
          account={editing}
          stores={stores}
          onClose={() => setFormOpen(false)}
          onSaved={async (message) => {
            setFormOpen(false)
            showToast(message)
            await reloadAccounts()
          }}
        />
      ) : null}
    </div>
  )
}

function AccountFormModal({
  account,
  stores,
  onClose,
  onSaved,
}: {
  account: Account | null
  stores: StoreOption[]
  onClose: () => void
  onSaved: (message: string) => Promise<void>
}) {
  const [code, setCode] = useState(account?.code ?? '')
  const [name, setName] = useState(account?.name ?? '')
  const [type, setType] = useState(account?.type ?? 'expense')
  const [storeId, setStoreId] = useState(account?.store_id ?? '')
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function handleSave(event: React.FormEvent) {
    event.preventDefault()
    if (saving || !name.trim()) return
    setSaving(true)
    setError(null)
    try {
      if (account) {
        await api(`/api/v1/accounting/accounts/${account.id}`, {
          method: 'PATCH',
          body: JSON.stringify({ name: name.trim() }),
        })
        await onSaved(`Account renamed to "${name.trim()}".`)
      } else {
        await api('/api/v1/accounting/accounts', {
          method: 'POST',
          body: JSON.stringify({
            code: code.trim() || undefined,
            name: name.trim(),
            type,
            store_id: storeId || null,
          }),
        })
        await onSaved(`Account "${name.trim()}" added.`)
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not save the account.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal title={account ? 'Rename Account' : 'Add Account'} onClose={onClose}>
      <form onSubmit={(event) => void handleSave(event)} className="space-y-4">
        {!account ? (
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <label className={labelClass}>Code (auto if blank)</label>
              <input
                type="text"
                value={code}
                onChange={(event) => setCode(event.target.value)}
                placeholder="e.g. 5150"
                className={inputClass}
              />
            </div>
            <div>
              <label className={labelClass}>Type *</label>
              <GlassySelect
                value={type}
                onChange={setType}
                options={ACCOUNT_TYPES.map((accountType) => ({
                  value: accountType,
                  label: titleCase(accountType),
                }))}
              />
            </div>
          </div>
        ) : null}
        <div>
          <label className={labelClass}>Account Name *</label>
          <input
            type="text"
            value={name}
            onChange={(event) => setName(event.target.value)}
            placeholder="e.g. Marketing Expense"
            required
            className={inputClass}
          />
        </div>
        {!account && stores.length > 0 ? (
          <div>
            <label className={labelClass}>Store</label>
            <GlassySelect
              value={storeId}
              onChange={setStoreId}
              options={[
                { value: '', label: 'Company (all stores)' },
                ...stores.map((store) => ({ value: store.id, label: store.name })),
              ]}
            />
          </div>
        ) : null}
        {error ? <ErrorBox message={error} /> : null}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onClose} className={ghostBtnClass}>
            Cancel
          </button>
          <button type="submit" disabled={saving} className={primaryBtnClass}>
            {saving ? 'Saving…' : account ? 'Save Name' : 'Add Account'}
          </button>
        </div>
      </form>
    </Modal>
  )
}

// --------------------------------------------------------- opening balance

interface OpeningLine {
  key: number
  account_id: string
  account_code?: string | null
  account_name: string
  debit: string
  credit: string
  customer_id?: string | null
  supplier_id?: string | null
  store_id?: string | null
  memo: string
}

interface OpeningSuggestLine {
  account_id: string
  account_code?: string | null
  account_name?: string | null
  debit?: string | number
  credit?: string | number
  customer_id?: string | null
  supplier_id?: string | null
  store_id?: string | null
  memo?: string | null
}

function OpeningTab({ accounts, storeName, showToast, reloadAccounts }: SharedProps) {
  const [entryDate, setEntryDate] = useState(monthStartValue())
  const [lines, setLines] = useState<OpeningLine[]>([])
  const [loaded, setLoaded] = useState(false)
  const [loading, setLoading] = useState(false)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [confirmOpen, setConfirmOpen] = useState(false)
  const [alreadyPosted, setAlreadyPosted] = useState(false)
  const [postedEntry, setPostedEntry] = useState<JournalEntry | null>(null)
  const [notes, setNotes] = useState<string[]>([])
  const [suggestedTotals, setSuggestedTotals] = useState<{ debit: number; credit: number } | null>(null)

  const totalDebit = lines.reduce((sum, line) => sum + num(line.debit), 0)
  const totalCredit = lines.reduce((sum, line) => sum + num(line.credit), 0)
  const difference = Math.round((totalDebit - totalCredit) * 100) / 100
  const balanced = totalDebit > 0 && difference === 0
  const isFirstOfMonth = /^\d{4}-\d{2}-01$/.test(entryDate)
  const validLineCount = lines.filter(
    (line) => line.account_id && (num(line.debit) > 0 || num(line.credit) > 0),
  ).length
  const canPost =
    loaded && !alreadyPosted && balanced && isFirstOfMonth && validLineCount >= 2 && !saving

  async function loadSuggestion() {
    setLoading(true)
    setError(null)
    try {
      const res = await api<{
        data?: {
          already_posted?: boolean
          entry?: JournalEntry | null
          suggested_date?: string
          lines?: OpeningSuggestLine[]
          totals?: { debit?: string | number; credit?: string | number }
          notes?: string[]
        }
      }>('/api/v1/accounting/opening/suggest')
      const suggestion = res.data ?? {}
      setAlreadyPosted(suggestion.already_posted === true)
      setPostedEntry(suggestion.entry ?? null)
      setNotes(suggestion.notes ?? [])
      setSuggestedTotals(
        suggestion.totals
          ? { debit: num(suggestion.totals.debit), credit: num(suggestion.totals.credit) }
          : null,
      )
      if (suggestion.already_posted && suggestion.entry?.entry_date) {
        setEntryDate(suggestion.entry.entry_date)
      } else if (suggestion.suggested_date) {
        setEntryDate(suggestion.suggested_date)
      }
      setLines(
        suggestion.already_posted
          ? []
          : (suggestion.lines ?? []).map((line) => {
              draftKeySeq += 1
              return {
                key: draftKeySeq,
                account_id: String(line.account_id),
                account_code: line.account_code ?? null,
                account_name:
                  line.account_name ??
                  accounts.find((account) => account.id === String(line.account_id))?.name ??
                  String(line.account_id),
                debit: num(line.debit) > 0 ? String(num(line.debit)) : '',
                credit: num(line.credit) > 0 ? String(num(line.credit)) : '',
                customer_id: line.customer_id ?? null,
                supplier_id: line.supplier_id ?? null,
                store_id: line.store_id ?? null,
                memo: line.memo ?? '',
              }
            }),
      )
      setLoaded(true)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not load the opening suggestion.')
    } finally {
      setLoading(false)
    }
  }

  // Load once on open so the already-posted state and notes show
  // without waiting for a button click.
  useEffect(() => {
    void loadSuggestion()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  function updateLine(key: number, patch: Partial<OpeningLine>) {
    setLines((prev) => prev.map((line) => (line.key === key ? { ...line, ...patch } : line)))
  }

  function addLine() {
    draftKeySeq += 1
    setLines((prev) => [
      ...prev,
      { key: draftKeySeq, account_id: '', account_name: '', debit: '', credit: '', memo: '' },
    ])
    setLoaded(true)
  }

  async function postOpening() {
    if (!canPost) return
    setSaving(true)
    setError(null)
    try {
      const res = await api<{
        data?: { already_posted?: boolean; entry?: JournalEntry | null }
      }>('/api/v1/accounting/opening', {
        method: 'POST',
        body: JSON.stringify({
          entry_date: entryDate,
          lines: lines
            .filter((line) => line.account_id && (num(line.debit) > 0 || num(line.credit) > 0))
            .map((line) => ({
              account_id: line.account_id,
              debit: num(line.debit),
              credit: num(line.credit),
              customer_id: line.customer_id ?? undefined,
              supplier_id: line.supplier_id ?? undefined,
              store_id: line.store_id ?? undefined,
              memo: line.memo.trim() || undefined,
            })),
        }),
      })
      const entry = res.data?.entry ?? null
      setConfirmOpen(false)
      setAlreadyPosted(true)
      setPostedEntry(entry)
      if (entry?.entry_date) setEntryDate(entry.entry_date)
      setLines([])
      showToast(
        res.data?.already_posted
          ? `Opening balance was already posted${entry?.entry_no ? ` (${entry.entry_no})` : ''}. Nothing was changed.`
          : `Opening balance entry posted${entry?.entry_no ? ` (${entry.entry_no})` : ''}.`,
      )
      void reloadAccounts()
    } catch (err) {
      setConfirmOpen(false)
      setError(err instanceof Error ? err.message : 'Could not post the opening balance.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className="space-y-4">
      <div className="rounded-xl bg-brand-primary/10 px-4 py-3 text-sm text-brand-deep">
        <p className="font-semibold">Start accounting from one opening entry.</p>
        <p className="mt-1 text-text-muted">
          The accounting start date must be the 1st of a month. The system suggests opening
          figures from your current cash/bank balances, customer due, stock value and supplier
          due. Review every line, fix anything wrong, then confirm. The difference goes to
          Owner Capital. This is posted once; a mistake is fixed with a reversal, not an edit.
        </p>
      </div>

      {alreadyPosted ? (
        <div className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-800">
          <p className="font-bold">
            Opening balance already posted
            {postedEntry?.entry_no ? ` — ${postedEntry.entry_no}` : ''}
            {postedEntry?.entry_date ? ` on ${formatDate(postedEntry.entry_date)}` : ''}
            {postedEntry ? ` · Total ${money(postedEntry.total_debit)}` : ''}
          </p>
          <p className="mt-1">
            It cannot be posted again. If a figure is wrong, fix it with a reversal or a manual
            journal entry from the Journal tab.
          </p>
          {(postedEntry?.lines ?? []).length > 0 ? (
            <div className="mt-3 overflow-x-auto rounded-xl bg-white/60 p-3">
              <table className="min-w-full text-left text-sm">
                <thead className="text-xs text-text-muted">
                  <tr>
                    <th className={thClass}>Account</th>
                    <th className={`${thClass} text-right`}>Debit</th>
                    <th className={`${thClass} text-right`}>Credit</th>
                    <th className="pb-2">Memo</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted/30">
                  {(postedEntry?.lines ?? []).map((line, index) => (
                    <tr key={line.id ?? index}>
                      <td className={`${tdClass} ${num(line.credit) > 0 ? 'pl-8' : ''} text-ink-dark`}>
                        {line.account_code ? `${line.account_code} — ` : ''}
                        {line.account_name || line.account_id}
                      </td>
                      <td className={`${tdClass} text-right`}>{dc(line.debit)}</td>
                      <td className={`${tdClass} text-right`}>{dc(line.credit)}</td>
                      <td className="py-2.5 text-text-muted">{line.memo || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : null}
        </div>
      ) : null}

      {notes.length > 0 ? (
        <div className="rounded-xl border border-white/80 bg-white/55 px-4 py-3 text-sm text-text-muted">
          <p className="font-bold text-ink-dark">Please check</p>
          <ul className="mt-1 list-disc space-y-1 pl-5">
            {notes.map((note) => (
              <li key={note}>{note}</li>
            ))}
          </ul>
        </div>
      ) : null}

      <div className="flex flex-wrap items-end gap-3">
        <div className="w-48">
          <label className={labelClass}>Accounting Start Date (1st of month)</label>
          <GlassyDatePicker value={entryDate} onChange={setEntryDate} />
          {!isFirstOfMonth && entryDate ? (
            <p className="mt-1 text-xs font-medium text-accent-coral">
              Start date must be the 1st day of a month.
            </p>
          ) : null}
        </div>
        <button
          type="button"
          disabled={loading}
          onClick={() => void loadSuggestion()}
          className={ghostBtnClass}
        >
          {loading ? 'Loading suggestion…' : loaded ? 'Reload Suggestion' : 'Load Suggested Opening'}
        </button>
        {!alreadyPosted ? (
          <button type="button" onClick={addLine} className={ghostBtnClass}>
            + Add Line
          </button>
        ) : null}
        {suggestedTotals && !alreadyPosted ? (
          <p className="pb-2 text-xs text-text-muted">
            Suggested total debit {money(suggestedTotals.debit)} · credit{' '}
            {money(suggestedTotals.credit)}
          </p>
        ) : null}
      </div>

      {error ? <ErrorBox message={error} /> : null}

      {alreadyPosted ? null : lines.length > 0 ? (
        <>
          <div className="space-y-2">
            <div className="grid grid-cols-[1fr_130px_130px_1fr_36px] gap-2 text-xs font-bold text-text-muted">
              <span>Account</span>
              <span>Debit</span>
              <span>Credit</span>
              <span>Memo</span>
              <span />
            </div>
            {lines.map((line) => (
              <div
                key={line.key}
                className="grid grid-cols-[1fr_130px_130px_1fr_36px] items-center gap-2"
              >
                {line.account_id && line.account_name ? (
                  <span className="min-w-0 truncate rounded-xl border border-white/80 bg-white/60 px-3 py-2.5 text-sm font-medium text-ink-dark" title={line.account_name}>
                    {line.account_code ? `${line.account_code} — ` : ''}
                    {line.account_name}
                    {line.store_id ? (
                      <span className="ml-2 rounded-full bg-brand-primary/15 px-2 py-0.5 text-[11px] font-bold text-brand-deep">
                        {storeName(line.store_id)}
                      </span>
                    ) : null}
                    {line.customer_id ? (
                      <span className="ml-2 rounded-full bg-brand-primary/15 px-2 py-0.5 text-[11px] font-bold text-brand-deep">
                        Customer
                      </span>
                    ) : null}
                    {line.supplier_id ? (
                      <span className="ml-2 rounded-full bg-brand-primary/15 px-2 py-0.5 text-[11px] font-bold text-brand-deep">
                        Supplier
                      </span>
                    ) : null}
                  </span>
                ) : (
                  <GlassySelect
                    value={line.account_id}
                    onChange={(value) =>
                      updateLine(line.key, {
                        account_id: value,
                        account_code:
                          accounts.find((account) => account.id === value)?.code ?? null,
                        account_name:
                          accounts.find((account) => account.id === value)?.name ?? '',
                      })
                    }
                    placeholder="Select account"
                    options={accounts
                      .filter((account) => account.is_active !== false)
                      .map((account) => ({
                        value: account.id,
                        label: `${account.code} — ${account.name}`,
                      }))}
                  />
                )}
                <input
                  type="number"
                  min={0}
                  step="0.01"
                  value={line.debit}
                  onChange={(event) =>
                    updateLine(line.key, {
                      debit: event.target.value,
                      credit: num(event.target.value) > 0 ? '' : line.credit,
                    })
                  }
                  placeholder="0.00"
                  aria-label="Opening debit"
                  className={inputClass}
                />
                <input
                  type="number"
                  min={0}
                  step="0.01"
                  value={line.credit}
                  onChange={(event) =>
                    updateLine(line.key, {
                      credit: event.target.value,
                      debit: num(event.target.value) > 0 ? '' : line.debit,
                    })
                  }
                  placeholder="0.00"
                  aria-label="Opening credit"
                  className={inputClass}
                />
                <input
                  type="text"
                  value={line.memo}
                  onChange={(event) => updateLine(line.key, { memo: event.target.value })}
                  placeholder="Memo"
                  aria-label="Opening line memo"
                  className={inputClass}
                />
                <button
                  type="button"
                  onClick={() => setLines((prev) => prev.filter((item) => item.key !== line.key))}
                  aria-label="Remove opening line"
                  className="rounded-lg border border-white/80 bg-white/80 py-2 text-sm font-bold text-accent-coral"
                >
                  ✕
                </button>
              </div>
            ))}
          </div>

          <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-white/70 px-4 py-3 text-sm">
            <span className="font-medium text-text-muted">
              Total Debit <strong className="text-ink-dark">{money(totalDebit)}</strong>
              {'  ·  '}
              Total Credit <strong className="text-ink-dark">{money(totalCredit)}</strong>
            </span>
            {balanced ? (
              <span className="rounded-full bg-emerald-500/15 px-3 py-1 text-xs font-bold text-emerald-700">
                Balanced
              </span>
            ) : (
              <span className="rounded-full bg-accent-coral/15 px-3 py-1 text-xs font-bold text-accent-coral">
                Difference {money(Math.abs(difference))} — adjust a line (usually Owner Capital)
              </span>
            )}
          </div>
          {!isFirstOfMonth ? (
            <p className="text-xs font-medium text-accent-coral">
              Change the accounting start date to the 1st of a month before posting.
            </p>
          ) : null}

          <div className="flex justify-end">
            <button
              type="button"
              disabled={!canPost}
              onClick={() => setConfirmOpen(true)}
              className={primaryBtnClass}
            >
              Post Opening Balance
            </button>
          </div>
        </>
      ) : (
        <p className="py-6 text-center text-sm text-text-muted">
          {loading
            ? 'Loading the suggested opening figures…'
            : loaded
              ? 'The suggestion came back empty — add lines manually or check that accounts exist.'
              : 'Load the suggested opening figures to review them here.'}
        </p>
      )}

      {confirmOpen ? (
        <Modal title="Post Opening Balance?" onClose={() => setConfirmOpen(false)}>
          <div className="space-y-4">
            <p className="text-sm text-text-muted">
              This posts one opening journal entry dated{' '}
              <strong className="text-ink-dark">{formatDate(entryDate)}</strong> with total debit{' '}
              <strong className="text-ink-dark">{money(totalDebit)}</strong>. Documents before
              this date will not create journal entries; their due is covered by this opening
              entry. Post it only once.
            </p>
            <div className="flex justify-end gap-2">
              <button type="button" onClick={() => setConfirmOpen(false)} className={ghostBtnClass}>
                Review Again
              </button>
              <button
                type="button"
                disabled={saving}
                onClick={() => void postOpening()}
                className={primaryBtnClass}
              >
                {saving ? 'Posting…' : 'Yes, Post Opening'}
              </button>
            </div>
          </div>
        </Modal>
      ) : null}
    </div>
  )
}

// ------------------------------------------------------------------- page

export default function Accounting() {
  const [tab, setTab] = useState<TabKey>('journal')
  const [accounts, setAccounts] = useState<Account[]>([])
  const [stores, setStores] = useState<StoreOption[]>([])
  const [accountsError, setAccountsError] = useState<string | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const toastTimer = useRef<number | null>(null)

  useEscapeClose(toast !== null, () => setToast(null))

  const showToast = useCallback((message: string) => {
    setToast(message)
    if (toastTimer.current) window.clearTimeout(toastTimer.current)
    toastTimer.current = window.setTimeout(() => setToast(null), 4500)
  }, [])

  const reloadAccounts = useCallback(async () => {
    try {
      const res = await api<{ data?: Account[] } | Account[]>('/api/v1/accounting/accounts')
      setAccounts(
        unwrapList(res).map((account) => ({ ...account, id: String(account.id) })),
      )
      setAccountsError(null)
    } catch (err) {
      setAccountsError(
        err instanceof Error ? err.message : 'Could not load the chart of accounts.',
      )
    }
  }, [])

  useEffect(() => {
    void reloadAccounts()
    void (async () => {
      const summary = await api<OwnerSummary>('/api/v1/owner/summary').catch(() => null)
      if (summary?.store_list) {
        setStores(summary.store_list.map((store) => ({ id: store.id, name: store.name })))
      }
    })()
  }, [reloadAccounts])

  const storeName = useCallback(
    (storeId?: string | null) =>
      stores.find((store) => store.id === storeId)?.name ?? 'Store',
    [stores],
  )

  const shared: SharedProps = { accounts, stores, storeName, showToast, reloadAccounts }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
          Accounting
        </p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Journal &amp; Accounts</h1>
        <p className="mt-1 text-sm text-text-muted">
          Every sale, purchase, expense and payment posts a double-entry journal automatically.
          Entries are never edited or deleted — a mistake is fixed with a reversal.
        </p>
      </div>

      {toast ? (
        <div className="fixed bottom-6 right-6 z-[70] flex items-center gap-3 rounded-2xl bg-ink-dark px-5 py-3.5 text-sm font-medium text-white shadow-2xl">
          <span>{toast}</span>
          <button
            type="button"
            onClick={() => setToast(null)}
            aria-label="Close"
            className="text-white/70 hover:text-white"
          >
            ✕
          </button>
        </div>
      ) : null}

      <div className="flex flex-wrap gap-2">
        {TABS.map((item) => (
          <button
            key={item.key}
            type="button"
            onClick={() => setTab(item.key)}
            className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
              tab === item.key
                ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
                : 'border border-white/80 bg-white/70 text-ink-dark hover:bg-white'
            }`}
          >
            {item.label}
          </button>
        ))}
      </div>

      <section className={cardClass}>
        {accountsError && tab !== 'journal' ? (
          <div className="mb-4">
            <ErrorBox message={accountsError} onRetry={() => void reloadAccounts()} />
          </div>
        ) : null}
        {tab === 'journal' ? <JournalTab {...shared} /> : null}
        {tab === 'ledger' ? <LedgerTab {...shared} mode="ledger" /> : null}
        {tab === 'cash-book' ? <LedgerTab {...shared} mode="cash-book" /> : null}
        {tab === 'trial-balance' ? <TrialBalanceTab {...shared} /> : null}
        {tab === 'profit-loss' ? <ProfitLossTab {...shared} /> : null}
        {tab === 'accounts' ? <AccountsTab {...shared} /> : null}
        {tab === 'opening' ? <OpeningTab {...shared} /> : null}
      </section>
    </div>
  )
}
