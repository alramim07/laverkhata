import { useCallback, useEffect, useRef, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, getToken, resolveStoreId, type OwnerSummary } from '../api/client'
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
  const [brandOptionsError, setBrandOptionsError] = useState<string | null>(null)
  const [allCategoryNames, setAllCategoryNames] = useState<string[]>([])
  const [loading, setLoading] = useState(true)
  const [ready, setReady] = useState(false)
  const [total, setTotal] = useState(0)
  const [totalAll, setTotalAll] = useState(0)
  const [lastPage, setLastPage] = useState(1)
  const [debouncedSearch, setDebouncedSearch] = useState('')
  const [reloadKey, setReloadKey] = useState(0)
  const [exporting, setExporting] = useState(false)
  const [filterOptions, setFilterOptions] = useState<{
    suppliers: string[]
    has_no_brand: boolean
    has_no_category: boolean
    has_no_supplier: boolean
  }>({ suppliers: [], has_no_brand: false, has_no_category: false, has_no_supplier: false })
  const [page, setPage] = useState(1)
  const [deleteTarget, setDeleteTarget] = useState<ProductItem | null>(null)
  const [deleteRemarks, setDeleteRemarks] = useState('')
  const [deleteQuantity, setDeleteQuantity] = useState(1)
  const [deleting, setDeleting] = useState(false)

  useEscapeClose(deleteTarget !== null, () => {
    setDeleteTarget(null)
    setDeleteRemarks('')
  })
  const [message, setMessage] = useState<string | null>(null)

  // Server-side pagination: the list endpoint returns one page plus
  // meta totals for the current search/filters/sort and store scope
  // (one store, or "all" for the owner across all their stores).
  const listParams = useCallback(
    (forExport = false) => {
      const params = new URLSearchParams({ store_id: storeId })
      if (forExport) {
        params.set('all', '1')
      } else {
        params.set('page', String(page))
        params.set('per_page', String(PAGE_SIZE))
        params.set('include_filter_options', '1')
      }
      const term = (forExport ? search : debouncedSearch).trim()
      if (term) params.set('search', term)
      if (brandFilter !== 'all') params.set('brand', brandFilter)
      if (categoryFilter !== 'all') params.set('category', categoryFilter)
      if (supplierFilter !== 'all') params.set('supplier', supplierFilter)
      if (sortBy !== 'default') params.set('sort', sortBy)
      return params
    },
    [storeId, page, search, debouncedSearch, brandFilter, categoryFilter, supplierFilter, sortBy],
  )

  // Debounce the search box so typing does not fire a request per key.
  useEffect(() => {
    const timer = window.setTimeout(() => setDebouncedSearch(search), 300)
    return () => window.clearTimeout(timer)
  }, [search])

  // Dropdown options come from the Brands/Categories lists themselves, not
  // only from products (purchase-created products may have none assigned).
  // Brands are owner-wide shared, so one unscoped call loads every brand
  // for the filter; categories stay per store. A brand load failure is
  // shown to the user, never swallowed as an empty list.
  const loadFilterOptions = useCallback(async (storeIds: string[]) => {
    const fetchCategoryNames = async (): Promise<string[]> => {
      const perStore = await Promise.all(
        storeIds.map(async (id) => {
          const res = await api<{ data?: { name: string }[] } | { name: string }[]>(
            `/api/v1/categories?store_id=${encodeURIComponent(id)}`,
          ).catch(() => [])
          const list = Array.isArray(res) ? res : (res.data ?? [])
          return list.map((item) => item.name).filter(Boolean)
        }),
      )
      return [...new Set(perStore.flat())].sort((a, b) => a.localeCompare(b))
    }
    const loadBrandNames = async (): Promise<void> => {
      try {
        const res = await api<{ data?: { name: string }[] } | { name: string }[]>('/api/v1/brands')
        const list = Array.isArray(res) ? res : (res.data ?? [])
        setAllBrandNames(
          [...new Set(list.map((item) => item.name).filter(Boolean))].sort((a, b) =>
            a.localeCompare(b),
          ),
        )
        setBrandOptionsError(null)
      } catch (err) {
        setBrandOptionsError(
          err instanceof Error
            ? `Could not load brands for the filter: ${err.message}`
            : 'Could not load brands for the filter.',
        )
      }
    }
    const [, categories] = await Promise.all([loadBrandNames(), fetchCategoryNames()])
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

  // Resolve who is viewing and which store scope applies, once.
  useEffect(() => {
    void (async () => {
      try {
        if (storeSlug) {
          const targetId = await resolveStoreId(storeSlug)
          setStoreId(targetId)
          void loadFilterOptions(targetId ? [targetId] : [])
          setReady(Boolean(targetId))
          if (!targetId) setLoading(false)
          return
        }

        const [me, summary] = await Promise.all([
          api<{ role?: string; user?: { role?: string } }>('/api/v1/me'),
          api<OwnerSummary>('/api/v1/owner/summary').catch(() => null),
        ])
        const role = me.role ?? me.user?.role ?? 'owner'
        const owner = role === 'owner' || role === 'super_admin'
        setIsOwner(owner)
        if (!owner) {
          // A manager is locked to their own store, never "all".
          const targetId = await resolveStoreId()
          setStoreId(targetId)
          void loadFilterOptions(targetId ? [targetId] : [])
          setReady(Boolean(targetId))
          if (!targetId) setLoading(false)
          return
        }
        const storeList = summary?.store_list ?? []
        setStores(storeList)
        setStoreId('all')
        void loadFilterOptions(storeList.map((store) => String(store.id)))
        setReady(true)
      } catch (err) {
        setMessage(err instanceof Error ? err.message : 'Could not load products.')
        setLoading(false)
      }
    })()
  }, [storeSlug, loadFilterOptions])

  // Fetch the current page whenever scope/search/filters/sort/page change.
  // Previous rows stay visible while the next page loads (no flicker);
  // a request counter drops stale responses.
  const fetchSeq = useRef(0)
  useEffect(() => {
    if (!ready || !storeId) return
    const seq = ++fetchSeq.current
    void (async () => {
      try {
        setLoading(true)
        const res = await api<{
          data?: ProductItem[]
          meta?: { total?: number; total_all?: number; last_page?: number }
          filter_options?: typeof filterOptions
        }>(`/api/v1/products?${listParams().toString()}`)
        if (fetchSeq.current !== seq) return
        setProducts(res.data ?? [])
        setTotal(res.meta?.total ?? (res.data ?? []).length)
        setTotalAll(res.meta?.total_all ?? res.meta?.total ?? (res.data ?? []).length)
        setLastPage(res.meta?.last_page ?? 1)
        if (res.filter_options) setFilterOptions(res.filter_options)
      } catch (err) {
        if (fetchSeq.current !== seq) return
        setMessage(err instanceof Error ? err.message : 'Could not load products.')
      } finally {
        if (fetchSeq.current === seq) setLoading(false)
      }
    })()
  }, [ready, storeId, listParams, reloadKey])

  // If rows were deleted elsewhere, step back to the last real page.
  useEffect(() => {
    if (ready && !loading && total > 0 && products.length === 0 && page > lastPage) {
      setPage(lastPage)
    }
  }, [ready, loading, total, products.length, page, lastPage])

  function handleStoreChange(nextStoreId: string) {
    setPage(1)
    setStoreId(nextStoreId)
    // Brand filter stays: brands are owner-wide, so the selected brand is
    // still valid for whichever store's stock is shown.
    setCategoryFilter('all')
    setSupplierFilter('all')
    void loadFilterOptions(
      nextStoreId === 'all' ? stores.map((store) => String(store.id)) : [nextStoreId],
    )
  }

  async function exportCsv() {
    try {
      setExporting(true)
      const response = await fetch(`/api/v1/products/export?${listParams(true).toString()}`, {
        headers: {
          Accept: 'text/csv',
          ...(getToken() ? { Authorization: `Bearer ${getToken()}` } : {}),
        },
      })
      if (!response.ok) throw new Error('Could not export products.')
      const blob = await response.blob()
      const url = URL.createObjectURL(blob)
      const link = document.createElement('a')
      link.href = url
      link.download = 'products.csv'
      link.click()
      URL.revokeObjectURL(url)
    } catch (err) {
      setMessage(err instanceof Error ? err.message : 'Could not export products.')
    } finally {
      setExporting(false)
    }
  }

  async function confirmDeleteProduct() {
    if (!deleteTarget || deleteRemarks.trim() === '') return
    const target = deleteTarget
    try {
      setDeleting(true)
      await api(`/api/v1/products/${target.id}?store_id=${encodeURIComponent(target.store_id)}`, {
        method: 'DELETE',
        body: JSON.stringify({ remarks: deleteRemarks.trim(), quantity: deleteQuantity }),
      })
      // Refetch the page so totals/pagination stay server-true; step
      // back a page when the last row of a later page was deleted.
      if (products.length === 1 && page > 1) setPage(page - 1)
      else setReloadKey((key) => key + 1)
      setDeleteTarget(null)
      setDeleteRemarks('')
      setMessage(deleteQuantity < (target.stock_quantity ?? 0)
        ? `${deleteQuantity} deleted from stock. ${(target.stock_quantity ?? 0) - deleteQuantity} remaining.`
        : `Product deleted. It is now in Super Admin's Deleted Products list.`)
    } catch (err) {
      setMessage(err instanceof Error ? err.message : 'Could not delete product.')
    } finally {
      setDeleting(false)
    }
  }

  const formatPrice = (value?: string | number | null) => (Number(value ?? 0) || 0).toFixed(2)

  const brandOptions = [
    ...allBrandNames,
    ...(filterOptions.has_no_brand ? ['No Brand'] : []),
  ].sort((a, b) => a.localeCompare(b))
  const categoryOptions = [
    ...allCategoryNames,
    ...(filterOptions.has_no_category ? ['No Category'] : []),
  ].sort((a, b) => a.localeCompare(b))
  const supplierOptions = [
    ...new Set([
      ...allSupplierNames,
      ...filterOptions.suppliers,
      ...(filterOptions.has_no_supplier ? ['No Supplier'] : []),
    ]),
  ].sort((a, b) => a.localeCompare(b))

  const filtersActive = search.trim() !== '' || brandFilter !== 'all' || categoryFilter !== 'all' || supplierFilter !== 'all' || sortBy !== 'default'

  function clearFilters() {
    setPage(1)
    setSearch('')
    setBrandFilter('all')
    setCategoryFilter('all')
    setSupplierFilter('all')
    setSortBy('default')
  }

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
              onChange={(e) => handleStoreChange(e.target.value)}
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
                ({total} of {totalAll})
              </span>
            </h2>
            <span className="flex flex-wrap items-center gap-2">
            {loading && products.length > 0 ? (
              <span className="text-xs font-medium text-text-muted">Updating…</span>
            ) : null}
            <button
              type="button"
              onClick={() => void exportCsv()}
              disabled={exporting || !ready}
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2 text-sm font-semibold text-brand-deep hover:bg-white disabled:opacity-50"
            >
              {exporting ? 'Exporting…' : 'Export CSV'}
            </button>
            {filtersActive ? (
              <button
                type="button"
                onClick={clearFilters}
                className="rounded-xl border border-white/80 bg-white/80 px-4 py-2 text-sm font-semibold text-brand-deep hover:bg-white"
              >
                Clear Filters
              </button>
            ) : null}
            </span>
          </div>
          {brandOptionsError ? (
            <p className="text-sm font-semibold text-accent-coral" role="alert">
              {brandOptionsError}
            </p>
          ) : null}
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

        {loading && products.length === 0 ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading stock…</p>
        ) : total === 0 ? (
          <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
            <p className="text-base font-medium text-ink-dark">No products found</p>
            <p className="mt-1 text-sm text-text-muted">
              Confirm a purchase invoice and its products will appear here.
            </p>
          </div>
        ) : (
          <>
          <Pagination position="top" page={page} total={total} onPageChange={setPage} />
          <div className={`overflow-x-auto ${loading ? 'opacity-60' : ''}`} aria-busy={loading}>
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
                {products.map((item) => (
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
                        onClick={() => { setDeleteTarget(item); setDeleteQuantity(Math.max(1, item.stock_quantity ?? 1)) }}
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
          <Pagination page={page} total={total} onPageChange={setPage} />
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
            {(deleteTarget.stock_quantity ?? 0) > 0 ? (
              <div>
                <label htmlFor="delete-quantity" className="text-sm font-medium text-ink-dark">
                  Quantity to Delete <span className="text-text-muted">(Total Stock: {deleteTarget.stock_quantity})</span>
                </label>
                <input
                  id="delete-quantity"
                  type="number"
                  min={1}
                  max={deleteTarget.stock_quantity}
                  value={deleteQuantity}
                  onChange={(e) => setDeleteQuantity(Math.max(1, Math.min(deleteTarget.stock_quantity ?? 1, Number(e.target.value) || 1)))}
                  className="mt-1.5 w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
                />
                <p className="mt-1 text-xs text-text-muted">
                  {deleteQuantity < (deleteTarget.stock_quantity ?? 0)
                    ? `${(deleteTarget.stock_quantity ?? 0) - deleteQuantity} will remain in stock.`
                    : 'All stock will be deleted and the product will move to Deleted Products.'}
                </p>
              </div>
            ) : null}
            <div>
              <label htmlFor="delete-remarks"  className="text-sm font-medium text-ink-dark">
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
