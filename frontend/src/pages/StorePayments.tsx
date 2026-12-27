import { useCallback, useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from '../components/Pagination'

interface PaymentAccount {
  id: string
  name: string
  account_no?: string | null
  type?: string
}

const TYPE_SUGGESTIONS = ['Bank', 'Mobile Bank', 'Card', 'MFS']

export default function StorePayments() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const isManager = localStorage.getItem('laverkhata.role') === 'manager'
  const [storeId, setStoreId] = useState('')
  const [items, setItems] = useState<PaymentAccount[]>([])
  const [name, setName] = useState('')
  const [accountNo, setAccountNo] = useState('')
  const [type, setType] = useState('')
  const [saving, setSaving] = useState(false)
  const [toast, setToast] = useState<string | null>(null)
  const [page, setPage] = useState(1)

  // Edit modal state
  const [editingItem, setEditingItem] = useState<PaymentAccount | null>(null)
  const [editName, setEditName] = useState('')
  const [editAccountNo, setEditAccountNo] = useState('')
  const [editType, setEditType] = useState('')

  useEscapeClose(editingItem !== null, () => setEditingItem(null))
  useEscapeClose(toast !== null, () => setToast(null))

  useEffect(() => {
    if (!toast) return
    const timer = window.setTimeout(() => setToast(null), 4000)
    return () => window.clearTimeout(timer)
  }, [toast])

  const loadItems = useCallback(async (targetId: string) => {
    const res = await api<{ data?: PaymentAccount[] } | PaymentAccount[]>(
      `/api/v1/payment-accounts?store_id=${encodeURIComponent(targetId)}`,
    ).catch(() => [])
    const list = Array.isArray(res) ? res : (res.data ?? [])
    // Cash is the invoice default — it never shows in Payment Options.
    setItems(list.filter((p) => (p.type ?? '').trim().toLowerCase() !== 'cash'))
  }, [])

  useEffect(() => {
    setPage(1)
    void (async () => {
      const targetId = await resolveStoreId(storeSlug)
      if (!targetId) return
      setStoreId(targetId)
      await loadItems(targetId)
    })()
  }, [storeSlug, loadItems])

  const typeOptions = [
    ...new Set([...TYPE_SUGGESTIONS, ...items.map((p) => p.type ?? '').filter(Boolean)]),
  ]

  const totalPages = Math.max(1, Math.ceil(items.length / PAGE_SIZE))
  const safePage = Math.min(Math.max(1, page), totalPages)
  const pagedItems = items.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE)

  async function handleAdd(e: React.FormEvent) {
    e.preventDefault()
    if (!storeId || !name.trim() || !type.trim() || saving) return
    try {
      setSaving(true)
      const res = await api<{ data?: PaymentAccount } | PaymentAccount>('/api/v1/payment-accounts', {
        method: 'POST',
        body: JSON.stringify({
          store_id: storeId,
          name: name.trim(),
          account_no: accountNo.trim() || null,
          type: type.trim(),
        }),
      })
      const created = (res as { data?: PaymentAccount }).data ?? (res as PaymentAccount)
      setItems((prev) => [...prev, created])
      setToast(`Payment option "${created.name}" added successfully.`)
      setName('')
      setAccountNo('')
      setType('')
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not add payment option.')
    } finally {
      setSaving(false)
    }
  }

  function openEditModal(p: PaymentAccount) {
    setEditingItem(p)
    setEditName(p.name)
    setEditAccountNo(p.account_no ?? '')
    setEditType(p.type ?? '')
  }

  async function handleSaveEdit(e: React.FormEvent) {
    e.preventDefault()
    if (!editingItem || !editName.trim() || !editType.trim() || saving) return
    try {
      setSaving(true)
      const res = await api<{ data?: PaymentAccount } | PaymentAccount>(
        `/api/v1/payment-accounts/${editingItem.id}`,
        {
          method: 'PUT',
          body: JSON.stringify({
            store_id: storeId,
            name: editName.trim(),
            account_no: editAccountNo.trim() || null,
            type: editType.trim(),
          }),
        },
      )
      const updated = (res as { data?: PaymentAccount }).data ?? (res as PaymentAccount)
      setItems((prev) => prev.map((p) => (p.id === updated.id ? updated : p)))
      setEditingItem(null)
      setToast(`Payment option "${updated.name}" updated successfully.`)
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not update payment option.')
    } finally {
      setSaving(false)
    }
  }

  async function handleRemove(item: PaymentAccount) {
    try {
      await api(`/api/v1/payment-accounts/${item.id}?store_id=${encodeURIComponent(storeId)}`, {
        method: 'DELETE',
      })
      setItems((prev) => prev.filter((p) => p.id !== item.id))
      setToast(`Payment option "${item.name}" removed.`)
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not remove payment option.')
    }
  }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Payment Options</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Payment Accounts</h1>
        <p className="mt-1 text-sm text-text-muted">
          Cash is included on invoices by default. Add your own payment options here — Bank, Mobile Bank, Card, or any type you like.
        </p>
      </div>

      {toast ? (
        <div className="fixed bottom-6 right-6 z-[70] flex items-center gap-3 rounded-2xl bg-ink-dark px-5 py-3.5 text-sm font-medium text-white shadow-2xl">
          <span>{toast}</span>
          <button type="button" onClick={() => setToast(null)} aria-label="Close" className="text-white/70 hover:text-white">
            ✕
          </button>
        </div>
      ) : null}

      <datalist id="payment-type-suggestions">
        {typeOptions.map((option) => (
          <option key={option} value={option} />
        ))}
      </datalist>

      {isManager ? (
        <div className="rounded-xl border border-brand-primary/30 bg-brand-primary/10 px-4 py-3 text-sm text-brand-deep">
          Only Super Admin can change payment options.
        </div>
      ) : (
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
        <input
          type="text"
          value={type}
          onChange={(e) => setType(e.target.value)}
          placeholder="Type (e.g. Bank / Mobile Bank / Card)"
          list="payment-type-suggestions"
          required
          className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
        />
        <button
          type="submit"
          disabled={saving}
          className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
        >
          {saving ? 'Adding…' : '+ Add Option'}
        </button>
      </form>
      )}

      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] overflow-x-auto">
        <table className="min-w-full text-left text-sm">
          <thead className="border-b border-silver-muted/60 text-text-muted">
            <tr>
              <th className="pb-2 pr-4">Name</th>
              <th className="pb-2 pr-4">Account No</th>
              <th className="pb-2 pr-4">Type</th>
              {!isManager ? <th className="pb-2 text-right">Action</th> : null}
            </tr>
          </thead>
          <tbody className="divide-y divide-silver-muted/40">
            {items.length === 0 ? (
              <tr>
                <td colSpan={isManager ? 3 : 4} className="py-6 text-center text-text-muted">
                  {isManager ? 'No payment options yet. Cash is already the invoice default.' : 'No payment options yet. Add your first one above — Cash is already the invoice default.'}
                </td>
              </tr>
            ) : (
              pagedItems.map((p) => (
                <tr key={p.id} className="hover:bg-white/50 transition-colors">
                  <td className="py-2.5 pr-4 font-medium text-ink-dark">{p.name}</td>
                  <td className="py-2.5 pr-4 text-text-muted">{p.account_no || '—'}</td>
                  <td className="py-2.5 pr-4 text-text-muted">{p.type || '—'}</td>
                  {!isManager ? (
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
                      onClick={() => void handleRemove(p)}
                      className="rounded-lg bg-accent-coral/10 px-3 py-1 text-xs font-semibold text-accent-coral hover:bg-accent-coral/20"
                    >
                      Remove
                    </button>
                  </td>
                  ) : null}
                </tr>
              ))
            )}
          </tbody>
        </table>
        <Pagination page={safePage} total={items.length} onPageChange={setPage} />
      </section>

      {editingItem ? (
        <div
          className="fixed inset-0 z-50 flex items-center justify-center bg-ink-dark/40 backdrop-blur-sm p-4"
          onClick={() => setEditingItem(null)}
        >
          <form
            onSubmit={(e) => void handleSaveEdit(e)}
            onClick={(e) => e.stopPropagation()}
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
              <input
                type="text"
                value={editType}
                onChange={(e) => setEditType(e.target.value)}
                placeholder="Type (e.g. Bank / Mobile Bank / Card)"
                list="payment-type-suggestions"
                required
                className="w-full rounded-xl border bg-white px-3 py-2.5 text-sm text-ink-dark"
              />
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
                disabled={saving}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2 text-sm font-semibold text-white shadow-brand disabled:opacity-60"
              >
                {saving ? 'Saving…' : 'Save Changes'}
              </button>
            </div>
          </form>
        </div>
      ) : null}
    </div>
  )
}
