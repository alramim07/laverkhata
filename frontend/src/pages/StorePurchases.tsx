import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, type OwnerSummary } from '../api/client'

interface PurchaseItem {
  id: string
  invoice_no?: string
  supplier_name?: string
  status?: string
  total_cost?: string | number
  created_at?: string
}

export default function StorePurchases() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [storeId, setStoreId] = useState('')
  const [tab, setTab] = useState<'purchase' | 'list' | 'confirm'>('purchase')
  const [purchases, setPurchases] = useState<PurchaseItem[]>([])

  // Purchase form
  const [invNo, setInvNo] = useState('')
  const [invDate, setInvDate] = useState(() => new Date().toISOString().slice(0, 10))
  const [imei, setImei] = useState('')
  const [costPrice, setCostPrice] = useState('')
  const [salePrice, setSalePrice] = useState('')
  const [qty, setQty] = useState(1)
  const [draftRows, setDraftRows] = useState<Array<{ imei: string; qty: number; cost: string; sale: string }>>([])
  const [toast, setToast] = useState<string | null>(null)

  useEffect(() => {
    void (async () => {
      const summary = await api<OwnerSummary>('/api/v1/owner/summary').catch(() => null)
      const matched = summary?.store_list.find((s) => s.slug === storeSlug)
      if (!matched) return
      setStoreId(matched.id)
      const res = await api<{ data?: PurchaseItem[] } | PurchaseItem[]>(`/api/v1/purchases?store_id=${matched.id}`).catch(() => [])
      setPurchases(Array.isArray(res) ? res : (res.data ?? []))
    })()
  }, [storeSlug])

  function addRow() {
    if (!imei.trim()) return
    setDraftRows((prev) => [...prev, { imei: imei.trim(), qty, cost: costPrice, sale: salePrice }])
    setImei('')
  }

  async function savePurchase(e: React.FormEvent) {
    e.preventDefault()
    if (!storeId || !invNo.trim()) return
    try {
      await api('/api/v1/purchases', {
        method: 'POST',
        body: JSON.stringify({
          store_id: storeId,
          invoice_no: invNo.trim(),
          invoice_date: invDate,
          items: draftRows,
        }),
      })
      setToast('Purchase saved to pending list.')
      setDraftRows([])
      setInvNo('')
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not save purchase.')
    }
  }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">7. Stock Purchase History</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Purchases & Approvals</h1>
      </div>

      {toast ? (
        <div className="fixed top-20 right-6 z-50 rounded-2xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-3 text-sm font-medium text-white shadow-brand">
          {toast}
        </div>
      ) : null}

      <div className="flex flex-wrap gap-2">
        {(['purchase', 'list', 'confirm'] as const).map((t) => (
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
            {t === 'purchase' ? 'Purchase' : t === 'list' ? 'Purchase List' : 'Purchase Confirm'}
          </button>
        ))}
      </div>

      {tab === 'purchase' ? (
        <form
          onSubmit={(e) => void savePurchase(e)}
          className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4"
        >
          <div className="grid gap-4 sm:grid-cols-3">
            <input
              type="text"
              value={invNo}
              onChange={(e) => setInvNo(e.target.value)}
              placeholder="Invoice No *"
              required
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <input
              type="date"
              value={invDate}
              onChange={(e) => setInvDate(e.target.value)}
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
              placeholder="IMEI / Barcode / SL Scan"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <input
              type="number"
              value={costPrice}
              onChange={(e) => setCostPrice(e.target.value)}
              placeholder="Cost Price"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <div className="flex gap-2">
              <input
                type="number"
                value={salePrice}
                onChange={(e) => setSalePrice(e.target.value)}
                placeholder="Sale Price"
                className="flex-1 rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
              />
              <button
                type="button"
                onClick={addRow}
                className="rounded-xl bg-brand-primary px-4 py-2 text-sm font-bold text-white"
              >
                +
              </button>
            </div>
          </div>

          {draftRows.length > 0 ? (
            <div className="text-xs text-text-muted">
              {draftRows.length} item(s) added to draft purchase.
            </div>
          ) : null}

          <button
            type="submit"
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand"
          >
            Save Purchase
          </button>
        </form>
      ) : (
        <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
          <table className="min-w-full text-left text-sm">
            <thead className="border-b border-silver-muted/60 text-text-muted">
              <tr>
                <th className="pb-2 pr-4">Invoice No</th>
                <th className="pb-2 pr-4">Supplier</th>
                <th className="pb-2 pr-4">Status</th>
                <th className="pb-2">Total Cost</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {purchases
                .filter((p) => (tab === 'confirm' ? p.status === 'pending' : true))
                .map((p) => (
                  <tr key={p.id}>
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{p.invoice_no || p.id}</td>
                    <td className="py-2.5 pr-4 text-text-muted">{p.supplier_name || '—'}</td>
                    <td className="py-2.5 pr-4 text-brand-deep font-semibold">{p.status || 'pending'}</td>
                    <td className="py-2.5 text-ink-dark">{p.total_cost ?? '0.00'}</td>
                  </tr>
                ))}
            </tbody>
          </table>
        </section>
      )}
    </div>
  )
}
