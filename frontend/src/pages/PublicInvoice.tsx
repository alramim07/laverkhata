import { useEffect, useState } from 'react'
import { Navigate, useParams } from 'react-router-dom'
import InvoicePaper from '../components/InvoicePaper'

interface PublicInvoiceData {
  invoice_number?: string
  invoice_no?: string
  customer_name?: string | null
  customer_number?: string | null
  customer_address?: string | null
  discount_amount?: string | number
  warranty_months?: string | number
  remarks?: string | null
  created_at?: string
  store?: {
    name?: string
    slug?: string
    logo?: string | null
    logo_url?: string | null
    retail_address?: string | null
    email?: string | null
    phone?: string | null
  } | null
  store_name?: string
  store_retail_address?: string | null
  store_email?: string | null
  store_phone?: string | null
  company_logo?: string | null
  logo_url?: string | null
  logo?: string | null
  owner?: { logo?: string | null; logo_url?: string | null; company_logo?: string | null } | null
  customer?: { name?: string; mobile?: string | null; address?: string | null } | null
  items?: Array<{
    product_name?: string
    brand_name?: string | null
    variant_name?: string | null
    imei?: string | null
    serial?: string | null
    quantity?: number
    unit_price?: string | number
  }>
  payments?: Array<{ method?: string; amount?: string | number }>
}

function printInvoicePaper(elementId: string) {
  const el = document.getElementById(elementId)
  if (!el) return
  el.classList.add('invoice-printing')
  const cleanup = () => {
    el.classList.remove('invoice-printing')
    window.removeEventListener('afterprint', cleanup)
  }
  window.addEventListener('afterprint', cleanup)
  window.print()
  window.setTimeout(cleanup, 1000)
}

function readCompanyLogo(): string | null {
  try {
    const raw = localStorage.getItem('laverkhata.settings')
    const parsed = raw ? (JSON.parse(raw) as { logoPreview?: string | null }) : null
    return parsed?.logoPreview || null
  } catch {
    return null
  }
}

export default function PublicInvoice() {
  const { token, invoiceNumber } = useParams<{ token?: string; invoiceNumber?: string }>()
  const lookup = token ?? invoiceNumber ?? ''
  const isInvoiceNumberRoute = invoiceNumber !== undefined && token === undefined
  const [invoice, setInvoice] = useState<PublicInvoiceData | null>(null)
  const [loading, setLoading] = useState(true)
  const [notFound, setNotFound] = useState(false)

  useEffect(() => {
    void (async () => {
      try {
        const response = await fetch(`/api/v1/public-invoice/${encodeURIComponent(lookup)}`, {
          headers: { Accept: 'application/json' },
        })
        if (!response.ok) {
          setNotFound(true)
          return
        }
        const res = (await response.json().catch(() => null)) as
          | { data?: PublicInvoiceData }
          | PublicInvoiceData
          | null
        const data = (res as { data?: PublicInvoiceData } | null)?.data ?? (res as PublicInvoiceData | null)
        if (!data) {
          setNotFound(true)
          return
        }
        setInvoice(data)
      } catch {
        setNotFound(true)
      } finally {
        setLoading(false)
      }
    })()
  }, [lookup])

  // Bare /:invoiceNumber route only serves real invoice numbers (INV-000001);
  // anything else (e.g. a store slug) falls through to the dashboard redirect.
  if (isInvoiceNumberRoute && !/^INV-\d+$/i.test(lookup)) {
    return <Navigate to="/" replace />
  }

  return (
    <div className="min-h-screen bg-gradient-to-br from-[#EAF4FC] via-white to-[#DCEFFB] px-4 py-8">
      <div className="mx-auto w-full max-w-3xl space-y-4">
        {loading ? (
          <div className="rounded-3xl border border-white/80 bg-white/80 p-10 text-center shadow-xl backdrop-blur-xl">
            <p className="text-sm font-medium text-text-muted">Loading invoice…</p>
          </div>
        ) : notFound || !invoice ? (
          <div className="rounded-3xl border border-white/80 bg-white/80 p-10 text-center shadow-xl backdrop-blur-xl space-y-2">
            <h1 className="text-xl font-bold text-ink-dark">Invoice not found</h1>
            <p className="text-sm text-text-muted">
              This invoice link is invalid or has expired. Please contact the store for help.
            </p>
          </div>
        ) : (
          <>
            <div className="flex flex-wrap items-center justify-between gap-3">
              <div>
                <h1 className="text-xl font-bold text-ink-dark">Your Invoice</h1>
                <p className="text-sm text-text-muted">Thank you for shopping with us.</p>
              </div>
              <button
                type="button"
                onClick={() => printInvoicePaper('public-invoice-paper')}
                className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-bold text-white shadow-brand hover:opacity-95 transition"
              >
                Download / Print Invoice
              </button>
            </div>
            <div id="public-invoice-paper" className="overflow-hidden rounded-3xl shadow-xl">
              <InvoicePaper
                data={{
                  storeName: invoice.store?.name || invoice.store_name || 'Store',
                  retailAddress: invoice.store_retail_address || invoice.store?.retail_address || '',
                  email: invoice.store_email || invoice.store?.email || '',
                  phone: invoice.store_phone || invoice.store?.phone || '',
                  logoUrl:
                    invoice.company_logo ||
                    invoice.logo_url ||
                    invoice.logo ||
                    invoice.store?.logo_url ||
                    invoice.store?.logo ||
                    invoice.owner?.company_logo ||
                    invoice.owner?.logo_url ||
                    invoice.owner?.logo ||
                    readCompanyLogo(), 
                  customerName: invoice.customer?.name || invoice.customer_name || '',
                  customerMobile: invoice.customer?.mobile || invoice.customer_number || '',
                  customerAddress: invoice.customer?.address || invoice.customer_address || '',
                  date: (invoice.created_at ? new Date(invoice.created_at) : new Date())
                    .toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' })
                    .replace(/ /g, '-'),
                  receiptNo: invoice.invoice_number || invoice.invoice_no || '',
                  salesPerson: invoice.store?.name || invoice.store_name || '',
                  items: (invoice.items ?? []).map((item, idx) => ({
                    brand: item.brand_name || '',
                    description: item.product_name || 'Product',
                    color: item.variant_name || '',
                    imei: item.imei || item.serial || '',
                    qty: item.quantity ?? 1,
                    price: Number(item.unit_price) || 0,
                    discount: idx === 0 ? Number(invoice.discount_amount) || 0 : 0,
                  })),
                  remarks: invoice.remarks || '',
                  warrantyMonths: Number(invoice.warranty_months) || 0,
                  payments: (invoice.payments ?? []).map((p) => ({
                    label: p.method === 'cash' ? 'Cash' : p.method || 'Cash',
                    amount: Number(p.amount) || 0,
                  })),
                }}
              />
            </div>
            <p className="text-center text-xs text-text-muted">Powered by Laverkhata</p>
          </>
        )}
      </div>
    </div>
  )
}
