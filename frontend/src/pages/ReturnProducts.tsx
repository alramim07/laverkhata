import { useEffect, useMemo, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId, type OwnerSummary } from '../api/client'

interface ReturnProduct {
  id: string
  invoice_number?: string | null
  store_id?: string
  store_name?: string | null
  product_name: string
  imei?: string | null
  quantity?: number
  amount?: string | number
  reason?: string | null
  remarks?: string | null
  return_action?: string | null
  status?: string | null
  deleted_by?: string | null
  deleted_by_name?: string | null
  returned_at?: string | null
}

type Period = 'daily' | 'monthly' | 'yearly'
const PER_PAGE = 25

function inPeriod(dateStr: string | null | undefined, period: Period): boolean {
  if (!dateStr) return false
  const d = new Date(dateStr)
  if (Number.isNaN(d.getTime())) return false
  const now = new Date()
  if (period === 'daily')
    return d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth() && d.getDate() === now.getDate()
  if (period === 'monthly') return d.getFullYear() === now.getFullYear() && d.getMonth() === now.getMonth()
  return d.getFullYear() === now.getFullYear()
}

function actionLabel(item: ReturnProduct): string {
  const raw = (item.return_action || item.status || '').toLowerCase()
  if (raw.includes('stock')) return 'Added to Stock'
  return 'Return Product'
}

function escapeHtml(value: string): string {
  return value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
}

function csvCell(value: string | number): string {
  const text = String(value)
  return /[",\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text
}

export default function ReturnProducts() {
  const { storeSlug } = useParams<{ storeSlug?: string }>()
  const isOwnerView = !storeSlug
  const [stores, setStores] = useState<OwnerSummary['store_list']>([])
  const [storeId, setStoreId] = useState('all')
  const [items, setItems] = useState<ReturnProduct[]>([])
  const [search, setSearch] = useState('')
  const [period, setPeriod] = useState<Period>('daily')
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [message, setMessage] = useState<string | null>(null)

  async function load(targetStoreId?: string) {
    try {
      setLoading(true)
      const query =
        targetStoreId && targetStoreId !== 'all'
          ? `?store_id=${encodeURIComponent(targetStoreId)}`
          : ''
      const data = await api<{ data?: ReturnProduct[] } | ReturnProduct[]>(
        `/api/v1/return-products${query}`,
      )
      setItems(Array.isArray(data) ? data : (data.data ?? []))
    } catch (err) {
      setItems([])
      setMessage(err instanceof Error ? err.message : 'Could not load return products.')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    void (async () => {
      if (storeSlug) {
        const targetId = await resolveStoreId(storeSlug).catch(() => '')
        await load(targetId || undefined)
        return
      }
      try {
        const summary = await api<OwnerSummary>('/api/v1/owner/summary')
        setStores(summary.store_list)
      } catch {
        // store filter is optional
      }
      await load('all')
    })()
  }, [storeSlug])

  const periodItems = useMemo(() => items.filter((i) => inPeriod(i.returned_at, period)), [items, period])
  const totalCount = periodItems.reduce((sum, i) => sum + (Number(i.quantity) || 1), 0)
  const totalAmount = periodItems.reduce((sum, i) => sum + (Number(i.amount) || 0), 0)

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    if (!q) return items
    return items.filter((item) =>
      [item.invoice_number, item.product_name, item.imei, item.store_name, item.remarks, item.reason, item.deleted_by_name, item.deleted_by]
        .filter(Boolean)
        .some((value) => String(value).toLowerCase().includes(q)),
    )
  }, [items, search])

  const totalPages = Math.max(Math.ceil(filtered.length / PER_PAGE), 1)
  const safePage = Math.min(page, totalPages)
  const paged = filtered.slice((safePage - 1) * PER_PAGE, safePage * PER_PAGE)
  const pageWindow = (() => {
    const pages: Array<number | '…'> = []
    for (let p = 1; p <= totalPages; p++) {
      if (p === 1 || p === totalPages || Math.abs(p - safePage) <= 1) pages.push(p)
      else if (pages[pages.length - 1] !== '…') pages.push('…')
    }
    return pages
  })()

  const periodLabel = period === 'daily' ? "Today's" : period === 'monthly' ? "This Month's" : "This Year's"
  const periodName = period === 'daily' ? 'Daily' : period === 'monthly' ? 'Monthly' : 'Yearly'
  const selectedStoreName = !isOwnerView
    ? items[0]?.store_name || 'Store'
    : storeId === 'all'
      ? 'All Stores'
      : stores.find((s) => s.id === storeId)?.name || 'Store'
  // Export respects store filter (items already store-scoped), period tab and search.
  const exportRows = filtered.filter((i) => inPeriod(i.returned_at, period))
  const exportTotals = exportRows.reduce(
    (acc, i) => ({
      qty: acc.qty + (Number(i.quantity) || 1),
      amount: acc.amount + (Number(i.amount) || 0),
    }),
    { qty: 0, amount: 0 },
  )

  function exportExcel() {
    const header = ['Invoice No', 'Store', 'Product', 'IMEI', 'Qty', 'Amount', 'Status', 'Remarks', 'Deleted By', 'Returned At']
    const lines = [header.map(csvCell).join(',')]
    for (const item of exportRows) {
      lines.push(
        [
          item.invoice_number || '',
          item.store_name || selectedStoreName,
          item.product_name,
          item.imei || '',
          item.quantity ?? 1,
          (Number(item.amount) || 0).toFixed(2),
          actionLabel(item),
          item.remarks || item.reason || '',
          item.deleted_by_name || item.deleted_by || '',
          item.returned_at ? new Date(item.returned_at).toLocaleString() : '',
        ]
          .map(csvCell)
          .join(','),
      )
    }
    lines.push(['Total', '', '', '', exportTotals.qty, exportTotals.amount.toFixed(2), '', '', '', ''].map(csvCell).join(','))
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `return-products-${period}-${selectedStoreName.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.csv`
    document.body.appendChild(link)
    link.click()
    link.remove()
    URL.revokeObjectURL(url)
  }

  function exportPdf() {
    const printWindow = window.open('', '_blank')
    if (!printWindow) return
    const bodyRows = exportRows
      .map(
        (item) =>
          `<tr><td>${escapeHtml(item.invoice_number || '')}</td><td>${escapeHtml(item.store_name || selectedStoreName)}</td><td>${escapeHtml(item.product_name)}</td><td>${escapeHtml(item.imei || '')}</td><td class="num">${item.quantity ?? 1}</td><td class="num">${(Number(item.amount) || 0).toFixed(2)}</td><td>${escapeHtml(actionLabel(item))}</td><td>${escapeHtml(item.remarks || item.reason || '')}</td><td>${escapeHtml(item.deleted_by_name || item.deleted_by || '')}</td><td>${escapeHtml(item.returned_at ? new Date(item.returned_at).toLocaleString() : '')}</td></tr>`,
      )
      .join('')
    printWindow.document.write(`<!DOCTYPE html>
<html><head><title>Return Products Report</title><style>
body{font-family:Arial,sans-serif;color:#111;padding:24px}
h1{margin:0 0 4px;font-size:22px} p{margin:2px 0;color:#444;font-size:13px}
table{width:100%;border-collapse:collapse;margin-top:16px;font-size:12px}
th,td{border:1px solid #ccc;padding:7px;text-align:left} th{background:#f0f6fc}
.num{text-align:right} tfoot td{font-weight:bold;background:#f0f6fc}
.summary{margin-top:12px;font-size:14px}
</style></head><body>
<h1>Return Products Report</h1>
<p>Store: ${escapeHtml(selectedStoreName)}</p>
<p>Period: ${escapeHtml(periodName)}</p>
<p>Date: ${escapeHtml(new Date().toLocaleString())}</p>
<p class="summary">Total Return Products: ${exportTotals.qty} &nbsp;|&nbsp; Total Return Amount: ${exportTotals.amount.toFixed(2)}</p>
<table><thead><tr><th>Invoice No</th><th>Store</th><th>Product</th><th>IMEI</th><th class="num">Qty</th><th class="num">Amount</th><th>Status</th><th>Remarks</th><th>Deleted By</th><th>Returned At</th></tr></thead>
<tbody>${bodyRows || '<tr><td colspan="10">No return products in this period.</td></tr>'}</tbody>
<tfoot><tr><td>Total</td><td></td><td></td><td></td><td class="num">${exportTotals.qty}</td><td class="num">${exportTotals.amount.toFixed(2)}</td><td></td><td></td><td></td><td></td></tr></tfoot></table>
</body></html>`)
    printWindow.document.close()
    printWindow.focus()
    printWindow.print()
  }

  return (
    <div className="space-y-6">
      <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Stock Management</p>
          <h1 className="mt-1 text-3xl font-bold text-ink-dark">Return Products</h1>
          <p className="mt-1 text-sm text-text-muted">
            {isOwnerView
              ? 'Products returned from refunded or deleted invoices, across all stores.'
              : 'Products returned from refunded or deleted invoices in this store.'}
          </p>
        </div>
        {isOwnerView && stores.length > 0 ? (
          <select
            value={storeId}
            onChange={(e) => {
              setStoreId(e.target.value)
              setPage(1)
              void load(e.target.value)
            }}
            className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-medium text-ink-dark outline-none focus:border-brand-primary"
          >
            <option value="all">All Stores</option>
            {stores.map((s) => (
              <option key={s.id} value={s.id}>
                {s.name}
              </option>
            ))}
          </select>
        ) : null}
      </div>

      {message ? (
        <div className="rounded-xl border border-brand-primary/30 bg-brand-primary/10 px-4 py-3 text-sm text-brand-deep">
          {message}
        </div>
      ) : null}

      <div className="flex flex-wrap items-center gap-2">
        {(['daily', 'monthly', 'yearly'] as Period[]).map((p) => (
          <button
            key={p}
            type="button"
            onClick={() => setPeriod(p)}
            className={`rounded-xl px-5 py-2.5 text-sm font-bold capitalize ${
              period === p
                ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
                : 'border border-silver-muted bg-white text-ink-dark hover:bg-background-alt'
            }`}
          >
            {p}
          </button>
        ))}
        <div className="ml-auto flex gap-2">
          <button
            type="button"
            disabled={loading || exportRows.length === 0}
            onClick={exportExcel}
            className="rounded-xl border border-silver-muted bg-white px-5 py-2.5 text-sm font-bold text-ink-dark hover:bg-background-alt disabled:opacity-50"
          >
            Export Excel
          </button>
          <button
            type="button"
            disabled={loading || exportRows.length === 0}
            onClick={exportPdf}
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-bold text-white shadow-brand disabled:opacity-50"
          >
            Export PDF
          </button>
        </div>
      </div>

      <div className="grid gap-4 sm:grid-cols-2">
        <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
          <p className="text-sm text-text-muted">{periodLabel} Total Return Products</p>
          <p className="mt-2 text-3xl font-bold text-ink-dark">{totalCount}</p>
        </div>
        <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
          <p className="text-sm text-text-muted">{periodLabel} Total Return Amount</p>
          <p className="mt-2 text-3xl font-bold text-ink-dark">{totalAmount.toFixed(2)}</p>
        </div>
      </div>

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <h2 className="text-lg font-semibold text-ink-dark">Return List</h2>
          <div className="flex w-full gap-2 sm:max-w-md">
            <input
              type="text"
              value={search}
              onChange={(e) => {
                setSearch(e.target.value)
                setPage(1)
              }}
              placeholder="Search invoice, product, IMEI, store or remarks"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
            {search ? (
              <button
                type="button"
                onClick={() => {
                  setSearch('')
                  setPage(1)
                }}
                className="shrink-0 rounded-xl border border-silver-muted bg-white px-4 py-2.5 text-sm font-bold text-ink-dark hover:bg-background-alt"
              >
                Clear
              </button>
            ) : null}
          </div>
        </div>
        {loading ? (
          <p className="py-8 text-center text-sm text-text-muted">Loading return products…</p>
        ) : filtered.length === 0 ? (
          <div className="rounded-2xl border-2 border-dashed border-silver-muted bg-white/40 px-6 py-10 text-center">
            <p className="text-base font-medium text-ink-dark">No return products</p>
            <p className="mt-1 text-sm text-text-muted">
              {search
                ? 'No return product matches your search.'
                : 'When a refund comes in or an invoice is deleted, the returned products will appear here.'}
            </p>
          </div>
        ) : (
          <>
            <div className="overflow-x-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="border-b border-silver-muted/60 text-text-muted">
                  <tr>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Invoice No</th>
                    {isOwnerView ? <th className="pb-3 pr-4 font-medium text-ink-dark">Store</th> : null}
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Product</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">IMEI</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Qty</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Amount</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Status</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Remarks</th>
                    <th className="pb-3 pr-4 font-medium text-ink-dark">Deleted By</th>
                    <th className="pb-3 font-medium text-ink-dark">Returned At</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted/40">
                  {paged.map((item) => {
                    const label = actionLabel(item)
                    return (
                      <tr key={item.id} className="hover:bg-white/50 transition-colors">
                        <td className="py-3 pr-4 font-medium text-ink-dark">{item.invoice_number || '—'}</td>
                        {isOwnerView ? <td className="py-3 pr-4 text-text-muted">{item.store_name || '—'}</td> : null}
                        <td className="py-3 pr-4 font-medium text-ink-dark">{item.product_name}</td>
                        <td className="py-3 pr-4 text-text-muted">{item.imei || '—'}</td>
                        <td className="py-3 pr-4 font-semibold text-ink-dark">{item.quantity ?? 1}</td>
                        <td className="py-3 pr-4 text-text-muted">{(Number(item.amount) || 0).toFixed(2)}</td>
                        <td className="py-3 pr-4">
                          <span className={`rounded-full px-2.5 py-1 text-xs font-bold ${label === 'Added to Stock' ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'}`}>
                            {label}
                          </span>
                        </td>
                        <td className="max-w-[180px] truncate py-3 pr-4 text-text-muted" title={item.remarks || item.reason || ''}>
                          {item.remarks || item.reason || '—'}
                        </td>
                        <td className="py-3 pr-4 text-text-muted">{item.deleted_by_name || item.deleted_by || '—'}</td>
                        <td className="py-3 text-text-muted">
                          {item.returned_at ? new Date(item.returned_at).toLocaleString() : '—'}
                        </td>
                      </tr>
                    )
                  })}
                </tbody>
              </table>
            </div>
            <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
              <p className="text-sm font-medium text-text-muted">
                Showing {(safePage - 1) * PER_PAGE + 1}–{Math.min(safePage * PER_PAGE, filtered.length)} of {filtered.length} return products
              </p>
              {totalPages > 1 ? (
                <div className="flex items-center gap-1.5">
                  <button type="button" disabled={safePage <= 1} onClick={() => setPage(safePage - 1)} className="rounded-lg border border-silver-muted bg-white px-3.5 py-1.5 text-xs font-bold text-ink-dark hover:bg-background-alt disabled:opacity-50">Previous</button>
                  {pageWindow.map((p, idx) =>
                    p === '…' ? (
                      <span key={`ellipsis-${idx}`} className="px-1 text-sm text-text-muted">…</span>
                    ) : (
                      <button
                        key={p}
                        type="button"
                        onClick={() => setPage(p)}
                        className={`rounded-lg px-3.5 py-1.5 text-xs font-bold ${p === safePage ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand' : 'border border-silver-muted bg-white text-ink-dark hover:bg-background-alt'}`}
                      >
                        {p}
                      </button>
                    ),
                  )}
                  <button type="button" disabled={safePage >= totalPages} onClick={() => setPage(safePage + 1)} className="rounded-lg border border-silver-muted bg-white px-3.5 py-1.5 text-xs font-bold text-ink-dark hover:bg-background-alt disabled:opacity-50">Next</button>
                </div>
              ) : null}
            </div>
          </>
        )}
      </section>
    </div>
  )
}
