import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, type OwnerSummary } from '../api/client'

interface PaymentAccount {
  id: string
  name: string
  account_no?: string
  type?: string
  remarks?: string
}

export default function StorePayments() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [storeId, setStoreId] = useState('')
  const [items, setItems] = useState<PaymentAccount[]>([])
  const [name, setName] = useState('')
  const [accountNo, setAccountNo] = useState('')
  const [type, setType] = useState('cash')
  const [remarks, setRemarks] = useState('')

  useEffect(() => {
    void (async () => {
      const summary = await api<OwnerSummary>('/api/v1/owner/summary').catch(() => null)
      const matched = summary?.store_list.find((s) => s.slug === storeSlug)
      if (!matched) return
      setStoreId(matched.id)
      const res = await api<{ data?: PaymentAccount[] } | PaymentAccount[]>(`/api/v1/payment-accounts?store_id=${matched.id}`).catch(() => [])
      setItems(Array.isArray(res) ? res : (res.data ?? []))
    })()
  }, [storeSlug])

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault()
    if (!storeId || !name.trim()) return
    const created = await api<PaymentAccount>('/api/v1/payment-accounts', {
      method: 'POST',
      body: JSON.stringify({ store_id: storeId, name: name.trim(), account_no: accountNo, type, remarks }),
    })
    setItems((prev) => [...prev, created])
    setName('')
    setAccountNo('')
    setRemarks('')
  }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">8. Payment Options</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Payment Accounts</h1>
      </div>

      <form
        onSubmit={(e) => void handleAdd(e)}
        className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] grid gap-4 sm:grid-cols-4"
      >
        <input
          type="text"
          value={name}
          onChange={(e) => setName(e.target.value)}
          placeholder="Name (e.g. bKash / Cash)"
          required
          className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
        />
        <input
          type="text"
          value={accountNo}
          onChange={(e) => setAccountNo(e.target.value)}
          placeholder="Account No"
          className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
        />
        <select
          value={type}
          onChange={(e) => setType(e.target.value)}
          className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
        >
          <option value="cash">Cash</option>
          <option value="bank">Bank</option>
          <option value="mfs">Mobile Banking</option>
        </select>
        <button
          type="submit"
          className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand"
        >
          + Add Option
        </button>
      </form>

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
        <table className="min-w-full text-left text-sm">
          <thead className="border-b border-silver-muted/60 text-text-muted">
            <tr>
              <th className="pb-2 pr-4">Name</th>
              <th className="pb-2 pr-4">Account No</th>
              <th className="pb-2 pr-4">Type</th>
              <th className="pb-2">Remarks</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-silver-muted/40">
            {items.map((p) => (
              <tr key={p.id}>
                <td className="py-2.5 pr-4 font-medium text-ink-dark">{p.name}</td>
                <td className="py-2.5 pr-4 text-text-muted">{p.account_no || '—'}</td>
                <td className="py-2.5 pr-4 text-text-muted">{p.type || '—'}</td>
                <td className="py-2.5 text-text-muted">{p.remarks || '—'}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>
    </div>
  )
}
