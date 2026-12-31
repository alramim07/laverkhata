import { useCallback, useEffect, useState } from 'react'
import { api, type OwnerSummary } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from '../components/Pagination'
import { GlassyDatePicker } from '../components/GlassyDatePicker'
import {
  DuePaymentModal,
  PaymentAccountSelect,
  dueAmountFromRecord,
  paymentMethodName,
  remainingDueFromResponse,
  usePaymentAccounts,
  type DuePaymentPayload,
  type DuePaymentResponse,
} from '../components/PaymentAccounts'

interface PurchaseItemRow {
  id?: string
  supplierName?: string
  invNo?: string
  invDate?: string
  productName: string
  brand?: string | null
  brand_id?: string | null
  color?: string
  imei?: string
  qty: number
  cost?: string | number
  sale?: string | number
  remaining_qty?: number
  distributed_qty?: number
}

interface OwnerPurchase {
  id: string
  supplier_name?: string
  invoice_no?: string
  invoice_date?: string
  items?: PurchaseItemRow[]
  total_quantity?: number
  distributed_quantity?: number
  remaining_quantity?: number
  invoice_amount?: string | number
  paid_amount?: string | number
  due_amount?: string | number
  created_at?: string
}

interface Distribution {
  id: string
  invoice_no?: string
  store_id?: string
  store_name?: string
  items?: PurchaseItemRow[]
  created_at?: string
}

interface Supplier {
  id: string
  prefix?: string
  name: string
  mobile?: string
  alternate_number?: string
  address?: string
  due_amount?: string | number
  opening_due?: string | number
  total_due?: string | number
}

interface StoreOption {
  id: string
  name: string
  slug: string
}

interface BrandOption {
  id: string
  name: string
}

interface DraftRow {
  key: string
  productName: string
  brand: string
  brand_id: string
  color: string
  imei: string
  qty: number
  cost: string
  sale: string
}

function unwrap<T>(res: { data?: T[] } | T[]): T[] {
  return Array.isArray(res) ? res : (res.data ?? [])
}

function emptyRow(): DraftRow {
  return {
    key: String(Date.now() + Math.random()),
    productName: '',
    brand: '',
    brand_id: '',
    color: '',
    imei: '',
    qty: 1,
    cost: '',
    sale: '',
  }
}

const inputClass =
  'w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary'
const glassClass =
  'rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]'

// Searchable brand dropdown for one product row. Typing filters the list;
// only a picked brand is kept (free text alone is not saved as a brand).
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
        className={`${inputClass} pr-8`}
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

export default function OwnerStockPurchase() {
  const [tab, setTab] = useState<'add' | 'inventory' | 'distributions' | 'suppliers'>('add')
  const [suppliers, setSuppliers] = useState<Supplier[]>([])
  const [purchases, setPurchases] = useState<OwnerPurchase[]>([])
  const [distributions, setDistributions] = useState<Distribution[]>([])
  const [stores, setStores] = useState<StoreOption[]>([])
  const [brands, setBrands] = useState<BrandOption[]>([])
  const [brandsError, setBrandsError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [toast, setToast] = useState<string | null>(null)

  // Add form
  const [supplierName, setSupplierName] = useState('')
  const [invoiceNo, setInvoiceNo] = useState('')
  const [invoiceDate, setInvoiceDate] = useState(() => new Date().toISOString().slice(0, 10))
  const [invoiceAmount, setInvoiceAmount] = useState('')
  const [paidAmount, setPaidAmount] = useState('')
  // Paid From: '' = Cash (default), otherwise a payment account id.
  // Payment accounts are per store, so owner screens merge every store's
  // accounts and label them with the store name.
  const [paidFrom, setPaidFrom] = useState('')
  const paymentAccounts = usePaymentAccounts('', stores)
  const [paySupplier, setPaySupplier] = useState<Supplier | null>(null)
  const dueAmount = Math.max((Number(invoiceAmount) || 0) - (Number(paidAmount) || 0), 0)
  const [rows, setRows] = useState<DraftRow[]>([emptyRow()])
  const [saving, setSaving] = useState(false)

  // Modals
  const [viewPurchase, setViewPurchase] = useState<OwnerPurchase | null>(null)
  const [deletePurchase, setDeletePurchase] = useState<OwnerPurchase | null>(null)
  const [distributePurchase, setDistributePurchase] = useState<OwnerPurchase | null>(null)
  const [distributeStoreId, setDistributeStoreId] = useState('')
  const [distributeSelection, setDistributeSelection] = useState<
    Record<number, { checked: boolean; qty: number }>
  >({})
  const [distributing, setDistributing] = useState(false)
  const [addSupplierOpen, setAddSupplierOpen] = useState(false)
  const [supplierForm, setSupplierForm] = useState({ prefix: '', name: '', mobile: '', alternate_number: '', address: '' })
  const [savingSupplier, setSavingSupplier] = useState(false)
  const [removeSupplier, setRemoveSupplier] = useState<Supplier | null>(null)
  const [inventoryPage, setInventoryPage] = useState(1)
  const [distributionsPage, setDistributionsPage] = useState(1)
  const [suppliersPage, setSuppliersPage] = useState(1)
  const [inventorySearch, setInventorySearch] = useState('')
  const [inventorySupplier, setInventorySupplier] = useState('')
  const [inventorySort, setInventorySort] = useState('newest')
  const [distributionSearch, setDistributionSearch] = useState('')
  const [distributionStore, setDistributionStore] = useState('')
  const [distributionSort, setDistributionSort] = useState('newest')

  useEscapeClose(addSupplierOpen, () => setAddSupplierOpen(false))
  useEscapeClose(removeSupplier !== null, () => setRemoveSupplier(null))
  useEscapeClose(paySupplier !== null, () => setPaySupplier(null))
  useEscapeClose(viewPurchase !== null, () => setViewPurchase(null))
  useEscapeClose(deletePurchase !== null, () => setDeletePurchase(null))
  useEscapeClose(distributePurchase !== null, () => setDistributePurchase(null))
  useEscapeClose(toast !== null, () => setToast(null))

  const refresh = useCallback(async () => {
    const summary = await api<OwnerSummary>('/api/v1/owner/summary').catch(() => null)
    const storeList = summary?.store_list ?? []
    if (summary?.store_list) setStores(summary.store_list)
    const supplierUrl = storeList[0] ? `/api/v1/suppliers?store_id=${storeList[0].id}` : '/api/v1/suppliers'
    const [purRes, distRes, supRes] = await Promise.all([
      api<{ data?: OwnerPurchase[] } | OwnerPurchase[]>('/api/v1/owner-purchases').catch(() => []),
      api<{ data?: Distribution[] } | Distribution[]>('/api/v1/owner-distributions').catch(() => []),
      api<{ data?: Supplier[] } | Supplier[]>(supplierUrl).catch(() => []),
    ])
    setPurchases(unwrap(purRes))
    setDistributions(unwrap(distRes))
    setSuppliers(unwrap(supRes))
    // Brands are owner-wide shared: one unscoped call loads the full list.
    // A failure is shown, never swallowed as an empty dropdown.
    try {
      const res = await api<{ data?: BrandOption[] } | BrandOption[]>('/api/v1/brands')
      const brandByName = new Map<string, BrandOption>()
      for (const option of unwrap(res)) {
        const name = (option.name ?? '').trim()
        if (!name) continue
        const key = name.toLowerCase()
        if (!brandByName.has(key)) brandByName.set(key, { id: String(option.id), name })
      }
      setBrands([...brandByName.values()].sort((a, b) => a.name.localeCompare(b.name)))
      setBrandsError(null)
    } catch (err) {
      setBrandsError(
        err instanceof Error
          ? `Could not load brands: ${err.message} Refresh to try again.`
          : 'Could not load brands. Refresh to try again.',
      )
    }
    setLoading(false)
  }, [])

  useEffect(() => {
    void refresh()
  }, [refresh])

  useEffect(() => {
    if (!toast) return
    const t = window.setTimeout(() => setToast(null), 4000)
    return () => window.clearTimeout(t)
  }, [toast])

  function updateRow(key: string, patch: Partial<DraftRow>) {
    setRows((prev) => prev.map((r) => (r.key === key ? { ...r, ...patch } : r)))
  }

  async function savePurchase(e: React.FormEvent) {
    e.preventDefault()
    if (!invoiceNo.trim()) {
      setToast('Invoice No is required.')
      return
    }
    if (invoiceAmount.trim() === '' || Number(invoiceAmount) < 0) {
      setToast('Invoice Amount is required.')
      return
    }
    if (paidAmount.trim() === '' || Number(paidAmount) < 0) {
      setToast('Paid Amount is required.')
      return
    }
    if (Number(paidAmount) > Number(invoiceAmount)) {
      setToast('Paid Amount cannot be more than Invoice Amount.')
      return
    }
    const items = rows.filter((r) => r.productName.trim())
    if (items.length === 0) {
      setToast('Add at least one product.')
      return
    }
    setSaving(true)
    try {
      await api('/api/v1/owner-purchases', {
        method: 'POST',
        body: JSON.stringify({
          supplier_name: supplierName.trim() || undefined,
          supplier_id:
            suppliers.find((supplier) => supplier.name === supplierName.trim())?.id ??
            undefined,
          payment_account_id: paidFrom || null,
          method: paymentMethodName(paymentAccounts.options, paidFrom),
          invoice_no: invoiceNo.trim(),
          invoice_date: invoiceDate,
          invoice_amount: Number(invoiceAmount) || 0,
          paid_amount: Number(paidAmount) || 0,
          items: items.map((r) => ({
            supplierName: supplierName.trim(),
            invNo: invoiceNo.trim(),
            invDate: invoiceDate,
            productName: r.productName.trim(),
            brand: r.brand.trim() || null,
            brand_id: r.brand_id || null,
            color: r.color.trim(),
            imei: r.imei.trim(),
            qty: Math.max(1, r.qty || 1),
            cost: r.cost || '0',
            sale: r.sale || '0',
          })),
        }),
      })
      setToast(`Invoice ${invoiceNo.trim()} added to My Inventory.`)
      setSupplierName('')
      setInvoiceNo('')
      setInvoiceAmount('')
      setPaidAmount('')
      setPaidFrom('')
      setRows([emptyRow()])
      await refresh()
      setTab('inventory')
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not save stock purchase.')
    } finally {
      setSaving(false)
    }
  }

  function itemRemaining(purchase: OwnerPurchase, item: PurchaseItemRow): number {
    if (typeof item.remaining_qty === 'number') return item.remaining_qty
    // Compute from distributions of same invoice: match by imei if present, else product+color.
    const distributed = distributions
      .filter((d) => d.invoice_no === purchase.invoice_no)
      .flatMap((d) => d.items ?? [])
      .filter((di) =>
        item.imei
          ? di.imei === item.imei
          : di.productName === item.productName && (di.color ?? '') === (item.color ?? ''),
      )
      .reduce((sum, di) => sum + (Number(di.qty) || 0), 0)
    return Math.max((Number(item.qty) || 0) - distributed, 0)
  }

  function openDistribute(purchase: OwnerPurchase) {
    const selection: Record<number, { checked: boolean; qty: number }> = {}
    ;(purchase.items ?? []).forEach((item, idx) => {
      const remaining = itemRemaining(purchase, item)
      selection[idx] = { checked: remaining > 0, qty: remaining }
    })
    setDistributeSelection(selection)
    setDistributeStoreId(stores[0]?.id ?? '')
    setDistributePurchase(purchase)
  }

  async function submitDistribute() {
    if (!distributePurchase || !distributeStoreId) {
      setToast('Select a store first.')
      return
    }
    const items = (distributePurchase.items ?? [])
      .map((item, idx) => ({ item, sel: distributeSelection[idx] }))
      .filter(({ sel }) => sel?.checked && sel.qty > 0)
      .map(({ item, sel }) => ({ ...item, qty: sel.qty }))
    if (items.length === 0) {
      setToast('Select at least one product to distribute.')
      return
    }
    const store = stores.find((s) => s.id === distributeStoreId)
    setDistributing(true)
    try {
      await api(`/api/v1/owner-purchases/${distributePurchase.id}/distribute`, {
        method: 'POST',
        body: JSON.stringify({ store_id: distributeStoreId, items }),
      })
      setToast(
        `Distributed to ${store?.name ?? 'store'} — Invoice ${distributePurchase.invoice_no ?? ''}`,
      )
      setDistributePurchase(null)
      await refresh()
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not distribute.')
    } finally {
      setDistributing(false)
    }
  }

  async function submitDelete() {
    if (!deletePurchase) return
    try {
      await api(`/api/v1/owner-purchases/${deletePurchase.id}`, { method: 'DELETE' })
      setToast(`Invoice ${deletePurchase.invoice_no ?? ''} deleted from My Inventory.`)
      setDeletePurchase(null)
      await refresh()
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not delete.')
    }
  }

  // Live due only; null when the backend sends no live-due field
  // (supplier list sends opening_due only, which is not current due).
  function supplierDue(supplier: Supplier): number | null {
    return dueAmountFromRecord(supplier)
  }

  async function handleSupplierPayment(payload: DuePaymentPayload) {
    if (!paySupplier) return
    const res = await api<DuePaymentResponse>(`/api/v1/suppliers/${paySupplier.id}/payment`, {
      method: 'POST',
      body: JSON.stringify(payload),
    })
    const remaining = remainingDueFromResponse(res)
    setToast(
      `Payment of ${payload.amount.toFixed(2)} sent to supplier ${paySupplier.name}.` +
        (remaining !== null ? ` Remaining due: ${remaining.toFixed(2)}.` : ''),
    )
    setPaySupplier(null)
    await refresh()
  }

  async function saveSupplier(e: React.FormEvent) {
    e.preventDefault()
    if (!supplierForm.name.trim() || !supplierForm.mobile.trim()) {
      setToast('Supplier Name and Mobile are required.')
      return
    }
    setSavingSupplier(true)
    try {
      const created = await api<{ data?: Supplier } | Supplier>('/api/v1/suppliers', {
        method: 'POST',
        body: JSON.stringify({
          store_id: stores[0]?.id,
          prefix: supplierForm.prefix.trim() || undefined,
          name: supplierForm.name.trim(),
          mobile: supplierForm.mobile.trim(),
          alternate_number: supplierForm.alternate_number.trim() || undefined,
          address: supplierForm.address.trim() || undefined,
          brands: [],
        }),
      })
      const createdSupplier = (created as { data?: Supplier }).data ?? (created as Supplier)
      await refresh()
      setSupplierName(createdSupplier?.name || supplierForm.name.trim())
      setSupplierForm({ prefix: '', name: '', mobile: '', alternate_number: '', address: '' })
      setAddSupplierOpen(false)
      setToast(`Supplier "${createdSupplier?.name || supplierForm.name.trim()}" added successfully.`)
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not save supplier.')
    } finally {
      setSavingSupplier(false)
    }
  }

  async function submitRemoveSupplier() {
    if (!removeSupplier) return
    try {
      await api(`/api/v1/suppliers/${removeSupplier.id}`, { method: 'DELETE' })
      if (supplierName === removeSupplier.name) setSupplierName('')
      setToast(`Supplier "${removeSupplier.name}" removed.`)
      setRemoveSupplier(null)
      await refresh()
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not remove supplier.')
    }
  }

  useEffect(() => {
    setInventoryPage(1)
    setDistributionsPage(1)
    setSuppliersPage(1)
  }, [tab])

  const supplierFilterOptions = Array.from(new Set([...suppliers.map((s) => s.name), ...purchases.map((p) => p.supplier_name ?? '')].filter(Boolean))).sort((a, b) => a.localeCompare(b))
  const filteredPurchases = purchases
    .filter((p) => (p.invoice_no ?? '').toLowerCase().includes(inventorySearch.trim().toLowerCase()))
    .filter((p) => !inventorySupplier || (p.supplier_name ?? '') === inventorySupplier)
    .slice()
    .sort((a, b) => {
      if (inventorySort === 'supplier-asc') return (a.supplier_name ?? '').localeCompare(b.supplier_name ?? '')
      if (inventorySort === 'supplier-desc') return (b.supplier_name ?? '').localeCompare(a.supplier_name ?? '')
      const da = a.invoice_date || a.created_at || ''
      const db = b.invoice_date || b.created_at || ''
      return inventorySort === 'oldest' ? da.localeCompare(db) : db.localeCompare(da)
    })
  const safeInventoryPage = Math.min(inventoryPage, Math.max(1, Math.ceil(filteredPurchases.length / PAGE_SIZE)))
  const pagedPurchases = filteredPurchases.slice((safeInventoryPage - 1) * PAGE_SIZE, safeInventoryPage * PAGE_SIZE)
  const storeNameOf = (d: Distribution) => d.store_name || stores.find((s) => s.id === d.store_id)?.name || ''
  const storeFilterOptions = Array.from(new Set([...stores.map((s) => s.name), ...distributions.map(storeNameOf)].filter(Boolean))).sort((a, b) => a.localeCompare(b))
  const filteredDistributions = distributions
    .filter((d) => (d.invoice_no ?? '').toLowerCase().includes(distributionSearch.trim().toLowerCase()))
    .filter((d) => !distributionStore || storeNameOf(d) === distributionStore)
    .slice()
    .sort((a, b) => {
      if (distributionSort === 'store-asc') return storeNameOf(a).localeCompare(storeNameOf(b))
      if (distributionSort === 'store-desc') return storeNameOf(b).localeCompare(storeNameOf(a))
      const da = a.created_at || ''
      const db = b.created_at || ''
      return distributionSort === 'oldest' ? da.localeCompare(db) : db.localeCompare(da)
    })
  const safeDistributionsPage = Math.min(distributionsPage, Math.max(1, Math.ceil(filteredDistributions.length / PAGE_SIZE)))
  const pagedDistributions = filteredDistributions.slice((safeDistributionsPage - 1) * PAGE_SIZE, safeDistributionsPage * PAGE_SIZE)
  const safeSuppliersPage = Math.min(suppliersPage, Math.max(1, Math.ceil(suppliers.length / PAGE_SIZE)))
  const pagedSuppliers = suppliers.slice((safeSuppliersPage - 1) * PAGE_SIZE, safeSuppliersPage * PAGE_SIZE)

  const tabs = [
    { key: 'add' as const, label: 'Add Stock Purchase' },
    { key: 'inventory' as const, label: 'My Inventory' },
    { key: 'distributions' as const, label: 'Distributions' },
    { key: 'suppliers' as const, label: 'Suppliers' },
  ]

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
          Super Admin
        </p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Stock Purchase</h1>
        <p className="mt-1 text-sm text-text-muted">
          Buy from dealers/companies into your own inventory, then distribute to stores.
        </p>
      </div>

      {toast ? (
        <div className="fixed bottom-6 right-6 z-[60] flex max-w-sm items-center gap-3 rounded-2xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-3 text-sm font-medium text-white shadow-brand">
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
        {tabs.map((t) => (
          <button
            key={t.key}
            type="button"
            onClick={() => setTab(t.key)}
            className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
              tab === t.key
                ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
                : 'border border-white/80 bg-white/70 text-ink-dark hover:bg-white'
            }`}
          >
            {t.label}
          </button>
        ))}
      </div>

      {tab === 'add' ? (
        <form onSubmit={(e) => void savePurchase(e)} className={`${glassClass} space-y-4`}>
          <div className="grid gap-4 sm:grid-cols-3">
            <div className="block">
              <span className="mb-1 block text-xs font-bold text-text-muted">Supplier Name</span>
              <div className="flex gap-2">
                <select value={supplierName} onChange={(e) => setSupplierName(e.target.value)} className={inputClass}>
                  <option value="">Select Supplier</option>
                  {suppliers.map((s) => (
                    <option key={s.id} value={s.name}>{s.name}</option>
                  ))}
                </select>
                <button type="button" onClick={() => setAddSupplierOpen(true)} className="shrink-0 rounded-xl border border-brand-primary/40 bg-brand-primary/10 px-3 py-2.5 text-sm font-bold text-brand-deep hover:bg-brand-primary/20">
                  + Add Supplier
                </button>
              </div>
            </div>
            <label className="block">
              <span className="mb-1 block text-xs font-bold text-text-muted">Invoice No *</span>
              <input
                type="text"
                value={invoiceNo}
                onChange={(e) => setInvoiceNo(e.target.value)}
                placeholder="Invoice No *"
                className={inputClass}
              />
            </label>
            <div className="block">
              <span className="mb-1 block text-xs font-bold text-text-muted">Invoice Date</span>
              <GlassyDatePicker
                value={invoiceDate}
                onChange={setInvoiceDate}
                placeholder="Invoice Date"
                className={inputClass}
                allowClear
              />
            </div>
          </div>

          <div className="grid gap-4 sm:grid-cols-3">
            <label className="block">
              <span className="mb-1 block text-xs font-bold text-text-muted">Invoice Amount *</span>
              <input type="number" min={0} step="0.01" value={invoiceAmount} onChange={(e) => setInvoiceAmount(e.target.value)} placeholder="Invoice Amount *" className={inputClass} />
            </label>
            <label className="block">
              <span className="mb-1 block text-xs font-bold text-text-muted">Paid Amount *</span>
              <input type="number" min={0} step="0.01" value={paidAmount} onChange={(e) => setPaidAmount(e.target.value)} placeholder="Paid Amount *" className={inputClass} />
            </label>
            <label className="block">
              <span className="mb-1 block text-xs font-bold text-text-muted">Due Amount</span>
              <input type="text" readOnly value={dueAmount.toFixed(2)} className={`${inputClass} font-bold ${dueAmount > 0 ? 'text-accent-coral' : 'text-text-muted'}`} />
            </label>
            <div className="block">
              <span className="mb-1 block text-xs font-bold text-text-muted">Paid From</span>
              <PaymentAccountSelect
                value={paidFrom}
                onChange={setPaidFrom}
                options={paymentAccounts.options}
                loading={paymentAccounts.loading}
                cashLabel="Cash (default)"
              />
              {paymentAccounts.error ? (
                <p className="mt-1 text-xs font-medium text-accent-coral">
                  {paymentAccounts.error} Cash is still available.
                </p>
              ) : null}
            </div>
          </div>

          <div className="space-y-3">
            <h2 className="text-lg font-semibold text-ink-dark">Products</h2>
            {brandsError ? <p className="text-sm font-semibold text-accent-coral">{brandsError}</p> : null}
            {rows.map((row, idx) => (
              <div key={row.key} className="grid gap-3 rounded-2xl border border-white/80 bg-white/50 p-4 sm:grid-cols-6 xl:grid-cols-12">
                <label className="block sm:col-span-3 xl:col-span-3">
                  <span className="mb-1 block text-xs font-bold text-text-muted">Product Name *</span>
                  <input
                    type="text"
                    value={row.productName}
                    onChange={(e) => updateRow(row.key, { productName: e.target.value })}
                    placeholder={`Product ${idx + 1} *`}
                    className={inputClass}
                  />
                </label>
                <div className="block sm:col-span-3 xl:col-span-2">
                  <span className="mb-1 block text-xs font-bold text-text-muted">Brand</span>
                  <BrandSearchSelect
                    brands={brands}
                    brand={row.brand}
                    onChange={(brand, brand_id) => updateRow(row.key, { brand, brand_id })}
                  />
                </div>
                <label className="block sm:col-span-2 xl:col-span-2">
                  <span className="mb-1 block text-xs font-bold text-text-muted">Color</span>
                  <input type="text" value={row.color} onChange={(e) => updateRow(row.key, { color: e.target.value })} placeholder="Color" className={inputClass} />
                </label>
                <label className="block sm:col-span-2 xl:col-span-2">
                  <span className="mb-1 block text-xs font-bold text-text-muted">IMEI</span>
                  <input type="text" value={row.imei} onChange={(e) => updateRow(row.key, { imei: e.target.value })} placeholder="IMEI / SL" className={inputClass} />
                </label>
                <label className="block sm:col-span-2 xl:col-span-1">
                  <span className="mb-1 block text-xs font-bold text-text-muted">Qty</span>
                  <input type="number" min={1} value={row.qty} onChange={(e) => updateRow(row.key, { qty: Number(e.target.value) })} className={inputClass} />
                </label>
                <div className="flex items-end gap-2 sm:col-span-6 xl:col-span-2">
                  <label className="block flex-1">
                    <span className="mb-1 block text-xs font-bold text-text-muted">P.P</span>
                    <input type="number" min={0} value={row.cost} onChange={(e) => updateRow(row.key, { cost: e.target.value })} placeholder="P.P" className={inputClass} />
                  </label>
                  <label className="block flex-1">
                    <span className="mb-1 block text-xs font-bold text-text-muted">MRP</span>
                    <input type="number" min={0} value={row.sale} onChange={(e) => updateRow(row.key, { sale: e.target.value })} placeholder="MRP" className={inputClass} />
                  </label>
                  {rows.length > 1 ? (
                    <button type="button" onClick={() => setRows((prev) => prev.filter((r) => r.key !== row.key))} className="rounded-xl bg-accent-coral/10 px-3 py-2.5 text-xs font-semibold text-accent-coral" aria-label="Remove row">
                      ✕
                    </button>
                  ) : null}
                </div>
              </div>
            ))}
            <button type="button" onClick={() => setRows((prev) => [...prev, emptyRow()])} className="rounded-xl border border-brand-primary/40 bg-brand-primary/10 px-4 py-2 text-sm font-bold text-brand-deep hover:bg-brand-primary/20">
              + Add Product
            </button>
          </div>

          <button type="submit" disabled={saving} className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-60">
            {saving ? 'Saving…' : 'Save Stock Purchase'}
          </button>
        </form>
      ) : null}

      {tab === 'inventory' ? (
        <section className={`${glassClass} overflow-x-auto`}>
          <div className="mb-4 flex flex-wrap items-end gap-3">
            <label className="block min-w-[220px] flex-1">
              <span className="mb-1 block text-xs font-bold text-text-muted">Search by Invoice No</span>
              <input type="text" value={inventorySearch} onChange={(e) => { setInventorySearch(e.target.value); setInventoryPage(1) }} placeholder="Search Invoice No" className={inputClass} />
            </label>
            <label className="block min-w-[200px]">
              <span className="mb-1 block text-xs font-bold text-text-muted">Supplier</span>
              <select value={inventorySupplier} onChange={(e) => { setInventorySupplier(e.target.value); setInventoryPage(1) }} className={inputClass}>
                <option value="">All Suppliers</option>
                {supplierFilterOptions.map((name) => (<option key={name} value={name}>{name}</option>))}
              </select>
            </label>
            <label className="block min-w-[180px]">
              <span className="mb-1 block text-xs font-bold text-text-muted">Sort</span>
              <select value={inventorySort} onChange={(e) => { setInventorySort(e.target.value); setInventoryPage(1) }} className={inputClass}>
                <option value="newest">Newest First</option>
                <option value="oldest">Oldest First</option>
                <option value="supplier-asc">Supplier A–Z</option>
                <option value="supplier-desc">Supplier Z–A</option>
              </select>
            </label>
            {(inventorySearch || inventorySupplier) ? (<button type="button" onClick={() => { setInventorySearch(''); setInventorySupplier(''); setInventoryPage(1) }} className="rounded-xl border border-brand-primary/40 bg-brand-primary/10 px-4 py-2.5 text-sm font-bold text-brand-deep hover:bg-brand-primary/20">Clear Filters</button>) : null}
            <p className="pb-2.5 text-sm text-text-muted">Showing {filteredPurchases.length} of {purchases.length}</p>
          </div>
          <Pagination position="top" page={safeInventoryPage} total={filteredPurchases.length} onPageChange={setInventoryPage} />
          <table className="min-w-full text-left text-sm">
            <thead className="border-b border-silver-muted/60 text-text-muted">
              <tr>
                <th className="pb-2 pr-4">Invoice No</th>
                <th className="pb-2 pr-4">Supplier</th>
                <th className="pb-2 pr-4">Date</th>
                <th className="pb-2 pr-4">Products</th>
                <th className="pb-2 pr-4">Total Qty</th>
                <th className="pb-2 pr-4">Distributed</th>
                <th className="pb-2 pr-4">Remaining</th>
                <th className="pb-2 pr-4">Invoice Amount</th>
                <th className="pb-2 pr-4">Paid</th>
                <th className="pb-2 pr-4">Due</th>
                <th className="pb-2 text-right">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {filteredPurchases.length === 0 ? (
                <tr><td colSpan={11} className="py-6 text-center text-text-muted">{loading ? 'Loading…' : purchases.length === 0 ? 'No stock purchases yet. Add one from Add Stock Purchase.' : 'No invoices match your search or supplier filter.'}</td></tr>
              ) : (
                pagedPurchases.map((p) => (
                  <tr key={p.id}>
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{p.invoice_no || p.id}</td>
                    <td className="py-2.5 pr-4">{p.supplier_name || '—'}</td>
                    <td className="py-2.5 pr-4">{p.invoice_date || (p.created_at ? p.created_at.slice(0, 10) : '—')}</td>
                    <td className="py-2.5 pr-4">{p.items?.length ?? 0}</td>
                    <td className="py-2.5 pr-4">{p.total_quantity ?? (p.items ?? []).reduce((s, i) => s + (Number(i.qty) || 0), 0)}</td>
                    <td className="py-2.5 pr-4">{p.distributed_quantity ?? 0}</td>
                    <td className="py-2.5 pr-4 font-bold text-brand-deep">{p.remaining_quantity ?? '—'}</td>
                    <td className="py-2.5 pr-4">{p.invoice_amount != null ? Number(p.invoice_amount).toFixed(2) : '—'}</td>
                    <td className="py-2.5 pr-4">{p.paid_amount != null ? Number(p.paid_amount).toFixed(2) : '—'}</td>
                    <td className={`py-2.5 pr-4 font-bold ${Number(p.due_amount ?? 0) > 0 ? 'text-accent-coral' : 'text-text-muted'}`}>{p.due_amount != null ? Number(p.due_amount).toFixed(2) : '—'}</td>
                    <td className="py-2.5">
                      <div className="flex justify-end gap-2">
                        <button type="button" onClick={() => setViewPurchase(p)} className="rounded-lg bg-brand-primary/10 px-3 py-1 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20">View</button>
                        <button type="button" onClick={() => openDistribute(p)} className="rounded-lg bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-3 py-1 text-xs font-semibold text-white shadow-brand">Distribute</button>
                        <button type="button" onClick={() => setDeletePurchase(p)} className="rounded-lg bg-accent-coral/10 px-3 py-1 text-xs font-semibold text-accent-coral">Delete</button>
                      </div>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
          <Pagination page={safeInventoryPage} total={filteredPurchases.length} onPageChange={setInventoryPage} />
        </section>
      ) : null}

      {tab === 'distributions' ? (
        <section className={`${glassClass} overflow-x-auto`}>
          <div className="mb-4 flex flex-wrap items-end gap-3">
            <label className="block min-w-[220px] flex-1">
              <span className="mb-1 block text-xs font-bold text-text-muted">Search by Invoice No</span>
              <input type="text" value={distributionSearch} onChange={(e) => { setDistributionSearch(e.target.value); setDistributionsPage(1) }} placeholder="Search Invoice No" className={inputClass} />
            </label>
            <label className="block min-w-[200px]">
              <span className="mb-1 block text-xs font-bold text-text-muted">Store</span>
              <select value={distributionStore} onChange={(e) => { setDistributionStore(e.target.value); setDistributionsPage(1) }} className={inputClass}>
                <option value="">All Stores</option>
                {storeFilterOptions.map((name) => (<option key={name} value={name}>{name}</option>))}
              </select>
            </label>
            <label className="block min-w-[180px]">
              <span className="mb-1 block text-xs font-bold text-text-muted">Sort</span>
              <select value={distributionSort} onChange={(e) => { setDistributionSort(e.target.value); setDistributionsPage(1) }} className={inputClass}>
                <option value="newest">Newest First</option>
                <option value="oldest">Oldest First</option>
                <option value="store-asc">Store A–Z</option>
                <option value="store-desc">Store Z–A</option>
              </select>
            </label>
            {(distributionSearch || distributionStore) ? (<button type="button" onClick={() => { setDistributionSearch(''); setDistributionStore(''); setDistributionsPage(1) }} className="rounded-xl border border-brand-primary/40 bg-brand-primary/10 px-4 py-2.5 text-sm font-bold text-brand-deep hover:bg-brand-primary/20">Clear Filters</button>) : null}
            <p className="pb-2.5 text-sm text-text-muted">Showing {filteredDistributions.length} of {distributions.length}</p>
          </div>
          <Pagination position="top" page={safeDistributionsPage} total={filteredDistributions.length} onPageChange={setDistributionsPage} />
          <table className="min-w-full text-left text-sm">
            <thead className="border-b border-silver-muted/60 text-text-muted">
              <tr>
                <th className="pb-2 pr-4">Invoice No</th>
                <th className="pb-2 pr-4">Store</th>
                <th className="pb-2 pr-4">Products</th>
                <th className="pb-2 pr-4">Qty</th>
                <th className="pb-2">Date</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {filteredDistributions.length === 0 ? (
                <tr><td colSpan={5} className="py-6 text-center text-text-muted">{loading ? 'Loading…' : distributions.length === 0 ? 'No distributions yet.' : 'No distributions match your search or store filter.'}</td></tr>
              ) : (
                pagedDistributions.map((d) => (
                  <tr key={d.id}>
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{d.invoice_no || '—'}</td>
                    <td className="py-2.5 pr-4">{d.store_name || stores.find((s) => s.id === d.store_id)?.name || '—'}</td>
                    <td className="py-2.5 pr-4">{d.items?.length ?? 0}</td>
                    <td className="py-2.5 pr-4">{(d.items ?? []).reduce((s, i) => s + (Number(i.qty) || 0), 0)}</td>
                    <td className="py-2.5">{d.created_at ? d.created_at.slice(0, 10) : '—'}</td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
          <Pagination page={safeDistributionsPage} total={filteredDistributions.length} onPageChange={setDistributionsPage} />
        </section>
      ) : null}

      {tab === 'suppliers' ? (
        <section className={`${glassClass} space-y-4`}>
          <div className="flex items-center justify-between">
            <h2 className="text-lg font-semibold text-ink-dark">Supplier List</h2>
            <button type="button" onClick={() => setAddSupplierOpen(true)} className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-4 py-2 text-sm font-semibold text-white shadow-brand">+ Add Supplier</button>
          </div>
          <Pagination position="top" page={safeSuppliersPage} total={suppliers.length} onPageChange={setSuppliersPage} />
          <div className="overflow-x-auto">
            <table className="min-w-full text-left text-sm">
              <thead className="border-b border-silver-muted/60 text-text-muted">
                <tr><th className="pb-2 pr-4">Name</th><th className="pb-2 pr-4">Mobile</th><th className="pb-2 pr-4">Address</th><th className="pb-2 pr-4">Due Amount</th><th className="pb-2 text-right">Action</th></tr>
              </thead>
              <tbody className="divide-y divide-silver-muted/40">
                {suppliers.length === 0 ? (
                  <tr><td colSpan={5} className="py-6 text-center text-text-muted">{loading ? 'Loading…' : 'No suppliers yet. Add one with "+ Add Supplier".'}</td></tr>
                ) : pagedSuppliers.map((s) => (
                  <tr key={s.id}>
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{s.prefix ? `${s.prefix} ` : ''}{s.name}</td>
                    <td className="py-2.5 pr-4">{s.mobile || '—'}</td>
                    <td className="py-2.5 pr-4">{s.address || s.alternate_number || '—'}</td>
                    <td className={`py-2.5 pr-4 font-bold ${(supplierDue(s) ?? 0) > 0 ? 'text-accent-coral' : 'text-text-muted'}`}>{supplierDue(s)?.toFixed(2) ?? '—'}</td>
                    <td className="py-2.5 text-right">
                      <span className="flex justify-end gap-1.5">
                        <button type="button" onClick={() => setPaySupplier(s)} className="rounded-lg bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-3 py-1 text-xs font-semibold text-white shadow-brand">Pay Supplier</button>
                        <button type="button" onClick={() => setRemoveSupplier(s)} className="rounded-lg bg-accent-coral/10 px-3 py-1 text-xs font-semibold text-accent-coral">Remove</button>
                      </span>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pagination page={safeSuppliersPage} total={suppliers.length} onPageChange={setSuppliersPage} />
        </section>
      ) : null}

      {paySupplier ? (
        <DuePaymentModal
          title="Pay Supplier"
          subtitle={`Pay ${paySupplier.name}${paySupplier.mobile ? ` (${paySupplier.mobile})` : ''} against supplier due. A journal entry is posted automatically.`}
          dueAmount={supplierDue(paySupplier)}
          storeId=""
          stores={stores}
          submitLabel="Pay Supplier"
          onClose={() => setPaySupplier(null)}
          onSubmit={handleSupplierPayment}
        />
      ) : null}

      {addSupplierOpen ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4" onClick={() => setAddSupplierOpen(false)}>
          <form onSubmit={(e) => void saveSupplier(e)} className="w-full max-w-lg rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4" onClick={(e) => e.stopPropagation()}>
            <div className="flex items-center justify-between">
              <h2 className="text-lg font-bold text-ink-dark">Add Supplier</h2>
              <button type="button" onClick={() => setAddSupplierOpen(false)} className="rounded-lg px-2 py-1 text-text-muted hover:bg-background-alt">✕</button>
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
              <label className="block"><span className="mb-1 block text-xs font-bold text-text-muted">Prefix</span><input type="text" value={supplierForm.prefix} onChange={(e) => setSupplierForm((f) => ({ ...f, prefix: e.target.value }))} placeholder="Mr. / Ms." className={inputClass} /></label>
              <label className="block"><span className="mb-1 block text-xs font-bold text-text-muted">Supplier Name *</span><input type="text" value={supplierForm.name} onChange={(e) => setSupplierForm((f) => ({ ...f, name: e.target.value }))} placeholder="Supplier Name *" className={inputClass} /></label>
              <label className="block"><span className="mb-1 block text-xs font-bold text-text-muted">Mobile *</span><input type="text" value={supplierForm.mobile} onChange={(e) => setSupplierForm((f) => ({ ...f, mobile: e.target.value }))} placeholder="Mobile *" className={inputClass} /></label>
              <label className="block"><span className="mb-1 block text-xs font-bold text-text-muted">Alternate Number</span><input type="text" value={supplierForm.alternate_number} onChange={(e) => setSupplierForm((f) => ({ ...f, alternate_number: e.target.value }))} placeholder="Alternate Number" className={inputClass} /></label>
              <label className="block sm:col-span-2"><span className="mb-1 block text-xs font-bold text-text-muted">Address</span><input type="text" value={supplierForm.address} onChange={(e) => setSupplierForm((f) => ({ ...f, address: e.target.value }))} placeholder="Address" className={inputClass} /></label>
            </div>
            <div className="flex justify-end gap-2">
              <button type="button" onClick={() => setAddSupplierOpen(false)} className="rounded-xl border border-white/80 bg-white/70 px-5 py-2 text-sm font-semibold text-ink-dark hover:bg-white">Cancel</button>
              <button type="submit" disabled={savingSupplier} className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand disabled:opacity-60">{savingSupplier ? 'Saving…' : 'Save Supplier'}</button>
            </div>
          </form>
        </div>
      ) : null}

      {removeSupplier ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4" onClick={() => setRemoveSupplier(null)}>
          <div className="w-full max-w-md rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4" onClick={(e) => e.stopPropagation()}>
            <h2 className="text-lg font-bold text-ink-dark">Are You Sure To Remove This Supplier?</h2>
            <p className="text-sm text-text-muted">Supplier "{removeSupplier.name}" will be removed from the Supplier List in all dashboards.</p>
            <div className="flex justify-end gap-2">
              <button type="button" onClick={() => setRemoveSupplier(null)} className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand">No</button>
              <button type="button" onClick={() => void submitRemoveSupplier()} className="rounded-xl bg-accent-coral px-5 py-2 text-sm font-semibold text-white">Yes</button>
            </div>
          </div>
        </div>
      ) : null}

      {viewPurchase ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4" onClick={() => setViewPurchase(null)}>
          <div className="flex max-h-[82vh] w-[92vw] max-w-5xl flex-col rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4" onClick={(e) => e.stopPropagation()}>
            <div className="flex items-center justify-between">
              <div>
                <h2 className="text-lg font-bold text-ink-dark">Owner Invoice — {viewPurchase.invoice_no || viewPurchase.id}</h2>
                <p className="text-xs text-text-muted">Supplier: {viewPurchase.supplier_name || '—'} | Date: {viewPurchase.invoice_date || '—'}</p>
              </div>
              <button type="button" onClick={() => setViewPurchase(null)} className="rounded-lg px-2 py-1 text-text-muted hover:bg-background-alt">✕</button>
            </div>
            <div className="flex-1 overflow-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="border-b border-silver-muted/60 text-text-muted">
                  <tr><th className="pb-2 pr-3">Product</th><th className="pb-2 pr-3">Brand</th><th className="pb-2 pr-3">Color</th><th className="pb-2 pr-3">IMEI / SL</th><th className="pb-2 pr-3">Qty</th><th className="pb-2 pr-3">Purchase Price</th><th className="pb-2">MRP</th></tr>
                </thead>
                <tbody className="divide-y divide-silver-muted/40">
                  {(viewPurchase.items ?? []).map((item, idx) => (
                    <tr key={idx}>
                      <td className="py-2 pr-3 font-medium text-ink-dark">{item.productName || '—'}</td>
                      <td className="py-2 pr-3">{item.brand || '—'}</td>
                      <td className="py-2 pr-3">{item.color || '—'}</td>
                      <td className="py-2 pr-3">{item.imei || '—'}</td>
                      <td className="py-2 pr-3">{item.qty ?? 1}</td>
                      <td className="py-2 pr-3">{item.cost ?? '0'}</td>
                      <td className="py-2">{item.sale ?? '0'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <div className="flex justify-end">
              <button type="button" onClick={() => setViewPurchase(null)} className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand">Close</button>
            </div>
          </div>
        </div>
      ) : null}

      {distributePurchase ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4" onClick={() => setDistributePurchase(null)}>
          <div className="flex max-h-[86vh] w-[92vw] max-w-4xl flex-col rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4" onClick={(e) => e.stopPropagation()}>
            <div className="flex items-center justify-between">
              <div>
                <h2 className="text-lg font-bold text-ink-dark">Distribute — Invoice {distributePurchase.invoice_no || distributePurchase.id}</h2>
                <p className="text-xs text-text-muted">Select which products to distribute, how many, and to which store.</p>
              </div>
              <button type="button" onClick={() => setDistributePurchase(null)} className="rounded-lg px-2 py-1 text-text-muted hover:bg-background-alt">✕</button>
            </div>
            <label className="block max-w-sm">
              <span className="mb-1 block text-xs font-bold text-text-muted">Store *</span>
              <select value={distributeStoreId} onChange={(e) => setDistributeStoreId(e.target.value)} className={inputClass}>
                <option value="">Select Store</option>
                {stores.map((s) => (<option key={s.id} value={s.id}>{s.name}</option>))}
              </select>
            </label>
            <div className="flex-1 overflow-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="border-b border-silver-muted/60 text-text-muted">
                  <tr><th className="pb-2 pr-3">Select</th><th className="pb-2 pr-3">Product</th><th className="pb-2 pr-3">Brand</th><th className="pb-2 pr-3">Color</th><th className="pb-2 pr-3">IMEI / SL</th><th className="pb-2 pr-3">Remaining</th><th className="pb-2">Distribute Qty</th></tr>
                </thead>
                <tbody className="divide-y divide-silver-muted/40">
                  {(distributePurchase.items ?? []).map((item, idx) => {
                    const remaining = itemRemaining(distributePurchase, item)
                    const sel = distributeSelection[idx] ?? { checked: false, qty: remaining }
                    return (
                      <tr key={idx} className={remaining === 0 ? 'opacity-50' : ''}>
                        <td className="py-2 pr-3">
                          <input type="checkbox" disabled={remaining === 0} checked={sel.checked} onChange={(e) => setDistributeSelection((prev) => ({ ...prev, [idx]: { ...sel, checked: e.target.checked } }))} className="h-4 w-4 accent-[#1689D8]" />
                        </td>
                        <td className="py-2 pr-3 font-medium text-ink-dark">{item.productName || '—'}</td>
                        <td className="py-2 pr-3">{item.brand || '—'}</td>
                        <td className="py-2 pr-3">{item.color || '—'}</td>
                        <td className="py-2 pr-3">{item.imei || '—'}</td>
                        <td className="py-2 pr-3">{remaining} / {item.qty ?? 0}</td>
                        <td className="py-2">
                          <input type="number" min={0} max={remaining} disabled={!sel.checked || remaining === 0} value={sel.qty} onChange={(e) => setDistributeSelection((prev) => ({ ...prev, [idx]: { ...sel, qty: Math.min(Math.max(Number(e.target.value) || 0, 0), remaining) } }))} className="w-24 rounded-lg border border-white/80 bg-white/80 px-2 py-1.5 text-sm text-ink-dark disabled:opacity-50" />
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
            <div className="flex justify-end gap-2">
              <button type="button" onClick={() => setDistributePurchase(null)} className="rounded-xl border border-white/80 bg-white/70 px-5 py-2 text-sm font-semibold text-ink-dark hover:bg-white">Cancel</button>
              <button type="button" disabled={distributing} onClick={() => void submitDistribute()} className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand disabled:opacity-60">
                {distributing ? 'Distributing…' : 'Distribute'}
              </button>
            </div>
          </div>
        </div>
      ) : null}

      {deletePurchase ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4" onClick={() => setDeletePurchase(null)}>
          <div className="w-full max-w-md rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4" onClick={(e) => e.stopPropagation()}>
            <h2 className="text-lg font-bold text-ink-dark">Are You Sure To Delete This Invoice?</h2>
            <p className="text-sm text-text-muted">Invoice {deletePurchase.invoice_no || deletePurchase.id} will be deleted from My Inventory.</p>
            <div className="flex justify-end gap-2">
              <button type="button" onClick={() => setDeletePurchase(null)} className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand">No</button>
              <button type="button" onClick={() => void submitDelete()} className="rounded-xl bg-accent-coral px-5 py-2 text-sm font-semibold text-white">Yes</button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  )
}
