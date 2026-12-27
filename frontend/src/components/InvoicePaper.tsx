export interface InvoicePaperItem {
  brand?: string
  description: string
  color?: string
  imei?: string
  qty: number
  price: number
  discount?: number
}

export interface InvoicePaperPayment {
  label: string
  amount: number
}

export interface InvoicePaperData {
  storeName: string
  logoUrl?: string | null
  storeAddress?: string
  storeEmail?: string
  storeHotline?: string
  retailAddress?: string
  email?: string
  phone?: string
  customerName?: string
  customerMobile?: string
  customerAddress?: string
  date: string
  receiptNo?: string
  salesPerson?: string
  items: InvoicePaperItem[]
  remarks?: string
  payments: InvoicePaperPayment[]
  vatPercent?: number
  taxPercent?: number
  warrantyMonths?: number
}

function tk(value: number): string {
  return value.toFixed(2)
}

// Invoice paper design following GetAccountsSalesInvoiceReport.pdf (Mushok-6.3 style).
export default function InvoicePaper({ data }: { data: InvoicePaperData }) {
  const gross = data.items.reduce((sum, item) => sum + item.qty * item.price, 0)
  const discount = data.items.reduce((sum, item) => sum + (item.discount ?? 0), 0)
  const vat = ((gross - discount) * (data.vatPercent ?? 0)) / 100
  const tax = ((gross - discount) * (data.taxPercent ?? 0)) / 100
  const total = gross - discount + vat + tax
  const paid = data.payments.reduce((sum, payment) => sum + payment.amount, 0)
  const due = Math.max(total - paid, 0)

  const retailAddress = data.retailAddress || data.storeAddress
  const email = data.email || data.storeEmail
  const phone = data.phone || data.storeHotline

  return (
    <div className="invoice-paper w-full overflow-hidden bg-white text-black shadow-xl" style={{ fontFamily: 'Georgia, "Times New Roman", serif' }}>
      <div className="relative px-4 pt-3">
        <h2 className="text-center text-lg font-bold tracking-wide">INVOICE</h2>
        <span className="absolute right-4 top-3 text-sm">Mushok-6.3</span>
      </div>

      <div className="mx-3 mb-3 border-2 border-black">
        {/* Store header */}
        <div className="flex items-center gap-4 border-b border-black px-4 py-3">
          {data.logoUrl ? (
            <img src={data.logoUrl} alt={data.storeName} className="h-14 w-14 shrink-0 rounded object-contain" />
          ) : (
            <div className="flex h-16 w-16 shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] text-xl font-bold text-white" style={{ fontFamily: 'sans-serif' }}>
              {data.storeName.slice(0, 2).toUpperCase()}
            </div>
          )}
          <div className="min-w-0 flex-1 text-sm leading-relaxed">
            <p className="break-words text-base font-bold">{data.storeName}</p>
            {retailAddress ? <p className="break-words">Retail Address: {retailAddress}</p> : null}
            {email ? <p className="break-all">Email: {email}</p> : null}
            {phone ? <p className="break-words">HOTLINE: {phone}</p> : null}
          </div>
        </div>

        {/* Customer + receipt info */}
        <div className="grid grid-cols-1 gap-4 px-4 py-3 text-[13px] sm:grid-cols-2">
          <div className="min-w-0">
            <p className="mb-1 font-bold">Customer Information:</p>
            <div className="border-2 border-black px-3 py-2 leading-relaxed">
              <p className="flex gap-1">
                <span className="w-24 shrink-0 font-bold">Customer Name</span>
                <span className="min-w-0 break-words">:{data.customerName || ''}</span>
              </p>
              <p className="flex gap-1">
                <span className="w-24 shrink-0 font-bold">Mobile Number</span>
                <span className="min-w-0 break-words">:{data.customerMobile || ''}</span>
              </p>
              <p className="flex gap-1">
                <span className="w-24 shrink-0 font-bold">Address</span>
                <span className="min-w-0 break-words">:{data.customerAddress || ''}</span>
              </p>
            </div>
          </div>
          <div className="min-w-0 space-y-2 leading-relaxed sm:pt-6">
            <p className="flex gap-1">
              <span className="w-24 shrink-0 font-bold">Date</span>
              <span className="min-w-0 break-words">: {data.date}</span>
            </p>
            <p className="flex gap-1">
              <span className="w-24 shrink-0 font-bold">Receipt No</span>
              <span className="min-w-0 break-words">: {data.receiptNo || ''}</span>
            </p>
            <p className="flex gap-1">
              <span className="w-24 shrink-0 font-bold">Sales Person</span>
              <span className="min-w-0 break-words">: {data.salesPerson || ''}</span>
            </p>
          </div>
        </div>

        {/* Items */}
        <div className="px-4">
          <table className="w-full table-fixed border-collapse text-center text-[11px] leading-tight">
            <colgroup>
              <col style={{ width: '6%' }} />
              <col style={{ width: '11%' }} />
              <col style={{ width: '20%' }} />
              <col style={{ width: '19%' }} />
              <col style={{ width: '6%' }} />
              <col style={{ width: '12%' }} />
              <col style={{ width: '12%' }} />
              <col style={{ width: '14%' }} />
            </colgroup>
            <thead>
              <tr className="font-bold">
                {['Item', 'Brand', 'Description/Color', 'IMEI/Barcode', 'Qty', 'Price', 'Discount(Tk)', 'Total (TK)'].map(
                  (head) => (
                    <th key={head} className="border border-gray-400 px-1 py-1.5 break-words">
                      {head}
                    </th>
                  ),
                )}
              </tr>
            </thead>
            <tbody>
              {data.items.length === 0 ? (
                <tr>
                  <td colSpan={8} className="border border-gray-400 px-1 py-4 break-words text-gray-500">
                    Scan an IMEI and the product will appear here
                  </td>
                </tr>
              ) : (
                data.items.map((item, idx) => (
                  <tr key={idx}>
                    <td className="border border-gray-400 px-1 py-1.5 break-words">{idx + 1}</td>
                    <td className="border border-gray-400 px-1 py-1.5 break-words">{item.brand || ''}</td>
                    <td className="border border-gray-400 px-1 py-1.5 break-words">
                      {item.description}
                      {item.color ? <div className="break-words">{item.color}</div> : null}
                      {item.imei ? <div className="break-words">{item.imei}</div> : null}
                    </td>
                    <td className="border border-gray-400 px-1 py-1.5 break-words">{item.imei || ''}</td>
                    <td className="border border-gray-400 px-1 py-1.5 break-words">{item.qty}</td>
                    <td className="border border-gray-400 px-1 py-1.5 break-words">{tk(item.price)}</td>
                    <td className="border border-gray-400 px-1 py-1.5 break-words">{tk(item.discount ?? 0)}</td>
                    <td className="border border-gray-400 px-1 py-1.5 break-words">{tk(item.qty * item.price - (item.discount ?? 0))}</td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>

        {/* Remarks + totals */}
        <div className="grid grid-cols-2 gap-4 px-4 py-3 text-sm">
          <div>
            <p>Remarks: {data.remarks || ''}</p>
            {data.warrantyMonths ? <p className="mt-1 font-bold">Warranty: {data.warrantyMonths} Months</p> : null}
          </div>
          <div className="space-y-1 text-right font-bold">
            <p>Gross Amount : {tk(gross)}</p>
            <p>Discount : {tk(discount)}</p>
            <p>Vat({(data.vatPercent ?? 0).toFixed(2)}%) : {tk(vat)}</p>
            <p>Tax({(data.taxPercent ?? 0).toFixed(2)}%) : {tk(tax)}</p>
            {data.payments.map((payment, idx) => (
              <p key={idx}>
                {payment.label} : {tk(payment.amount)}
              </p>
            ))}
            <p>Total Amount : {tk(total)}</p>
            <p>Paid Amount : {tk(paid)}</p>
            <p>Due Amount : {tk(due)}</p>
          </div>
        </div>
        <div className="h-16" />
      </div>

      {/* Signatures */}
      <div className="invoice-signatures flex items-end justify-between px-8 pb-2 pt-6 text-sm font-bold">
        <div className="w-40 border-t-2 border-black pt-1 text-center">Customer Signature</div>
        <div className="w-40 border-t-2 border-black pt-1 text-center">Issued By</div>
      </div>
      <p className="invoice-footer-note pb-4 text-center text-[13px]">Please Retain This Receipt As Proof of Purchase For Warranty Purposes</p>
    </div>
  )
}
