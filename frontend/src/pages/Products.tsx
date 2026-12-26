import { useEffect, useState } from 'react'
import { api, type OwnerSummary } from '../api/client'

interface ProductItem {
  id: string
  name: string
  sku?: string
  category?: { name?: string } | null
  brand?: { name?: string } | null
  selling_price?: string | number
  cost_price?: string | number
  stock_quantity?: number
  status?: string
}

export default function Products() {
  const [stores, setStores] = useState<OwnerSummary['store_list']>([])
  const [storeId, setStoreId] = useState('')
  const [isOwner, setIsOwner] = useState(true)
  const [products, setProducts] = useState<ProductItem[]>([])
  const [search, setSearch] = useState('')
  const [loading, setLoading] = useState(true)

  // Add Product modal/form state (Owner only)
  const [showAdd, setShowAdd] = useState(false)
  const [categories, setCategories] = useState<Array<{ id: string; name: string }>>([])
  const [brands, setBrands] = useState<Array<{ id: string; name: string }>>([])
  const [newCategoryId, setNewCategoryId] = useState('')
  const [newBrandId, setNewBrandId] = useState('')
  const [newName, setNewName] = useState('')
  const [newSku, setNewSku] = useState('')
  const [newPrice, setNewPrice] = useState('')
  const [newCost, setNewCost] = useState('')
  const [deleteTarget, setDeleteTarget] = useState<ProductItem | null>(null)
  const [message, setMessage] = useState<string | null>(null)

  useEffect(() => {
    void (async () => {
      try {
        const [me, summary] = await Promise.all([
          api<{ role?: string; user?: { role?: string } }>('/api/v1/me'),
          api<OwnerSummary>('/api/v1/owner/summary'),
        ])
        const role = me.role ?? me.user?.role ?? 'owner'
        setIsOwner(role === 'owner' || role === 'super_admin')
        setStores(summary.store_list)
        if (summary.store_list.length > 0) {
          setStoreId(String(summary.store_list[0].id))
        }
      } catch {
        // fallback if /me or /owner/summary fails
      } finally {
        setLoading(false)
      }
    })()
  }, [])

  async function loadProducts(targetStoreId: string) {
    if (!targetStoreId) return
    try {
      setLoading(true)
      const data = await api<{ data?: ProductItem[] } | ProductItem[]>(
        `/api/v1/products?store_id=${encodeURIComponent(targetStoreId)}`,
      )
      setProducts(Array.isArray(data) ? data : (data.data ?? []))
    } catch {
      setProducts([])
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    if (storeId) {
      void loadProducts(storeId)
      void (async () => {
        const [cats, brs] = await Promise.all([
          api<{ data?: Array<{ id: string; name: string }> } | Array<{ id: string; name: string }>>(`/api/v1/categories?store_id=${encodeURIComponent(storeId)}`).catch(() => []),
          api<{ data?: Array<{ id: string; name: string }> } | Array<{ id: string; name: string }>>(`/api/v1/brands?store_id=${encodeURIComponent(storeId)}`).catch(() => []),
        ])
        const catList = Array.isArray(cats) ? cats : (cats.data ?? [])
        const brList = Array.isArray(brs) ? brs : (brs.data ?? [])
        setCategories(catList)
        setBrands(brList)
        if (catList.length > 0 && !newCategoryId) setNewCategoryId(catList[0].id)
        if (brList.length > 0 && !newBrandId) setNewBrandId(brList[0].id)
      })()
    }
  }, [storeId])

  async function handleCreateProduct(e: React.FormEvent) {
    e.preventDefault()
    if (!isOwner || !storeId || !newName.trim()) return
    try {
      await api('/api/v1/products', {
        method: 'POST',
        body: JSON.stringify({
          store_id: storeId,
          category_id: newCategoryId || undefined,
          brand_id: newBrandId || undefined,
          name: newName.trim(),
          barcode: newSku.trim() || undefined,
          purchase_price: newCost ? Number(newCost) : 0,
          sale_price: newPrice ? Number(newPrice) : 0,
        }),
      })
      setNewName('')
      setNewSku('')
      setNewPrice('')
      setNewCost('')
      setShowAdd(false)
      setMessage('Product created.')
      await loadProducts(storeId)
    } catch (err) {
      setMessage(err instanceof Error ? err.message : 'Could not create product.')
    }
  }

  async function confirmDeleteProduct() {
    if (!isOwner || !deleteTarget) return
    const id = deleteTarget.id
    setDeleteTarget(null)
    try {
      await api(`/api/v1/products/${id}?store_id=${encodeURIComponent(storeId)}`, { method: 'DELETE' })
      setProducts((prev) => prev.filter((p) => p.id !== id))
      setMessage('Product deleted.')
    } catch (err) {
      setMessage(err instanceof Error ? err.message : 'Could not delete product.')
    }
  }

  const filtered = products.filter((p) => {
    const q = search.trim().toLowerCase()
    if (!q) return true
    return (
      p.name.toLowerCase().includes(q) ||
      (p.sku ?? '').toLowerCase().includes(q) ||
      (p.brand?.name ?? '').toLowerCase().includes(q)
    )
  })

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
            Stock Management
          </p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">Inventory & Products</h1>
          <p className="mt-1 text-sm text-text-muted">
            {isOwner
              ? 'Full access: create, view, update, and import/export stock.'
              : 'View-only access: browse store inventory and stock levels.'}
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          {stores.length > 0 ? (
            <select
              value={storeId}
              onChange={(e) => setStoreId(e.target.value)}
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
            >
              {stores.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </select>
          ) : null}

          {isOwner ? (
            <button
              type="button"
              onClick={() => setShowAdd((prev) => !prev)}
              className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand hover:opacity-95 transition"
            >
              {showAdd ? 'Close Form' : '+ Add Product'}
            </button>
          ) : null}
        </div>
      </div>

      {message ? (
        <div className="rounded-xl border border-brand-primary/30 bg-brand-primary/10 px-4 py-3 text-sm text-brand-deep">
          {message}
        </div>
      ) : null}

      {isOwner && showAdd ? (
        <form
          onSubmit={(e) => void handleCreateProduct(e)}
          className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4"
        >
          <h2 className="text-lg font-semibold text-ink-dark">Add New Product</h2>
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <select
              value={newCategoryId}
              onChange={(e) => setNewCategoryId(e.target.value)}
              required
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            >
              <option value="">Select Category *</option>
              {categories.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
            <select
              value={newBrandId}
              onChange={(e) => setNewBrandId(e.target.value)}
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            >
              <option value="">Select Brand</option>
              {brands.map((b) => (
                <option key={b.id} value={b.id}>
                  {b.name}
                </option>
              ))}
            </select>
            <input
              type="text"
              value={newName}
              onChange={(e) => setNewName(e.target.value)}
              placeholder="Product name *"
              required
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
            <input
              type="text"
              value={newSku}
              onChange={(e) => setNewSku(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter') e.preventDefault()
              }}
              placeholder="SKU / Barcode"
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
            <input
              type="number"
              step="0.01"
              value={newCost}
              onChange={(e) => setNewCost(e.target.value)}
              placeholder="Cost price"
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
            <input
              type="number"
              step="0.01"
              value={newPrice}
              onChange={(e) => setNewPrice(e.target.value)}
              placeholder="Selling price"
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>
          <button
            type="submit"
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand hover:opacity-95 transition"
          >
            Save Product
          </button>
        </form>
      ) : null}

      {/* Product List */}
      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <h2 className="text-lg font-semibold text-ink-dark">Stock List</h2>
          <input
            type="search"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search by name, SKU, brand..."
            className="w-full sm:w-72 rounded-xl border border-white/80 bg-white/80 px-4 py-2 text-sm text-ink-dark outline-none focus:border-brand-primary"
          />
        </div>

        {loading ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading stock…</p>
        ) : filtered.length === 0 ? (
          <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
            <p className="text-base font-medium text-ink-dark">No products found</p>
            <p className="mt-1 text-sm text-text-muted">
              {isOwner ? 'Add a product or import a CSV to get started.' : 'No stock items in this store yet.'}
            </p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="border-b border-silver-muted/60 text-text-muted">
                <tr>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Product</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">SKU</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Brand</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Selling Price</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Stock</th>
                  {isOwner ? <th className="pb-3 font-medium text-ink-dark text-right">Action</th> : null}
                </tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {filtered.map((item) => (
                  <tr key={item.id} className="hover:bg-white/50 transition-colors">
                    <td className="py-3 pr-4 font-medium text-ink-dark">{item.name}</td>
                    <td className="py-3 pr-4 text-text-muted">{item.sku || '—'}</td>
                    <td className="py-3 pr-4 text-text-muted">{item.brand?.name || '—'}</td>
                    <td className="py-3 pr-4 text-text-muted">{item.selling_price ?? '0.00'}</td>
                    <td className="py-3 pr-4 font-semibold text-ink-dark">{item.stock_quantity ?? 0}</td>
                    {isOwner ? (
                      <td className="py-3 text-right">
                        <button
                          type="button"
                          onClick={() => setDeleteTarget(item)}
                          className="rounded-lg bg-accent-coral/10 px-3 py-1 text-xs font-semibold text-accent-coral hover:bg-accent-coral/20"
                        >
                          Delete
                        </button>
                      </td>
                    ) : null}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>

      {deleteTarget ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4">
          <div className="w-full max-w-sm rounded-2xl border border-white/80 bg-white/90 backdrop-blur-xl p-6 shadow-2xl space-y-4">
            <h3 className="text-lg font-bold text-ink-dark">Confirm Delete</h3>
            <p className="text-sm text-text-muted">
              Are you sure you want to delete <strong className="text-ink-dark">{deleteTarget.name}</strong>?
            </p>
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setDeleteTarget(null)}
                className="rounded-xl border border-silver-muted bg-white px-4 py-2 text-sm font-medium text-ink-dark hover:bg-background-alt"
              >
                Cancel
              </button>
              <button
                type="button"
                onClick={() => void confirmDeleteProduct()}
                className="rounded-xl bg-accent-coral px-5 py-2 text-sm font-semibold text-white shadow-sm hover:opacity-95"
              >
                Delete
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  )
}
