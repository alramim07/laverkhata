import { useEffect, useMemo, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId } from '../api/client'
import Pagination, { PAGE_SIZE } from '../components/Pagination'

interface WarrantyItem {
  id?: string
  status?: string
  product_name?: string
  imei?: string | null
  customer_name?: string | null
  customer_mobile?: string | null
  customer_number?: string | null
  invoice_number?: string | null
  receipt_no?: string | null
  sale_date?: string | null
  purchase_date?: string | null
  warranty_end?: string | null
  expires_at?: string | null
  model?: string
  brand?: string
}

function formatDate(value?: string | null): string {
  if (!value) return '—'
  const date = new Date(value)
  if (Number.isNaN(date.getTime())) return value
  return date.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' })
}

function isAvailable(item: WarrantyItem): boolean {
  const status = (item.status || '').toLowerCase()
  if (status === 'available' || status === 'active') return true
  if (status === 'unavailable' || status === 'expired' || status === 'inactive') return false
  const end = item.warranty_end || item.expires_at
  if (end) return new Date(end).getTime() >= Date.now()
  return false
}

export default function StoreWarranties() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [items, setItems] = useState<WarrantyItem[]>([])
  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState<'all' | 'available' | 'unavailable'>('all')
  const [loading, setLoading] = useState(true)
  const [page, setPage] = useState(1)

  useEffect(() => {
    setPage(1)
    void (async () => {
      setLoading(true)
      const targetId = await resolveStoreId(storeSlug)
      if (!targetId) {
        setLoading(false)
        return
      }
      const res = await api<{ data?: WarrantyItem[] } | WarrantyItem[]>(
        `/api/v1/warranties?store_id=${encodeURIComponent(targetId)}`,
      ).catch(() => [])
      setItems(Array.isArray(res) ? res : (res.data ?? []))
      setLoading(false)
    })()
  }, [storeSlug])

  const filtered = useMemo(() => {
    const query = search.trim().toLowerCase()
    return items.filter((item) => {
      const available = isAvailable(item)
      if (statusFilter === 'available' && !available) return false
      if (statusFilter === 'unavailable' && available) return false
      if (!query) return true
      const haystack = [
        item.invoice_number,
        item.receipt_no,
        item.product_name,
        item.imei,
        item.customer_name,
        item.customer_mobile,
        item.customer_number,
        item.brand,
        item.model,
      ]
        .filter(Boolean)
        .join(' ')
        .toLowerCase()
      return haystack.includes(query)
    })
  }, [items, search, statusFilter])

  const totalPages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE))
  const safePage = Math.min(Math.max(1, page), totalPages)
  const paged = filtered.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Warranties</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Warranty Tracking</h1>
        <p className="mt-1 text-sm text-text-muted">
          Showing {filtered.length} of {items.length} warranty records
        </p>
      </div>

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4">
        <div className="flex flex-wrap gap-3">
          <input
            type="text"
            value={search}
            onChange={(e) => { setSearch(e.target.value); setPage(1) }}
            placeholder="Search by Receipt No, Product, IMEI or Customer"
            className="min-w-[260px] flex-1 rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
          />
          <select
            value={statusFilter}
            onChange={(e) => { setStatusFilter(e.target.value as 'all' | 'available' | 'unavailable'); setPage(1) }}
            className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm font-semibold text-ink-dark outline-none focus:border-brand-primary"
          >
            <option value="all">All Status</option>
            <option value="available">Available</option>
            <option value="unavailable">Unavailable</option>
          </select>
          {(search || statusFilter !== 'all') && (
            <button
              type="button"
              onClick={() => {
                setSearch('')
                setStatusFilter('all')
                setPage(1)
              }}
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-bold text-ink-dark hover:bg-white"
            >
              Clear Filters
            </button>
          )}
        </div>

        <Pagination position="top" page={safePage} total={filtered.length} onPageChange={setPage} />
        <div className="overflow-x-auto">
          <table className="min-w-full text-left text-sm">
            <thead className="border-b border-silver-muted/60 text-text-muted">
              <tr>
                <th className="pb-2 pr-4">Product</th>
                <th className="pb-2 pr-4">IMEI</th>
                <th className="pb-2 pr-4">Customer</th>
                <th className="pb-2 pr-4">Receipt No</th>
                <th className="pb-2 pr-4">Sale Date</th>
                <th className="pb-2 pr-4">Warranty End</th>
                <th className="pb-2">Status</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {loading ? (
                <tr>
                  <td colSpan={7} className="py-6 text-center text-text-muted">
                    Loading warranty records…
                  </td>
                </tr>
              ) : filtered.length === 0 ? (
                <tr>
                  <td colSpan={7} className="py-6 text-center text-text-muted">
                    {items.length === 0
                      ? 'No warranty records found.'
                      : 'No warranty records match your search or filter.'}
                  </td>
                </tr>
              ) : (
                paged.map((item, idx) => {
                  const available = isAvailable(item)
                  return (
                    <tr key={item.id || `${item.invoice_number || item.receipt_no || 'warranty'}-${(safePage - 1) * PAGE_SIZE + idx}`} className="hover:bg-white/50 transition-colors">
                      <td className="py-2.5 pr-4 font-medium text-ink-dark">
                        {item.product_name || item.model || '—'}
                        {item.brand ? <span className="block text-xs text-text-muted">{item.brand}</span> : null}
                      </td>
                      <td className="py-2.5 pr-4 text-text-muted">{item.imei || '—'}</td>
                      <td className="py-2.5 pr-4 text-ink-dark">
                        {item.customer_name || '—'}
                        {(item.customer_mobile || item.customer_number) ? (
                          <span className="block text-xs text-text-muted">{item.customer_mobile || item.customer_number}</span>
                        ) : null}
                      </td>
                      <td className="py-2.5 pr-4 font-semibold text-brand-deep">{item.invoice_number || item.receipt_no || '—'}</td>
                      <td className="py-2.5 pr-4 text-text-muted">{formatDate(item.sale_date || item.purchase_date)}</td>
                      <td className="py-2.5 pr-4 text-text-muted">{formatDate(item.warranty_end || item.expires_at)}</td>
                      <td className="py-2.5">
                        <span
                          className={`inline-flex rounded-full px-3 py-1 text-xs font-bold ${
                            available ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-600'
                          }`}
                        >
                          {available ? 'Available' : 'Unavailable'}
                        </span>
                      </td>
                    </tr>
                  )
                })
              )}
            </tbody>
          </table>
        </div>
        <Pagination page={safePage} total={filtered.length} onPageChange={setPage} />
      </section>
    </div>
  )
}
