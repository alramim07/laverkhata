import { useEffect, useState } from 'react'
import { api, type OwnerSummary } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from '../components/Pagination'

interface PurchaseItem {
  supplierName?: string
  invNo?: string
  productName?: string
  brand?: string | null
  brand_id?: string | null
  color?: string
  imei?: string
  qty?: number
  cost?: string | number
  sale?: string | number
}

interface PendingPurchase {
  id: string
  invoice_no?: string
  supplier_name?: string
  store_id: string
  store_name: string
  status?: string
  expected_quantity?: number
  items?: PurchaseItem[]
}

interface OwnerDistribution {
  id: string
  invoice_no: string
  store_id: string
  store_name?: string
  items?: PurchaseItem[]
  created_at?: string
}

type MatchStatus = 'match' | 'unmatch' | 'not-distributed'
type StatusFilter = 'all' | MatchStatus

function normalize(value?: string | null): string {
  return (value ?? '').trim().toLowerCase()
}

function lineKey(item: PurchaseItem): string {
  const imei = normalize(item.imei)
  if (imei) return `imei:${imei}`
  return `name:${normalize(item.productName)}|${normalize(item.color)}`
}

function numbersEqual(a: string | number | undefined, b: string | number | undefined): boolean {
  return Math.abs((Number(a) || 0) - (Number(b) || 0)) < 0.005
}

function lineMatches(item: PurchaseItem, counterpart: PurchaseItem | undefined): boolean {
  if (!counterpart) return false
  // Brand only counts when both sides carry one: store entries are typed
  // without a brand, so a missing brand must not turn a line into Unmatch.
  const brandMatches =
    !normalize(item.brand) ||
    !normalize(counterpart.brand) ||
    normalize(item.brand) === normalize(counterpart.brand)
  return (
    brandMatches &&
    numbersEqual(item.qty ?? 1, counterpart.qty ?? 1) &&
    numbersEqual(item.cost, counterpart.cost) &&
    numbersEqual(item.sale, counterpart.sale)
  )
}

interface Comparison {
  status: MatchStatus
  ownerItems: PurchaseItem[]
  storeLineMatched: boolean[]
  ownerLineMatched: boolean[]
}

function comparePurchase(purchase: PendingPurchase, distributions: OwnerDistribution[]): Comparison {
  const storeItems = purchase.items ?? []
  const matching = distributions.filter(
    (d) =>
      String(d.store_id) === String(purchase.store_id) &&
      normalize(d.invoice_no) === normalize(purchase.invoice_no),
  )
  if (matching.length === 0) {
    return {
      status: 'not-distributed',
      ownerItems: [],
      storeLineMatched: storeItems.map(() => false),
      ownerLineMatched: [],
    }
  }
  const ownerItems = matching.flatMap((d) => d.items ?? [])
  const ownerByKey = new Map<string, PurchaseItem[]>()
  for (const item of ownerItems) {
    const key = lineKey(item)
    ownerByKey.set(key, [...(ownerByKey.get(key) ?? []), item])
  }
  const storeByKey = new Map<string, PurchaseItem[]>()
  for (const item of storeItems) {
    const key = lineKey(item)
    storeByKey.set(key, [...(storeByKey.get(key) ?? []), item])
  }
  const storeLineMatched = storeItems.map((item) =>
    (ownerByKey.get(lineKey(item)) ?? []).some((o) => lineMatches(item, o)),
  )
  const ownerLineMatched = ownerItems.map((item) =>
    (storeByKey.get(lineKey(item)) ?? []).some((s) => lineMatches(item, s)),
  )
  const isMatch =
    storeItems.length === ownerItems.length &&
    storeLineMatched.every(Boolean) &&
    ownerLineMatched.every(Boolean)
  return {
    status: isMatch ? 'match' : 'unmatch',
    ownerItems,
    storeLineMatched,
    ownerLineMatched,
  }
}

function StatusBadge({ status }: { status: MatchStatus }) {
  if (status === 'match') {
    return (
      <span className="inline-flex rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-bold text-emerald-700">
        Match
      </span>
    )
  }
  if (status === 'unmatch') {
    return (
      <span className="inline-flex rounded-full bg-red-100 px-2.5 py-1 text-xs font-bold text-red-700">
        Unmatch
      </span>
    )
  }
  return (
    <span className="inline-flex rounded-full bg-slate-200 px-2.5 py-1 text-xs font-bold text-slate-600">
      Not Distributed
    </span>
  )
}

function LineBadge({ matched }: { matched: boolean }) {
  return matched ? (
    <span className="inline-flex rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-bold text-emerald-700">Match</span>
  ) : (
    <span className="inline-flex rounded-full bg-red-100 px-2 py-0.5 text-xs font-bold text-red-700">Unmatch</span>
  )
}

export default function ConfirmStorePurchase() {
  const [rows, setRows] = useState<PendingPurchase[]>([])
  const [distributions, setDistributions] = useState<OwnerDistribution[]>([])
  const [statusFilter, setStatusFilter] = useState<StatusFilter>('all')
  const [showUnmatchOnly, setShowUnmatchOnly] = useState(false)
  const [loading, setLoading] = useState(true)
  const [selected, setSelected] = useState<PendingPurchase | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const [approveConfirmOpen, setApproveConfirmOpen] = useState(false)
  const [approving, setApproving] = useState(false)
  const [rejectConfirmOpen, setRejectConfirmOpen] = useState(false)
  const [rejectRemarks, setRejectRemarks] = useState('')
  const [rejecting, setRejecting] = useState(false)
  const [page, setPage] = useState(1)

  async function loadAll() {
    try {
      setLoading(true)
      const [summary, distributionRes] = await Promise.all([
        api<OwnerSummary>('/api/v1/owner/summary'),
        api<{ data?: OwnerDistribution[] } | OwnerDistribution[]>('/api/v1/owner-distributions').catch(
          () => [] as OwnerDistribution[],
        ),
      ])
      setDistributions(Array.isArray(distributionRes) ? distributionRes : (distributionRes.data ?? []))
      const all: PendingPurchase[] = []
      await Promise.all(
        summary.store_list.map(async (store) => {
          const res = await api<{ data?: PendingPurchase[] } | PendingPurchase[]>(
            `/api/v1/purchases?store_id=${encodeURIComponent(store.id)}`,
          ).catch(() => [])
          const list = Array.isArray(res) ? res : (res.data ?? [])
          for (const p of list) {
            if (
              !p.status ||
              p.status === 'pending' ||
              p.status === 'pending_approval' ||
              p.status === 'draft' ||
              p.status === 'submitted'
            ) {
              all.push({ ...p, store_id: store.id, store_name: store.name })
            }
          }
        }),
      )
      setRows(all)
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    void loadAll()
  }, [])

  useEscapeClose(selected !== null, () => setSelected(null))
  useEscapeClose(approveConfirmOpen, () => setApproveConfirmOpen(false))
  useEscapeClose(rejectConfirmOpen, () => {
    setRejectConfirmOpen(false)
    setRejectRemarks('')
  })

  async function handleConfirm(p: PendingPurchase) {
    try {
      setApproving(true)
      await api(`/api/v1/purchases/${p.id}/approve`, {
        method: 'POST',
        body: JSON.stringify({ store_id: p.store_id }),
      })
      setToast(`Invoice ${p.invoice_no || p.id} confirmed and added to ${p.store_name} Stock List.`)
      setRows((prev) => prev.filter((r) => r.id !== p.id))
      setApproveConfirmOpen(false)
      setSelected(null)
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not confirm purchase.')
    } finally {
      setApproving(false)
    }
  }

  async function handleReject(p: PendingPurchase) {
    try {
      setRejecting(true)
      await api(`/api/v1/purchases/${p.id}/reject`, {
        method: 'POST',
        body: JSON.stringify({ store_id: p.store_id, reason: rejectRemarks.trim() || undefined }),
      })
      setToast(`Invoice ${p.invoice_no || p.id} is Rejected`)
      setRows((prev) => prev.filter((r) => r.id !== p.id))
      setRejectConfirmOpen(false)
      setRejectRemarks('')
      setSelected(null)
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not reject purchase.')
    } finally {
      setRejecting(false)
    }
  } 

  const comparedRows = rows.map((purchase) => ({
    purchase,
    comparison: comparePurchase(purchase, distributions),
  }))
  const visibleRows = comparedRows.filter(
    ({ comparison }) => statusFilter === 'all' || comparison.status === statusFilter,
  )
  const selectedComparison = selected ? comparePurchase(selected, distributions) : null
  const safePage = Math.min(page, Math.max(1, Math.ceil(visibleRows.length / PAGE_SIZE)))
  const pagedVisibleRows = visibleRows.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)

  const filterOptions: Array<{ key: StatusFilter; label: string }> = [
    { key: 'all', label: 'All' },
    { key: 'match', label: 'Match' },
    { key: 'unmatch', label: 'Unmatch' },
    { key: 'not-distributed', label: 'Not Distributed' },
  ]

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Owner Approval</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Confirm Store Purchase</h1>
      </div>

      {toast ? (
        <div className="fixed top-20 right-6 z-50 flex max-w-sm items-center gap-3 rounded-2xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-3 text-sm font-medium text-white shadow-brand">
          <span className="flex-1">{toast}</span>
          <button
            type="button"
            onClick={() => setToast(null)}
            className="rounded-lg px-1.5 py-0.5 text-white/80 hover:bg-white/15 hover:text-white"
            aria-label="Close alert"
          >
            ✕
          </button>
        </div>
      ) : null}

      <div className="flex flex-wrap gap-2">
        {filterOptions.map((option) => (
          <button
            key={option.key}
            type="button"
            onClick={() => { setStatusFilter(option.key); setPage(1) }}
            className={`rounded-xl px-4 py-2 text-sm font-bold ${
              statusFilter === option.key
                ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
                : 'border border-white/80 bg-white/65 text-text-muted hover:text-ink-dark'
            }`}
          >
            {option.label}
          </button>
        ))}
      </div>

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] overflow-x-auto">
        {loading ? (
          <p className="py-6 text-center text-sm text-text-muted">Loading pending store purchases…</p>
        ) : (
          <>
          <Pagination position="top" page={safePage} total={visibleRows.length} onPageChange={setPage} />
          <table className="min-w-full text-left text-sm">
            <thead className="border-b border-silver-muted/60 text-text-muted">
              <tr>
                <th className="pb-2.5 pr-4">Invoice No</th>
                <th className="pb-2.5 pr-4">Store Name</th>
                <th className="pb-2.5 pr-4">Status</th>
                <th className="pb-2.5 text-right">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {visibleRows.length === 0 ? (
                <tr>
                  <td colSpan={4} className="py-6 text-center text-text-muted">
                    No pending store purchases.
                  </td>
                </tr>
              ) : (
                pagedVisibleRows.map(({ purchase: p, comparison }) => (
                  <tr key={p.id}>
                    <td className="py-3 pr-4 font-medium text-ink-dark">{p.invoice_no || p.id}</td>
                    <td className="py-3 pr-4 text-text-muted">{p.store_name}</td>
                    <td className="py-3 pr-4">
                      <StatusBadge status={comparison.status} />
                    </td>
                    <td className="py-3 text-right">
                      <button
                        type="button"
                        onClick={() => {
                          setShowUnmatchOnly(false)
                          setSelected(p)
                        }}
                        className="rounded-lg bg-brand-primary/10 px-3 py-1.5 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20"
                      >
                        View
                      </button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
          <Pagination page={safePage} total={visibleRows.length} onPageChange={setPage} />
          </>
        )}
      </section>

      {selected ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4">
          <div className="flex h-[88vh] w-[96vw] max-w-7xl flex-col rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4">
            <div className="flex items-center justify-between">
              <div>
                <h2 className="text-lg font-bold text-ink-dark">
                  Purchase List — {selected.invoice_no || selected.id}
                </h2>
                <p className="flex flex-wrap items-center gap-1.5 text-xs text-text-muted">
                  Supplier: {selected.supplier_name || '—'} | Store: {selected.store_name} | Status:{' '}
                  {selectedComparison ? (
                    <StatusBadge status={selectedComparison.status} />
                  ) : (
                    <span className="capitalize font-semibold text-brand-deep">pending</span>
                  )}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setSelected(null)}
                className="rounded-lg px-2 py-1 text-text-muted hover:bg-background-alt"
              >
                ✕
              </button>
            </div>

            <div className="flex-1 overflow-auto space-y-3">
              <label className="flex cursor-pointer items-center gap-2 text-sm font-medium text-ink-dark">
                <input
                  type="checkbox"
                  checked={showUnmatchOnly}
                  onChange={(e) => setShowUnmatchOnly(e.target.checked)}
                  className="h-4 w-4"
                />
                Show Unmatch Only
              </label>

              {selectedComparison ? (
                <div className="grid gap-4 lg:grid-cols-2">
                  <section>
                    <h3 className="rounded-t-xl bg-[#FF3B4E] py-2 text-center font-bold text-white">
                      Store Invoice
                    </h3>
                    <div className="overflow-x-auto">
                      <table className="min-w-full text-left text-sm">
                        <thead className="border-b border-silver-muted/60 text-text-muted">
                          <tr>
                            <th className="pb-2 pr-3">Product</th>
                            <th className="pb-2 pr-3">Brand</th>
                            <th className="pb-2 pr-3">Color</th>
                            <th className="pb-2 pr-3">IMEI</th>
                            <th className="pb-2 pr-3">Qty</th>
                            <th className="pb-2 pr-3">Purchase Price</th>
                            <th className="pb-2 pr-3">MRP</th>
                            <th className="pb-2">Status</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-silver-muted/40">
                          {(selected.items ?? []).length === 0 ? (
                            <tr>
                              <td colSpan={8} className="py-6 text-center text-text-muted">
                                No product items recorded (Expected Qty:{' '}
                                {selected.expected_quantity ?? 0}).
                              </td>
                            </tr>
                          ) : showUnmatchOnly &&
                            selectedComparison.storeLineMatched.every(Boolean) ? (
                            <tr>
                              <td colSpan={8} className="py-6 text-center text-text-muted">
                                No unmatch items.
                              </td>
                            </tr>
                          ) : (
                            (selected.items ?? []).map((item, idx) => {
                              const matched = selectedComparison.storeLineMatched[idx] ?? false
                              if (showUnmatchOnly && matched) return null
                              return (
                                <tr key={idx}>
                                  <td className="py-2 pr-3 font-medium text-ink-dark">
                                    {item.productName || '—'}
                                  </td>
                                  <td className="py-2 pr-3">{item.brand || '—'}</td>
                                  <td className="py-2 pr-3">{item.color || '—'}</td>
                                  <td className="py-2 pr-3">{item.imei || '—'}</td>
                                  <td className="py-2 pr-3">{item.qty ?? 1}</td>
                                  <td className="py-2 pr-3">{item.cost ?? '0'}</td>
                                  <td className="py-2 pr-3">{item.sale ?? '0'}</td>
                                  <td className="py-2">
                                    <LineBadge matched={matched} />
                                  </td>
                                </tr>
                              )
                            })
                          )}
                        </tbody>
                      </table>
                    </div>
                  </section>

                  <section>
                    <h3 className="rounded-t-xl bg-[#FF3B4E] py-2 text-center font-bold text-white">
                      Owner Invoice
                    </h3>
                    <div className="overflow-x-auto">
                      <table className="min-w-full text-left text-sm">
                        <thead className="border-b border-silver-muted/60 text-text-muted">
                          <tr>
                            <th className="pb-2 pr-3">Product</th>
                            <th className="pb-2 pr-3">Brand</th>
                            <th className="pb-2 pr-3">Color</th>
                            <th className="pb-2 pr-3">IMEI</th>
                            <th className="pb-2 pr-3">Qty</th>
                            <th className="pb-2 pr-3">Purchase Price</th>
                            <th className="pb-2 pr-3">MRP</th>
                            <th className="pb-2">Status</th>
                          </tr>
                        </thead>
                        <tbody className="divide-y divide-silver-muted/40">
                          {selectedComparison.status === 'not-distributed' ? (
                            <tr>
                              <td colSpan={8} className="py-6 text-center text-text-muted">
                                The owner has not distributed anything to this store from this invoice.
                              </td>
                            </tr>
                          ) : selectedComparison.ownerItems.length === 0 ? (
                            <tr>
                              <td colSpan={8} className="py-6 text-center text-text-muted">
                                No product items recorded.
                              </td>
                            </tr>
                          ) : showUnmatchOnly &&
                            selectedComparison.ownerLineMatched.every(Boolean) ? (
                            <tr>
                              <td colSpan={8} className="py-6 text-center text-text-muted">
                                No unmatch items.
                              </td>
                            </tr>
                          ) : (
                            selectedComparison.ownerItems.map((item, idx) => {
                              const matched = selectedComparison.ownerLineMatched[idx] ?? false
                              if (showUnmatchOnly && matched) return null
                              return (
                                <tr key={idx}>
                                  <td className="py-2 pr-3 font-medium text-ink-dark">
                                    {item.productName || '—'}
                                  </td>
                                  <td className="py-2 pr-3">{item.brand || '—'}</td>
                                  <td className="py-2 pr-3">{item.color || '—'}</td>
                                  <td className="py-2 pr-3">{item.imei || '—'}</td>
                                  <td className="py-2 pr-3">{item.qty ?? 1}</td>
                                  <td className="py-2 pr-3">{item.cost ?? '0'}</td>
                                  <td className="py-2 pr-3">{item.sale ?? '0'}</td>
                                  <td className="py-2">
                                    <LineBadge matched={matched} />
                                  </td>
                                </tr>
                              )
                            })
                          )}
                        </tbody>
                      </table>
                    </div>
                  </section>
                </div>
              ) : null}
            </div>

            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setRejectConfirmOpen(true)}
                className="rounded-xl bg-accent-coral px-5 py-2 text-sm font-semibold text-white hover:opacity-95"
              >
                Reject
              </button>
              <button
                type="button"
                onClick={() => setApproveConfirmOpen(true)}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand"
              >
                Confirm
              </button>
            </div>
          </div>
        </div>
      ) : null}

      {selected && approveConfirmOpen ? (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4">
          <div className="w-full max-w-md rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4">
            <div>
              <h2 className="text-lg font-bold text-ink-dark">Are You Sure To Approve This Invoice?</h2>
              <p className="mt-1 text-sm text-text-muted">
                Invoice {selected.invoice_no || selected.id} from {selected.supplier_name || '—'} ({selected.store_name}) will be approved and added to the store Stock List.
              </p>
            </div>

            <div className="flex justify-end gap-2">
              <button
                type="button"
                disabled={approving}
                onClick={() => setApproveConfirmOpen(false)}
                className="rounded-xl bg-accent-coral px-5 py-2 text-sm font-semibold text-white hover:opacity-95 disabled:opacity-60"
              >
                No
              </button>
              <button
                type="button"
                disabled={approving}
                onClick={() => void handleConfirm(selected)}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
              >
                {approving ? 'Approving…' : 'Yes'}
              </button>
            </div>
          </div>
        </div>
      ) : null}

      {selected && rejectConfirmOpen ? (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4">
          <div className="w-full max-w-md rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4">
            <div>
              <h2 className="text-lg font-bold text-ink-dark">Are You Sure To Reject This Invoice?</h2>
              <p className="mt-1 text-sm text-text-muted">
                Invoice {selected.invoice_no || selected.id} from {selected.supplier_name || '—'} ({selected.store_name}) will be marked as Rejected.
              </p>
            </div>

            <div>
              <label htmlFor="reject-remarks" className="text-sm font-medium text-ink-dark">
                Remarks <span className="font-normal text-text-muted">(optional)</span>
              </label>
              <textarea
                id="reject-remarks"
                value={rejectRemarks}
                onChange={(e) => setRejectRemarks(e.target.value)}
                rows={3}
                placeholder="Write remarks (optional)"
                className="mt-1.5 w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
            </div>

            <div className="flex justify-end gap-2">
              <button
                type="button"
                disabled={rejecting}
                onClick={() => {
                  setRejectConfirmOpen(false)
                  setRejectRemarks('')
                }}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
              >
                No
              </button>
              <button
                type="button"
                disabled={rejecting}
                onClick={() => void handleReject(selected)}
                className="rounded-xl bg-accent-coral px-5 py-2 text-sm font-semibold text-white hover:opacity-95 disabled:opacity-60"
              >
                {rejecting ? 'Rejecting…' : 'Yes'}
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  )
}
