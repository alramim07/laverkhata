import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, type OwnerSummary } from '../api/client'

interface CategoryItem {
  id: string
  name: string
  total_quantity?: number
}

export default function StoreCategories() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [storeId, setStoreId] = useState('')
  const [items, setItems] = useState<CategoryItem[]>([])
  const [name, setName] = useState('')

  useEffect(() => {
    void (async () => {
      const summary = await api<OwnerSummary>('/api/v1/owner/summary').catch(() => null)
      const matched = summary?.store_list.find((s) => s.slug === storeSlug)
      if (!matched) return
      setStoreId(matched.id)
      const res = await api<{ data?: CategoryItem[] } | CategoryItem[]>(`/api/v1/categories?store_id=${matched.id}`).catch(() => [])
      setItems(Array.isArray(res) ? res : (res.data ?? []))
    })()
  }, [storeSlug])

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault()
    if (!storeId || !name.trim()) return
    const created = await api<CategoryItem>('/api/v1/categories', {
      method: 'POST',
      body: JSON.stringify({ store_id: storeId, name: name.trim() }),
    })
    setItems((prev) => [...prev, created])
    setName('')
  }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">4. Categories</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Product Categories</h1>
      </div>

      <form onSubmit={(e) => void handleAdd(e)} className="flex gap-3">
        <input
          type="text"
          value={name}
          onChange={(e) => setName(e.target.value)}
          placeholder="New category name"
          required
          className="flex-1 max-w-sm rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark"
        />
        <button
          type="submit"
          className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand"
        >
          + Add Category
        </button>
      </form>

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
        <table className="min-w-full text-left text-sm">
          <thead className="border-b border-silver-muted/60 text-text-muted">
            <tr>
              <th className="pb-2 pr-4">Category Name</th>
              <th className="pb-2">Total Quantity</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-silver-muted/40">
            {items.map((c) => (
              <tr key={c.id}>
                <td className="py-2.5 pr-4 font-medium text-ink-dark">{c.name}</td>
                <td className="py-2.5 text-text-muted">{c.total_quantity ?? 0}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </div>
  )
}
