import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, type OwnerSummary } from '../api/client'

interface BrandItem {
  id: string
  name: string
  total_products?: number
  category_count?: number
}

export default function StoreBrands() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [storeId, setStoreId] = useState('')
  const [items, setItems] = useState<BrandItem[]>([])
  const [name, setName] = useState('')

  useEffect(() => {
    void (async () => {
      const summary = await api<OwnerSummary>('/api/v1/owner/summary').catch(() => null)
      const matched = summary?.store_list.find((s) => s.slug === storeSlug)
      if (!matched) return
      setStoreId(matched.id)
      const res = await api<{ data?: BrandItem[] } | BrandItem[]>(`/api/v1/brands?store_id=${matched.id}`).catch(() => [])
      setItems(Array.isArray(res) ? res : (res.data ?? []))
    })()
  }, [storeSlug])

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault()
    if (!storeId || !name.trim()) return
    const created = await api<BrandItem>('/api/v1/brands', {
      method: 'POST',
      body: JSON.stringify({ store_id: storeId, name: name.trim() }),
    })
    setItems((prev) => [...prev, created])
    setName('')
  }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">5. Brands</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Product Brands</h1>
      </div>

      <form onSubmit={(e) => void handleAdd(e)} className="flex gap-3">
        <input
          type="text"
          value={name}
          onChange={(e) => setName(e.target.value)}
          placeholder="New brand name"
          required
          className="flex-1 max-w-sm rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark"
        />
        <button
          type="submit"
          className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand"
        >
          + Add Brand
        </button>
      </form>

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
        <table className="min-w-full text-left text-sm">
          <thead className="border-b border-silver-muted/60 text-text-muted">
            <tr>
              <th className="pb-2 pr-4">Brand Name</th>
              <th className="pb-2 pr-4">Total Products</th>
              <th className="pb-2">Categories</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-silver-muted/40">
            {items.map((b) => (
              <tr key={b.id}>
                <td className="py-2.5 pr-4 font-medium text-ink-dark">{b.name}</td>
                <td className="py-2.5 pr-4 text-text-muted">{b.total_products ?? 0}</td>
                <td className="py-2.5 text-text-muted">{b.category_count ?? 0}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </div>
  )
}
