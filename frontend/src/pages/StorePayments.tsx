import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId } from '../api/client'

interface PaymentAccount {
  id: string
  name: string
  account_no?: string
  type?: string
}

export default function StorePayments() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [storeId, setStoreId] = useState('')
  const [items, setItems] = useState<PaymentAccount[]>([])
  const [name, setName] = useState('')
  const [accountNo, setAccountNo] = useState('')
  const [type, setType] = useState('bank')

  // Edit modal state
  const [editingItem, setEditingItem] = useState<PaymentAccount | null>(null)
  const [editName, setEditName] = useState('')
  const [editAccountNo, setEditAccountNo] = useState('')
  const [editType, setEditType] = useState('bank')

  useEffect(() => {
    void (async () => {
      const targetId = await resolveStoreId(storeSlug)
      if (!targetId) return
      setStoreId(targetId)
      const res = await api<{ data?: PaymentAccount[] } | PaymentAccount[]>(`/api/v1/payment-accounts?store_id=${targetId}`).catch(() => [])
      setItems(Array.isArray(res) ? res : (res.data ?? []))
    })()
  }, [storeSlug])

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault()
    if (!storeId || !name.trim()) return

    const created = await api<PaymentAccount>('/api/v1/payment-accounts', {
      method: 'POST',
      body: JSON.stringify({ store_id: storeId, name: name.trim(), account_no: accountNo, type }),
    })
    setItems((prev) => [...prev, created])
    setName('')
    setAccountNo('')
  }

  function openEditModal(p: PaymentAccount) {
    setEditingItem(p)
    setEditName(p.name)
    setEditAccountNo(p.account_no ?? '')
    setEditType(p.type === 'mfs' ? 'mfs' : 'bank')
  }

  function handleSaveEdit(e: React.FormEvent) {
    e.preventDefault()
    if (!editingItem || !editName.trim()) return
    setItems((prev) =>
      prev.map((p) =>
        p.id === editingItem.id
          ? { ...p, name: editName.trim(), account_no: editAccountNo, type: editType }
          : p,
      ),
    )
    setEditingItem(null)
  }

  async function handleRemove(id: string) {
    try {
      await api(`/api/v1/payment-accounts/${id}`, { method: 'DELETE' })
    } catch {
      // remove from local state even if backend delete endpoint is absent
    }
    setItems((prev) => prev.filter((p) => p.id !== id))
  }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Payment Options</p>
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
          placeholder="Name (e.g. bKash / DBBL)"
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
              <th className="pb-2 text-right">Action</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-silver-muted/40">
            {items.map((p) => (
              <tr key={p.id}>
                <td className="py-2.5 pr-4 font-medium text-ink-dark">{p.name}</td>
                <td className="py-2.5 pr-4 text-text-muted">{p.account_no || '—'}</td>
                <td className="py-2.5 pr-4 text-text-muted">{p.type || '—'}</td>
                <td className="py-2.5 text-right space-x-2">
                  <button
                    type="button"
                    onClick={() => openEditModal(p)}
                    className="rounded-lg bg-brand-primary/10 px-3 py-1 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20"
                  >
                    Edit
                  </button>
                  <button
                    type="button"
                    onClick={() => void handleRemove(p.id)}
                    className="rounded-lg bg-accent-coral/10 px-3 py-1 text-xs font-semibold text-accent-coral hover:bg-accent-coral/20"
                  >
                    Remove
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </section>

      {editingItem ? (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4">
          <form
            onSubmit={handleSaveEdit}
            className="w-full max-w-md rounded-2xl border border-white/80 bg-white/90 backdrop-blur-xl p-6 shadow-2xl space-y-4"
          >
            <h2 className="text-lg font-bold text-ink-dark">Edit Payment Option</h2>

            <div>
              <label className="block text-xs font-medium text-text-muted mb-1">Name</label>
              <input
                type="text"
                value={editName}
                onChange={(e) => setEditName(e.target.value)}
                required
                className="w-full rounded-xl border bg-white px-3 py-2.5 text-sm text-ink-dark"
              />
            </div>

            <div>
              <label className="block text-xs font-medium text-text-muted mb-1">Account No</label>
              <input
                type="text"
                value={editAccountNo}
                onChange={(e) => setEditAccountNo(e.target.value)}
                className="w-full rounded-xl border bg-white px-3 py-2.5 text-sm text-ink-dark"
              />
            </div>

            <div>
              <label className="block text-xs font-medium text-text-muted mb-1">Type</label>
              <select
                value={editType}
                onChange={(e) => setEditType(e.target.value)}
                className="w-full rounded-xl border bg-white px-3 py-2.5 text-sm text-ink-dark"
              >
                <option value="bank">Bank</option>
                <option value="mfs">Mobile Banking</option>
              </select>
            </div>

            <div className="flex justify-end gap-2 pt-2">
              <button
                type="button"
                onClick={() => setEditingItem(null)}
                className="rounded-xl border border-silver-muted bg-white px-4 py-2 text-sm font-medium text-ink-dark hover:bg-background-alt"
              >
                Cancel
              </button>
              <button
                type="submit"
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand"
              >
                Save Changes
              </button>
            </div>
          </form>
        </div>
      ) : null}
    </div>
  )
}
