import { useCallback, useEffect, useRef, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId, type OwnerSummary } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import InvoicePaper from '../components/InvoicePaper'
import { printInvoicePaper } from '../components/printInvoice'
import Pagination, { PAGE_SIZE } from '../components/Pagination'

interface InvoiceRow {
  id: string
  invoice_number?: string
  invoice_no?: string
  customer_name?: string | null
  customer_number?: string | null
  status?: string
  net_amount?: string | number
  total_amount?: string | number
  paid_amount?: string | number
  due_amount?: string | number
  created_at?: string
  store_retail_address?: string | null
  store_email?: string | null
  store_phone?: string | null
}

interface InvoicePreview extends InvoiceRow {
  vat_amount?: string | number
  discount_amount?: string | number
  warranty_months?: string | number
  customer_address?: string | null
  store?: {
    name?: string
    slug?: string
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
    net_amount?: string | number
  }>
  payments?: Array<{ method?: string; amount?: string | number; created_at?: string }>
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

interface StoreContactInfo {
  name?: string
  retailAddress: string
  email: string
  phone: string
}

// Fallback store contact from locally saved settings, used when the
// owner summary is unavailable (e.g. a manager session) or a field is empty.
function readLocalStoreContact(): StoreContactInfo {
  const empty: StoreContactInfo = { retailAddress: '', email: '', phone: '' }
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

function money(value: string | number | undefined | null): string {
  const n = Number(value ?? 0)
  return Number.isFinite(n) ? n.toFixed(2) : '0.00'
}

export default function StoreInvoices() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [storeId, setStoreId] = useState('')
  const [tab, setTab] = useState<'create' | 'list'>('create')
  const [invoices, setInvoices] = useState<InvoiceRow[]>([])
  const [preview, setPreview] = useState<InvoicePreview | null>(null)
  const [previewLoading, setPreviewLoading] = useState(false)
  const [currentStore, setCurrentStore] = useState<StoreContactInfo>(() => readLocalStoreContact())

  // Create Invoice
  const [imeiSearch, setImeiSearch] = useState('')
  const [customerNumber, setCustomerNumber] = useState('')
  const [customerName, setCustomerName] = useState('')
  const [customerAddress, setCustomerAddress] = useState('')
  const [paymentOptions, setPaymentOptions] = useState<Array<{ id: string; name: string; type?: string }>>([])
  // Split payment: selected method key -> amount. Cash selected by default.
  const [selectedPayments, setSelectedPayments] = useState<Record<string, string>>({ cash: '' })
  const [remarks, setRemarks] = useState('')
  const [discountPercent, setDiscountPercent] = useState('')
  const [discountAmount, setDiscountAmount] = useState('')
  const [warrantyMonths, setWarrantyMonths] = useState('12')
  const [creating, setCreating] = useState(false)
  const [storeProducts, setStoreProducts] = useState<
    Array<{
      id?: string
      name: string
      imei?: string | null
      serial?: string | null
      sku?: string | null
      brand_name?: string | null
      variant_name?: string | null
      selling_price?: string | number
      sale_price?: string | number
      stock_quantity?: string | number | null
    }>
  >([])
  const [imeiProduct, setImeiProduct] = useState<(typeof storeProducts)[number] | null>(null)
  const [productsLoading, setProductsLoading] = useState(false)
  const [paymentDropdownOpen, setPaymentDropdownOpen] = useState(false)
  const [productSearch, setProductSearch] = useState('')
  const [productDropdownOpen, setProductDropdownOpen] = useState(false)
  const [selectedProduct, setSelectedProduct] = useState<(typeof storeProducts)[number] | null>(null)
  const [productQty, setProductQty] = useState('1')
  const [invoiceSearch, setInvoiceSearch] = useState('')
  const [invoicePage, setInvoicePage] = useState(1)
  const [deleteTarget, setDeleteTarget] = useState<InvoiceRow | null>(null)
  const [deleteRemarks, setDeleteRemarks] = useState('')
  const [returnAction, setReturnAction] = useState<'return_product' | 'add_to_stock'>('return_product')
  const [deleting, setDeleting] = useState(false)
  const [toast, setToast] = useState<string | null>(null)

  useEscapeClose(toast !== null, () => setToast(null))
  useEscapeClose(preview !== null, () => setPreview(null))
  useEscapeClose(paymentDropdownOpen, () => setPaymentDropdownOpen(false))
  useEscapeClose(productDropdownOpen, () => setProductDropdownOpen(false))
  useEscapeClose(deleteTarget !== null, () => setDeleteTarget(null))

  useEffect(() => {
    if (!toast) return
    const timer = window.setTimeout(() => setToast(null), 4500)
    return () => window.clearTimeout(timer)
  }, [toast])

  const loadInvoices = useCallback(async (targetId: string) => {
    const res = await api<{ data?: InvoiceRow[] } | InvoiceRow[]>(
      `/api/v1/invoices?store_id=${encodeURIComponent(targetId)}`,
    ).catch(() => [])
    setInvoices(Array.isArray(res) ? res : (res.data ?? []))
  }, [])

  useEffect(() => {
    void (async () => {
      const targetId = await resolveStoreId(storeSlug)
      if (!targetId) return
      setStoreId(targetId)
      // Current store contact for the live invoice preview. Managers use
      // the store settings endpoint (owner/summary is Super Admin only and
      // must never be called with a manager token); local settings remain
      // the fallback per field.
      const isManager = localStorage.getItem('laverkhata.role') === 'manager'
      if (isManager) {
        const settings = await api<{
          data?: { retail_address?: string | null; email?: string | null; phone?: string | null }
        }>(`/api/v1/settings?store_id=${encodeURIComponent(targetId)}`).catch(() => null)
        if (settings?.data) {
          const local = readLocalStoreContact()
          setCurrentStore({
            name: local.name,
            retailAddress: settings.data.retail_address || local.retailAddress,
            email: settings.data.email || local.email,
            phone: settings.data.phone || local.phone,
          })
        }
      } else {
        const summary = await api<OwnerSummary>('/api/v1/owner/summary').catch(() => null)
        const matchedStore = summary?.store_list?.find(
          (store) => store.slug === storeSlug || store.id === targetId,
        )
        if (matchedStore) {
          const local = readLocalStoreContact()
          setCurrentStore({
            name: matchedStore.name || local.name,
            retailAddress: matchedStore.retail_address || local.retailAddress,
            email: matchedStore.email || local.email,
            phone: matchedStore.phone || local.phone,
          })
        }
      }
      const payRes = await api<
        | { data?: Array<{ id: string; name: string; type?: string }> }
        | Array<{ id: string; name: string; type?: string }>
      >(`/api/v1/payment-accounts?store_id=${targetId}`).catch(() => [])
      setPaymentOptions(Array.isArray(payRes) ? payRes : (payRes.data ?? []))
      // Products are NOT loaded up front any more: the create-invoice
      // search/scan below queries the paginated endpoint with a limit.
      await loadInvoices(targetId)
    })()
  }, [storeSlug, loadInvoices])

  // Product name search: debounced server search, 10 suggestions max.
  const productSearchSeq = useRef(0)
  useEffect(() => {
    const term = productSearch.trim()
    if (!storeId || !term) {
      setStoreProducts([])
      setProductsLoading(false)
      return
    }
    const seq = ++productSearchSeq.current
    setProductsLoading(true)
    const timer = window.setTimeout(() => {
      void (async () => {
        try {
          const params = new URLSearchParams({
            store_id: storeId,
            search: term,
            page: '1',
            per_page: '10',
          })
          const res = await api<{ data?: typeof storeProducts }>(
            `/api/v1/products?${params.toString()}`,
          )
          if (productSearchSeq.current !== seq) return
          setStoreProducts(res.data ?? [])
        } catch {
          if (productSearchSeq.current === seq) setStoreProducts([])
        } finally {
          if (productSearchSeq.current === seq) setProductsLoading(false)
        }
      })()
    }, 250)
    return () => window.clearTimeout(timer)
  }, [storeId, productSearch])

  // IMEI/Serial/SKU scan lookup: server search, then exact match only,
  // so a partial scan never prices or previews the wrong product.
  const imeiSearchSeq = useRef(0)
  useEffect(() => {
    const code = imeiSearch.trim()
    if (!storeId || !code) {
      setImeiProduct(null)
      return
    }
    const seq = ++imeiSearchSeq.current
    const timer = window.setTimeout(() => {
      void (async () => {
        try {
          const params = new URLSearchParams({
            store_id: storeId,
            search: code,
            page: '1',
            // Wider bounded page so substring hits cannot crowd out
            // the exact IMEI/Serial/SKU match found below.
            per_page: '100',
          })
          const res = await api<{ data?: typeof storeProducts }>(
            `/api/v1/products?${params.toString()}`,
          )
          if (imeiSearchSeq.current !== seq) return
          const exact = (res.data ?? []).find(
            (product) => product.imei === code || product.serial === code || product.sku === code,
          )
          setImeiProduct(exact ?? null)
        } catch {
          if (imeiSearchSeq.current === seq) setImeiProduct(null)
        }
      })()
    }, 250)
    return () => window.clearTimeout(timer)
  }, [storeId, imeiSearch])

  async function openPreview(invoice: InvoiceRow) {
    try {
      setPreviewLoading(true)
      const res = await api<{ data?: InvoicePreview } | InvoicePreview>(
        `/api/v1/invoices/${invoice.id}?store_id=${encodeURIComponent(storeId)}`,
      )
      setPreview((res as { data?: InvoicePreview }).data ?? (res as InvoicePreview))
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not load invoice preview.')
    } finally {
      setPreviewLoading(false)
    }
  }

  // A Cash row may come back from payment-accounts; it is the built-in
  // Cash method (with its id), never a second duplicate option.
  const cashPaymentOption = paymentOptions.find(
    (opt) =>
      (opt.type ?? '').trim().toLowerCase() === 'cash' ||
      opt.name.trim().toLowerCase() === 'cash',
  )
  const paymentMethods = [
    {
      key: 'cash',
      label: 'Cash',
      methodName: 'cash',
      paymentAccountId: cashPaymentOption?.id ?? null,
    },
    ...paymentOptions
      .filter((opt) => opt.id !== cashPaymentOption?.id)
      .map((opt) => ({
        key: opt.id,
        label: opt.type ? `${opt.name} (${opt.type})` : opt.name,
        methodName: opt.name,
        paymentAccountId: opt.id as string | null,
      })),
  ]

  function togglePaymentMethod(key: string) {
    setSelectedPayments((prev) => {
      if (key in prev) {
        if (Object.keys(prev).length === 1) return prev // at least one method
        const next = { ...prev }
        delete next[key]
        return next
      }
      return { ...prev, [key]: '' }
    })
  }

  const totalPaid = Object.values(selectedPayments).reduce(
    (sum, amount) => sum + (Number(amount) || 0),
    0,
  )

  const qtyValue = Math.max(Number(productQty) || 1, 1)
  const imeiCode = imeiSearch.trim()
  const matchedProduct = !imeiCode
    ? undefined
    : selectedProduct &&
        (selectedProduct.imei === imeiCode ||
          selectedProduct.serial === imeiCode ||
          selectedProduct.sku === imeiCode)
      ? selectedProduct
      : imeiProduct &&
          (imeiProduct.imei === imeiCode ||
            imeiProduct.serial === imeiCode ||
            imeiProduct.sku === imeiCode)
        ? imeiProduct
        : undefined
  const grossAmount = (() => {
    if (selectedProduct && !selectedProduct.imei && !selectedProduct.serial) {
      return (Number(selectedProduct.selling_price ?? selectedProduct.sale_price ?? 0) || 0) * qtyValue
    }
    return Number(matchedProduct?.selling_price ?? matchedProduct?.sale_price ?? 0) || 0
  })()

  const productSuggestions = productSearch.trim() ? storeProducts.slice(0, 10) : []

  function selectProduct(product: (typeof storeProducts)[number]) {
    setSelectedProduct(product)
    setProductSearch(product.name)
    setProductDropdownOpen(false)
    if (product.imei || product.serial) {
      setImeiSearch(product.imei || product.serial || '')
      setProductQty('1')
    } else {
      setImeiSearch('')
      setProductQty('1')
    }
  }
  const discountValue = Math.min(Number(discountAmount) || 0, grossAmount)
  const netAmount = Math.max(grossAmount - discountValue, 0)
  const changeAmount = Math.max(totalPaid - netAmount, 0)
  const dueAmount = Math.max(netAmount - totalPaid, 0)

  function handleDiscountPercentChange(value: string) {
    setDiscountPercent(value)
    const percent = Number(value) || 0
    setDiscountAmount(grossAmount > 0 && value !== '' ? ((grossAmount * percent) / 100).toFixed(2) : '')
  }

  function handleDiscountAmountChange(value: string) {
    setDiscountAmount(value)
    const amount = Number(value) || 0
    setDiscountPercent(grossAmount > 0 && value !== '' ? ((amount / grossAmount) * 100).toFixed(2) : '')
  }

  async function handleCreateInvoice(e: React.FormEvent, printAfter = false) {
    e.preventDefault()
    if (!storeId || creating) return
    try {
      setCreating(true)
      const res = await api<{
        data?: { id?: string; invoice_number?: string; customer_created?: boolean; customer?: { name?: string } }
      }>('/api/v1/invoices', {
        method: 'POST',
        body: JSON.stringify({
          store_id: storeId,
          customer_name: customerName,
          customer_number: customerNumber,
          customer_address: customerAddress,
          discount: discountValue,
          payments: (() => {
            // Customer may pay extra; excess is Change, so recorded payments cap at net amount.
            let remaining = netAmount > 0 ? netAmount : Number.POSITIVE_INFINITY
            return paymentMethods
              .filter((method) => method.key in selectedPayments)
              .map((method) => {
                const amount = Math.min(Number(selectedPayments[method.key]) || 0, Math.max(remaining, 0))
                remaining -= amount
                return { method: method.methodName, amount, payment_account_id: method.paymentAccountId }
              })
          })(), 
          remarks,
          warranty_months: Math.max(Number(warrantyMonths) || 0, 0),
          items: imeiSearch.trim()
            ? [{ imei: imeiSearch.trim(), qty: 1 }]
            : selectedProduct?.id
              ? [{ product_id: selectedProduct.id, qty: qtyValue }]
              : [],
        }),
      })
      const created = res.data ?? {}
      setToast(
        created.customer_created
          ? `Invoice ${created.invoice_number ?? ''} created. Customer "${created.customer?.name ?? customerName}" added to Customer List.`
          : `Invoice ${created.invoice_number ?? ''} created.`,
      )
      setImeiSearch('')
      setProductSearch('')
      setSelectedProduct(null)
      setStoreProducts([])
      setImeiProduct(null)
      setProductQty('1')
      setSelectedPayments({ cash: '' })
      setDiscountPercent('')
      setDiscountAmount('')
      setWarrantyMonths('12')
      setRemarks('') 
      if (changeAmount > 0) {
        setToast(`Invoice created. Change to return: ${changeAmount.toFixed(2)}`)
      }
      setCustomerNumber('')
      setCustomerName('')
      setCustomerAddress('')
      await loadInvoices(storeId)
      if (printAfter && created.id) {
        await openPreview({ id: created.id })
      }
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not create invoice.')
    } finally {
      setCreating(false)
    }
  }

  async function handleDeleteInvoice() {
    if (!deleteTarget || deleting || !deleteRemarks.trim()) return
    try {
      setDeleting(true)
      await api(`/api/v1/invoices/${deleteTarget.id}?store_id=${encodeURIComponent(storeId)}`, {
        method: 'DELETE',
        body: JSON.stringify({ remarks: deleteRemarks.trim(), return_action: returnAction }),
      })
      setToast(
        returnAction === 'add_to_stock'
          ? `Invoice ${deleteTarget.invoice_number || deleteTarget.invoice_no || ''} deleted. Product added back to stock.`
          : `Invoice ${deleteTarget.invoice_number || deleteTarget.invoice_no || ''} deleted. Product moved to Return Products.`,
      )
      setDeleteTarget(null)
      setDeleteRemarks('')
      setReturnAction('return_product')
      await loadInvoices(storeId)
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not delete invoice.')
    } finally {
      setDeleting(false)
    }
  }

  const filteredInvoices = invoiceSearch.trim()
    ? invoices.filter((inv) => {
        const q = invoiceSearch.trim().toLowerCase()
        return [inv.customer_number, inv.customer_name, inv.invoice_number, inv.invoice_no]
          .filter(Boolean)
          .some((v) => String(v).toLowerCase().includes(q))
      })
    : invoices
  const invoiceTotalPages = Math.max(Math.ceil(filteredInvoices.length / PAGE_SIZE), 1)
  const safeInvoicePage = Math.min(Math.max(1, invoicePage), invoiceTotalPages)
  const pagedInvoices = filteredInvoices.slice(
    (safeInvoicePage - 1) * PAGE_SIZE,
    safeInvoicePage * PAGE_SIZE,
  )

  const storeDisplayName = (storeSlug || 'Store')
    .split('-')
    .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
    .join(' ')

  const livePreviewData = {
    storeName: currentStore.name || storeDisplayName,
    retailAddress: currentStore.retailAddress,
    email: currentStore.email,
    phone: currentStore.phone,
    logoUrl: readCompanyLogo(),
    customerName,
    customerMobile: customerNumber,
    customerAddress,
    date: new Date().toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }).replace(/ /g, '-'),
    receiptNo: '',
    salesPerson: currentStore.name || storeDisplayName,
    items: imeiSearch.trim()
      ? [
          {
            brand: matchedProduct?.brand_name ?? '',
            description: matchedProduct?.name ?? imeiSearch.trim(),
            color: matchedProduct?.variant_name ?? '',
            imei: imeiSearch.trim(),
            qty: 1,
            price: Number(matchedProduct?.selling_price ?? matchedProduct?.sale_price ?? 0) || 0,
            discount: discountValue,
          },
        ]
      : selectedProduct
        ? [
            {
              brand: selectedProduct.brand_name ?? '',
              description: selectedProduct.name,
              color: selectedProduct.variant_name ?? '',
              imei: selectedProduct.serial || selectedProduct.sku || '',
              qty: qtyValue,
              price: Number(selectedProduct.selling_price ?? selectedProduct.sale_price ?? 0) || 0,
              discount: discountValue,
            },
          ]
        : [],
    remarks,
    warrantyMonths: Math.max(Number(warrantyMonths) || 0, 0),
    payments: paymentMethods
      .filter((method) => method.key in selectedPayments)
      .map((method) => ({
        label: method.methodName === 'cash' ? 'Cash' : method.methodName,
        amount: Number(selectedPayments[method.key]) || 0,
      })),
  }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Invoice</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">POS Billing & Invoices</h1>
      </div>

      {toast ? (
        <div className="fixed bottom-6 right-6 z-[70] flex items-center gap-3 rounded-2xl bg-ink-dark px-5 py-3.5 text-sm font-medium text-white shadow-2xl">
          <span>{toast}</span>
          <button type="button" onClick={() => setToast(null)} aria-label="Close" className="text-white/70 hover:text-white">
            ✕
          </button>
        </div>
      ) : null}

      <div className="flex items-center justify-between gap-2">
        <div className="flex gap-2">
        <button
          type="button"
          onClick={() => setTab('create')}
          className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
            tab === 'create'
              ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
              : 'border border-white/80 bg-white/70 text-ink-dark hover:bg-white'
          }`}
        >
          Create Invoice
        </button>
        <button
          type="button"
          onClick={() => {
            setTab('list')
            setInvoicePage(1)
          }}
          className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
            tab === 'list'
              ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
              : 'border border-white/80 bg-white/70 text-ink-dark hover:bg-white'
          }`}
        >
          Invoice List
        </button>
        </div>
        {tab === 'create' ? (
          <button
            type="button"
            onClick={() => printInvoicePaper('live-invoice-paper')}
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-4 py-2 text-sm font-bold text-white shadow-brand"
          >
            🖨 Print Invoice
          </button>
        ) : null}
      </div>

      {tab === 'create' ? (
        <div className="grid items-start gap-6 xl:grid-cols-2">
        <form
          onSubmit={(e) => void handleCreateInvoice(e, false)}
          className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4"
        >
          <div className="relative">
            <label className="mb-1 block text-xs font-bold text-text-muted">Product Name</label>
            <input
              type="text"
              value={productSearch}
              onChange={(e) => {
                setProductSearch(e.target.value)
                setProductDropdownOpen(true)
                if (selectedProduct && e.target.value !== selectedProduct.name) setSelectedProduct(null)
              }}
              onFocus={() => setProductDropdownOpen(true)}
              placeholder="Search product by name, brand, IMEI, Serial or SKU"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
            {productDropdownOpen && productSearch.trim() && (productsLoading || productSuggestions.length === 0) ? (
              <div className="absolute left-0 right-0 top-full z-20 mt-1 rounded-2xl border border-white/80 bg-white px-4 py-3 text-sm text-text-muted shadow-2xl">
                {productsLoading ? 'Searching products…' : 'No products match your search.'}
              </div>
            ) : null}
            {productDropdownOpen && productSuggestions.length > 0 ? (
              <>
                <div className="fixed inset-0 z-10" onClick={() => setProductDropdownOpen(false)} />
                <div className="absolute left-0 right-0 top-full z-20 mt-1 max-h-72 overflow-y-auto rounded-2xl border border-white/80 bg-white shadow-2xl">
                  {productSuggestions.map((product, idx) => {
                    const stock = Number(product.stock_quantity ?? 0) || 0
                    const out = stock <= 0
                    return (
                      <button
                        key={`${product.id ?? product.name}-${product.imei ?? idx}`}
                        type="button"
                        disabled={out}
                        onClick={() => selectProduct(product)}
                        className={`flex w-full items-center justify-between gap-3 px-4 py-2.5 text-left text-sm ${out ? 'cursor-not-allowed opacity-50' : 'hover:bg-brand-primary/5'}`}
                      >
                        <span>
                          <span className="font-bold text-ink-dark">{product.name}</span>
                          <span className="block text-xs text-text-muted">
                            {[product.brand_name, product.imei || product.serial || product.sku].filter(Boolean).join(' · ') || '—'}
                          </span>
                        </span>
                        <span className="text-right">
                          <span className="font-bold text-ink-dark">{money(product.selling_price ?? product.sale_price)}</span>
                          <span className={`block text-xs font-bold ${out ? 'text-accent-coral' : 'text-text-muted'}`}>
                            {out ? 'Out of stock' : `Stock: ${stock}`}
                          </span>
                        </span>
                      </button>
                    )
                  })}
                </div>
              </>
            ) : null}
            {selectedProduct && !selectedProduct.imei && !selectedProduct.serial ? (
              <label className="mt-3 block max-w-[180px]">
                <span className="mb-1 block text-xs font-bold text-text-muted">Quantity</span>
                <input
                  type="number"
                  min="1"
                  max={Number(selectedProduct.stock_quantity ?? 0) || undefined}
                  value={productQty}
                  onChange={(e) => setProductQty(e.target.value)}
                  className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
                />
              </label>
            ) : null}
          </div>
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <label className="block">
              <span className="mb-1 block text-xs font-bold text-text-muted">IMEI / Serial No</span>
              <input
                type="text"
                value={imeiSearch}
                onChange={(e) => {
                  setImeiSearch(e.target.value)
                  if (
                    selectedProduct &&
                    selectedProduct.imei !== e.target.value.trim() &&
                    selectedProduct.serial !== e.target.value.trim()
                  )
                    setSelectedProduct(null)
                }}
                placeholder="Scan IMEI or Serial (SL) code"
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
              />
            </label>
            <input
              type="text"
              value={customerNumber}
              onChange={(e) => setCustomerNumber(e.target.value)}
              placeholder="Customer Number"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <input
              type="text"
              value={customerName}
              onChange={(e) => setCustomerName(e.target.value)}
              placeholder="Customer Name"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <input
              type="text"
              value={customerAddress}
              onChange={(e) => setCustomerAddress(e.target.value)}
              placeholder="Customer Address"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <input
              type="text"
              value={remarks}
              onChange={(e) => setRemarks(e.target.value)}
              placeholder="Remarks"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <label className="block">
              <span className="mb-1 block text-xs font-bold text-text-muted">Warranty Time (Months)</span>
              <input
                type="number"
                min="0"
                step="1"
                value={warrantyMonths}
                onChange={(e) => setWarrantyMonths(e.target.value)}
                placeholder="Warranty Time (Months)"
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
              />
            </label>
          </div>
          <div className="rounded-2xl border border-white/80 bg-white/50 p-4 space-y-3">
            <p className="text-sm font-bold text-ink-dark">
              Payment Method <span className="font-medium text-text-muted">(select one or more — you can split it, e.g. half Cash, half bKash)</span>
            </p>
            <div className="relative max-w-md">
              <button
                type="button"
                onClick={() => setPaymentDropdownOpen((open) => !open)}
                className="flex w-full items-center justify-between rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-bold text-ink-dark hover:bg-white"
              >
                <span className="min-w-0 truncate">
                  {paymentMethods
                    .filter((method) => method.key in selectedPayments)
                    .map((method) => method.label)
                    .join(', ') || 'Select Payment Method'}
                </span>
                <svg className={`h-5 w-5 shrink-0 transition-transform ${paymentDropdownOpen ? 'rotate-180' : ''}`} viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                  <path fillRule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clipRule="evenodd" />
                </svg>
              </button>
              {paymentDropdownOpen ? (
                <>
                  <div className="fixed inset-0 z-10" onClick={() => setPaymentDropdownOpen(false)} />
                  <div className="absolute left-0 right-0 top-full z-20 mt-1 rounded-2xl border border-white/80 bg-white p-2 shadow-2xl">
                    {paymentMethods.map((method) => {
                      const selected = method.key in selectedPayments
                      const onlyOne = selected && Object.keys(selectedPayments).length === 1
                      return (
                        <label
                          key={method.key}
                          className={`flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-bold text-ink-dark ${onlyOne ? 'opacity-60' : 'cursor-pointer hover:bg-brand-primary/5'}`}
                        >
                          <input
                            type="checkbox"
                            checked={selected}
                            disabled={onlyOne}
                            onChange={() => togglePaymentMethod(method.key)}
                            className="h-4 w-4 accent-[#1689D8]"
                          />
                          {method.label}
                        </label>
                      )
                    })}
                  </div>
                </>
              ) : null}
            </div>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {paymentMethods
                .filter((method) => method.key in selectedPayments)
                .map((method) => (
                  <label key={method.key} className="block min-w-0">
                    <span
                      className="mb-1 block truncate text-xs font-bold text-text-muted"
                      title={`Payment Amount for ${method.label}`}
                    >
                      Payment Amount for {method.label}
                    </span>
                    <input
                      type="number"
                      min="0"
                      value={selectedPayments[method.key]}
                      onChange={(e) =>
                        setSelectedPayments((prev) => ({ ...prev, [method.key]: e.target.value }))
                      }
                      placeholder="Payment Amount"
                      className="w-full min-w-0 rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
                    />
                  </label>
                ))}
            </div>
          </div>

          <div className="rounded-2xl border border-white/80 bg-white/50 p-4 space-y-3">
            <div className="grid gap-3 sm:grid-cols-2">
              <label className="block">
                <span className="mb-1 block text-xs font-bold text-text-muted">Discount Percentage (%)</span>
                <input
                  type="number"
                  min="0"
                  max="100"
                  step="0.01"
                  value={discountPercent}
                  onChange={(e) => handleDiscountPercentChange(e.target.value)}
                  placeholder="Discount Percentage"
                  className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
                />
              </label>
              <label className="block">
                <span className="mb-1 block text-xs font-bold text-text-muted">Discount Amount</span>
                <input
                  type="number"
                  min="0"
                  step="0.01"
                  value={discountAmount}
                  onChange={(e) => handleDiscountAmountChange(e.target.value)}
                  placeholder="Discount Amount"
                  className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
                />
              </label>
            </div>
            <div className="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
              <div className="rounded-xl bg-white/80 px-3 py-2.5">
                <p className="text-xs font-bold text-text-muted">Net Amount</p>
                <p className="text-base font-bold text-ink-dark">{netAmount.toFixed(2)}</p>
              </div>
              <div className="rounded-xl bg-white/80 px-3 py-2.5">
                <p className="text-xs font-bold text-text-muted">Customer Paid</p>
                <p className="text-base font-bold text-ink-dark">{totalPaid.toFixed(2)}</p>
              </div>
              <div className="rounded-xl bg-white/80 px-3 py-2.5">
                <p className="text-xs font-bold text-text-muted">Change</p>
                <p className="text-base font-bold text-brand-deep">{changeAmount.toFixed(2)}</p>
              </div>
              <div className="rounded-xl bg-white/80 px-3 py-2.5">
                <p className="text-xs font-bold text-text-muted">Due Amount</p>
                <p className="text-base font-bold text-accent-coral">{dueAmount.toFixed(2)}</p>
              </div>
            </div>
          </div>

          <p className="text-xs text-text-muted">
            If you enter the customer's name/number, they will be added to the Customer List automatically when the invoice is created.
          </p>

          <div className="flex flex-wrap gap-3">
            <button
              type="submit"
              disabled={creating}
              className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
            >
              {creating ? 'Saving…' : 'Save Sale'}
            </button>
            <button
              type="button"
              disabled={creating}
              onClick={(e) => void handleCreateInvoice(e, true)}
              className="rounded-xl border border-brand-primary/30 bg-white/80 px-5 py-2.5 text-sm font-semibold text-brand-deep hover:bg-white disabled:opacity-60"
            >
              Save & Preview Invoice
            </button>
          </div>
        </form>
        <div className="xl:sticky xl:top-24">
          <div id="live-invoice-paper">
            <InvoicePaper data={livePreviewData} />
          </div>
        </div>
        </div>
      ) : (
        <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] overflow-x-auto">
          <div className="mb-4 flex flex-wrap items-center gap-3">
            <input
              type="text"
              value={invoiceSearch}
              onChange={(e) => {
                setInvoiceSearch(e.target.value)
                setInvoicePage(1)
              }}
              placeholder="Search by customer phone number, name or invoice number"
              className="w-full max-w-md rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
            {invoiceSearch ? (
              <button
                type="button"
                onClick={() => {
                  setInvoiceSearch('')
                  setInvoicePage(1)
                }}
                className="rounded-xl border border-silver-muted bg-white px-4 py-2.5 text-sm font-bold text-ink-dark hover:bg-background-alt"
              >
                Clear Search
              </button>
            ) : null}
          </div>
          <Pagination position="top" page={safeInvoicePage} total={filteredInvoices.length} onPageChange={setInvoicePage} />
          <table className="min-w-full text-left text-sm">
            <thead className="border-b border-silver-muted/60 text-text-muted">
              <tr>
                <th className="pb-2 pr-4">Invoice</th>
                <th className="pb-2 pr-4">Customer</th>
                <th className="pb-2 pr-4">Number</th>
                <th className="pb-2 pr-4">Status</th>
                <th className="pb-2 pr-4">Total</th>
                <th className="pb-2 pr-4">Paid</th>
                <th className="pb-2 pr-4">Due</th>
                <th className="pb-2 text-right">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {pagedInvoices.length === 0 ? (
                <tr>
                  <td colSpan={8} className="py-6 text-center text-text-muted">
                    {invoiceSearch ? 'No invoices match your search.' : 'No invoices found.'}
                  </td>
                </tr>
              ) : (
                pagedInvoices.map((inv) => (
                  <tr key={inv.id} className="hover:bg-white/50 transition-colors">
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{inv.invoice_number || inv.invoice_no || inv.id}</td>
                    <td className="py-2.5 pr-4 text-ink-dark">{inv.customer_name || '—'}</td>
                    <td className="py-2.5 pr-4 text-text-muted">{inv.customer_number || '—'}</td>
                    <td className="py-2.5 pr-4 text-brand-deep font-semibold capitalize">{inv.status || 'completed'}</td>
                    <td className="py-2.5 pr-4 text-ink-dark">{money(inv.total_amount ?? inv.net_amount)}</td>
                    <td className="py-2.5 pr-4 text-ink-dark">{money(inv.paid_amount)}</td>
                    <td className="py-2.5 pr-4 text-ink-dark">{money(inv.due_amount)}</td>
                    <td className="py-2.5">
                      <div className="flex justify-end gap-2">
                        <button
                          type="button"
                          disabled={previewLoading}
                          onClick={() => void openPreview(inv)}
                          className="rounded-lg bg-brand-primary/10 px-3.5 py-1.5 text-xs font-bold text-brand-deep hover:bg-brand-primary/20 disabled:opacity-60"
                        >
                          Preview
                        </button>
                        <button
                          type="button"
                          disabled={previewLoading}
                          onClick={() =>
                            void (async () => {
                              await openPreview(inv)
                              window.setTimeout(() => printInvoicePaper('modal-invoice-paper'), 350)
                            })()
                          }
                          className="rounded-lg border border-silver-muted bg-white px-3.5 py-1.5 text-xs font-bold text-ink-dark hover:bg-background-alt disabled:opacity-60"
                        >
                          🖨 Print
                        </button>
                        {!['returned', 'void', 'voided', 'cancelled'].includes((inv.status || '').toLowerCase()) ? (
                          <button
                            type="button"
                            onClick={() => {
                              setDeleteRemarks('')
                              setReturnAction('return_product')
                              setDeleteTarget(inv)
                            }}
                            className="rounded-lg bg-accent-coral/10 px-3.5 py-1.5 text-xs font-bold text-accent-coral hover:bg-accent-coral/20"
                          >
                            Delete
                          </button>
                        ) : null}
                      </div>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
          <Pagination page={safeInvoicePage} total={filteredInvoices.length} onPageChange={setInvoicePage} />
        </section>
      )}

      {deleteTarget ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4" onClick={() => setDeleteTarget(null)}>
          <div onClick={(e) => e.stopPropagation()} className="w-full max-w-md rounded-3xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4">
            <h2 className="text-lg font-bold text-ink-dark text-center">Are You Sure To Delete This Invoice?</h2>
            <div className="space-y-2">
              <label className="flex cursor-pointer items-start gap-2.5 rounded-xl border border-silver-muted bg-white px-3.5 py-2.5 text-sm text-ink-dark">
                <input type="radio" name="return-action" checked={returnAction === 'return_product'} onChange={() => setReturnAction('return_product')} className="mt-0.5" />
                <span><span className="font-semibold">Keep in Return Products</span> <span className="text-text-muted">(not added to stock)</span></span>
              </label>
              <label className="flex cursor-pointer items-start gap-2.5 rounded-xl border border-silver-muted bg-white px-3.5 py-2.5 text-sm text-ink-dark">
                <input type="radio" name="return-action" checked={returnAction === 'add_to_stock'} onChange={() => setReturnAction('add_to_stock')} className="mt-0.5" />
                <span className="font-semibold">Add back to Stock</span>
              </label>
            </div>
            <div>
              <label className="mb-1 block text-xs font-semibold text-ink-dark">Remarks *</label>
              <textarea value={deleteRemarks} onChange={(e) => setDeleteRemarks(e.target.value)} rows={3} placeholder="Why is this invoice being deleted?" className="w-full rounded-xl border border-silver-muted bg-white px-3.5 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary" />
            </div>
            <div className="flex justify-center gap-3">
              <button type="button" onClick={() => setDeleteTarget(null)} className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-6 py-2.5 text-sm font-bold text-white shadow-brand">No</button>
              <button type="button" disabled={deleting || !deleteRemarks.trim()} onClick={() => void handleDeleteInvoice()} className="rounded-xl bg-accent-coral px-6 py-2.5 text-sm font-bold text-white disabled:opacity-60">{deleting ? 'Deleting…' : 'Yes'}</button>
            </div>
          </div>
        </div>
      ) : null}

      {preview ? (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4"
          onClick={() => setPreview(null)}
        >
          <div
            onClick={(e) => e.stopPropagation()}
            className="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-3xl border border-white/80 bg-white/95 backdrop-blur-xl p-5 shadow-2xl space-y-4"
          >
            <div id="modal-invoice-paper">
            <InvoicePaper
              data={{
                storeName: preview.store?.name || currentStore.name || storeDisplayName,
                retailAddress: preview.store_retail_address || preview.store?.retail_address || currentStore.retailAddress,
                email: preview.store_email || preview.store?.email || currentStore.email,
                phone: preview.store_phone || preview.store?.phone || currentStore.phone,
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
              }}
            />
            </div>
            <div className="flex justify-end gap-2">
              <button
                type="button"
                onClick={() => setPreview(null)}
                className="rounded-xl border border-silver-muted bg-white px-5 py-2.5 text-sm font-bold text-ink-dark hover:bg-background-alt"
              >
                Close
              </button>
              <button
                type="button"
                onClick={() => printInvoicePaper('modal-invoice-paper')}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-bold text-white shadow-brand"
              >
                🖨 Print Invoice
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  )
}
