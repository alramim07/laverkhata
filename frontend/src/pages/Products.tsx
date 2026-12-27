import { useCallback, useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId, type OwnerSummary } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from '../components/Pagination'

interface ProductItem {
  id: string
  store_id: string
  store_name?: string | null
  name: string
  sku?: string | null
  imei?: string | null
  variant_name?: string | null
  category_name?: string | null
  brand_name?: string | null
  brand?: { name?: string } | null
  supplier_name?: string | null
  supplier?: { name?: string } | null
  selling_price?: string | number
  sale_price?: string | number
  purchase_price?: string | number | null
  cost_price?: string | number | null
  stock_quantity?: number
  status?: string
}

type StoreOption = OwnerSummary['store_list'][number]

export default function Products() {
  const { storeSlug } = useParams<{ storeSlug?: string }>()
  const [stores, setStores] = useState<StoreOption[]>([])
  // Owner page (/products): 'all' or a store id. Store page (/:storeSlug/products):
  // locked to that store only, so stock never mixes between stores.
  const [storeId, setStoreId] = useState(storeSlug ? '' : 'all')
  const [isOwner, setIsOwner] = useState(true)
  const [products, setProducts] = useState<ProductItem[]>([])
  const [search, setSearch] = useState('')
  const [brandFilter, setBrandFilter] = useState('all')
  const [categoryFilter, setCategoryFilter] = useState('all')
  const [supplierFilter, setSupplierFilter] = useState('all')
  const [allSupplierNames, setAllSupplierNames] = useState<string[]>([])
  const [sortBy, setSortBy] = useState<'default' | 'name-asc' | 'name-desc' | 'price-asc' | 'price-desc'>('default')
  const [allBrandNames, setAllBrandNames] = useState<string[]>([])
  const [allCategoryNames, setAllCategoryNames] = useState<string[]>([])
  const [loading, setLoading] = useState(true)
  const [page, setPage] = useState(1)
  const [deleteTarget, setDeleteTarget] = useState<ProductItem | null>(null)
  const [deleteRemarks, setDeleteRemarks] = useState('')
  const [deleting, setDeleting] = useState(false)

  useEscapeClose(deleteTarget !== null, () => {
    setDeleteTarget(null)
    setDeleteRemarks('')
  })
  const [message, setMessage] = useState<string | null>(null)

  const loadForStore = useCallback(async (targetStoreId: string): Promise<ProductItem[]> => {
    const data = await api<{ data?: ProductItem[] } | ProductItem[]>(
      `/api/v1/products?store_id=${encodeURIComponent(targetStoreId)}`,
    )
    return Array.isArray(data) ? data : (data.data ?? [])
  }, [])

  // Dropdown options come from the Brands/Categories lists themselves, not
  // only from products (purchase-created products may have none assigned).
  const loadFilterOptions = useCallback(async (storeIds: string[]) => {
    const fetchNames = async (path: string): Promise<string[]> => {
      const perStore = await Promise.all(
        storeIds.map(async (id) => {
          const res = await api<{ data?: { name: string }[] } | { name: string }[]>(
            `${path}?store_id=${encodeURIComponent(id)}`,
          ).catch(() => [])
          const list = Array.isArray(res) ? res : (res.data ?? [])
          return list.map((item) => item.name).filter(Boolean)
        }),
      )
      return [...new Set(perStore.flat())].sort((a, b) => a.localeCompare(b))
    }
    const [brands, categories] = await Promise.all([
      fetchNames('/api/v1/brands'),
      fetchNames('/api/v1/categories'),
    ])
    setAllBrandNames(brands)
    setAllCategoryNames(categories)
    // Suppliers are owner-wide shared, so one call covers every store.
    const supplierRes = await api<{ data?: { name: string }[] } | { name: string }[]>(
      '/api/v1/suppliers',
    ).catch(() => [])
    const supplierList = Array.isArray(supplierRes) ? supplierRes : (supplierRes.data ?? [])
    setAllSupplierNames(
      [...new Set(supplierList.map((item) => item.name).filter(Boolean))].sort((a, b) =>
        a.localeCompare(b),
      ),
    )
  }, [])

  useEffect(() => {
    setPage(1)
    void (async () => {
      try {
        setLoading(true)
        if (storeSlug) {
          const targetId = await resolveStoreId(storeSlug)
          setStoreId(targetId)
          setProducts(targetId ? await loadForStore(targetId) : [])
          if (targetId) void loadFilterOptions([targetId])
          return
        }

        const [me, summary] = await Promise.all([
          api<{ role?: string; user?: { role?: string } }>('/api/v1/me'),
          api<OwnerSummary>('/api/v1/owner/summary'),
        ])
        const role = me.role ?? me.user?.role ?? 'owner'
        setIsOwner(role === 'owner' || role === 'super_admin')
        setStores(summary.store_list)

        // Super admin sees every store's products, each row labeled with its
        // store; stock stays separate per store (never merged).
        const perStore = await Promise.all(
          summary.store_list.map(async (store) => {
            const list = await loadForStore(String(store.id)).catch(() => [])
            return list.map((p) => ({ ...p, store_id: p.store_id || String(store.id), store_name: p.store_name || store.name }))
          }),
        )
        setProducts(perStore.flat())
        void loadFilterOptions(summary.store_list.map((store) => String(store.id)))
      } catch (err) {
        setProducts([])
        setMessage(err instanceof Error ? err.message : 'Could not load products.')
      } finally {
        setLoading(false)
      }
    })()
  }, [storeSlug, loadForStore, loadFilterOptions])

  async function handleStoreChange(nextStoreId: string) {
    setPage(1)
    setStoreId(nextStoreId)
    setBrandFilter('all')
    setCategoryFilter('all')
    setSupplierFilter('all')
    void loadFilterOptions(
      nextStoreId === 'all' ? stores.map((store) => String(store.id)) : [nextStoreId],
    )
    try {
      setLoading(true)
      if (nextStoreId === 'all') {
        const perStore = await Promise.all(
          stores.map(async (store) => {
            const list = await loadForStore(String(store.id)).catch(() => [])
            return list.map((p) => ({ ...p, store_id: p.store_id || String(store.id), store_name: p.store_name || store.name }))
          }),
        )
        setProducts(perStore.flat())
      } else {
        setProducts(await loadForStore(nextStoreId))
      }
    } catch {
      setProducts([])
    } finally {
      setLoading(false)
    }
  }

  async function confirmDeleteProduct() {
    if (!deleteTarget || deleteRemarks.trim() === '') return
    const target = deleteTarget
    try {
      setDeleting(true)
      await api(`/api/v1/products/${target.id}?store_id=${encodeURIComponent(target.store_id)}`, {
        method: 'DELETE',
        body: JSON.stringify({ remarks: deleteRemarks.trim() }),
      })
      setProducts((prev) => prev.filter((p) => p.id !== target.id))
      setDeleteTarget(null)
      setDeleteRemarks('')
      setMessage(`Product deleted. It is now in Super Admin's Deleted Products list.`)
    } catch (err) {
      setMessage(err instanceof Error ? err.message : 'Could not delete product.')
    } finally {
      setDeleting(false)
    }
  }

  const brandOf = (p: ProductItem) => p.brand_name || p.brand?.name || 'No Brand'
  const categoryOf = (p: ProductItem) => p.category_name || 'No Category'
  const supplierOf = (p: ProductItem) => p.supplier_name || p.supplier?.name || 'No Supplier'
  const priceOf = (p: ProductItem) => Number(p.selling_price ?? p.sale_price ?? 0) || 0
  const formatPrice = (value?: string | number | null) => (Number(value ?? 0) || 0).toFixed(2)

  const brandOptions = [...new Set([...allBrandNames, ...products.map(brandOf)])].sort((a, b) =>
    a.localeCompare(b),
  )
  const categoryOptions = [...new Set([...allCategoryNames, ...products.map(categoryOf)])].sort((a, b) =>
    a.localeCompare(b),
  )
  const supplierOptions = [...new Set([...allSupplierNames, ...products.map(supplierOf)])].sort(
    (a, b) => a.localeCompare(b),
  )

  const filtered = products
    .filter((p) => {
      if (brandFilter !== 'all' && brandOf(p) !== brandFilter) return false
      if (categoryFilter !== 'all' && categoryOf(p) !== categoryFilter) return false
      if (supplierFilter !== 'all' && supplierOf(p) !== supplierFilter) return false
      const q = search.trim().toLowerCase()
      if (!q) return true
      return (
        p.name.toLowerCase().includes(q) ||
        (p.sku ?? '').toLowerCase().includes(q) ||
        (p.imei ?? '').toLowerCase().includes(q) ||
        brandOf(p).toLowerCase().includes(q) ||
        categoryOf(p).toLowerCase().includes(q) ||
        supplierOf(p).toLowerCase().includes(q) ||
        (p.store_name ?? '').toLowerCase().includes(q)
      )
    })
    .sort((a, b) => {
      switch (sortBy) {
        case 'name-asc':
          return a.name.localeCompare(b.name)
        case 'name-desc':
          return b.name.localeCompare(a.name)
        case 'price-asc':
          return priceOf(a) - priceOf(b)
        case 'price-desc':
          return priceOf(b) - priceOf(a)
        default:
          return 0
      }
    })

  const filtersActive = search.trim() !== '' || brandFilter !== 'all' || categoryFilter !== 'all' || supplierFilter !== 'all' || sortBy !== 'default'

  function clearFilters() {
    setPage(1)
    setSearch('')
    setBrandFilter('all')
    setCategoryFilter('all')
    setSupplierFilter('all')
    setSortBy('default')
  }

  const totalPages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE))
  const safePage = Math.min(Math.max(1, page), totalPages)
  const paged = filtered.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)

  const showStoreColumn = !storeSlug

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
            Stock Management
          </p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">Inventory & Products</h1>
          <p className="mt-1 text-sm text-text-muted">
            {storeSlug
              ? 'Only this store\'s products and stock.'
              : isOwner
                ? 'All stores\' products, labeled by store. Stock is kept separate per store.'
                : 'View-only access: browse store inventory and stock levels.'}
          </p>
        </div>

        {!storeSlug && stores.length > 0 ? (
          <div className="flex flex-wrap items-center gap-3">
            <select
              value={storeId}
              onChange={(e) => void handleStoreChange(e.target.value)}
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
            >
              <option value="all">All Stores</option>
              {stores.map((s) => (
                <option key={s.id} value={s.id}>
                  {s.name}
                </option>
              ))}
            </select>
          </div>
        ) : null}
      </div>

      {message ? (
        <div className="rounded-xl border border-brand-primary/30 bg-brand-primary/10 px-4 py-3 text-sm text-brand-deep">
          {message}
        </div>
      ) : null}

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
        <div className="flex flex-col gap-3">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="text-lg font-semibold text-ink-dark">
              Stock List{' '}
              <span className="text-sm font-medium text-text-muted">
                ({filtered.length} of {products.length})
              </span>
            </h2>
            {filtersActive ? (
              <button
                type="button"
                onClick={clearFilters}
                className="rounded-xl border border-white/80 bg-white/80 px-4 py-2 text-sm font-semibold text-brand-deep hover:bg-white"
              >
                Clear Filters
              </button>
            ) : null}
          </div>
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <input
              type="search"
              value={search}
              onChange={(e) => { setSearch(e.target.value); setPage(1) }}
              placeholder="Search by name, SKU, IMEI, brand..."
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
            <select
              value={brandFilter}
              onChange={(e) => { setBrandFilter(e.target.value); setPage(1) }}
              aria-label="Filter by brand"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
            >
              <option value="all">All Brands</option>
              {brandOptions.map((brand) => (
                <option key={brand} value={brand}>
                  {brand}
                </option>
              ))}
            </select>
            <select
              value={categoryFilter}
              onChange={(e) => { setCategoryFilter(e.target.value); setPage(1) }}
              aria-label="Filter by category"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
            >
              <option value="all">All Categories</option>
              {categoryOptions.map((category) => (
                <option key={category} value={category}>
                  {category}
                </option>
              ))}
            </select>
            <select
              value={supplierFilter}
              onChange={(e) => { setSupplierFilter(e.target.value); setPage(1) }}
              aria-label="Filter by supplier"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
            >
              <option value="all">All Suppliers</option>
              {supplierOptions.map((supplier) => (
                <option key={supplier} value={supplier}>
                  {supplier}
                </option>
              ))}
            </select>
            <select
              value={sortBy}
              onChange={(e) => { setSortBy(e.target.value as typeof sortBy); setPage(1) }}
              aria-label="Sort products"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
            >
              <option value="default">Sort: Default</option>
              <option value="name-asc">Alphabetically (A-Z)</option>
              <option value="name-desc">Alphabetically (Z-A)</option>
              <option value="price-asc">Price (Low to High)</option>
              <option value="price-desc">Price (High to Low)</option>
            </select>
          </div>
        </div>

        {loading ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading stock…</p>
        ) : filtered.length === 0 ? (
          <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
            <p className="text-base font-medium text-ink-dark">No products found</p>
            <p className="mt-1 text-sm text-text-muted">
              Confirm a purchase invoice and its products will appear here.
            </p>
          </div>
        ) : (
          <>
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="border-b border-silver-muted/60 text-text-muted">
                <tr>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Product</th>
                  {showStoreColumn ? <th className="pb-3 pr-4 font-medium text-ink-dark">Store</th> : null}
                  <th className="pb-3 pr-4 font-medium text-ink-dark">IMEI / SKU</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Brand</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Category</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Supplier</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Purchase Price</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">MRP</th>
                  <th className="pb-3 pr-4 font-medium text-ink-dark">Stock</th>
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
                    {showStoreColumn ? <td className="py-3 pr-4 text-text-muted">{item.store_name || '—'}</td> : null}
                    <td className="py-3 pr-4 text-text-muted">{item.imei || item.sku || '—'}</td>
                    <td className="py-3 pr-4 text-text-muted">{item.brand_name || item.brand?.name || '—'}</td>
                    <td className="py-3 pr-4 text-text-muted">{item.category_name || '—'}</td>
                    <td className="py-3 pr-4 text-text-muted">{item.supplier_name || item.supplier?.name || '—'}</td>
                    <td className="py-3 pr-4 text-text-muted">{formatPrice(item.purchase_price ?? item.cost_price)}</td>
                    <td className="py-3 pr-4 text-text-muted">{formatPrice(item.selling_price ?? item.sale_price)}</td>
                    <td className="py-3 pr-4 font-semibold text-ink-dark">{item.stock_quantity ?? 0}</td>
                    <td className="py-3 text-right">
                      <button
                        type="button"
                        onClick={() => setDeleteTarget(item)}
                        className="rounded-lg bg-accent-coral/10 px-3 py-1 text-xs font-semibold text-accent-coral hover:bg-accent-coral/20"
                      >
                        Delete
                      </button>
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

      {deleteTarget ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4">
          <div className="w-full max-w-sm rounded-2xl border border-white/80 bg-white/90 backdrop-blur-xl p-6 shadow-2xl space-y-4">
            <h3 className="text-lg font-bold text-ink-dark">Confirm Delete</h3>
            <p className="text-sm text-text-muted">
              Are you sure you want to delete <strong className="text-ink-dark">{deleteTarget.name}</strong>
              {deleteTarget.store_name ? <> from <strong className="text-ink-dark">{deleteTarget.store_name}</strong></> : null}?
              It will appear in Super Admin's Deleted Products list.
            </p>
            <div>
              <label htmlFor="delete-remarks" className="text-sm font-medium text-ink-dark">
                Remarks <span className="text-accent-coral">*</span>
              </label>
              <textarea
                id="delete-remarks"
                value={deleteRemarks}
                onChange={(e) => setDeleteRemarks(e.target.value)}
                rows={3}
                required
                placeholder="Why is this product being deleted? (required)"
                className="mt-1.5 w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
              {deleteRemarks.trim() === '' ? (
                <p className="mt-1 text-xs text-text-muted">Remarks are required to delete a product.</p>
              ) : null}
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                disabled={deleting}
                onClick={() => {
                  setDeleteTarget(null)
                  setDeleteRemarks('')
                }}
                className="rounded-xl border border-silver-muted bg-white px-4 py-2 text-sm font-medium text-ink-dark hover:bg-background-alt disabled:opacity-60"
              >
                Cancel
              </button>
              <button
                type="button"
                disabled={deleting || deleteRemarks.trim() === ''}
                onClick={() => void confirmDeleteProduct()}
                className="rounded-xl bg-accent-coral px-5 py-2 text-sm font-semibold text-white shadow-sm hover:opacity-95 disabled:cursor-not-allowed disabled:opacity-50"
              >
                {deleting ? 'Deleting…' : 'Delete'}
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  )
}
