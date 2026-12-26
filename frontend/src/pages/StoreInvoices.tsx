import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { api, resolveStoreId } from '../api/client'

interface InvoiceRow {
  id: string
  invoice_no?: string
  customer_name?: string
  customer_number?: string
  status?: string
  net_amount?: string | number
  paid_amount?: string | number
  created_at?: string
}

export default function StoreInvoices() {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const [storeId, setStoreId] = useState('')
  const [tab, setTab] = useState<'create' | 'list'>('create')
  const [invoices, setInvoices] = useState<InvoiceRow[]>([])

  // Create Invoice
  const [imeiSearch, setImeiSearch] = useState('')
  const [customerNumber, setCustomerNumber] = useState('')
  const [customerName, setCustomerName] = useState('')
  const [customerAddress, setCustomerAddress] = useState('')
  const [paymentOptions, setPaymentOptions] = useState<Array<{ id: string; name: string; type?: string }>>([])
  const [paymentVia, setPaymentVia] = useState('cash')
  const [paidAmount, setPaidAmount] = useState('')
  const [remarks, setRemarks] = useState('')
  const [toast, setToast] = useState<string | null>(null)

  useEffect(() => {
    void (async () => {
      const targetId = await resolveStoreId(storeSlug)
      if (!targetId) return
      setStoreId(targetId)
      const [invRes, payRes] = await Promise.all([
        api<{ data?: InvoiceRow[] } | InvoiceRow[]>(`/api/v1/invoices?store_id=${targetId}`).catch(() => []),
        api<{ data?: Array<{ id: string; name: string; type?: string }> } | Array<{ id: string; name: string; type?: string }>>(`/api/v1/payment-accounts?store_id=${targetId}`).catch(() => []),
      ])
      setInvoices(Array.isArray(invRes) ? invRes : (invRes.data ?? []))
      setPaymentOptions(Array.isArray(payRes) ? payRes : (payRes.data ?? []))
    })()
  }, [storeSlug])

  async function handleCreateInvoice(e: React.FormEvent, printAfter = false) {
    e.preventDefault()
    if (!storeId) return
    try {
      await api('/api/v1/invoices', {
        method: 'POST',
        body: JSON.stringify({
          store_id: storeId,
          customer_name: customerName,
          customer_number: customerNumber,
          customer_address: customerAddress,
          payment_method: paymentVia,
          paid_amount: paidAmount ? Number(paidAmount) : 0,
          remarks,
          items: imeiSearch ? [{ imei: imeiSearch, qty: 1 }] : [],
        }),
      })
      setToast('Invoice created.')
      if (printAfter) window.print()
    } catch (err) {
      setToast(err instanceof Error ? err.message : 'Could not create invoice.')
    }
  }

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Invoice</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">POS Billing & Invoices</h1>
      </div>

      {toast ? (
        <div className="fixed top-20 right-6 z-50 rounded-2xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-3 text-sm font-medium text-white shadow-brand">
          {toast}
        </div>
      ) : null}

      <div className="flex gap-2">
        <button
          type="button"
          onClick={() => setTab('create')}
          className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
            tab === 'create'
              ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
              : 'border border-white/80 bg-white/70 text-ink-dark hover:bg-white'
          }`}
        >
          Create Invoice
        </button>
        <button
          type="button"
          onClick={() => setTab('list')}
          className={`rounded-xl px-4 py-2 text-sm font-semibold transition ${
            tab === 'list'
              ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white shadow-brand'
              : 'border border-white/80 bg-white/70 text-ink-dark hover:bg-white'
          }`}
        >
          Invoice List
        </button>
      </div>

      {tab === 'create' ? (
        <form
          onSubmit={(e) => void handleCreateInvoice(e, false)}
          className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-4"
        >
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <input
              type="text"
              value={imeiSearch}
              onChange={(e) => setImeiSearch(e.target.value)}
              placeholder="Scan / Search IMEI / Barcode / SL"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <input
              type="text"
              value={customerNumber}
              onChange={(e) => setCustomerNumber(e.target.value)}
              placeholder="Customer Number"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <input
              type="text"
              value={customerName}
              onChange={(e) => setCustomerName(e.target.value)}
              placeholder="Customer Name"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <input
              type="text"
              value={customerAddress}
              onChange={(e) => setCustomerAddress(e.target.value)}
              placeholder="Customer Address"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <select
              value={paymentVia}
              onChange={(e) => setPaymentVia(e.target.value)}
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            >
              <option value="cash">Cash (Default)</option>
              {paymentOptions.map((opt) => (
                <option key={opt.id} value={opt.id}>
                  {opt.name}
                </option>
              ))}
            </select>
            <input
              type="number"
              value={paidAmount}
              onChange={(e) => setPaidAmount(e.target.value)}
              placeholder="Customer Paid"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
            <input
              type="text"
              value={remarks}
              onChange={(e) => setRemarks(e.target.value)}
              placeholder="Remarks"
              className="rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark"
            />
          </div>

          <div className="flex flex-wrap gap-3">
            <button
              type="submit"
              className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand"
            >
              Save Sale
            </button>
            <button
              type="button"
              onClick={(e) => void handleCreateInvoice(e, true)}
              className="rounded-xl border border-brand-primary/30 bg-white/80 px-5 py-2.5 text-sm font-semibold text-brand-deep hover:bg-white"
            >
              Save & Print Sell
            </button>
          </div>
        </form>
      ) : (
        <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] overflow-x-auto">
          <table className="min-w-full text-left text-sm">
            <thead className="border-b border-silver-muted/60 text-text-muted">
              <tr>
                <th className="pb-2 pr-4">Invoice</th>
                <th className="pb-2 pr-4">Customer</th>
                <th className="pb-2 pr-4">Number</th>
                <th className="pb-2 pr-4">Status</th>
                <th className="pb-2 pr-4">Net Amount</th>
                <th className="pb-2">Paid</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {invoices.length === 0 ? (
                <tr>
                  <td colSpan={6} className="py-6 text-center text-text-muted">
                    No invoices found.
                  </td>
                </tr>
              ) : (
                invoices.map((inv) => (
                  <tr key={inv.id}>
                    <td className="py-2.5 pr-4 font-medium text-ink-dark">{inv.invoice_no || inv.id}</td>
                    <td className="py-2.5 pr-4 text-ink-dark">{inv.customer_name || '—'}</td>
                    <td className="py-2.5 pr-4 text-text-muted">{inv.customer_number || '—'}</td>
                    <td className="py-2.5 pr-4 text-brand-deep font-semibold">{inv.status || 'paid'}</td>
                    <td className="py-2.5 pr-4 text-ink-dark">{inv.net_amount ?? '0.00'}</td>
                    <td className="py-2.5 text-ink-dark">{inv.paid_amount ?? '0.00'}</td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </section>
      )}
    </div>
  )
}
