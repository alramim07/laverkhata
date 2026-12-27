import { useEffect, useState } from 'react'
import { api, resolveStoreId, type OwnerSummary } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from './Pagination'

interface BrandItem {
  id: string
  name: string
  store_id: string
  store_name?: string
  total_products?: number
  category_count?: number
}

type StoreOption = OwnerSummary['store_list'][number]

interface BrandManagerProps {
  /** 'owner': merged list across all stores (Super Admin page, like Stock Management).
   *  'store': only the store in the URL (manager, or Super Admin inside a store). */
  mode: 'owner' | 'store'
  storeSlug?: string
}

function sortBrands(items: BrandItem[]): BrandItem[] {
  return [...items].sort(
    (a, b) =>
      (a.store_name ?? '').localeCompare(b.store_name ?? '') || a.name.localeCompare(b.name),
  )
}

/**
 * Brand management shared by the owner dashboard and the store dashboard.
 * Owner (Super Admin) and managers can add and edit brands; only the
 * owner sees Remove (the backend also blocks manager deletes). Brands
 * stay per store: the owner list merges every store with a Store column,
 * and adding a brand always targets one selected store.
 */
export default function BrandManager({ mode, storeSlug }: BrandManagerProps) {
  const isOwnerMode = mode === 'owner'
  const isManager = localStorage.getItem('laverkhata.role') === 'manager'
  const canRemove = !isManager

  const [stores, setStores] = useState<StoreOption[]>([])
  const [storeId, setStoreId] = useState('')
  const [filterStoreId, setFilterStoreId] = useState('all')
  const [addStoreId, setAddStoreId] = useState('')
  const [items, setItems] = useState<BrandItem[]>([])
  const [name, setName] = useState('')
  const [adding, setAdding] = useState(false)
  const [loading, setLoading] = useState(true)
  const [toast, setToast] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [page, setPage] = useState(1)

  const [editTarget, setEditTarget] = useState<BrandItem | null>(null)
  const [editName, setEditName] = useState('')
  const [savingEdit, setSavingEdit] = useState(false)
  const [editError, setEditError] = useState<string | null>(null)

  const [removeTarget, setRemoveTarget] = useState<BrandItem | null>(null)
  const [removing, setRemoving] = useState(false)
  const [removeError, setRemoveError] = useState<string | null>(null)

  useEscapeClose(editTarget !== null, () => setEditTarget(null))
  useEscapeClose(removeTarget !== null, () => setRemoveTarget(null))
  useEscapeClose(toast !== null, () => setToast(null))

  useEffect(() => {
    if (!toast) return
    const timer = window.setTimeout(() => setToast(null), 4000)
    return () => window.clearTimeout(timer)
  }, [toast])

  useEffect(() => {
    setPage(1)
    void (async () => {
      try {
        setLoading(true)
        setError(null)
        if (isOwnerMode) {
          const summary = await api<OwnerSummary>('/api/v1/owner/summary')
          setStores(summary.store_list)
          if (summary.store_list.length > 0) {
            setAddStoreId((prev) => prev || String(summary.store_list[0].id))
          }
          const perStore = await Promise.all(
            summary.store_list.map(async (store) => {
              const res = await api<{ data?: BrandItem[] } | BrandItem[]>(
                `/api/v1/brands?store_id=${encodeURIComponent(String(store.id))}`,
              )
              const list = Array.isArray(res) ? res : (res.data ?? [])
              return list.map((b) => ({
                ...b,
                store_id: b.store_id || String(store.id),
                store_name: b.store_name || store.name,
              }))
            }),
          )
          setItems(sortBrands(perStore.flat()))
          return
        }

        const targetId = await resolveStoreId(storeSlug)
        if (!targetId) {
          setItems([])
          setError('Could not load brands: store not found.')
          return
        }
        setStoreId(targetId)
        const res = await api<{ data?: BrandItem[] } | BrandItem[]>(
          `/api/v1/brands?store_id=${encodeURIComponent(targetId)}`,
        )
        const list = Array.isArray(res) ? res : (res.data ?? [])
        setItems(sortBrands(list.map((b) => ({ ...b, store_id: b.store_id || targetId }))))
      } catch (err) {
        setItems([])
        setError(err instanceof Error ? `Could not load brands: ${err.message}` : 'Could not load brands.')
      } finally {
        setLoading(false)
      }
    })()
  }, [isOwnerMode, storeSlug])

  const targetAddStoreId = isOwnerMode ? addStoreId : storeId

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault()
    const brandName = name.trim()
    if (!targetAddStoreId || !brandName || adding) return
    try {
      setAdding(true)
      setError(null)
      const res = await api<{ data?: BrandItem } | BrandItem>('/api/v1/brands', {
        method: 'POST',
        body: JSON.stringify({ store_id: targetAddStoreId, name: brandName }),
      })
      const created = (res as { data?: BrandItem }).data ?? (res as BrandItem)
      const storeName =
        created.store_name || stores.find((s) => String(s.id) === targetAddStoreId)?.name
      setItems((prev) =>
        sortBrands([
          ...prev,
          {
            ...created,
            name: created.name || brandName,
            store_id: created.store_id || targetAddStoreId,
            store_name: storeName,
            total_products: created.total_products ?? 0,
            category_count: created.category_count ?? 0,
          },
        ]),
      )
      setName('')
      setToast(
        isOwnerMode && storeName
          ? `Brand "${created.name || brandName}" added to ${storeName}.`
          : `Brand "${created.name || brandName}" added successfully.`,
      )
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not add brand.')
    } finally {
      setAdding(false)
    }
  }

  function openEdit(brand: BrandItem) {
    setEditTarget(brand)
    setEditName(brand.name)
    setEditError(null)
  }

  async function handleEdit(e: React.FormEvent) {
    e.preventDefault()
    const brandName = editName.trim()
    if (!editTarget || !brandName || savingEdit) return
    const target = editTarget
    try {
      setSavingEdit(true)
      setEditError(null)
      const res = await api<{ data?: BrandItem } | BrandItem>(
        `/api/v1/brands/${target.id}?store_id=${encodeURIComponent(target.store_id)}`,
        {
          method: 'PUT',
          body: JSON.stringify({ store_id: target.store_id, name: brandName }),
        },
      )
      const updated = (res as { data?: BrandItem }).data ?? (res as BrandItem)
      const newName = updated.name || brandName
      setItems((prev) =>
        sortBrands(prev.map((b) => (b.id === target.id ? { ...b, name: newName } : b))),
      )
      setEditTarget(null)
      setToast(`Brand renamed to "${newName}".`)
    } catch (err) {
      setEditError(err instanceof Error ? err.message : 'Could not update brand.')
    } finally {
      setSavingEdit(false)
    }
  }

  async function handleRemove() {
    if (!removeTarget || removing) return
    const target = removeTarget
    try {
      setRemoving(true)
      setRemoveError(null)
      await api(
        `/api/v1/brands/${target.id}?store_id=${encodeURIComponent(target.store_id)}`,
        { method: 'DELETE' },
      )
      setItems((prev) => prev.filter((b) => b.id !== target.id))
      setRemoveTarget(null)
      setToast(`Brand "${target.name}" removed.`)
    } catch (err) {
      // e.g. 409 BRAND_IN_USE: keep the modal open and show why.
      setRemoveError(err instanceof Error ? err.message : 'Could not remove brand.')
    } finally {
      setRemoving(false)
    }
  }

  const filtered =
    isOwnerMode && filterStoreId !== 'all'
      ? items.filter((b) => b.store_id === filterStoreId)
      : items
  const totalPages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE))
  const safePage = Math.min(Math.max(1, page), totalPages)
  const paged = filtered.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
            {isOwnerMode ? 'Owner Dashboard' : 'Brands'}
          </p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">
            {isOwnerMode ? 'Brands' : 'Product Brands'}
          </h1>
          <p className="mt-1 text-sm text-text-muted">
            {isOwnerMode
              ? 'All stores\' brands, labeled by store. Each brand belongs to one store.'
              : 'Brands for this store. Add a new brand or rename an existing one.'}
          </p>
        </div>
        {isOwnerMode && stores.length > 0 ? (
          <select
            value={filterStoreId}
            onChange={(e) => {
              setFilterStoreId(e.target.value)
              setPage(1)
              if (e.target.value !== 'all') setAddStoreId(e.target.value)
            }}
            aria-label="Filter by store"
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

      {error ? (
        <div className="rounded-xl border border-accent-coral/30 bg-accent-coral/10 px-4 py-3 text-sm text-accent-coral" role="alert">
          {error}
        </div>
      ) : null}

      {isOwnerMode && !loading && stores.length === 0 ? (
        <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
          <p className="text-base font-medium text-ink-dark">No store yet</p>
          <p className="mt-1 text-sm text-text-muted">
            Add a store from the Dashboard first, then add brands for that store here.
          </p>
        </div>
      ) : (
        <form onSubmit={(e) => void handleAdd(e)} className="flex flex-wrap gap-3">
          {isOwnerMode ? (
            <select
              value={addStoreId}
              onChange={(e) => setAddStoreId(e.target.value)}
              aria-label="Select store for new brand"
              required
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
            >
              {stores.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </select>
          ) : null}
          <input
            type="text"
            value={name}
            onChange={(e) => setName(e.target.value)}
            placeholder="New brand name"
            required
            className="flex-1 min-w-[200px] max-w-sm rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark"
          />
          <button
            type="submit"
            disabled={adding || !targetAddStoreId}
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
          >
            {adding ? 'Adding…' : '+ Add Brand'}
          </button>
        </form>
      )}

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
        {loading ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading brands…</p>
        ) : (
          <>
            <div className="overflow-x-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="border-b border-silver-muted/60 text-text-muted">
                  <tr>
                    <th className="pb-2 pr-4">Brand Name</th>
                    {isOwnerMode ? <th className="pb-2 pr-4">Store</th> : null}
                    <th className="pb-2 pr-4">Total Products</th>
                    <th className="pb-2 pr-4">Categories</th>
                    <th className="pb-2 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted/40">
                  {paged.length === 0 ? (
                    <tr>
                      <td
                        colSpan={isOwnerMode ? 5 : 4}
                        className="py-6 text-center text-text-muted"
                      >
                        No brands found. Add your first brand above.
                      </td>
                    </tr>
                  ) : null}
                  {paged.map((b) => (
                    <tr key={`${b.store_id}-${b.id}`}>
                      <td className="py-2.5 pr-4 font-medium text-ink-dark">{b.name}</td>
                      {isOwnerMode ? (
                        <td className="py-2.5 pr-4 text-text-muted">{b.store_name || '—'}</td>
                      ) : null}
                      <td className="py-2.5 pr-4 text-text-muted">{b.total_products ?? 0}</td>
                      <td className="py-2.5 pr-4 text-text-muted">{b.category_count ?? 0}</td>
                      <td className="py-2.5 text-right">
                        <span className="inline-flex gap-2">
                          <button
                            type="button"
                            onClick={() => openEdit(b)}
                            className="rounded-lg bg-brand-primary/10 px-3 py-1 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20"
                          >
                            Edit
                          </button>
                          {canRemove ? (
                            <button
                              type="button"
                              onClick={() => {
                                setRemoveTarget(b)
                                setRemoveError(null)
                              }}
                              className="rounded-lg bg-accent-coral/10 px-3 py-1 text-xs font-semibold text-accent-coral hover:bg-accent-coral/20"
                            >
                              Remove
                            </button>
                          ) : null}
                        </span>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <Pagination page={safePage} total={filtered.length} onPageChange={setPage} />
          </>
        )}
      </section>

      {editTarget ? (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4"
          onClick={() => setEditTarget(null)}
        >
          <form
            onSubmit={(e) => void handleEdit(e)}
            onClick={(e) => e.stopPropagation()}
            className="w-full max-w-md rounded-3xl border border-white/80 bg-white/90 backdrop-blur-xl p-6 shadow-2xl space-y-5"
          >
            <div>
              <h3 className="text-xl font-bold text-ink-dark">Edit Brand</h3>
              <p className="mt-0.5 text-sm text-text-muted">
                {isOwnerMode && editTarget.store_name
                  ? `Store: ${editTarget.store_name}`
                  : 'Rename this brand.'}
              </p>
            </div>
            {editError ? (
              <div className="rounded-xl border border-accent-coral/30 bg-accent-coral/10 px-4 py-3 text-sm text-accent-coral" role="alert">
                {editError}
              </div>
            ) : null}
            <div>
              <label htmlFor="edit-brand-name" className="text-sm font-bold text-ink-dark">
                Brand Name <span className="text-accent-coral">*</span>
              </label>
              <input
                id="edit-brand-name"
                type="text"
                value={editName}
                onChange={(e) => setEditName(e.target.value)}
                required
                autoFocus
                className="mt-1.5 w-full rounded-xl border border-white/80 bg-white/80 px-4 py-3 text-base font-medium text-ink-dark outline-none focus:border-brand-primary"
              />
            </div>
            <div className="flex justify-end gap-2">
              <button
                type="button"
                disabled={savingEdit}
                onClick={() => setEditTarget(null)}
                className="rounded-xl border border-silver-muted bg-white px-5 py-2.5 text-sm font-bold text-ink-dark hover:bg-background-alt disabled:opacity-60"
              >
                Cancel
              </button>
              <button
                type="submit"
                disabled={savingEdit || editName.trim() === ''}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-6 py-2.5 text-sm font-bold text-white shadow-brand hover:opacity-95 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {savingEdit ? 'Saving…' : 'Save Changes'}
              </button>
            </div>
          </form>
        </div>
      ) : null}

      {removeTarget ? (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4"
          onClick={() => setRemoveTarget(null)}
        >
          <div
            onClick={(e) => e.stopPropagation()}
            className="w-full max-w-sm rounded-2xl border border-white/80 bg-white/90 backdrop-blur-xl p-6 shadow-2xl space-y-4"
          >
            <h3 className="text-lg font-bold text-ink-dark">Remove Brand</h3>
            <p className="text-sm text-text-muted">
              Are you sure you want to remove{' '}
              <strong className="text-ink-dark">{removeTarget.name}</strong>
              {isOwnerMode && removeTarget.store_name ? (
                <>
                  {' '}from <strong className="text-ink-dark">{removeTarget.store_name}</strong>
                </>
              ) : null}
              ? If any product still uses this brand, removal will be blocked.
            </p>
            {removeError ? (
              <div className="rounded-xl border border-accent-coral/30 bg-accent-coral/10 px-4 py-3 text-sm text-accent-coral" role="alert">
                {removeError}
              </div>
            ) : null}
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                disabled={removing}
                onClick={() => setRemoveTarget(null)}
                className="rounded-xl border border-silver-muted bg-white px-4 py-2 text-sm font-medium text-ink-dark hover:bg-background-alt disabled:opacity-60"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={removing}
                onClick={() => void handleRemove()}
                className="rounded-xl bg-accent-coral px-5 py-2 text-sm font-semibold text-white shadow-sm hover:opacity-95 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {removing ? 'Removing…' : 'Remove'}
              </button>
            </div>
          </div>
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
    </div>
  )
}
