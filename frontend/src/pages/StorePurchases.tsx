import { useEffect, useRef, useState } from 'react'
import { useParams, useSearchParams } from 'react-router-dom'
import { api, resolveStoreId, type OwnerSummary } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from '../components/Pagination'
import { GlassyDatePicker } from '../components/GlassyDatePicker'

interface PurchaseItem {
  id: string
  invoice_no?: string
  supplier_name?: string
  status?: string
  rejection_reason?: string | null
  total_cost?: string | number
  expected_quantity?: number
  created_at?: string
  items?: DraftRow[]
  items_json?: DraftRow[] | string | null
}

interface DraftRow {
  id: string
  supplierName: string
  invNo: string
  invDate: string
  productName: string
  brand?: string | null
  brand_id?: string | null
  color: string
  imei: string
  qty: number
  cost: string
  sale: string
}

interface BrandOption {
  id: string
  name: string
}

function purchaseItems(p: PurchaseItem): DraftRow[] {
  if (Array.isArray(p.items)) return p.items
  if (Array.isArray(p.items_json)) return p.items_json
  if (typeof p.items_json === 'string' && p.items_json.trim()) {
    try {
      const parsed: unknown = JSON.parse(p.items_json)
      if (Array.isArray(parsed)) return parsed as DraftRow[]
    } catch {
      return []
    }
  }
  return []
}

// Deduped brand names across a purchase's items, for list tables.
function purchaseBrands(p: PurchaseItem): string {
  const seen = new Set<string>()
  const names: string[] = []
  for (const item of purchaseItems(p)) {
    const name = (item.brand ?? '').trim()
    if (!name || seen.has(name.toLowerCase())) continue
    seen.add(name.toLowerCase())
    names.push(name)
  }
  return names.length > 0 ? names.join(', ') : '—'
}

// Searchable brand dropdown, same pattern as Stock Purchase
// (OwnerStockPurchase): typing filters the list; only a picked brand is
// kept (free text alone is not saved as a brand).
function BrandSearchSelect({
  brands,
  brand,
  onChange,
}: {
  brands: BrandOption[]
  brand: string
  onChange: (brand: string, brandId: string) => void
}) {
  const [query, setQuery] = useState<string | null>(null)
  const [open, setOpen] = useState(false)
  const [highlight, setHighlight] = useState(0)
  const display = query ?? brand
  const filtered =
    query === null || query.trim() === ''
      ? brands
      : brands.filter((b) => b.name.toLowerCase().includes(query.trim().toLowerCase()))

  function select(option: BrandOption) {
    onChange(option.name, option.id)
    setQuery(null)
    setOpen(false)
  }

  function clear() {
    onChange('', '')
    setQuery('')
    setHighlight(0)
    setOpen(true)
  }

  return (
    <div className="relative">
      <input
        type="text"
        role="combobox"
        aria-expanded={open}
        aria-label="Brand"
        value={display}
        placeholder="Search Brand"
        autoComplete="off"
        onFocus={() => setOpen(true)}
        onBlur={() => {
          setOpen(false)
          setQuery(null)
        }}
        onChange={(e) => {
          const value = e.target.value
          setQuery(value)
          setOpen(true)
          setHighlight(0)
          // Editing the text away from the picked brand clears the pick,
          // so a stale brand_id is never saved with different text.
          if (brand && value.trim().toLowerCase() !== brand.trim().toLowerCase()) {
            onChange('', '')
          }
        }}
        onKeyDown={(e) => {
          if (e.key === 'ArrowDown') {
            e.preventDefault()
            setOpen(true)
            setHighlight((h) => Math.min(h + 1, Math.max(filtered.length - 1, 0)))
          } else if (e.key === 'ArrowUp') {
            e.preventDefault()
            setHighlight((h) => Math.max(h - 1, 0))
          } else if (e.key === 'Enter' && open && filtered[highlight]) {
            e.preventDefault()
            select(filtered[highlight])
          } else if (e.key === 'Escape' && open) {
            e.preventDefault()
            e.stopPropagation()
            setOpen(false)
            setQuery(null)
          } else if (e.key === 'Tab') {
            setOpen(false)
            setQuery(null)
          }
        }}
        className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 pr-8 text-sm text-ink-dark outline-none focus:border-brand-primary"
      />
      {display ? (
        <button
          type="button"
          aria-label="Clear brand"
          onMouseDown={(e) => e.preventDefault()}
          onClick={clear}
          className="absolute right-2 top-1/2 -translate-y-1/2 rounded-lg px-1.5 py-0.5 text-xs font-bold text-text-muted hover:bg-background-alt hover:text-ink-dark"
        >
          ✕
        </button>
      ) : null}
      {open ? (
        <ul
          role="listbox"
          aria-label="Brands"
          className="absolute left-0 right-0 top-full z-30 mt-1 max-h-56 overflow-auto rounded-xl border border-white/80 bg-white py-1 shadow-2xl"
        >
          {filtered.length === 0 ? (
            <li className="px-3 py-2 text-sm text-text-muted">
              {brands.length === 0
                ? 'No brands yet. Add a brand from the Brands page.'
                : 'No brands match your search.'}
            </li>
          ) : (
            filtered.map((option, idx) => (
              <li key={`${option.id}-${option.name}`} role="option" aria-selected={option.name === brand}>
                <button
                  type="button"
                  onMouseDown={(e) => e.preventDefault()}
                  onMouseEnter={() => setHighlight(idx)}
                  onClick={() => select(option)}
                  className={`block w-full px-3 py-2 text-left text-sm ${
                    idx === highlight
                      ? 'bg-brand-primary/15 font-semibold text-brand-deep'
                      : 'text-ink-dark hover:bg-brand-primary/10'
                  }`}
                >
                  {option.name}
                </button>
              </li>
            ))
          )}
        </ul>
      ) : null}
    </div>
  )
}

// Backend purchase statuses (PurchaseState enum). A confirmed invoice is
// 'approved_awaiting_receipt' (then partially_received /
// received_awaiting_final_confirmation / finalized) — never plain 'approved'.
const CONFIRMED_STATUSES = [
  'approved',
  'approved_awaiting_receipt',
  'partially_received',
  'received_awaiting_final_confirmation',
  'finalized',
]

function isConfirmed(p: PurchaseItem): boolean {
  return CONFIRMED_STATUSES.includes(p.status ?? '')
}

function statusLabel(p: PurchaseItem): string {
  if (p.status === 'rejected') return 'rejected'
  if (isConfirmed(p)) return 'approved'
  return 'pending'
}

export default function StorePurchases() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [searchParams, setSearchParams] = useSearchParams()
  const [storeId, setStoreId] = useState('')
  // Real Store Name (e.g. "Main Store"), never the slug ("mainstore").
  // Same source as the Store POS header (StorePOSLayout): cached per slug
  // in localStorage, refreshed from /me (manager) or owner summary (owner).
  const [storeName, setStoreName] = useState<string>(() =>
    storeSlug ? localStorage.getItem(`laverkhata.store_name.${storeSlug}`) || '' : '',
  )
  const [tab, setTab] = useState<'purchase' | 'list' | 'confirm'>(() => {
    const t = searchParams.get('tab')
    return t === 'list' || t === 'confirm' ? t : 'purchase'
  })
  const [purchases, setPurchases] = useState<PurchaseItem[]>([])
  const [suppliers, setSuppliers] = useState<Array<{ id: string; name: string }>>([])
  const [brands, setBrands] = useState<BrandOption[]>([])
  const [brandsError, setBrandsError] = useState<string | null>(null)

  // Purchase form fields
  const [supplierName, setSupplierName] = useState('')
  const [supplierDropdownOpen, setSupplierDropdownOpen] = useState(false)
  const [supplierSearch, setSupplierSearch] = useState('')
  const supplierDropdownRef = useRef<HTMLDivElement>(null)
  const [invNo, setInvNo] = useState('')
  const [invDate, setInvDate] = useState(() => new Date().toISOString().slice(0, 10))
  const [productName, setProductName] = useState('')
  const [brand, setBrand] = useState('')
  const [brandId, setBrandId] = useState('')
  const [editingRowId, setEditingRowId] = useState<string | null>(null)
  const [color, setColor] = useState('')
  const [imei, setImei] = useState('')
  const [costPrice, setCostPrice] = useState('')
  const [salePrice, setSalePrice] = useState('')
  const [qty, setQty] = useState(1)
  const [draftRows, setDraftRows] = useState<DraftRow[]>([])
  const [viewPurchase, setViewPurchase] = useState<PurchaseItem | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const [draftPage, setDraftPage] = useState(1)
  const [listPage, setListPage] = useState(1)

  useEffect(() => {
    if (!supplierDropdownOpen) return
    const onMouseDown = (e: MouseEvent) => {
      if (supplierDropdownRef.current && !supplierDropdownRef.current.contains(e.target as Node)) {
        setSupplierDropdownOpen(false)
      }
    }
    document.addEventListener('mousedown', onMouseDown)
    return () => document.removeEventListener('mousedown', onMouseDown)
  }, [supplierDropdownOpen])

  useEscapeClose(viewPurchase !== null, () => setViewPurchase(null))
  useEscapeClose(supplierDropdownOpen, () => setSupplierDropdownOpen(false))

  useEffect(() => {
    if (searchParams.get('tab') === 'confirm') {
      setTab('confirm')
    }
  }, [searchParams])

  useEffect(() => {
    setDraftPage(1)
    setListPage(1)
  }, [tab, storeSlug])

  // Resolve the real store name exactly like the Store POS header does.
  async function fetchStoreName(): Promise<string> {
    if (!storeSlug) return ''
    const cached = localStorage.getItem(`laverkhata.store_name.${storeSlug}`)?.trim() || ''
    try {
      let name = ''
      if (localStorage.getItem('laverkhata.role') === 'manager') {
        const me = await api<{ store_name?: string | null; store_slug?: string | null }>('/api/v1/me')
        if (me.store_slug === storeSlug) name = me.store_name?.trim() || ''
      } else {
        const summary = await api<OwnerSummary>('/api/v1/owner/summary')
        name = summary.store_list.find((s) => s.slug === storeSlug)?.name?.trim() || ''
      }
      if (name) {
        setStoreName(name)
        localStorage.setItem(`laverkhata.store_name.${storeSlug}`, name)
        return name
      }
    } catch {
      // Keep the cached name below.
    }
    if (cached) setStoreName(cached)
    return cached
  }

  useEffect(() => {
    setStoreName(storeSlug ? localStorage.getItem(`laverkhata.store_name.${storeSlug}`) || '' : '')
    void fetchStoreName()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [storeSlug])

  useEffect(() => {
    // Brands are owner-wide shared: load them unscoped, independent of
    // store resolution, and surface failures instead of an empty dropdown.
    void (async () => {
      try {
        const brandRes = await api<{ data?: BrandOption[] } | BrandOption[]>('/api/v1/brands')
        const list = Array.isArray(brandRes) ? brandRes : (brandRes.data ?? [])
        setBrands(
          list
            .filter((b) => (b.name ?? '').trim() !== '')
            .map((b) => ({ id: String(b.id), name: b.name.trim() }))
            .sort((a, b) => a.name.localeCompare(b.name)),
        )
        setBrandsError(null)
      } catch (err) {
        setBrandsError(
          err instanceof Error
            ? `Could not load brands: ${err.message}`
            : 'Could not load brands.',
        )
      }
    })()
    void (async () => {
      const targetId = await resolveStoreId(storeSlug)
      if (!targetId) return
      setStoreId(targetId)
      const [purRes, supRes] = await Promise.all([
        api<{ data?: PurchaseItem[] } | PurchaseItem[]>(`/api/v1/purchases?store_id=${targetId}`).catch(
          (err: unknown) => {
            setToast(err instanceof Error ? err.message : 'Could not load purchases.')
            return []
          },
        ),
        api<{ data?: Array<{ id: string; name: string }> } | Array<{ id: string; name: string }>>(`/api/v1/suppliers?store_id=${targetId}`).catch(() => []),
      ])
      setPurchases(Array.isArray(purRes) ? purRes : (purRes.data ?? []))
      const supList = Array.isArray(supRes) ? supRes : (supRes.data ?? [])
      setSuppliers(supList)
    })()
  }, [storeSlug])

  function currentRow(id: string): DraftRow {
    return {
      id,
      supplierName: supplierName.trim(),
      invNo: invNo.trim(),
      invDate,
      productName: productName.trim(),
      brand: brand.trim() || null,
      brand_id: brandId || null,
      color: color.trim(),
      imei: imei.trim(),
      qty,
      cost: costPrice || '0',
      sale: salePrice || '0',
    }
  }

  function clearProductFields() {
    setProductName('')
    setBrand('')
    setBrandId('')
    setColor('')
    setImei('')
    setCostPrice('')
    setSalePrice('')
    setQty(1)
  }

  function addRow() {
    if (!supplierName.trim() || !invNo.trim() || !productName.trim()) {
      setToast('Supplier Name, Invoice No, and Product/Model are required.')
      return
    }
    if (editingRowId) {
      const updated = currentRow(editingRowId)
      setDraftRows((prev) => prev.map((r) => (r.id === editingRowId ? updated : r)))
      setEditingRowId(null)
    } else {
      setDraftRows((prev) => [...prev, currentRow(String(Date.now() + Math.random()))])
    }
    clearProductFields()
  }

  // Load a draft row back into the form (brand included) for editing;
  // "+" then updates that row in place.
  function editRow(row: DraftRow) {
    setEditingRowId(row.id)
    setSupplierName(row.supplierName)
    setInvNo(row.invNo)
    setInvDate(row.invDate)
    setProductName(row.productName)
    setBrand(row.brand ?? '')
    setBrandId(row.brand_id ?? '')
    setColor(row.color)
    setImei(row.imei)
    setQty(row.qty)
    setCostPrice(row.cost === '0' ? '' : row.cost)
    setSalePrice(row.sale === '0' ? '' : row.sale)
  }

  async function savePurchase(e: React.FormEvent) {
    e.preventDefault()
    if (!storeId) return
    const finalSupplier = supplierName.trim() || draftRows[0]?.supplierName || ''
    if (!finalSupplier) {
      setToast('Supplier Name is required.')
      return
    }
    // If a draft row is being edited, save its current form values
    // (brand included) even if "+" was not clicked again.
    const effectiveDraftRows =
      editingRowId && productName.trim()
        ? draftRows.map((r) => (r.id === editingRowId ? currentRow(editingRowId) : r))
        : draftRows
    const itemsToSave: DraftRow[] =
      effectiveDraftRows.length > 0
        ? effectiveDraftRows
        : productName.trim()
          ? [{ ...currentRow(String(Date.now())), supplierName: finalSupplier }]
          : []
    const totalQty = itemsToSave.length > 0 ? itemsToSave.reduce((sum, r) => sum + r.qty, 0) : qty

    try {
      const res = await api<{ data?: PurchaseItem } | PurchaseItem>('/api/v1/purchases', {
        method: 'POST',
        body: JSON.stringify({
          store_id: storeId,
          supplier_name: finalSupplier,
          expected_quantity: totalQty,
          invoice_no: invNo.trim() || undefined,
          invoice_date: invDate,
          items: itemsToSave,
        }),
      })
      const created = 'data' in res && res.data ? res.data : (res as PurchaseItem)
      if (created?.id) {
        setPurchases((prev) => [created, ...prev])
      }
      const displayStoreName = storeName.trim() || (await fetchStoreName()) || 'Store'
      setToast(`${displayStoreName} add ${totalQty} Product/Products sent for Super Admin approval.`)
      // Show the request where it now waits: Pending/Rejected List,
      // until the Super Admin confirms it into store stock.
      setTab('list')
      setSearchParams({ tab: 'list' })
      setDraftRows([])
      setEditingRowId(null)
      clearProductFields()
      setInvNo('')
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not save purchase.')
    }
  }

  const filteredPurchases = purchases.filter((p) =>
    tab === 'confirm' ? isConfirmed(p) : !isConfirmed(p),
  )
  const safeDraftPage = Math.min(draftPage, Math.max(1, Math.ceil(draftRows.length / PAGE_SIZE)))
  const pagedDraftRows = draftRows.slice((safeDraftPage - 1) * PAGE_SIZE, safeDraftPage * PAGE_SIZE)
  const safeListPage = Math.min(listPage, Math.max(1, Math.ceil(filteredPurchases.length / PAGE_SIZE)))
  const pagedPurchases = filteredPurchases.slice((safeListPage - 1) * PAGE_SIZE, safeListPage * PAGE_SIZE)

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Stock Purchase</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Purchases & Approvals</h1>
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
        {(['purchase', 'list', 'confirm'] as const).map((t) => (
          <button
            key={t}
            type="button"
            onClick={() => {
              setTab(t)
              setSearchParams({ tab: t })
            }}
            className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
              tab === t
                ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
                : 'border border-white/80 bg-white/70 text-ink-dark hover:bg-white'
            }`}
          >
            {t === 'purchase' ? 'Purchase' : t === 'list' ? 'Pending/Rejected List' : 'Purchase Confirm'}
          </button>
        ))}
      </div>

      {tab === 'purchase' ? (
        <div className="space-y-6">
          <form
            onSubmit={(e) => void savePurchase(e)}
            className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4"
          >
            <div className="grid gap-4 sm:grid-cols-3">
              <div className="relative" ref={supplierDropdownRef}>
                <button
                  type="button"
                  onClick={() => setSupplierDropdownOpen((o) => !o)}
                  className="flex w-full items-center justify-between rounded-xl border border-brand-primary/35 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
                >
                  <span className={supplierName ? 'text-ink-dark truncate' : 'text-text-muted truncate'}>
                    {supplierName || 'Select Supplier *'}
                  </span>
                  <span className="ml-2 text-xs text-text-muted">{supplierDropdownOpen ? '▴' : '▾'}</span>
                </button>
                {supplierDropdownOpen ? (
                  <div className="absolute z-30 mt-1.5 w-full rounded-xl border border-white/80 bg-white/95 backdrop-blur-xl p-2.5 shadow-xl space-y-2">
                    <input
                      type="search"
                      value={supplierSearch}
                      onChange={(e) => setSupplierSearch(e.target.value)}
                      placeholder="Search supplier..."
                      className="w-full rounded-lg border bg-white px-3 py-1.5 text-xs text-ink-dark"
                    />
                    <div className="max-h-40 overflow-y-auto space-y-1">
                      {suppliers
                        .filter((s) => s.name.toLowerCase().includes(supplierSearch.trim().toLowerCase()))
                        .map((s) => (
                          <button
                            key={s.id}
                            type="button"
                            onClick={() => {
                              setSupplierName(s.name)
                              setSupplierDropdownOpen(false)
                              setSupplierSearch('')
                            }}
                            className={`block w-full rounded-lg px-2.5 py-1.5 text-left text-sm transition ${
                              supplierName === s.name
                                ? 'bg-brand-primary/15 font-semibold text-brand-deep'
                                : 'text-ink-dark hover:bg-brand-primary/10'
                            }`}
                          >
                            {s.name}
                          </button>
                        ))}
                    </div>
                  </div>
                ) : null}
              </div>
              <input
                type="text"
                value={invNo}
                onChange={(e) => setInvNo(e.target.value)}
                placeholder="Invoice No *"
                className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
              <GlassyDatePicker
                value={invDate}
                onChange={setInvDate}
                placeholder="Invoice Date"
                className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
                allowClear
              />
              <div>
                <BrandSearchSelect
                  brands={brands}
                  brand={brand}
                  onChange={(nextBrand, nextBrandId) => {
                    setBrand(nextBrand)
                    setBrandId(nextBrandId)
                  }}
                />
                {brandsError ? (
                  <p className="mt-1 text-xs font-semibold text-accent-coral" role="alert">
                    {brandsError}
                  </p>
                ) : null}
              </div>
              <input
                type="text"
                value={productName}
                onChange={(e) => setProductName(e.target.value)}
                placeholder="Model / Product *"
                className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
              <input
                type="text"
                value={color}
                onChange={(e) => setColor(e.target.value)}
                placeholder="Color (e.g. Black)"
                className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
              <input
                type="number"
                min={1}
                value={qty}
                onChange={(e) => setQty(Number(e.target.value))}
                placeholder="Quantity"
                className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
              <input
                type="text"
                value={imei}
                onChange={(e) => setImei(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === 'Enter') e.preventDefault()
                }}
                placeholder="IMEI / Barcode / SL Scan"
                className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
              <input
                type="number"
                value={costPrice}
                onChange={(e) => setCostPrice(e.target.value)}
                placeholder="P.P"
                className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
              <div className="flex gap-2">
                <input
                  type="number"
                  value={salePrice}
                  onChange={(e) => setSalePrice(e.target.value)}
                  placeholder="MRP"
                  className="flex-1 rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
                />
                <button
                  type="button"
                  onClick={addRow}
                  title={editingRowId ? 'Update Purchase List row' : 'Add to Purchase List'}
                  className="rounded-xl bg-brand-primary px-4 py-2 text-sm font-bold text-white hover:bg-brand-deep"
                >
                  +
                </button>
              </div>
              <button
                type="button"
                onClick={(e) => void savePurchase(e)}
                className="justify-self-start whitespace-nowrap rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand"
              >
                Save Purchase
              </button>
            </div>
          </form>

          {/* Draft Purchase List */}
          <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
            <h2 className="text-lg font-semibold text-ink-dark">Purchase List</h2>
            <Pagination position="top" page={safeDraftPage} total={draftRows.length} onPageChange={setDraftPage} />
            <div className="overflow-x-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="border-b border-silver-muted/60 text-text-muted">
                  <tr>
                    <th className="pb-2 pr-3">Supplier</th>
                    <th className="pb-2 pr-3">Invoice No</th>
                    <th className="pb-2 pr-3">Brand</th>
                    <th className="pb-2 pr-3">Product</th>
                    <th className="pb-2 pr-3">Color</th>
                    <th className="pb-2 pr-3">IMEI / SL</th>
                    <th className="pb-2 pr-3">Qty</th>
                    <th className="pb-2 pr-3">Purchase Price</th>
                    <th className="pb-2 pr-3">MRP</th>
                    <th className="pb-2 text-right">Action</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted/40">
                  {draftRows.length === 0 ? (
                    <tr>
                      <td colSpan={10} className="py-4 text-center text-text-muted">
                        Click "+" to add products to the Purchase List before saving.
                      </td>
                    </tr>
                  ) : (
                    pagedDraftRows.map((r) => (
                      <tr key={r.id}>
                        <td className="py-2 pr-3">{r.supplierName}</td>
                        <td className="py-2 pr-3">{r.invNo}</td>
                        <td className="py-2 pr-3">{r.brand || '—'}</td>
                        <td className="py-2 pr-3 font-medium text-ink-dark">{r.productName}</td>
                        <td className="py-2 pr-3">{r.color || '—'}</td>
                        <td className="py-2 pr-3">{r.imei || '—'}</td>
                        <td className="py-2 pr-3">{r.qty}</td>
                        <td className="py-2 pr-3">{r.cost}</td>
                        <td className="py-2 pr-3">{r.sale}</td>
                        <td className="py-2 text-right">
                          <button
                            type="button"
                            onClick={() => editRow(r)}
                            className="mr-2 rounded-lg bg-brand-primary/10 px-2.5 py-1 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20"
                          >
                            Edit
                          </button>
                          <button
                            type="button"
                            onClick={() => {
                              setDraftRows((prev) => prev.filter((x) => x.id !== r.id))
                              if (editingRowId === r.id) {
                                setEditingRowId(null)
                                clearProductFields()
                              }
                            }}
                            className="rounded-lg bg-accent-coral/10 px-2.5 py-1 text-xs font-semibold text-accent-coral"
                          >
                            Remove
                          </button>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
            <Pagination page={safeDraftPage} total={draftRows.length} onPageChange={setDraftPage} />

            <button
              type="button"
              onClick={(e) => void savePurchase(e)}
              className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand"
            >
              Save Purchase
            </button>
          </section>
        </div>
      ) : (
        <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
          <Pagination position="top" page={safeListPage} total={filteredPurchases.length} onPageChange={setListPage} />
          <table className="min-w-full text-left text-sm">
            <thead className="border-b border-silver-muted/60 text-text-muted">
              <tr>
                <th className="pb-2 pr-4">Invoice No</th>
                <th className="pb-2 pr-4">Brand</th>
                <th className="pb-2 pr-4">Status</th>
                {tab !== 'confirm' ? <th className="pb-2 pr-4">Remarks</th> : null}
                <th className="pb-2 text-right">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {filteredPurchases.length === 0 ? (
                <tr>
                  <td colSpan={tab === 'confirm' ? 4 : 5} className="py-6 text-center text-text-muted">
                    {tab === 'confirm' ? 'No confirmed purchases yet.' : 'No pending or rejected purchases.'}
                  </td>
                </tr>
              ) : null}
              {pagedPurchases.map((p) => (
                  <tr key={p.id}>
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{p.invoice_no || p.id}</td>
                    <td className="py-2.5 pr-4">{purchaseBrands(p)}</td>
                    <td className="py-2.5 pr-4 text-brand-deep font-semibold capitalize">
                      {statusLabel(p)}
                    </td>
                    {tab !== 'confirm' ? (
                      <td className="py-2.5 pr-4 text-text-muted">
                        {p.rejection_reason ? (
                          <span className="block max-w-xs truncate" title={p.rejection_reason}>
                            {p.rejection_reason}
                          </span>
                        ) : (
                          '—'
                        )}
                      </td>
                    ) : null}
                    <td className="py-2.5 text-right">
                      <button
                        type="button"
                        onClick={() => setViewPurchase(p)}
                        className="rounded-lg bg-brand-primary/10 px-3 py-1 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20"
                      >
                        View
                      </button>
                    </td>
                  </tr>
                ))}
            </tbody>
          </table>
          <Pagination page={safeListPage} total={filteredPurchases.length} onPageChange={setListPage} />
        </section>
      )}

      {viewPurchase ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4">
          <div className="flex h-[82vh] w-[92vw] max-w-6xl flex-col rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4">
            <div className="flex items-center justify-between">
              <div>
                <h2 className="text-lg font-bold text-ink-dark">
                  Purchase List — {viewPurchase.invoice_no || viewPurchase.id}
                </h2>
                <p className="text-xs text-text-muted">
                  Supplier: {viewPurchase.supplier_name || '—'} | Status:{' '}
                  <span className="capitalize font-semibold text-brand-deep">
                    {statusLabel(viewPurchase)}
                  </span>
                  {viewPurchase.rejection_reason ? (
                    <>
                      {' '}| Remarks: <span className="font-medium text-ink-dark">{viewPurchase.rejection_reason}</span>
                    </>
                  ) : null}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setViewPurchase(null)}
                className="rounded-lg px-2 py-1 text-text-muted hover:bg-background-alt"
              >
                ✕
              </button>
            </div>

            <div className="flex-1 overflow-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="border-b border-silver-muted/60 text-text-muted">
                  <tr>
                    <th className="pb-2 pr-3">Supplier</th>
                    <th className="pb-2 pr-3">Invoice No</th>
                    <th className="pb-2 pr-3">Brand</th>
                    <th className="pb-2 pr-3">Product</th>
                    <th className="pb-2 pr-3">Color</th>
                    <th className="pb-2 pr-3">IMEI / SL</th>
                    <th className="pb-2 pr-3">Qty</th>
                    <th className="pb-2 pr-3">Purchase Price</th>
                    <th className="pb-2">MRP</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted/40">
                  {purchaseItems(viewPurchase).length === 0 ? (
                    <tr>
                      <td colSpan={9} className="py-6 text-center text-text-muted">
                        No product items recorded (Expected Qty: {viewPurchase.expected_quantity ?? 0}).
                      </td>
                    </tr>
                  ) : (
                    purchaseItems(viewPurchase).map((item, idx) => (
                      <tr key={idx}>
                        <td className="py-2 pr-3">{item.supplierName || viewPurchase.supplier_name || '—'}</td>
                        <td className="py-2 pr-3">{item.invNo || viewPurchase.invoice_no || '—'}</td>
                        <td className="py-2 pr-3">{item.brand || '—'}</td>
                        <td className="py-2 pr-3 font-medium text-ink-dark">{item.productName || '—'}</td>
                        <td className="py-2 pr-3">{item.color || '—'}</td>
                        <td className="py-2 pr-3">{item.imei || '—'}</td>
                        <td className="py-2 pr-3">{item.qty ?? 1}</td>
                        <td className="py-2 pr-3">{item.cost ?? '0'}</td>
                        <td className="py-2">{item.sale ?? '0'}</td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>

            <div className="flex justify-end">
              <button
                type="button"
                onClick={() => setViewPurchase(null)}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand"
              >
                Close
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  )
}
