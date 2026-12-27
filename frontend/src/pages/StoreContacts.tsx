import { useEffect, useRef, useState } from 'react'
import { flushSync } from 'react-dom'
import { useParams, useSearchParams } from 'react-router-dom'
import { api, resolveStoreId } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import InvoicePaper, { type InvoicePaperData } from '../components/InvoicePaper'
import {
  openInvoicePrintWindow,
  printInvoicePaper,
  writeInvoicePrintMessage,
} from '../components/printInvoice'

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
  invoices?: Array<{ id: string; invoice_number?: string | null; invoice_no?: string | null }>
}

// Invoice show response, same shape StoreInvoices maps into InvoicePaper.
interface InvoicePreview {
  invoice_number?: string
  invoice_no?: string
  customer_name?: string | null
  customer_number?: string | null
  customer_address?: string | null
  discount_amount?: string | number
  warranty_months?: string | number
  created_at?: string
  store_retail_address?: string | null
  store_email?: string | null
  store_phone?: string | null
  store?: {
    name?: string
    retail_address?: string | null
    email?: string | null
    phone?: string | null
  } | null
  customer?: { name?: string; mobile?: string | null; address?: string | null } | null
  items?: Array<{
    product_name?: string
    variant_name?: string | null
    imei?: string | null
    quantity?: number
    unit_price?: string | number
  }>
  payments?: Array<{ method?: string; amount?: string | number }>
}

function readCompanyLogo(): string | null {
  try {
    const raw = localStorage.getItem('laverkhata.settings')
    const parsed = raw ? (JSON.parse(raw) as { logoPreview?: string | null }) : null
    return parsed?.logoPreview || null
  } catch {
    return null
  }
}

// Fallback store contact from locally saved settings, same as StoreInvoices;
// the invoice show response fields take priority when present.
function readLocalStoreContact(): { name?: string; retailAddress: string; email: string; phone: string } {
  const empty = { retailAddress: '', email: '', phone: '' }
  try {
    const raw = localStorage.getItem('laverkhata.settings')
    if (!raw) return empty
    const parsed = JSON.parse(raw) as Record<string, unknown>
    const pick = (...keys: string[]): string => {
      for (const key of keys) {
        const value = parsed[key]
        if (typeof value === 'string' && value.trim()) return value.trim()
      }
      return ''
    }
    return {
      name: pick('storeName', 'store_name', 'companyName', 'company_name') || undefined,
      retailAddress: pick('retailAddress', 'retail_address', 'storeRetailAddress', 'store_retail_address', 'address'),
      email: pick('email', 'storeEmail', 'store_email', 'companyEmail'),
      phone: pick('phone', 'storePhone', 'store_phone', 'mobile', 'contactNumber', 'contact_number'),
    }
  } catch {
    return empty
  }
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
  const [page, setPage] = useState(1)
  const PAGE_SIZE = 25
  useEffect(() => { setPage(1) }, [tab])
  const [brands, setBrands] = useState<Array<{ id: string; name: string }>>([])
  const [toast, setToast] = useState<string | null>(null)
  const [printInvoiceData, setPrintInvoiceData] = useState<InvoicePaperData | null>(null)
  const [openingInvoiceId, setOpeningInvoiceId] = useState<string | null>(null)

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

  const listRows = tab === 'suppliers' ? suppliers : customers
  const totalPages = Math.max(1, Math.ceil(listRows.length / PAGE_SIZE))
  const safePage = Math.min(page, totalPages)
  const pagedRows = listRows.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)
  const pageNumbers = Array.from({ length: totalPages }, (_, i) => i + 1).filter(
    (n) => n === 1 || n === totalPages || Math.abs(n - safePage) <= 2,
  )

  // Open one invoice in a new full-screen window, view only (no print dialog).
  // The window is opened synchronously in the click handler, before the
  // async fetch, so popup blockers allow it; it shows a loading message
  // until the invoice paper is written into it.
  async function openInvoice(invoiceId: string) {
    if (!storeId) {
      setToast('Store is still loading. Please try again.')
      return
    }
    const printWindow = openInvoicePrintWindow()
    if (!printWindow) {
      setToast('Please allow pop-ups to open the invoice.')
    }
    setOpeningInvoiceId(invoiceId)
    try {
      const res = await api<{ data?: InvoicePreview } | InvoicePreview>(
        `/api/v1/invoices/${invoiceId}?store_id=${encodeURIComponent(storeId)}`,
      )
      const preview = (res as { data?: InvoicePreview }).data ?? (res as InvoicePreview)
      const localStore = readLocalStoreContact()
      const storeDisplayName = (storeSlug || 'Store')
        .split('-')
        .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
        .join(' ')
      // Same invoice-to-InvoicePaper mapping as the StoreInvoices preview modal.
      const data: InvoicePaperData = {
        storeName: preview.store?.name || localStore.name || storeDisplayName,
        retailAddress: preview.store_retail_address || preview.store?.retail_address || localStore.retailAddress,
        email: preview.store_email || preview.store?.email || localStore.email,
        phone: preview.store_phone || preview.store?.phone || localStore.phone,
        logoUrl: readCompanyLogo(),
        customerName: preview.customer?.name || preview.customer_name || '',
        customerMobile: preview.customer?.mobile || preview.customer_number || '',
        customerAddress: preview.customer?.address || preview.customer_address || '',
        date: (preview.created_at ? new Date(preview.created_at) : new Date())
          .toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' })
          .replace(/ /g, '-'),
        receiptNo: preview.invoice_number || preview.invoice_no || '',
        salesPerson: storeDisplayName,
        items: (preview.items ?? []).map((item, idx) => ({
          brand: '',
          description: item.product_name || 'Product',
          color: item.variant_name || '',
          imei: item.imei || '',
          qty: item.quantity ?? 1,
          price: Number(item.unit_price) || 0,
          discount: idx === 0 ? Number(preview.discount_amount) || 0 : 0,
        })),
        remarks: '',
        warrantyMonths: Number(preview.warranty_months) || 0,
        payments: (preview.payments ?? []).map((p) => ({
          label: p.method === 'cash' ? 'Cash' : p.method || 'Cash',
          amount: Number(p.amount) || 0,
        })),
      }
      // Render the paper offscreen in this page, then clone it into the
      // already-open full-screen window (flushSync so the DOM exists now).
      flushSync(() => setPrintInvoiceData(data))
      printInvoicePaper('customer-invoice-paper', printWindow, { viewOnly: true })
    } catch (err) {
      const message = err instanceof Error ? err.message : 'Could not load invoice.'
      setToast(message)
      if (printWindow && !printWindow.closed) {
        writeInvoicePrintMessage(printWindow, 'Invoice', message)
      }
    } finally {
      setOpeningInvoiceId(null)
    }
  }

  function printAll() {
    const esc = (v: unknown) => String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;')
    const isCust = tab === 'customers'
    const head = isCust
      ? '<th>Name</th><th>Mobile</th><th>Invoice</th><th>Product Name/Model</th><th>Quantity</th><th>Total Amount</th><th>Due Amount</th>'
      : '<th>Name</th><th>Mobile</th><th>Address</th>'
    const invoiceNumbers = (c: ContactItem) =>
      (c.invoices ?? []).map((inv) => inv.invoice_number || inv.invoice_no || inv.id).join(', ') || '—'
    const body = listRows.map((c) => isCust
      ? `<tr><td>${esc(c.name)}</td><td>${esc(c.mobile)}</td><td>${esc(invoiceNumbers(c))}</td><td>${esc(c.product_name || '—')}</td><td>${esc(c.quantity ?? c.purchases_count ?? 0)}</td><td>${esc(c.total_amount ?? '0.00')}</td><td>${(Number(c.due_amount ?? 0) || 0).toFixed(2)}</td></tr>`
      : `<tr><td>${esc(c.name)}</td><td>${esc(c.mobile)}</td><td>${esc(c.address || c.alternate_number || '—')}</td></tr>`).join('')
    const w = window.open('', '_blank', `left=0,top=0,width=${window.screen.availWidth},height=${window.screen.availHeight}`)
    if (!w) { window.print(); return }
    w.document.write(`<html><head><title>${isCust ? 'Customer List' : 'Supplier List'}</title><style>body{font-family:Arial,sans-serif;padding:24px}table{width:100%;border-collapse:collapse;font-size:13px}th,td{border-bottom:1px solid #ddd;padding:8px;text-align:left}</style></head><body><h2>${isCust ? 'Customer List' : 'Supplier List'}</h2><table><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table></body></html>`)
    w.document.close(); w.focus(); setTimeout(() => { w.print() }, 300)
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
              onClick={printAll}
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
                      <th className="pb-2 pr-4">Invoice</th>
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
                {listRows.length === 0 ? (
                  <tr>
                    <td colSpan={tab === 'customers' ? 7 : 3} className="py-6 text-center text-text-muted">
                      {tab === 'suppliers' ? 'No suppliers found.' : 'No customers found.'}
                    </td>
                  </tr>
                ) : null}
                {pagedRows.map((c) => (
                  <tr key={c.id}>
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{c.name}</td>
                    <td className="py-2.5 pr-4 text-text-muted">{c.mobile}</td>
                    {tab === 'customers' ? (
                      <>
                        <td className="py-2.5 pr-4">
                          {(c.invoices ?? []).length === 0 ? (
                            <span className="text-text-muted">—</span>
                          ) : (
                            <span className="flex max-w-[220px] flex-wrap gap-x-2 gap-y-1">
                              {(c.invoices ?? []).map((inv) => {
                                const number = inv.invoice_number || inv.invoice_no || inv.id
                                return (
                                  <button
                                    key={inv.id}
                                    type="button"
                                    title={`Open invoice ${number}`}
                                    disabled={openingInvoiceId !== null}
                                    onClick={() => void openInvoice(inv.id)}
                                    className="break-all text-left font-medium text-brand-deep underline decoration-brand-primary/40 underline-offset-2 hover:text-brand-primary disabled:opacity-50"
                                  >
                                    {number}
                                  </button>
                                )
                              })}
                            </span>
                          )}
                        </td>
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
          {listRows.length > 0 ? (
            <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
              <p className="text-xs text-text-muted">Showing {(safePage - 1) * PAGE_SIZE + 1}–{Math.min(safePage * PAGE_SIZE, listRows.length)} of {listRows.length}</p>
              {totalPages > 1 ? (
                <div className="flex flex-wrap items-center gap-1.5">
                  <button type="button" disabled={safePage <= 1} onClick={() => setPage(safePage - 1)} className="rounded-lg border border-white/80 bg-white/80 px-3 py-1.5 text-xs font-semibold text-brand-deep disabled:opacity-40">Previous</button>
                  {pageNumbers.map((n, i) => (
                    <span key={n} className="flex items-center gap-1.5">
                      {i > 0 && n - pageNumbers[i - 1] > 1 ? <span className="text-xs text-text-muted">…</span> : null}
                      <button type="button" onClick={() => setPage(n)} className={`rounded-lg px-3 py-1.5 text-xs font-semibold ${n === safePage ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white' : 'border border-white/80 bg-white/80 text-brand-deep'}`}>{n}</button>
                    </span>
                  ))}
                  <button type="button" disabled={safePage >= totalPages} onClick={() => setPage(safePage + 1)} className="rounded-lg border border-white/80 bg-white/80 px-3 py-1.5 text-xs font-semibold text-brand-deep disabled:opacity-40">Next</button>
                </div>
              ) : null}
            </div>
          ) : null}
        </section>
      )}

      {/* Offscreen invoice paper cloned into the full-screen print window
          when an invoice number in the Customer List is clicked. */}
      {printInvoiceData ? (
        <div
          id="customer-invoice-paper"
          aria-hidden="true"
          style={{
            position: 'fixed',
            left: '-10000px',
            top: 0,
            width: '900px',
            pointerEvents: 'none',
          }}
        >
          <InvoicePaper data={printInvoiceData} />
        </div>
      ) : null}
    </div>
  )
}
