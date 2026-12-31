import { useEffect, useRef, useState } from 'react'
import { flushSync } from 'react-dom'
import { useParams, useSearchParams } from 'react-router-dom'
import { api, resolveStoreId } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import InvoicePaper, { type InvoicePaperData } from '../components/InvoicePaper'
import Pagination from '../components/Pagination'
import {
  DuePaymentModal,
  dueAmountFromRecord,
  remainingDueFromResponse,
  type DuePaymentPayload,
  type DuePaymentResponse,
} from '../components/PaymentAccounts'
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
  opening_due?: string | number
  total_due?: string | number
  invoices?: Array<{ id: string; invoice_number?: string | null; invoice_no?: string | null }>
  invoices_count?: number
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
  const [customerSearch, setCustomerSearch] = useState('')
  const [debouncedCustomerSearch, setDebouncedCustomerSearch] = useState('')
  const [customerTotal, setCustomerTotal] = useState(0)
  const [customerLastPage, setCustomerLastPage] = useState(1)
  const [customersLoading, setCustomersLoading] = useState(false)
  const [printing, setPrinting] = useState(false)
  const [page, setPage] = useState(1)
  const PAGE_SIZE = 25
  useEffect(() => { setPage(1) }, [tab])
  const [brands, setBrands] = useState<Array<{ id: string; name: string }>>([])
  const [brandsError, setBrandsError] = useState<string | null>(null)
  const [toast, setToast] = useState<string | null>(null)
  const [printInvoiceData, setPrintInvoiceData] = useState<InvoicePaperData | null>(null)
  const [openingInvoiceId, setOpeningInvoiceId] = useState<string | null>(null)
  // Due payment modal: customer due collection (owner + manager, own
  // store) and supplier payment (owner only, enforced below + backend).
  const [payTarget, setPayTarget] = useState<{
    kind: 'customer' | 'supplier'
    contact: ContactItem
  } | null>(null)
  const [customerRefreshKey, setCustomerRefreshKey] = useState(0)

  useEscapeClose(brandDropdownOpen, () => setBrandDropdownOpen(false))
  useEscapeClose(payTarget !== null, () => setPayTarget(null))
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
    // Brands are owner-wide shared: load them unscoped, independent of
    // store resolution, and surface failures instead of hiding the field.
    void (async () => {
      try {
        const br = await api<
          { data?: Array<{ id: string; name: string }> } | Array<{ id: string; name: string }>
        >('/api/v1/brands')
        const list = Array.isArray(br) ? br : (br.data ?? [])
        setBrands(
          list
            .filter((b) => (b.name ?? '').trim() !== '')
            .map((b) => ({ id: String(b.id), name: b.name.trim() }))
            .sort((a, b) => a.name.localeCompare(b.name)),
        )
        setBrandsError(null)
      } catch (err) {
        setBrandsError(
          err instanceof Error ? `Could not load brands: ${err.message}` : 'Could not load brands.',
        )
      }
    })()
    void (async () => {
      try {
        const targetId = await resolveStoreId(storeSlug)
        if (!targetId) return
        setStoreId(targetId)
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

  // Debounce customer search so typing does not fire a request per key.
  useEffect(() => {
    const timer = window.setTimeout(() => setDebouncedCustomerSearch(customerSearch), 300)
    return () => window.clearTimeout(timer)
  }, [customerSearch])

  // Server-side customer pagination: one page plus meta totals for the
  // current search. Previous rows stay visible while loading.
  const customerFetchSeq = useRef(0)
  useEffect(() => {
    if (tab !== 'customers' || !storeId) return
    const seq = ++customerFetchSeq.current
    void (async () => {
      try {
        setCustomersLoading(true)
        const params = new URLSearchParams({
          store_id: storeId,
          page: String(page),
          per_page: String(PAGE_SIZE),
        })
        if (debouncedCustomerSearch.trim()) params.set('search', debouncedCustomerSearch.trim())
        const res = await api<{
          data?: ContactItem[]
          meta?: { total?: number; last_page?: number }
        }>(`/api/v1/customers?${params.toString()}`)
        if (customerFetchSeq.current !== seq) return
        setCustomers(res.data ?? [])
        setCustomerTotal(res.meta?.total ?? (res.data ?? []).length)
        setCustomerLastPage(res.meta?.last_page ?? 1)
      } catch (err) {
        if (customerFetchSeq.current !== seq) return
        setToast(err instanceof Error ? err.message : 'Failed to load customers.')
      } finally {
        if (customerFetchSeq.current === seq) setCustomersLoading(false)
      }
    })()
    // PAGE_SIZE is a constant for this screen.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tab, storeId, page, debouncedCustomerSearch, customerRefreshKey])

  // Step back to the last real page if rows were removed elsewhere.
  useEffect(() => {
    if (
      tab === 'customers' && !customersLoading && customerTotal > 0 &&
      customers.length === 0 && page > customerLastPage
    ) {
      setPage(customerLastPage)
    }
  }, [tab, customersLoading, customerTotal, customers.length, page, customerLastPage])

  function switchTab(t: 'add' | 'suppliers' | 'customers') {
    setTab(t)
    setSearchParams({ tab: t })
  }

  // Live due only; null when the backend sends no live-due field
  // (supplier list sends opening_due only, which is not current due).
  function contactDue(contact: ContactItem): number | null {
    return dueAmountFromRecord(contact)
  }

  async function handleDuePayment(payload: DuePaymentPayload) {
    if (!payTarget) return
    const { kind, contact } = payTarget
    if (kind === 'customer') {
      if (!storeId) throw new Error('Store is still loading. Please try again.')
      const res = await api<DuePaymentResponse>(`/api/v1/customers/${contact.id}/due-payment`, {
        method: 'POST',
        body: JSON.stringify({ ...payload, store_id: storeId }),
      })
      const remaining = remainingDueFromResponse(res)
      setPayTarget(null)
      setToast(
        `Due payment of ${payload.amount.toFixed(2)} received from ${contact.name}.` +
          (remaining !== null ? ` Remaining due: ${remaining.toFixed(2)}.` : ''),
      )
      // Refetch the customer page so the due amount updates in place.
      setCustomerRefreshKey((key) => key + 1)
    } else {
      const res = await api<DuePaymentResponse>(`/api/v1/suppliers/${contact.id}/payment`, {
        method: 'POST',
        body: JSON.stringify(payload),
      })
      const remaining = remainingDueFromResponse(res)
      setPayTarget(null)
      setToast(
        `Payment of ${payload.amount.toFixed(2)} sent to supplier ${contact.name}.` +
          (remaining !== null ? ` Remaining due: ${remaining.toFixed(2)}.` : ''),
      )
      await loadSuppliers()
    }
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

  const listTotal = tab === 'suppliers' ? suppliers.length : customerTotal
  const totalPages = tab === 'suppliers'
    ? Math.max(1, Math.ceil(suppliers.length / PAGE_SIZE))
    : customerLastPage
  const safePage = Math.min(page, totalPages)
  // Suppliers still page client-side; customers arrive as one server page.
  const pagedRows = tab === 'suppliers'
    ? suppliers.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)
    : customers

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

  async function printAll() {
    const esc = (v: unknown) => String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;')
    const isCust = tab === 'customers'
    const head = isCust
      ? '<th>Name</th><th>Mobile</th><th>Invoice</th><th>Product Name/Model</th><th>Quantity</th><th>Total Amount</th><th>Due Amount</th>'
      : '<th>Name</th><th>Mobile</th><th>Address</th>'
    const invoiceNumbers = (c: ContactItem) =>
      (c.invoices ?? []).map((inv) => inv.invoice_number || inv.invoice_no || inv.id).join(', ') || '—'
    const buildHtml = (rows: ContactItem[]) => {
      const body = rows.map((c) => isCust
        ? `<tr><td>${esc(c.name)}</td><td>${esc(c.mobile)}</td><td>${esc(invoiceNumbers(c))}</td><td>${esc(c.product_name || '—')}</td><td>${esc(c.quantity ?? c.purchases_count ?? 0)}</td><td>${esc(c.total_amount ?? '0.00')}</td><td>${dueAmountFromRecord(c)?.toFixed(2) ?? ''}</td></tr>`
        : `<tr><td>${esc(c.name)}</td><td>${esc(c.mobile)}</td><td>${esc(c.address || c.alternate_number || '—')}</td></tr>`).join('')
      return `<html><head><title>${isCust ? 'Customer List' : 'Supplier List'}</title><style>body{font-family:Arial,sans-serif;padding:24px}table{width:100%;border-collapse:collapse;font-size:13px}th,td{border-bottom:1px solid #ddd;padding:8px;text-align:left}</style></head><body><h2>${isCust ? 'Customer List' : 'Supplier List'}</h2><table><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table></body></html>`
    }
    // Open synchronously in the click handler so popup blockers allow
    // it, then fill it once the export rows arrive.
    const w = window.open('', '_blank', `left=0,top=0,width=${window.screen.availWidth},height=${window.screen.availHeight}`)
    if (!isCust) {
      if (!w) { window.print(); return }
      w.document.write(buildHtml(suppliers))
      w.document.close(); w.focus(); setTimeout(() => { w.print() }, 300)
      return
    }
    if (!storeId) {
      setToast('Store is still loading. Please try again.')
      if (w && !w.closed) w.close()
      return
    }
    if (w) {
      w.document.write('<html><body style="font-family:Arial,sans-serif;padding:24px">Loading customer list…</body></html>')
      w.document.close()
    }
    try {
      setPrinting(true)
      // Print/PDF covers every filtered customer, not just this page.
      const params = new URLSearchParams({ store_id: storeId, all: '1' })
      if (customerSearch.trim()) params.set('search', customerSearch.trim())
      const res = await api<{ data?: ContactItem[] }>(`/api/v1/customers?${params.toString()}`)
      const rows = res.data ?? []
      if (!w) { window.print(); return }
      w.document.open()
      w.document.write(buildHtml(rows))
      w.document.close(); w.focus(); setTimeout(() => { w.print() }, 300)
    } catch (err) {
      const message = err instanceof Error ? err.message : 'Could not load customer list for printing.'
      setToast(message)
      if (w && !w.closed) {
        w.document.open()
        w.document.write(`<html><body style="font-family:Arial,sans-serif;padding:24px">${esc(message)}</body></html>`)
        w.document.close()
      }
    } finally {
      setPrinting(false)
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

            <div className="relative" ref={brandDropdownRef}>
                <label className="block text-xs font-medium text-text-muted mb-1">Brands</label>
                {brandsError ? (
                  <p className="mb-1 text-xs font-semibold text-accent-coral" role="alert">
                    {brandsError}
                  </p>
                ) : null}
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
                      {brands.length === 0 ? (
                        <p className="px-2 py-1.5 text-sm text-text-muted">
                          No brands yet. Add a brand from the Brands page.
                        </p>
                      ) : null}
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
              onClick={() => void printAll()}
              disabled={printing}
              className="rounded-lg border border-white/80 bg-white/80 px-3 py-1.5 text-xs font-semibold text-brand-deep disabled:opacity-50"
            >
              {printing ? 'Preparing…' : 'Print / PDF'}
            </button>
          </div>
          {tab === 'customers' ? (
            <div className="mb-4 flex flex-wrap items-center gap-3">
              <input
                type="search"
                value={customerSearch}
                onChange={(e) => { setCustomerSearch(e.target.value); setPage(1) }}
                placeholder="Search by name, mobile or invoice number..."
                aria-label="Search customers"
                className="w-full max-w-md rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
              />
              {customersLoading && customers.length > 0 ? (
                <span className="text-xs font-medium text-text-muted">Updating…</span>
              ) : null}
            </div>
          ) : null}
          <Pagination position="top" page={safePage} total={listTotal} pageSize={PAGE_SIZE} onPageChange={setPage} />
          <div className={`overflow-x-auto ${tab === 'customers' && customersLoading ? 'opacity-60' : ''}`} aria-busy={tab === 'customers' && customersLoading}>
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
                      <th className="pb-2 pr-4">Due Amount</th>
                      <th className="pb-2">Action</th>
                    </>
                  ) : (
                    <>
                      <th className="pb-2 pr-4">Address</th>
                      {!isManager ? <th className="pb-2 pr-4">Due Amount</th> : null}
                      {!isManager ? <th className="pb-2">Action</th> : null}
                    </>
                  )}
                </tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {pagedRows.length === 0 ? (
                  <tr>
                    <td colSpan={tab === 'customers' ? 8 : isManager ? 3 : 5} className="py-6 text-center text-text-muted">
                      {tab === 'customers' && customersLoading
                        ? 'Loading customers…'
                        : tab === 'suppliers' ? 'No suppliers found.' : 'No customers found.'}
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
                              {(c.invoices_count ?? 0) > (c.invoices ?? []).length ? (
                                <span className="text-xs text-text-muted">
                                  +{(c.invoices_count ?? 0) - (c.invoices ?? []).length} more
                                </span>
                              ) : null}
                            </span>
                          )}
                        </td>
                        <td className="py-2.5 pr-4 text-text-muted">{c.product_name || '—'}</td>
                        <td className="py-2.5 pr-4 text-text-muted">{c.quantity ?? c.purchases_count ?? 0}</td>
                        <td className="py-2.5 pr-4 font-medium text-ink-dark">{c.total_amount ?? '0.00'}</td>
                        <td
                          className={`py-2.5 pr-4 font-bold ${
                            (contactDue(c) ?? 0) > 0 ? 'text-accent-coral' : 'text-text-muted'
                          }`}
                        >
                          {contactDue(c)?.toFixed(2) ?? '—'}
                        </td>
                        <td className="py-2.5">
                          {(contactDue(c) ?? 0) > 0 ? (
                            <button
                              type="button"
                              onClick={() => setPayTarget({ kind: 'customer', contact: c })}
                              className="rounded-lg bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-3 py-1.5 text-xs font-semibold text-white shadow-brand"
                            >
                              Collect Due
                            </button>
                          ) : (
                            <span className="text-xs text-text-muted">No due</span>
                          )}
                        </td>
                      </>
                    ) : (
                      <>
                        <td className="py-2.5 pr-4 text-text-muted">{c.address || c.alternate_number || '—'}</td>
                        {!isManager ? (
                          <td
                            className={`py-2.5 pr-4 font-bold ${
                              (contactDue(c) ?? 0) > 0 ? 'text-accent-coral' : 'text-text-muted'
                            }`}
                          >
                            {contactDue(c)?.toFixed(2) ?? '—'}
                          </td>
                        ) : null}
                        {!isManager ? (
                          <td className="py-2.5">
                            <button
                              type="button"
                              onClick={() => setPayTarget({ kind: 'supplier', contact: c })}
                              className="rounded-lg bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-3 py-1.5 text-xs font-semibold text-white shadow-brand"
                            >
                              Pay Supplier
                            </button>
                          </td>
                        ) : null}
                      </>
                    )}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pagination page={safePage} total={listTotal} pageSize={PAGE_SIZE} onPageChange={setPage} />
        </section>
      )}

      {payTarget ? (
        <DuePaymentModal
          title={payTarget.kind === 'customer' ? 'Collect Customer Due' : 'Pay Supplier'}
          subtitle={
            payTarget.kind === 'customer'
              ? `Receive a due payment from ${payTarget.contact.name} (${payTarget.contact.mobile}). A journal entry is posted automatically.`
              : `Pay ${payTarget.contact.name} (${payTarget.contact.mobile}) against supplier due. A journal entry is posted automatically.`
          }
          dueAmount={contactDue(payTarget.contact)}
          storeId={storeId}
          submitLabel={payTarget.kind === 'customer' ? 'Receive Payment' : 'Pay Supplier'}
          onClose={() => setPayTarget(null)}
          onSubmit={handleDuePayment}
        />
      ) : null}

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
