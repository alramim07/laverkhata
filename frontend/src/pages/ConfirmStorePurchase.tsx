import { useEffect, useState } from 'react'
import { api, type OwnerSummary } from '../api/client'

interface PendingPurchase {
  id: string
  invoice_no?: string
  supplier_name?: string
  store_id: string
  store_name: string
  status?: string
  expected_quantity?: number
  items?: Array<{
    productName?: string
    color?: string
    imei?: string
    qty?: number
    cost?: string | number
    sale?: string | number
  }>
}

export default function ConfirmStorePurchase() {
  const [rows, setRows] = useState<PendingPurchase[]>([])
  const [loading, setLoading] = useState(true)
  const [selected, setSelected] = useState<PendingPurchase | null>(null)
  const [toast, setToast] = useState<string | null>(null)

  async function loadAll() {
    try {
      setLoading(true)
      const summary = await api<OwnerSummary>('/api/v1/owner/summary')
      const all: PendingPurchase[] = []
      await Promise.all(
        summary.store_list.map(async (store) => {
          const res = await api<{ data?: PendingPurchase[] } | PendingPurchase[]>(
            `/api/v1/purchases?store_id=${encodeURIComponent(store.id)}`,
          ).catch(() => [])
          const list = Array.isArray(res) ? res : (res.data ?? [])
          for (const p of list) {
            if (!p.status || p.status === 'pending' || p.status === 'draft' || p.status === 'submitted') {
              all.push({ ...p, store_id: store.id, store_name: store.name })
            }
          }
        }),
      )
      setRows(all)
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    void loadAll()
  }, [])

  async function handleConfirm(p: PendingPurchase) {
    try {
      await api(`/api/v1/purchases/${p.id}/approve`, {
        method: 'POST',
        body: JSON.stringify({ store_id: p.store_id }),
      })
      setToast(`Invoice ${p.invoice_no || p.id} confirmed and added to ${p.store_name} Stock List.`)
      setRows((prev) => prev.filter((r) => r.id !== p.id))
      setSelected(null)
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not confirm purchase.')
    }
  }

  async function handleReject(p: PendingPurchase) {
    try {
      await api(`/api/v1/purchases/${p.id}/reject`, {
        method: 'POST',
        body: JSON.stringify({ store_id: p.store_id, reason: 'Rejected by Super Admin' }),
      })
      setToast(`${p.invoice_no || p.id} got Rejected`)
      setRows((prev) => prev.filter((r) => r.id !== p.id))
      setSelected(null)
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not reject purchase.')
    }
  }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Owner Approval</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Confirm Store Purchase</h1>
      </div>

      {toast ? (
        <div className="fixed top-20 right-6 z-50 rounded-2xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-3 text-sm font-medium text-white shadow-brand">
          {toast}
        </div>
      ) : null}

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] overflow-x-auto">
        {loading ? (
          <p className="py-6 text-center text-sm text-text-muted">Loading pending store purchases…</p>
        ) : (
          <table className="min-w-full text-left text-sm">
            <thead className="border-b border-silver-muted/60 text-text-muted">
              <tr>
                <th className="pb-2.5 pr-4">Invoice No</th>
                <th className="pb-2.5 pr-4">Store Name</th>
                <th className="pb-2.5 text-right">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {rows.length === 0 ? (
                <tr>
                  <td colSpan={3} className="py-6 text-center text-text-muted">
                    No pending store purchases.
                  </td>
                </tr>
              ) : (
                rows.map((p) => (
                  <tr key={p.id}>
                    <td className="py-3 pr-4 font-medium text-ink-dark">{p.invoice_no || p.id}</td>
                    <td className="py-3 pr-4 text-text-muted">{p.store_name}</td>
                    <td className="py-3 text-right">
                      <button
                        type="button"
                        onClick={() => setSelected(p)}
                        className="rounded-lg bg-brand-primary/10 px-3 py-1.5 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20"
                      >
                        View
                      </button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        )}
      </section>

      {selected ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4">
          <div className="w-full max-w-2xl rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-6 shadow-2xl space-y-4">
            <div className="flex items-center justify-between">
              <div>
                <h2 className="text-lg font-bold text-ink-dark">
                  Purchase Products — {selected.invoice_no || selected.id}
                </h2>
                <p className="text-xs text-text-muted">
                  Store: {selected.store_name} | Supplier: {selected.supplier_name || '—'}
                </p>
              </div>
              <button
                type="button"
                onClick={() => setSelected(null)}
                className="rounded-lg px-2 py-1 text-text-muted hover:bg-background-alt"
              >
                ✕
              </button>
            </div>

            <div className="overflow-x-auto">
              <table className="min-w-full text-left text-sm">
                <thead className="border-b border-silver-muted/60 text-text-muted">
                  <tr>
                    <th className="pb-2 pr-3">Product</th>
                    <th className="pb-2 pr-3">Color</th>
                    <th className="pb-2 pr-3">IMEI / SL</th>
                    <th className="pb-2 pr-3">Qty</th>
                    <th className="pb-2 pr-3">Cost</th>
                    <th className="pb-2">Sale</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-silver-muted/40">
                  {(selected.items ?? []).length === 0 ? (
                    <tr>
                      <td colSpan={6} className="py-4 text-center text-text-muted">
                        Expected Quantity: {selected.expected_quantity ?? 0}
                      </td>
                    </tr>
                  ) : (
                    (selected.items ?? []).map((item, idx) => (
                      <tr key={idx}>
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

            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => void handleReject(selected)}
                className="rounded-xl bg-accent-coral px-4 py-2 text-sm font-semibold text-white hover:opacity-95"
              >
                Reject
              </button>
              <button
                type="button"
                onClick={() => void handleConfirm(selected)}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand"
              >
                Confirm
              </button>
            </div>
          </div>
        </div>
      ) : null}
    </div>
  )
}
