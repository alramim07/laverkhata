import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, type OwnerSummary } from '../api/client'

interface WarrantyItem {
  id: string
  status: string
  customer_name?: string
  customer_number?: string
  product_name?: string
  model?: string
  brand?: string
  purchase_date?: string
  expires_at?: string
}

export default function StoreWarranties() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [items, setItems] = useState<WarrantyItem[]>([])

  useEffect(() => {
    void (async () => {
      const summary = await api<OwnerSummary>('/api/v1/owner/summary').catch(() => null)
      const matched = summary?.store_list.find((s) => s.slug === storeSlug)
      if (!matched) return
      const res = await api<{ data?: WarrantyItem[] } | WarrantyItem[]>(`/api/v1/warranties?store_id=${matched.id}`).catch(() => [])
      setItems(Array.isArray(res) ? res : (res.data ?? []))
    })()
  }, [storeSlug])

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">6. Warranties</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Warranty Tracking</h1>
      </div>

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] overflow-x-auto">
        <table className="min-w-full text-left text-sm">
          <thead className="border-b border-silver-muted/60 text-text-muted">
            <tr>
              <th className="pb-2 pr-4">Status</th>
              <th className="pb-2 pr-4">Customer</th>
              <th className="pb-2 pr-4">Number</th>
              <th className="pb-2 pr-4">Product</th>
              <th className="pb-2 pr-4">Brand</th>
              <th className="pb-2 pr-4">Purchase Date</th>
              <th className="pb-2">Expire Date</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-silver-muted/40">
            {items.length === 0 ? (
              <tr>
                <td colSpan={7} className="py-6 text-center text-text-muted">
                  No warranty records found.
                </td>
              </tr>
            ) : (
              items.map((w) => (
                <tr key={w.id}>
                  <td className="py-2.5 pr-4 font-semibold text-brand-deep">{w.status}</td>
                  <td className="py-2.5 pr-4 text-ink-dark">{w.customer_name || '—'}</td>
                  <td className="py-2.5 pr-4 text-text-muted">{w.customer_number || '—'}</td>
                  <td className="py-2.5 pr-4 text-ink-dark">{w.product_name || '—'}</td>
                  <td className="py-2.5 pr-4 text-text-muted">{w.brand || '—'}</td>
                  <td className="py-2.5 pr-4 text-text-muted">{w.purchase_date || '—'}</td>
                  <td className="py-2.5 text-text-muted">{w.expires_at || '—'}</td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </section>
    </div>
  )
}
