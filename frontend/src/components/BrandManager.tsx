import { useEffect, useState } from 'react'
import { api } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from './Pagination'

interface BrandItem {
  id: string
  name: string
  /** Counts are owner-wide: products/categories across every store. */
  total_products?: number
  category_count?: number
}

interface BrandManagerProps {
  /** Only the page heading differs: the brand list itself is the same
   *  owner-wide shared list on the owner page and inside any store. */
  mode: 'owner' | 'store'
}

function sortBrands(items: BrandItem[]): BrandItem[] {
  return [...items].sort((a, b) => a.name.localeCompare(b.name))
}

/**
 * Brand management shared by the owner dashboard and the store dashboard.
 * Brands are owner-wide: one shared list for every store, so there is no
 * store select, filter, or Store column. The owner (Super Admin) and
 * managers can add and edit brands (a manager-created brand becomes
 * owner-wide too); only the owner sees Remove, including when the owner
 * is inside a store (the backend also blocks manager deletes and blocks
 * removing a brand that products still use).
 */
export default function BrandManager({ mode }: BrandManagerProps) {
  const isOwnerMode = mode === 'owner'
  const isManager = localStorage.getItem('laverkhata.role') === 'manager'
  const canRemove = !isManager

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
        // One owner-wide shared list; no store scoping for owner or manager.
        const res = await api<{ data?: BrandItem[] } | BrandItem[]>('/api/v1/brands')
        const list = Array.isArray(res) ? res : (res.data ?? [])
        setItems(sortBrands(list.map((b) => ({ ...b, id: String(b.id) }))))
      } catch (err) {
        setItems([])
        setError(err instanceof Error ? `Could not load brands: ${err.message}` : 'Could not load brands.')
      } finally {
        setLoading(false)
      }
    })()
  }, [])

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault()
    const brandName = name.trim()
    if (!brandName || adding) return
    try {
      setAdding(true)
      setError(null)
      const res = await api<{ data?: BrandItem } | BrandItem>('/api/v1/brands', {
        method: 'POST',
        body: JSON.stringify({ name: brandName }),
      })
      const created = (res as { data?: BrandItem }).data ?? (res as BrandItem)
      setItems((prev) =>
        sortBrands([
          ...prev.filter((b) => String(b.id) !== String(created.id)),
          {
            ...created,
            id: String(created.id),
            name: created.name || brandName,
            total_products: created.total_products ?? 0,
            category_count: created.category_count ?? 0,
          },
        ]),
      )
      setName('')
      setToast(`Brand "${created.name || brandName}" added successfully. It is now available in every store.`)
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
      const res = await api<{ data?: BrandItem } | BrandItem>(`/api/v1/brands/${target.id}`, {
        method: 'PUT',
        body: JSON.stringify({ name: brandName }),
      })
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
      await api(`/api/v1/brands/${target.id}`, { method: 'DELETE' })
      setItems((prev) => prev.filter((b) => b.id !== target.id))
      setRemoveTarget(null)
      setToast(`Brand "${target.name}" removed.`)
    } catch (err) {
      // e.g. brand still used by products: keep the modal open and show why.
      setRemoveError(err instanceof Error ? err.message : 'Could not remove brand.')
    } finally {
      setRemoving(false)
    }
  }

  const totalPages = Math.max(1, Math.ceil(items.length / PAGE_SIZE))
  const safePage = Math.min(Math.max(1, page), totalPages)
  const paged = items.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)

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
              ? 'Shared brands for every store. Product and category counts include all stores.'
              : 'Shared brands for every store. Add a new brand or rename an existing one — changes apply to all stores.'}
          </p>
        </div>
      </div>

      {error ? (
        <div className="rounded-xl border border-accent-coral/30 bg-accent-coral/10 px-4 py-3 text-sm text-accent-coral" role="alert">
          {error}
        </div>
      ) : null}

      <form onSubmit={(e) => void handleAdd(e)} className="flex flex-wrap gap-3">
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
          disabled={adding}
          className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
        >
          {adding ? 'Adding…' : '+ Add Brand'}
        </button>
      </form>

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
        {loading ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading brands…</p>
        ) : (
          <>
            <Pagination position="top" page={safePage} total={items.length} onPageChange={setPage} />
            <div className="overflow-x-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="border-b border-silver-muted/60 text-text-muted">
                  <tr>
                    <th className="pb-2 pr-4">Brand Name</th>
                    <th className="pb-2 pr-4">Total Products (All Stores)</th>
                    <th className="pb-2 pr-4">Categories (All Stores)</th>
                    <th className="pb-2 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted/40">
                  {paged.length === 0 ? (
                    <tr>
                      <td
                        colSpan={4}
                        className="py-6 text-center text-text-muted"
                      >
                        No brands found. Add your first brand above.
                      </td>
                    </tr>
                  ) : null}
                  {paged.map((b) => (
                    <tr key={b.id}>
                      <td className="py-2.5 pr-4 font-medium text-ink-dark">{b.name}</td>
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
            <Pagination page={safePage} total={items.length} onPageChange={setPage} />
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
                Rename this shared brand. The new name applies to every store.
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
              <strong className="text-ink-dark">{removeTarget.name}</strong>? It will be
              removed for every store. If any product still uses this brand, removal will
              be blocked.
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
