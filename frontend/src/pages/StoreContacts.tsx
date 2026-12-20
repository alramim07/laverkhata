import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId } from '../api/client'

interface ContactItem {
  id: string
  prefix?: string
  name: string
  mobile: string
  alternate_number?: string
  brands?: string[]
  purchases_count?: number
}

export default function StoreContacts() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const isManager = localStorage.getItem('laverkhata.role') === 'manager'
  const [storeId, setStoreId] = useState('')
  const [tab, setTab] = useState<'add' | 'suppliers' | 'customers'>('add')
  const [contactType, setContactType] = useState<'supplier' | 'customer'>('customer')

  const [prefix, setPrefix] = useState('')
  const [name, setName] = useState('')
  const [mobile, setMobile] = useState('')
  const [altNumber, setAltNumber] = useState('')
  const [selectedBrands, setSelectedBrands] = useState<string[]>([])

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

  useEffect(() => {
    void (async () => {
      try {
        const targetId = await resolveStoreId(storeSlug)
        if (!targetId) return
        setStoreId(targetId)
        const [sup, cus, br] = await Promise.all([
          isManager ? Promise.resolve([]) : api<{ data?: ContactItem[] } | ContactItem[]>(`/api/v1/suppliers?store_id=${targetId}`).catch(() => []),
          api<{ data?: ContactItem[] } | ContactItem[]>(`/api/v1/customers?store_id=${targetId}`).catch(() => []),
          isManager ? Promise.resolve([]) : api<{ data?: Array<{ id: string; name: string }> } | Array<{ id: string; name: string }>>(`/api/v1/brands?store_id=${targetId}`).catch(() => []),
        ])
        setSuppliers(Array.isArray(sup) ? sup : (sup.data ?? []))
        setCustomers(Array.isArray(cus) ? cus : (cus.data ?? []))
        setBrands(Array.isArray(br) ? br : (br.data ?? []))
      } catch {
        // ignore
      }
    })()
  }, [storeSlug])

  function handleMobileChange(val: string) {
    setMobile(val)
    if (contactType === 'customer') {
      const found = customers.find((c) => c.mobile === val.trim())
      if (found) {
        setName(found.name)
        setPrefix(found.prefix ?? '')
      }
    }
  }

  const total = Math.max(0, qty * price * (1 - discountPct / 100)).toFixed(2)

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    if (!storeId || !name.trim() || !mobile.trim()) {
      setToast('Name and Mobile are required.')
      return
    }
    const endpoint = contactType === 'supplier' ? '/api/v1/suppliers' : '/api/v1/customers'
    try {
      await api(endpoint, {
        method: 'POST',
        body: JSON.stringify({
          store_id: storeId,
          prefix: prefix.trim() || undefined,
          name: name.trim(),
          mobile: mobile.trim(),
          alternate_number: altNumber.trim() || undefined,
          brands: contactType === 'supplier' ? selectedBrands : undefined,
        }),
      })
      setToast(`${contactType === 'supplier' ? 'Supplier' : 'Customer'} saved.`)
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
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">2. Contacts</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Suppliers & Customers</h1>
      </div>

      {toast ? (
        <div className="fixed top-20 right-6 z-50 rounded-2xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-3 text-sm font-medium text-white shadow-brand">
          {toast}
        </div>
      ) : null}

      <div className="flex flex-wrap gap-2">
        {(['add', ...(isManager ? [] : (['suppliers'] as const)), 'customers'] as const).map((t) => (
          <button
            key={t}
            type="button"
            onClick={() => setTab(t)}
            className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
              tab === t
                ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
                : 'border border-white/80 bg-white/70 text-ink-dark hover:bg-white'
            }`}
          >
            {t === 'add' ? '2.1 Add Contact' : t === 'suppliers' ? '2.2 Supplier List' : '2.3 Customer List'}
          </button>
        ))}
      </div>

      {tab === 'add' ? (
        <form
          onSubmit={(e) => void handleSubmit(e)}
          className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-5"
        >
          <div className="grid gap-4 sm:grid-cols-3">
            <div>
              <label className="block text-xs font-medium text-text-muted mb-1">Contact Type *</label>
              <select
                value={contactType}
                onChange={(e) => setContactType(e.target.value as 'supplier' | 'customer')}
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              >
                <option value="customer">Customer</option>
                {!isManager ? <option value="supplier">Supplier</option> : null}
              </select>
            </div>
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
              <label className="block text-xs font-medium text-text-muted mb-1">Name *</label>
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
            {contactType === 'supplier' ? (
              <div>
                <label className="block text-xs font-medium text-text-muted mb-1">Alternate Number</label>
                <input
                  type="text"
                  value={altNumber}
                  onChange={(e) => setAltNumber(e.target.value)}
                  className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
                />
              </div>
            ) : null}
          </div>

          {contactType === 'supplier' && brands.length > 0 ? (
            <div>
              <label className="block text-xs font-medium text-text-muted mb-2">Brands</label>
              <div className="flex flex-wrap gap-3">
                {brands.map((b) => (
                  <label key={b.id} className="inline-flex items-center gap-2 text-sm text-ink-dark">
                    <input
                      type="checkbox"
                      checked={selectedBrands.includes(b.id)}
                      onChange={(e) =>
                        setSelectedBrands((prev) =>
                          e.target.checked ? [...prev, b.id] : prev.filter((id) => id !== b.id),
                        )
                      }
                    />
                    {b.name}
                  </label>
                ))}
              </div>
            </div>
          ) : null}

          {contactType === 'customer' ? (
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
            Save Contact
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
                  <th className="pb-2">Details</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {(tab === 'suppliers' ? suppliers : customers).map((c) => (
                  <tr key={c.id}>
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{c.name}</td>
                    <td className="py-2.5 pr-4 text-text-muted">{c.mobile}</td>
                    <td className="py-2.5 text-text-muted">{c.alternate_number || '—'}</td>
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
