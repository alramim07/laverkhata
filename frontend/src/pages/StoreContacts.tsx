import { useEffect, useRef, useState } from 'react'
import { useParams, useSearchParams } from 'react-router-dom'
import { api, resolveStoreId } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'

interface ContactItem {
  id: string
  prefix?: string
  name: string
  mobile: string
  alternate_number?: string
  address?: string
  brands?: string[]
  purchases_count?: number
  product_name?: string
  quantity?: number
  total_amount?: string | number
  due_amount?: string | number
}

export default function StoreContacts() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [searchParams, setSearchParams] = useSearchParams()
  const isManager = localStorage.getItem('laverkhata.role') === 'manager'
  const [storeId, setStoreId] = useState('')
  const [tab, setTab] = useState<'add' | 'suppliers' | 'customers'>(() => {
    const t = searchParams.get('tab')
    if (t === 'customers' || t === 'suppliers' || t === 'add') return t
    return isManager ? 'customers' : 'add'
  })

  useEffect(() => {
    const t = searchParams.get('tab')
    if (t === 'customers' || t === 'suppliers' || t === 'add') {
      setTab(t)
    }
  }, [searchParams])

  const [prefix, setPrefix] = useState('')
  const [name, setName] = useState('')
  const [mobile, setMobile] = useState('')
  const [altNumber, setAltNumber] = useState('')
  const [selectedBrands, setSelectedBrands] = useState<string[]>([])
  const [brandDropdownOpen, setBrandDropdownOpen] = useState(false)
  const [brandSearch, setBrandSearch] = useState('')
  const brandDropdownRef = useRef<HTMLDivElement>(null)

  useEffect(() => {
    if (!brandDropdownOpen) return
    const onMouseDown = (e: MouseEvent) => {
      if (brandDropdownRef.current && !brandDropdownRef.current.contains(e.target as Node)) {
        setBrandDropdownOpen(false)
      }
    }
    document.addEventListener('mousedown', onMouseDown)
    return () => document.removeEventListener('mousedown', onMouseDown)
  }, [brandDropdownOpen])

  // Customer quick-sale fields
  const [productCode, setProductCode] = useState('')
  const [qty, setQty] = useState(1)
  const [price, setPrice] = useState(0)
  const [manualPrice, setManualPrice] = useState(false)
  const [discountPct, setDiscountPct] = useState(0)
  const [manualDiscount, setManualDiscount] = useState(false)

  const [suppliers, setSuppliers] = useState<ContactItem[]>([])
  const [customers, setCustomers] = useState<ContactItem[]>([])
  const [brands, setBrands] = useState<Array<{ id: string; name: string }>>([])
  const [toast, setToast] = useState<string | null>(null)

  useEscapeClose(brandDropdownOpen, () => setBrandDropdownOpen(false))
  useEscapeClose(toast !== null, () => setToast(null))

  async function loadSuppliers() {
    // Suppliers are shared owner-wide: load them without a store id so the
    // list works for managers even if store resolution is still pending.
    try {
      const sup = await api<{ data?: ContactItem[] } | ContactItem[]>('/api/v1/suppliers')
      setSuppliers(Array.isArray(sup) ? sup : (sup.data ?? []))
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Failed to load suppliers.')
    }
  }

  useEffect(() => {
    void loadSuppliers()
    void (async () => {
      try {
        const targetId = await resolveStoreId(storeSlug)
        if (!targetId) return
        setStoreId(targetId)
        const [cus, br] = await Promise.all([
          api<{ data?: ContactItem[] } | ContactItem[]>(`/api/v1/customers?store_id=${targetId}`).catch(() => []),
          api<{ data?: Array<{ id: string; name: string }> } | Array<{ id: string; name: string }>>(`/api/v1/brands?store_id=${targetId}`).catch(() => []),
        ])
        setCustomers(Array.isArray(cus) ? cus : (cus.data ?? []))
        setBrands(Array.isArray(br) ? br : (br.data ?? []))
      } catch {
        // ignore
      }
    })()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [storeSlug])

  // Refresh the supplier list whenever the Supplier List tab is opened.
  useEffect(() => {
    if (tab === 'suppliers') void loadSuppliers()
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tab])

  function switchTab(t: 'add' | 'suppliers' | 'customers') {
    setTab(t)
    setSearchParams({ tab: t })
  }

  function handleMobileChange(val: string) {
    setMobile(val)
  }

  const total = Math.max(0, qty * price * (1 - discountPct / 100)).toFixed(2)

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    if ((!storeId && !isManager) || !name.trim() || !mobile.trim()) {
      setToast('Name and Mobile are required.')
      return
    }
    try {
      const response = await api<{ data?: ContactItem } | ContactItem>('/api/v1/suppliers', {
        method: 'POST',
        body: JSON.stringify({
          store_id: storeId || undefined,
          prefix: prefix.trim() || undefined,
          name: name.trim(),
          mobile: mobile.trim(),
          alternate_number: altNumber.trim() || undefined,
          brands: selectedBrands,
        }),
      })
      const created = 'data' in response && response.data ? response.data : (response as ContactItem)
      setSuppliers((prev) => [
        ...prev,
        created?.id
          ? created
          : {
              id: String(Date.now()),
              prefix: prefix.trim(),
              name: name.trim(),
              mobile: mobile.trim(),
              alternate_number: altNumber.trim(),
            },
      ])
      setToast('Supplier saved.')
      setName('')
      setMobile('')
      setAltNumber('')
      setPrefix('')
      setSelectedBrands([])
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Failed to save contact.')
    }
  }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Contacts</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Suppliers & Customers</h1>
      </div>

      {toast ? (
        <div className="fixed top-20 right-6 z-50 rounded-2xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-3 text-sm font-medium text-white shadow-brand">
          {toast}
        </div>
      ) : null}

      {tab !== 'customers' ? (
        <div className="flex flex-wrap gap-2">
          {(['add', 'suppliers'] as const).map((t) => (
            <button
              key={t}
              type="button"
              onClick={() => switchTab(t)}
              className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
                tab === t
                  ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
                  : 'border border-white/80 bg-white/70 text-ink-dark hover:bg-white'
              }`}
            >
              {t === 'add' ? 'Add Supplier' : 'Supplier List'}
            </button>
          ))}
        </div>
      ) : null}

      {tab === 'add' ? (
        <form
          onSubmit={(e) => void handleSubmit(e)}
          className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-5"
        >
          <div className="grid gap-4 sm:grid-cols-3">
            <div>
              <label className="block text-xs font-medium text-text-muted mb-1">Prefix</label>
              <input
                type="text"
                value={prefix}
                onChange={(e) => setPrefix(e.target.value)}
                placeholder="Mr. / Ms."
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-text-muted mb-1">Supplier Name *</label>
              <input
                type="text"
                value={name}
                onChange={(e) => setName(e.target.value)}
                required
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-text-muted mb-1">Mobile *</label>
              <input
                type="text"
                value={mobile}
                onChange={(e) => handleMobileChange(e.target.value)}
                required
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-text-muted mb-1">Alternate Number</label>
              <input
                type="text"
                value={altNumber}
                onChange={(e) => setAltNumber(e.target.value)}
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
            </div>

            {brands.length > 0 ? (
              <div className="relative" ref={brandDropdownRef}>
                <label className="block text-xs font-medium text-text-muted mb-1">Brands</label>
                <button
                  type="button"
                  onClick={() => setBrandDropdownOpen((o) => !o)}
                  className="flex w-full items-center justify-between rounded-xl border border-brand-primary/35 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
                >
                  <span className="truncate">
                    {selectedBrands.length > 0
                      ? brands
                          .filter((b) => selectedBrands.includes(b.id))
                          .map((b) => b.name)
                          .join(', ')
                      : 'Select Brands...'}
                  </span>
                  <span className="ml-2 text-xs text-text-muted">{brandDropdownOpen ? '▴' : '▾'}</span>
                </button>

                {brandDropdownOpen ? (
                  <div className="absolute z-30 mt-1.5 w-full rounded-xl border border-white/80 bg-white/95 backdrop-blur-xl p-2.5 shadow-xl space-y-2">
                    <input
                      type="search"
                      value={brandSearch}
                      onChange={(e) => setBrandSearch(e.target.value)}
                      placeholder="Search brands..."
                      className="w-full rounded-lg border bg-white px-3 py-1.5 text-xs text-ink-dark"
                    />
                    <div className="max-h-40 overflow-y-auto space-y-1">
                      {brands
                        .filter((b) => b.name.toLowerCase().includes(brandSearch.trim().toLowerCase()))
                        .map((b) => (
                          <label
                            key={b.id}
                            className="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-sm text-ink-dark hover:bg-brand-primary/10"
                          >
                            <input
                              type="checkbox"
                              checked={selectedBrands.includes(b.id)}
                              onChange={(e) =>
                                setSelectedBrands((prev) =>
                                  e.target.checked ? [...prev, b.id] : prev.filter((id) => id !== b.id),
                                )
                              }
                            />
                            <span>{b.name}</span>
                          </label>
                        ))}
                    </div>
                  </div>
                ) : null}
              </div>
            ) : null}
          </div>

          {false ? (
            <div className="grid gap-4 sm:grid-cols-4 border-t border-silver-muted/40 pt-4">
              <div>
                <label className="block text-xs font-medium text-text-muted mb-1">Product Code / Barcode</label>
                <input
                  type="text"
                  value={productCode}
                  onChange={(e) => setProductCode(e.target.value)}
                  placeholder="Scan barcode..."
                  className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2 text-sm text-ink-dark"
                />
              </div>
              <div>
                <label className="block text-xs font-medium text-text-muted mb-1">Quantity</label>
                <input
                  type="number"
                  min={1}
                  value={qty}
                  onChange={(e) => setQty(Number(e.target.value))}
                  className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2 text-sm text-ink-dark"
                />
              </div>
              <div>
                <label className="flex items-center gap-2 text-xs font-medium text-text-muted mb-1">
                  <input type="checkbox" checked={manualPrice} onChange={(e) => setManualPrice(e.target.checked)} />
                  Price (Manual)
                </label>
                <input
                  type="number"
                  value={price}
                  readOnly={!manualPrice}
                  onChange={(e) => setPrice(Number(e.target.value))}
                  className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2 text-sm text-ink-dark"
                />
              </div>
              <div>
                <label className="flex items-center gap-2 text-xs font-medium text-text-muted mb-1">
                  <input type="checkbox" checked={manualDiscount} onChange={(e) => setManualDiscount(e.target.checked)} />
                  Discount (%) — Total: {total}
                </label>
                <input
                  type="number"
                  value={discountPct}
                  readOnly={!manualDiscount}
                  onChange={(e) => setDiscountPct(Number(e.target.value))}
                  className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2 text-sm text-ink-dark"
                />
              </div>
            </div>
          ) : null}

          <button
            type="submit"
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand"
          >
            Save Supplier
          </button>
        </form>
      ) : (
        <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
          <div className="flex items-center justify-between mb-4">
            <h2 className="text-lg font-semibold text-ink-dark">
              {tab === 'suppliers' ? 'Supplier List' : 'Customer List'}
            </h2>
            <button
              type="button"
              onClick={() => window.print()}
              className="rounded-lg border border-white/80 bg-white/80 px-3 py-1.5 text-xs font-semibold text-brand-deep"
            >
              Print / PDF
            </button>
          </div>
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="border-b border-silver-muted/60 text-text-muted">
                <tr>
                  <th className="pb-2 pr-4">Name</th>
                  <th className="pb-2 pr-4">Mobile</th>
                  {tab === 'customers' ? (
                    <>
                      <th className="pb-2 pr-4">Product Name/Model</th>
                      <th className="pb-2 pr-4">Quantity</th>
                      <th className="pb-2 pr-4">Total Amount</th>
                      <th className="pb-2">Due Amount</th>
                    </>
                  ) : (
                    <th className="pb-2">Address</th>
                  )}
                </tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {(tab === 'suppliers' ? suppliers : customers).length === 0 ? (
                  <tr>
                    <td colSpan={6} className="py-6 text-center text-text-muted">
                      {tab === 'suppliers' ? 'No suppliers found.' : 'No customers found.'}
                    </td>
                  </tr>
                ) : null}
                {(tab === 'suppliers' ? suppliers : customers).map((c) => (
                  <tr key={c.id}>
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{c.name}</td>
                    <td className="py-2.5 pr-4 text-text-muted">{c.mobile}</td>
                    {tab === 'customers' ? (
                      <>
                        <td className="py-2.5 pr-4 text-text-muted">{c.product_name || '—'}</td>
                        <td className="py-2.5 pr-4 text-text-muted">{c.quantity ?? c.purchases_count ?? 0}</td>
                        <td className="py-2.5 pr-4 font-medium text-ink-dark">{c.total_amount ?? '0.00'}</td>
                        <td
                          className={`py-2.5 font-bold ${
                            Number(c.due_amount ?? 0) > 0 ? 'text-accent-coral' : 'text-text-muted'
                          }`}
                        >
                          {(Number(c.due_amount ?? 0) || 0).toFixed(2)}
                        </td>
                      </>
                    ) : (
                      <td className="py-2.5 text-text-muted">{c.address || c.alternate_number || '—'}</td>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      )}
    </div>
  )
}
