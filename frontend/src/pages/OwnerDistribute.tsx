import { useCallback, useEffect, useState } from 'react'
import { api, type OwnerSummary } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from '../components/Pagination'

interface PurchaseItemRow {
  id?: string
  supplierName?: string
  invNo?: string
  invDate?: string
  productName: string
  brand?: string | null
  brand_id?: string | null
  color?: string
  imei?: string
  qty: number
  cost?: string | number
  sale?: string | number
  remaining_qty?: number
}

interface OwnerPurchase {
  id: string
  supplier_name?: string
  invoice_no?: string
  invoice_date?: string
  items?: PurchaseItemRow[]
  total_quantity?: number
  distributed_quantity?: number
  remaining_quantity?: number
  created_at?: string
}

interface Distribution {
  id: string
  invoice_no?: string
  store_id?: string
  store_name?: string
  items?: PurchaseItemRow[]
  created_at?: string
}

interface StoreOption {
  id: string
  name: string
  slug: string
}

function unwrap<T>(res: { data?: T[] } | T[]): T[] {
  return Array.isArray(res) ? res : (res.data ?? [])
}

const inputClass =
  'w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary'
const glassClass =
  'rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]'

export default function OwnerDistribute() {
  const [tab, setTab] = useState<'pending' | 'history'>('pending')
  const [purchases, setPurchases] = useState<OwnerPurchase[]>([])
  const [distributions, setDistributions] = useState<Distribution[]>([])
  const [stores, setStores] = useState<StoreOption[]>([])
  const [loading, setLoading] = useState(true)
  const [toast, setToast] = useState<string | null>(null)
  const [historySearch, setHistorySearch] = useState('')
  const [pendingPage, setPendingPage] = useState(1)
  const [historyPage, setHistoryPage] = useState(1)

  // Distribute modal
  const [distributePurchase, setDistributePurchase] = useState<OwnerPurchase | null>(null)
  const [totalStoreId, setTotalStoreId] = useState('')
  // grid[itemIndex][storeId] = qty string
  const [grid, setGrid] = useState<Record<number, Record<string, string>>>({})
  const [distributing, setDistributing] = useState(false)

  useEscapeClose(distributePurchase !== null, () => setDistributePurchase(null))
  useEscapeClose(toast !== null, () => setToast(null))

  const refresh = useCallback(async () => {
    const [purRes, distRes, summary] = await Promise.all([
      api<{ data?: OwnerPurchase[] } | OwnerPurchase[]>('/api/v1/owner-purchases').catch(() => []),
      api<{ data?: Distribution[] } | Distribution[]>('/api/v1/owner-distributions').catch(() => []),
      api<OwnerSummary>('/api/v1/owner/summary').catch(() => null),
    ])
    setPurchases(unwrap(purRes))
    setDistributions(unwrap(distRes))
    if (summary?.store_list) setStores(summary.store_list)
    setLoading(false)
  }, [])

  useEffect(() => {
    void refresh()
  }, [refresh])

  useEffect(() => {
    if (!toast) return
    const t = window.setTimeout(() => setToast(null), 5000)
    return () => window.clearTimeout(t)
  }, [toast])

  function itemRemaining(purchase: OwnerPurchase, item: PurchaseItemRow): number {
    if (typeof item.remaining_qty === 'number') return item.remaining_qty
    const distributed = distributions
      .filter((d) => d.invoice_no === purchase.invoice_no)
      .flatMap((d) => d.items ?? [])
      .filter((di) =>
        item.imei
          ? di.imei === item.imei
          : di.productName === item.productName && (di.color ?? '') === (item.color ?? ''),
      )
      .reduce((sum, di) => sum + (Number(di.qty) || 0), 0)
    return Math.max((Number(item.qty) || 0) - distributed, 0)
  }

  function purchaseRemaining(purchase: OwnerPurchase): number {
    if (typeof purchase.remaining_quantity === 'number') return purchase.remaining_quantity
    return (purchase.items ?? []).reduce((s, i) => s + itemRemaining(purchase, i), 0)
  }

  function openDistribute(purchase: OwnerPurchase) {
    setGrid({})
    setTotalStoreId(stores[0]?.id ?? '')
    setDistributePurchase(purchase)
  }

  function setGridQty(itemIdx: number, storeId: string, value: string) {
    setGrid((prev) => ({ ...prev, [itemIdx]: { ...(prev[itemIdx] ?? {}), [storeId]: value } }))
  }

  function rowAllocated(itemIdx: number): number {
    return Object.values(grid[itemIdx] ?? {}).reduce((s, v) => s + (Number(v) || 0), 0)
  }

  const gridErrors: string[] = []
  if (distributePurchase) {
    ;(distributePurchase.items ?? []).forEach((item, idx) => {
      const remaining = itemRemaining(distributePurchase, item)
      const allocated = rowAllocated(idx)
      if (allocated > remaining) {
        gridErrors.push(
          `${item.productName || 'Product'}: allocated ${allocated}, remaining ${remaining} — you cannot allocate more than the remaining quantity.`,
        )
      }
    })
  }
  const gridHasQty = Object.values(grid).some((row) =>
    Object.values(row).some((v) => (Number(v) || 0) > 0),
  )

  async function postDistribute(storeId: string, items: PurchaseItemRow[]) {
    if (!distributePurchase) return
    await api(`/api/v1/owner-purchases/${distributePurchase.id}/distribute`, {
      method: 'POST',
      body: JSON.stringify({ store_id: storeId, items }),
    })
  }

  async function submitTotalInvoice() {
    if (!distributePurchase) return
    if (!totalStoreId) {
      setToast('Select a store first.')
      return
    }
    const items = (distributePurchase.items ?? [])
      .map((item) => ({ ...item, qty: itemRemaining(distributePurchase, item) }))
      .filter((item) => item.qty > 0)
    if (items.length === 0) {
      setToast('There is nothing left to distribute on this invoice.')
      return
    }
    const store = stores.find((s) => s.id === totalStoreId)
    setDistributing(true)
    try {
      await postDistribute(totalStoreId, items)
      setToast(
        `Total Invoice ${distributePurchase.invoice_no ?? ''} distributed to ${store?.name ?? 'store'}.`,
      )
      setDistributePurchase(null)
      await refresh()
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not distribute.')
      await refresh()
    } finally {
      setDistributing(false)
    }
  }

  async function submitGrid() {
    if (!distributePurchase) return
    if (gridErrors.length > 0) {
      setToast(gridErrors[0])
      return
    }
    if (!gridHasQty) {
      setToast('Enter a quantity for at least one store first.')
      return
    }
    const doneStores: string[] = []
    setDistributing(true)
    try {
      for (const store of stores) {
        const items = (distributePurchase.items ?? [])
          .map((item, idx) => ({ ...item, qty: Number(grid[idx]?.[store.id]) || 0 }))
          .filter((item) => item.qty > 0)
        if (items.length === 0) continue
        await postDistribute(store.id, items)
        doneStores.push(store.name)
      }
      setToast(
        `Invoice ${distributePurchase.invoice_no ?? ''} distributed to: ${doneStores.join(', ')}`,
      )
      setDistributePurchase(null)
      await refresh()
    } catch (err) {
      setToast(
        `${err instanceof Error ? err.message : 'Could not distribute.'}${
          doneStores.length > 0 ? ` (Already distributed to: ${doneStores.join(', ')})` : ''
        }`,
      )
      await refresh()
    } finally {
      setDistributing(false)
    }
  }

  const pending = purchases.filter((p) => purchaseRemaining(p) > 0)
  const history = [...distributions]
    .sort((a, b) => (b.created_at ?? '').localeCompare(a.created_at ?? ''))
    .filter((d) => {
      const q = historySearch.trim().toLowerCase()
      if (!q) return true
      const storeName =
        d.store_name || stores.find((s) => s.id === d.store_id)?.name || ''
      return (
        (d.invoice_no ?? '').toLowerCase().includes(q) ||
        storeName.toLowerCase().includes(q)
      )
    })

  useEffect(() => {
    setPendingPage(1)
    setHistoryPage(1)
  }, [tab])

  useEffect(() => {
    setHistoryPage(1)
  }, [historySearch])

  const safePendingPage = Math.min(pendingPage, Math.max(1, Math.ceil(pending.length / PAGE_SIZE)))
  const pagedPending = pending.slice((safePendingPage - 1) * PAGE_SIZE, safePendingPage * PAGE_SIZE)
  const safeHistoryPage = Math.min(historyPage, Math.max(1, Math.ceil(history.length / PAGE_SIZE)))
  const pagedHistory = history.slice((safeHistoryPage - 1) * PAGE_SIZE, safeHistoryPage * PAGE_SIZE)

  const tabs = [
    { key: 'pending' as const, label: `Pending Distribution (${pending.length})` },
    { key: 'history' as const, label: 'Distribution History' },
  ]

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
          Super Admin
        </p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Distribute</h1>
        <p className="mt-1 text-sm text-text-muted">
          Distribute products from invoices in My Inventory to your stores.
        </p>
      </div>

      {toast ? (
        <div className="fixed bottom-6 right-6 z-[60] flex max-w-sm items-center gap-3 rounded-2xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-3 text-sm font-medium text-white shadow-brand">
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
        {tabs.map((t) => (
          <button
            key={t.key}
            type="button"
            onClick={() => setTab(t.key)}
            className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
              tab === t.key
                ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
                : 'border border-white/80 bg-white/70 text-ink-dark hover:bg-white'
            }`}
          >
            {t.label}
          </button>
        ))}
      </div>

      {tab === 'pending' ? (
        <section className={`${glassClass} overflow-x-auto`}>
          <Pagination position="top" page={safePendingPage} total={pending.length} onPageChange={setPendingPage} />
          <table className="min-w-full text-left text-sm">
            <thead className="border-b border-silver-muted/60 text-text-muted">
              <tr>
                <th className="pb-2 pr-4">Invoice No</th>
                <th className="pb-2 pr-4">Supplier</th>
                <th className="pb-2 pr-4">Date</th>
                <th className="pb-2 pr-4">Products</th>
                <th className="pb-2 pr-4">Total Qty</th>
                <th className="pb-2 pr-4">Distributed</th>
                <th className="pb-2 pr-4">Remaining</th>
                <th className="pb-2 text-right">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {pending.length === 0 ? (
                <tr>
                  <td colSpan={8} className="py-6 text-center text-text-muted">
                    {loading ? 'Loading…' : 'All invoices have been distributed ✅'}
                  </td>
                </tr>
              ) : (
                pagedPending.map((p) => (
                  <tr key={p.id}>
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{p.invoice_no || p.id}</td>
                    <td className="py-2.5 pr-4">{p.supplier_name || '—'}</td>
                    <td className="py-2.5 pr-4">{p.invoice_date || (p.created_at ? p.created_at.slice(0, 10) : '—')}</td>
                    <td className="py-2.5 pr-4">{p.items?.length ?? 0}</td>
                    <td className="py-2.5 pr-4">{p.total_quantity ?? (p.items ?? []).reduce((s, i) => s + (Number(i.qty) || 0), 0)}</td>
                    <td className="py-2.5 pr-4">{p.distributed_quantity ?? 0}</td>
                    <td className="py-2.5 pr-4 font-bold text-brand-deep">{purchaseRemaining(p)}</td>
                    <td className="py-2.5 text-right">
                      <button
                        type="button"
                        onClick={() => openDistribute(p)}
                        className="rounded-lg bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-3 py-1 text-xs font-semibold text-white shadow-brand"
                      >
                        Distribute
                      </button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
          <Pagination page={safePendingPage} total={pending.length} onPageChange={setPendingPage} />
        </section>
      ) : null}

      {tab === 'history' ? (
        <section className={`${glassClass} space-y-4`}>
          <input
            type="text"
            value={historySearch}
            onChange={(e) => setHistorySearch(e.target.value)}
            placeholder="Search by Invoice No or Store…"
            className={`${inputClass} max-w-sm`}
          />
          <Pagination position="top" page={safeHistoryPage} total={history.length} onPageChange={setHistoryPage} />
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="border-b border-silver-muted/60 text-text-muted">
                <tr>
                  <th className="pb-2 pr-4">Invoice No</th>
                  <th className="pb-2 pr-4">Store</th>
                  <th className="pb-2 pr-4">Products</th>
                  <th className="pb-2 pr-4">Qty</th>
                  <th className="pb-2">Date</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {history.length === 0 ? (
                  <tr>
                    <td colSpan={5} className="py-6 text-center text-text-muted">
                      {loading ? 'Loading…' : 'No distributions found.'}
                    </td>
                  </tr>
                ) : (
                  pagedHistory.map((d) => (
                    <tr key={d.id}>
                      <td className="py-2.5 pr-4 font-medium text-ink-dark">{d.invoice_no || '—'}</td>
                      <td className="py-2.5 pr-4">{d.store_name || stores.find((s) => s.id === d.store_id)?.name || '—'}</td>
                      <td className="py-2.5 pr-4">{d.items?.length ?? 0}</td>
                      <td className="py-2.5 pr-4">{(d.items ?? []).reduce((s, i) => s + (Number(i.qty) || 0), 0)}</td>
                      <td className="py-2.5">{d.created_at ? d.created_at.slice(0, 10) : '—'}</td>
                    </tr>
                  ))
                )}
              </tbody>
            </table>
          </div>
          <Pagination page={safeHistoryPage} total={history.length} onPageChange={setHistoryPage} />
        </section>
      ) : null}

      {distributePurchase ? (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4"
          onClick={() => setDistributePurchase(null)}
        >
          <div
            className="flex max-h-[88vh] w-[94vw] max-w-6xl flex-col rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between">
              <div>
                <h2 className="text-lg font-bold text-ink-dark">
                  Distribute — Invoice {distributePurchase.invoice_no || distributePurchase.id}
                </h2>
                <p className="text-xs text-text-muted">
                  Supplier: {distributePurchase.supplier_name || '—'} | Remaining:{' '}
                  {purchaseRemaining(distributePurchase)} qty
                </p>
              </div>
              <button
                type="button"
                onClick={() => setDistributePurchase(null)}
                className="rounded-lg px-2 py-1 text-text-muted hover:bg-background-alt"
              >
                ✕
              </button>
            </div>

            <div className="flex flex-wrap items-end gap-3 rounded-2xl border border-brand-primary/30 bg-brand-primary/5 p-4">
              <label className="block min-w-[220px] flex-1">
                <span className="mb-1 block text-xs font-bold text-text-muted">
                  Distribute Total Invoice To
                </span>
                <select
                  value={totalStoreId}
                  onChange={(e) => setTotalStoreId(e.target.value)}
                  className={inputClass}
                >
                  <option value="">Select Store</option>
                  {stores.map((s) => (
                    <option key={s.id} value={s.id}>
                      {s.name}
                    </option>
                  ))}
                </select>
              </label>
              <button
                type="button"
                disabled={distributing || !totalStoreId}
                onClick={() => void submitTotalInvoice()}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
              >
                {distributing ? 'Distributing…' : 'Distribute Total Invoice'}
              </button>
              <p className="w-full text-xs text-text-muted">
                All remaining products on this invoice will go to that store at once. Otherwise, split them store-wise below.
              </p>
            </div>

            <div className="flex-1 overflow-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="border-b border-silver-muted/60 text-text-muted">
                  <tr>
                    <th className="pb-2 pr-3">Product</th>
                    <th className="pb-2 pr-3">Brand</th>
                    <th className="pb-2 pr-3">Color</th>
                    <th className="pb-2 pr-3">IMEI / SL</th>
                    <th className="pb-2 pr-3">Remaining</th>
                    {stores.map((s) => (
                      <th key={s.id} className="pb-2 pr-3">
                        {s.name}
                      </th>
                    ))}
                    <th className="pb-2">Allocated</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted/40">
                  {(distributePurchase.items ?? []).map((item, idx) => {
                    const remaining = itemRemaining(distributePurchase, item)
                    const allocated = rowAllocated(idx)
                    const over = allocated > remaining
                    return (
                      <tr key={idx} className={remaining === 0 ? 'opacity-50' : over ? 'bg-accent-coral/10' : ''}>
                        <td className="py-2 pr-3 font-medium text-ink-dark">{item.productName || '—'}</td>
                        <td className="py-2 pr-3">{item.brand || '—'}</td>
                        <td className="py-2 pr-3">{item.color || '—'}</td>
                        <td className="py-2 pr-3">{item.imei || '—'}</td>
                        <td className="py-2 pr-3 font-bold text-brand-deep">{remaining}</td>
                        {stores.map((s) => (
                          <td key={s.id} className="py-2 pr-3">
                            <input
                              type="number"
                              min={0}
                              max={remaining}
                              disabled={remaining === 0}
                              value={grid[idx]?.[s.id] ?? ''}
                              placeholder="0"
                              onChange={(e) => setGridQty(idx, s.id, e.target.value)}
                              className={`w-20 rounded-lg border bg-white/80 px-2 py-1.5 text-sm text-ink-dark disabled:opacity-50 ${
                                over ? 'border-accent-coral' : 'border-white/80'
                              }`}
                            />
                          </td>
                        ))}
                        <td className={`py-2 font-bold ${over ? 'text-accent-coral' : 'text-ink-dark'}`}>
                          {allocated} / {remaining}
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
              {stores.length === 0 ? (
                <p className="py-4 text-center text-sm text-text-muted">
                  No stores found — add a store first.
                </p>
              ) : null}
            </div>

            {gridErrors.length > 0 ? (
              <div className="rounded-xl bg-accent-coral/10 px-4 py-2.5 text-sm font-semibold text-accent-coral">
                {gridErrors[0]}
              </div>
            ) : null}

            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setDistributePurchase(null)}
                className="rounded-xl border border-white/80 bg-white/70 px-5 py-2 text-sm font-semibold text-ink-dark hover:bg-white"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={distributing || gridErrors.length > 0 || !gridHasQty}
                onClick={() => void submitGrid()}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
              >
                {distributing ? 'Distributing…' : 'Distribute'}
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  )
}
