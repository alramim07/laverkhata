import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { api, type ApiError, type OwnerSummary } from '../api/client'
import UpgradeModal from '../components/UpgradeModal'
import StoreReports from '../components/StoreReports'
import Pagination, { PAGE_SIZE } from '../components/Pagination'
import { useEscapeClose } from '../hooks/useEscapeClose'

const emptySummary: OwnerSummary = {
  period: 'daily',
  stores: 0,
  stock_items: 0,
  brands: 0,
  sales: '0.0000',
  expenses: '0.0000',
  deleted_products: 0,
  report: {
    period: 'daily',
    period_start: '',
    period_end: '',
    stock_purchased_amount: '0.0000',
    sales_amount: '0.0000',
    expenses_amount: '0.0000',
    cogs_amount: '0.0000',
    total_profit: '0.0000',
    profit_note: 'Total Profit = Sales - COGS - Expenses.',
  },
  today_sales: '0.0000',
  today_expenses: '0.0000',
  today_deleted_products: 0,
  store_limit: 1,
  store_count: 0,
  store_list: [],
}

export default function OwnerLanding() {
  const [summary, setSummary] = useState<OwnerSummary>(emptySummary)
  const [loading, setLoading] = useState(true)
  const [refreshing, setRefreshing] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [contactNumber, setContactNumber] = useState<string | null>(null)
  const [showUpgrade, setShowUpgrade] = useState(false)
  const [period, setPeriod] = useState<'daily' | 'monthly' | 'yearly'>('daily')
  const [reportStoreId, setReportStoreId] = useState('')
  const [addStoreOpen, setAddStoreOpen] = useState(false)
  const [newStoreName, setNewStoreName] = useState('')
  const [creatingStore, setCreatingStore] = useState(false)
  const [toast, setToast] = useState<string | null>(null)
  const [storesPage, setStoresPage] = useState(1)

  useEscapeClose(addStoreOpen, () => setAddStoreOpen(false))
  useEscapeClose(toast !== null, () => setToast(null))

  useEffect(() => {
    if (!toast) return
    const timer = window.setTimeout(() => setToast(null), 4000)
    return () => window.clearTimeout(timer)
  }, [toast])

  // Report section defaults to the first store.
  useEffect(() => {
    if (!reportStoreId && summary.store_list.length > 0) {
      setReportStoreId(String(summary.store_list[0].id))
    }
  }, [summary.store_list, reportStoreId])

  const periodPrefix = period === 'yearly' ? "This Year's" : period === 'monthly' ? "This Month's" : "Today's"
  const report = summary.report
  const storesTotalPages = Math.max(1, Math.ceil(summary.store_list.length / PAGE_SIZE))
  const safeStoresPage = Math.min(Math.max(1, storesPage), storesTotalPages)
  const paginatedStores = summary.store_list.slice((safeStoresPage - 1) * PAGE_SIZE, safeStoresPage * PAGE_SIZE)

  const [storeTitle, setStoreTitle] = useState<string>(() => {
    try {
      const raw = localStorage.getItem('laverkhata.settings')
      const parsed = raw ? (JSON.parse(raw) as { storeName?: string }) : {}
      return parsed.storeName?.trim() || 'Laverkhata'
    } catch {
      return 'Laverkhata'
    }
  })

  async function loadSummary(targetPeriod: 'daily' | 'monthly' | 'yearly' = period, isRefresh = false) {
    try {
      // First load shows the page Loading; switching Daily/Monthly/Yearly only
      // refreshes the cards quietly, without a Loading label in Stores.
      if (isRefresh) setRefreshing(true)
      else setLoading(true)
      const data = await api<OwnerSummary>(`/api/v1/owner/summary?period=${targetPeriod}`)
      setSummary(data)
      setError(null)
    } catch (err) {
      const message = err instanceof Error ? err.message : 'Could not load the dashboard.'
      setError(message)
    } finally {
      setLoading(false)
      setRefreshing(false)
    }
  } 

  useEffect(() => {
    void loadSummary()
    const syncTitle = () => {
      try {
        const raw = localStorage.getItem('laverkhata.settings')
        const parsed = raw ? (JSON.parse(raw) as { storeName?: string }) : {}
        setStoreTitle(parsed.storeName?.trim() || 'Laverkhata')
      } catch {
        setStoreTitle('Laverkhata')
      }
    }
    window.addEventListener('laverkhata:settings-updated', syncTitle)
    return () => window.removeEventListener('laverkhata:settings-updated', syncTitle)
  }, [])

  async function copyManagerLoginLink(loginName: string) {
    const link = `${window.location.origin}/manager/login?login=${encodeURIComponent(loginName)}`
    try {
      await navigator.clipboard.writeText(link)
    } catch {
      const textarea = document.createElement('textarea')
      textarea.value = link
      textarea.style.position = 'fixed'
      textarea.style.opacity = '0'
      document.body.appendChild(textarea)
      textarea.select()
      document.execCommand('copy')
      document.body.removeChild(textarea)
    }
    setToast('Login link copied.')
  }

  async function handleAddStore(e: React.FormEvent) {
    e.preventDefault()
    const name = newStoreName.trim()
    if (!name || creatingStore) return

    try {
      setCreatingStore(true)
      setError(null)
      await api('/api/v1/stores', {
        method: 'POST',
        body: JSON.stringify({ name }),
      })
      setAddStoreOpen(false)
      setNewStoreName('')
      await loadSummary(period, true)
      setToast(`Store "${name}" added successfully.`)
    } catch (err) {
      const data = (err as Error & { data?: ApiError }).data
      if (data?.code === 'STORE_LIMIT_REACHED') {
        setAddStoreOpen(false)
        setContactNumber(data.contact_number ?? null)
        setShowUpgrade(true)
        return
      }
      setError(data?.message || 'Could not create the store.')
    } finally {
      setCreatingStore(false)
    }
  } 

  return (
    <div>
      <div className="mb-8 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Owner Dashboard</p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">{storeTitle}</h1>
          <p className="mt-1 text-text-muted max-w-2xl">
            Your shop, your stock, your sales — in one place.
          </p>
        </div>
        <div className="flex flex-col items-stretch gap-3 sm:items-end">
          <button
            type="button"
            onClick={() => setAddStoreOpen(true)}
            className="inline-flex items-center justify-center rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white font-semibold px-5 py-3 text-sm shadow-brand hover:opacity-95 transition-all disabled:opacity-50"
          >
            <svg className="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 4v16m8-8H4" />
            </svg>
            Add Store
          </button>
          <div className="flex rounded-xl border border-white/80 bg-white/65 backdrop-blur-xl p-1 shadow-sm" role="tablist" aria-label="Report period">
            {(['daily', 'monthly', 'yearly'] as const).map((option) => (
              <button
                key={option}
                type="button"
                role="tab"
                aria-selected={period === option}
                disabled={refreshing}
                onClick={() => {
                  if (option === period) return
                  setPeriod(option)
                  setStoresPage(1)
                  void loadSummary(option, true)
                }}
                className={[
                  'flex-1 sm:flex-none rounded-lg px-5 py-2 text-sm font-semibold capitalize transition-all',
                  period === option
                    ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                    : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
                ].join(' ')}
              >
                {option}
              </button>
            ))}
          </div>
        </div>
      </div>

        {error ? (
          <div className="mb-6 rounded-xl border border-accent-coral/30 bg-accent-coral/10 px-4 py-3 text-sm text-accent-coral" role="alert">
            {error}
          </div>
        ) : null}

        <section className={`grid gap-4 sm:grid-cols-2 xl:grid-cols-5 mb-8 transition-opacity ${refreshing ? 'opacity-60' : ''}`}>
          <StatCard label="Stock Items" value={String(summary.stock_items)} />
          <StatCard label="Brands" value={String(summary.brands)} to="/brands" />
          <StatCard label={`${periodPrefix} Sales`} value={formatMoney(summary.sales ?? summary.today_sales)} />
          <StatCard label={`${periodPrefix} Expenses`} value={formatMoney(summary.expenses ?? summary.today_expenses)} />
          <StatCard
            label={`${periodPrefix} Deleted Products`}
            value={String(summary.deleted_products ?? summary.today_deleted_products ?? 0)}
            to="/deleted-products"
          />
        </section>

        <section className={`mb-8 transition-opacity ${refreshing ? 'opacity-60' : ''}`}>
          <div className="mb-4">
            <h2 className="text-xl font-semibold text-ink-dark">Business Report</h2>
            <p className="mt-1 text-sm text-text-muted">
              {periodPrefix} stock purchase, sales, expenses and profit.
            </p>
          </div>
          <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <StatCard
              label={`${periodPrefix} Stock Purchased`}
              value={formatMoney(report?.stock_purchased_amount ?? summary.stock_purchased_amount ?? '0')}
            />
            <StatCard
              label={`${periodPrefix} Sales`}
              value={formatMoney(report?.sales_amount ?? summary.sales_amount ?? summary.sales ?? summary.today_sales)}
            />
            <StatCard
              label={`${periodPrefix} Expenses`}
              value={formatMoney(report?.expenses_amount ?? summary.expenses_amount ?? summary.expenses ?? summary.today_expenses)}
            />
            <StatCard
              label={`${periodPrefix} Total Profit`}
              value={formatMoney(report?.total_profit ?? summary.total_profit ?? '0')}
            />
          </div>
          <p className="mt-3 text-xs text-text-muted">
            {report?.profit_note ?? summary.profit_note ?? 'Total Profit = Sales - COGS - Expenses.'}
            {' '}Stock Purchased is your Stock Purchase invoice total for this period.
          </p>
        </section>

        <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
          <div className="flex items-center justify-between gap-4 mb-6">
            <div>
              <h2 className="text-xl font-semibold text-ink-dark">Stores</h2>
              <p className="mt-1 text-sm text-text-muted">
                {summary.store_count} of {summary.store_limit} store slots used.
              </p>
            </div>
            {loading ? <span className="text-sm text-text-muted">Loading…</span> : null}
          </div>

          {summary.store_list.length === 0 ? (
            <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-background-alt px-6 py-12 text-center">
              <p className="text-lg font-medium text-ink-dark">No store yet</p>
              <p className="mt-2 text-sm text-text-muted">
                Your summary starts at zero. Add your first store to begin.
              </p>
            </div>
          ) : (
            <>
            <Pagination position="top" page={safeStoresPage} total={summary.store_list.length} pageSize={PAGE_SIZE} onPageChange={setStoresPage} />
            <div className="overflow-x-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="text-text-muted">
                  <tr>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Name</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Status</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Managers</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Slug</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Manager Login Name</th>
                    <th className="pb-3 font-medium text-ink-dark text-right">Dashboard</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted">
                  {paginatedStores.map((store) => (
                    <tr key={store.id} className="hover:bg-background-alt transition-colors">
                      <td className="py-3 pr-4 font-medium text-ink-dark">{store.name}</td>
                      <td className="py-3 pr-4 text-text-muted">{store.status}</td>
                      <td className="py-3 pr-4 text-text-muted">{store.manager_count}</td>
                      <td className="py-3 pr-4 text-text-muted">{store.slug}</td>
                      <td className="py-3 pr-4">
                        {store.managers && store.managers.length > 0 ? (
                          <div className="space-y-2">
                            {store.managers.map((manager) => {
                              const loginName = manager.username?.trim() || manager.email
                              return (
                                <div key={manager.id} className="flex flex-wrap items-center gap-2">
                                  <span className="font-medium text-ink-dark" title={manager.name}>{loginName}</span>
                                  <button
                                    type="button"
                                    onClick={() => void copyManagerLoginLink(loginName)}
                                    className="inline-flex items-center rounded-lg border border-brand-primary/30 bg-white/70 px-2.5 py-1 text-xs font-semibold text-brand-deep hover:bg-brand-primary/10 transition"
                                  >
                                    Copy Login Link
                                  </button>
                                </div>
                              )
                            })}
                          </div>
                        ) : (
                          <div className="flex flex-wrap items-center gap-2">
                            <span className="text-text-muted">—</span>
                            <button
                              type="button"
                              disabled
                              title="No manager for this store yet"
                              className="inline-flex items-center rounded-lg border border-silver-muted bg-white/50 px-2.5 py-1 text-xs font-semibold text-text-muted opacity-60 cursor-not-allowed"
                            >
                              Copy Login Link
                            </button>
                          </div>
                        )}
                      </td>
                      <td className="py-3 text-right">
                        <Link
                          to={`/${store.slug}/dashboard`}
                          className="inline-flex items-center rounded-lg bg-brand-primary/10 px-3 py-1.5 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20 transition"
                        >
                          Open Dashboard →
                        </Link>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              <Pagination page={safeStoresPage} total={summary.store_list.length} pageSize={PAGE_SIZE} onPageChange={setStoresPage} />
            </div>
            </>
          )}
        </section>
        {summary.store_list.length > 0 ? (
          <section className="mt-8 space-y-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
              <div>
                <h2 className="text-xl font-semibold text-ink-dark">Store Report</h2>
                <p className="mt-1 text-sm text-text-muted">
                  Sales charts and low-stock alert for the selected store.
                </p>
              </div>
              <select
                value={reportStoreId}
                onChange={(e) => setReportStoreId(e.target.value)}
                aria-label="Select store for report"
                className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
              >
                {summary.store_list.map((store) => (
                  <option key={store.id} value={store.id}>
                    {store.name}
                  </option>
                ))}
              </select>
            </div>
            {reportStoreId ? <StoreReports storeId={reportStoreId} /> : null}
          </section>
        ) : null}
      {addStoreOpen ? (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4"
          onClick={() => setAddStoreOpen(false)}
        >
          <form
            onSubmit={(e) => void handleAddStore(e)}
            onClick={(e) => e.stopPropagation()}
            className="w-full max-w-md rounded-3xl border border-white/80 bg-white/90 backdrop-blur-xl p-6 shadow-2xl space-y-5"
          >
            <div className="flex items-start gap-4">
              <div className="flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] text-white shadow-brand">
                <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />
                </svg>
              </div>
              <div>
                <h3 className="text-xl font-bold text-ink-dark">
                  {summary.store_count >= summary.store_limit
                    ? 'Please Pay Laverkhata for Another Store'
                    : 'Add New Store'}
                </h3>
                <p className="mt-0.5 text-sm text-text-muted">
                  {summary.store_count} of {summary.store_limit} store slots used.
                </p>
              </div>
            </div>

            {summary.store_count >= summary.store_limit ? (
              <div className="rounded-2xl border border-white/80 bg-white/70 px-5 py-4 space-y-1.5">
                <p className="text-base font-bold text-ink-dark">Mobile:-01590015140</p>
                <p className="text-base font-bold text-ink-dark">E-mail:alramim@yahoo.com</p>
              </div>
            ) : (
            <div>
              <label htmlFor="new-store-name" className="text-sm font-bold text-ink-dark">
                Store Name <span className="text-accent-coral">*</span>
              </label>
              <input
                id="new-store-name"
                type="text"
                value={newStoreName}
                onChange={(e) => setNewStoreName(e.target.value)}
                placeholder="e.g. Main Store"
                required
                autoFocus
                className="mt-1.5 w-full rounded-xl border border-white/80 bg-white/80 px-4 py-3 text-base font-medium text-ink-dark outline-none focus:border-brand-primary"
              />
            </div>
            )}

            <div className="flex justify-end gap-2">
              <button
                type="button"
                disabled={creatingStore}
                onClick={() => setAddStoreOpen(false)}
                className="rounded-xl border border-silver-muted bg-white px-5 py-2.5 text-sm font-bold text-ink-dark hover:bg-background-alt disabled:opacity-60"
              >
                {summary.store_count >= summary.store_limit ? 'Close' : 'Cancel'}
              </button>
              {summary.store_count < summary.store_limit ? (
              <button
                type="submit"
                disabled={creatingStore || newStoreName.trim() === ''}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-6 py-2.5 text-sm font-bold text-white shadow-brand hover:opacity-95 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {creatingStore ? 'Adding…' : 'Add Store'}
              </button>
              ) : null}
            </div>
          </form>
        </div>
      ) : null}

      {toast ? (
        <div className="fixed bottom-6 right-6 z-[70] flex items-center gap-3 rounded-2xl bg-ink-dark px-5 py-3.5 text-sm font-medium text-white shadow-2xl">
          <span>{toast}</span>
          <button type="button" onClick={() => setToast(null)} aria-label="Close" className="text-white/70 hover:text-white">
            ✕
          </button>
        </div>
      ) : null}
      {showUpgrade ? (
        <UpgradeModal contactNumber={contactNumber} onClose={() => setShowUpgrade(false)} />
      ) : null}
    </div>
  )
}

function formatMoney(value: string): string {
  const amount = Number(value)
  return Number.isFinite(amount)
    ? amount.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    : value
}

function StatCard({ label, value, to }: { label: string; value: string; to?: string }) {
  const card = (
    <>
      <p className="text-sm font-medium text-text-muted">{label}</p>
      <p className="mt-3 text-3xl font-bold text-ink-dark">{value}</p>
    </>
  )
  const className =
    'block rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-5 shadow-[0_8px_32px_rgba(22,137,216,0.08)] transition-transform hover:-translate-y-0.5'
  return to ? (
    <Link to={to} className={className}>
      {card}
    </Link>
  ) : (
    <div className={className}>{card}</div>
  )
}