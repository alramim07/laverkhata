import { useEffect, useState } from 'react'
import { api, type OwnerSummary } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from '../components/Pagination'

interface DeletedProduct {
  id: string
  store_id: string
  store_name?: string | null
  name: string
  variant_name?: string | null
  imei?: string | null
  sku?: string | null
  selling_price?: string | number
  stock_quantity?: number
  deletion_remarks?: string | null
  deleted_by_name?: string | null
  deleted_by_role?: string | null
  deleted_at?: string | null
}

export default function DeletedProducts() {
  const [stores, setStores] = useState<OwnerSummary['store_list']>([])
  const [storeId, setStoreId] = useState('all')
  const [products, setProducts] = useState<DeletedProduct[]>([])
  const [loading, setLoading] = useState(true)
  const [message, setMessage] = useState<string | null>(null)
  const [restoreTarget, setRestoreTarget] = useState<DeletedProduct | null>(null)
  const [restoring, setRestoring] = useState(false)
  const [page, setPage] = useState(1)

  useEscapeClose(restoreTarget !== null, () => setRestoreTarget(null))

  async function load(targetStoreId: string) {
    try {
      setLoading(true)
      const data = await api<{ data?: DeletedProduct[] } | DeletedProduct[]>(
        `/api/v1/deleted-products?store_id=${encodeURIComponent(targetStoreId)}`,
      )
      setProducts(Array.isArray(data) ? data : (data.data ?? []))
    } catch (err) {
      setProducts([])
      setMessage(err instanceof Error ? err.message : 'Could not load deleted products.')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    void (async () => {
      try {
        const summary = await api<OwnerSummary>('/api/v1/owner/summary')
        setStores(summary.store_list)
      } catch {
        // store filter is optional
      }
      await load('all')
    })()
  }, [])

  async function confirmRestore() {
    if (!restoreTarget) return
    const target = restoreTarget
    try {
      setRestoring(true)
      await api(`/api/v1/products/${target.id}/restore`, { method: 'POST' })
      setProducts((prev) => prev.filter((p) => p.id !== target.id))
      setRestoreTarget(null)
      setMessage(`${target.name} restored to ${target.store_name || 'its store'} stock list.`)
    } catch (err) {
      setMessage(err instanceof Error ? err.message : 'Could not restore product.')
    } finally {
      setRestoring(false)
    }
  }

  const totalPages = Math.max(1, Math.ceil(products.length / PAGE_SIZE))
  const safePage = Math.min(Math.max(1, page), totalPages)
  const paged = products.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Stock Management</p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">Deleted Products</h1>
          <p className="mt-1 text-sm text-text-muted">
            Products deleted from any store, with who deleted them and their remarks.
          </p>
        </div>
        {stores.length > 0 ? (
          <select
            value={storeId}
            onChange={(e) => {
              setPage(1)
              setStoreId(e.target.value)
              void load(e.target.value)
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
      </div>

      {message ? (
        <div className="rounded-xl border border-brand-primary/30 bg-brand-primary/10 px-4 py-3 text-sm text-brand-deep">
          {message}
        </div>
      ) : null}

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
        <h2 className="text-lg font-semibold text-ink-dark">Deleted List</h2>
        {loading ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading deleted products…</p>
        ) : products.length === 0 ? (
          <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
            <p className="text-base font-medium text-ink-dark">No deleted products</p>
            <p className="mt-1 text-sm text-text-muted">When anyone deletes a product from a store, it will appear here.</p>
          </div>
        ) : (
          <>
          <Pagination position="top" page={safePage} total={products.length} onPageChange={setPage} />
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="border-b border-silver-muted/60 text-text-muted">
                <tr>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Product</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Store</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">IMEI / SKU</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Stock</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Deleted By</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Remarks</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Deleted At</th>
                  <th className="pb-3 font-medium text-ink-dark text-right">Action</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {paged.map((item) => (
                  <tr key={`${item.store_id}-${item.id}`} className="hover:bg-white/50 transition-colors">
                    <td className="py-3 pr-4 font-medium text-ink-dark">
                      {item.name}
                      {item.variant_name && item.variant_name !== item.name ? (
                        <span className="text-text-muted"> — {item.variant_name}</span>
                      ) : null}
                    </td>
                    <td className="py-3 pr-4 text-text-muted">{item.store_name || '—'}</td>
                    <td className="py-3 pr-4 text-text-muted">{item.imei || item.sku || '—'}</td>
                    <td className="py-3 pr-4 font-semibold text-ink-dark">{item.stock_quantity ?? 0}</td>
                    <td className="py-3 pr-4 text-text-muted">
                      {item.deleted_by_name || '—'}
                      {item.deleted_by_role ? <span className="capitalize"> ({item.deleted_by_role})</span> : null}
                    </td>
                    <td className="py-3 pr-4 text-text-muted">
                      {item.deletion_remarks ? (
                        <span className="block max-w-xs truncate" title={item.deletion_remarks}>
                          {item.deletion_remarks}
                        </span>
                      ) : (
                        '—'
                      )}
                    </td>
                    <td className="py-3 pr-4 text-text-muted">
                      {item.deleted_at ? new Date(item.deleted_at).toLocaleString() : '—'}
                    </td>
                    <td className="py-3 text-right">
                      <button
                        type="button"
                        onClick={() => setRestoreTarget(item)}
                        className="rounded-lg bg-brand-primary/10 px-3 py-1 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20"
                      >
                        Restore
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pagination page={safePage} total={products.length} onPageChange={setPage} />
          </>
        )}
      </section>

      {restoreTarget ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4">
          <div className="w-full max-w-sm rounded-2xl border border-white/80 bg-white/90 backdrop-blur-xl p-6 shadow-2xl space-y-4">
            <h3 className="text-lg font-bold text-ink-dark">Restore Product?</h3>
            <p className="text-sm text-text-muted">
              <strong className="text-ink-dark">{restoreTarget.name}</strong> will go back to{' '}
              <strong className="text-ink-dark">{restoreTarget.store_name || 'its store'}</strong> stock list with its stock quantity.
            </p>
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                disabled={restoring}
                onClick={() => setRestoreTarget(null)}
                className="rounded-xl border border-silver-muted bg-white px-4 py-2 text-sm font-medium text-ink-dark hover:bg-background-alt disabled:opacity-60"
              >
                No
              </button>
              <button
                type="button"
                disabled={restoring}
                onClick={() => void confirmRestore()}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
              >
                {restoring ? 'Restoring…' : 'Yes'}
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  )
}
