import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from '../components/Pagination'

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
  const [adding, setAdding] = useState(false)
  const [toast, setToast] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [page, setPage] = useState(1)

  useEscapeClose(toast !== null, () => setToast(null))

  useEffect(() => {
    if (!toast) return
    const timer = window.setTimeout(() => setToast(null), 4000)
    return () => window.clearTimeout(timer)
  }, [toast])

  useEffect(() => {
    setPage(1)
    void (async () => {
      const targetId = await resolveStoreId(storeSlug)
      if (!targetId) return
      setStoreId(targetId)
      const res = await api<{ data?: BrandItem[] } | BrandItem[]>(`/api/v1/brands?store_id=${targetId}`).catch(() => [])
      setItems(Array.isArray(res) ? res : (res.data ?? []))
    })()
  }, [storeSlug])

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault()
    const brandName = name.trim()
    if (!storeId || !brandName || adding) return
    try {
      setAdding(true)
      setError(null)
      const res = await api<{ data?: BrandItem } | BrandItem>('/api/v1/brands', {
        method: 'POST',
        body: JSON.stringify({ store_id: storeId, name: brandName }),
      })
      const created = (res as { data?: BrandItem }).data ?? (res as BrandItem)
      setItems((prev) =>
        [
          ...prev,
          {
            ...created,
            name: created.name || brandName,
            total_products: created.total_products ?? 0,
            category_count: created.category_count ?? 0,
          },
        ].sort((a, b) => a.name.localeCompare(b.name)),
      )
      setName('')
      setToast(`Brand "${created.name || brandName}" added successfully.`)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not add brand.')
    } finally {
      setAdding(false)
    }
  }

  const totalPages = Math.max(1, Math.ceil(items.length / PAGE_SIZE))
  const safePage = Math.min(Math.max(1, page), totalPages)
  const paged = items.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Brands</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Product Brands</h1>
      </div>

      {error ? (
        <div className="rounded-xl border border-accent-coral/30 bg-accent-coral/10 px-4 py-3 text-sm text-accent-coral" role="alert">
          {error}
        </div>
      ) : null}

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
          disabled={adding}
          className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
        >
          {adding ? 'Adding…' : '+ Add Brand'}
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
            {paged.map((b) => (
              <tr key={b.id}>
                <td className="py-2.5 pr-4 font-medium text-ink-dark">{b.name}</td>
                <td className="py-2.5 pr-4 text-text-muted">{b.total_products ?? 0}</td>
                <td className="py-2.5 text-text-muted">{b.category_count ?? 0}</td>
              </tr>
            ))}
          </tbody>
        </table>
        <Pagination page={safePage} total={items.length} onPageChange={setPage} />
      </section>

      {toast ? (
        <div className="fixed bottom-6 right-6 z-[70] flex items-center gap-3 rounded-2xl bg-ink-dark px-5 py-3.5 text-sm font-medium text-white shadow-2xl">
          <span>{toast}</span>
          <button type="button" onClick={() => setToast(null)} aria-label="Close" className="text-white/70 hover:text-white">
            ✕
          </button>
        </div>
      ) : null}
    </div>
  )
}
