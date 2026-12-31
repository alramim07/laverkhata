export const PAGE_SIZE = 25

type PaginationProps = {
  page: number
  total: number
  pageSize?: number
  /** 'top' renders above the table (margin below); default 'bottom'. */
  position?: 'top' | 'bottom'
  onPageChange: (page: number) => void
}

/** Standard list pagination: 25 rows per page, Previous/Next + compact page numbers. */
export default function Pagination({ page, total, pageSize = PAGE_SIZE, position = 'bottom', onPageChange }: PaginationProps) {
  if (total <= 0) return null
  const totalPages = Math.max(1, Math.ceil(total / pageSize))
  const safePage = Math.min(Math.max(1, page), totalPages)
  const pageNumbers = Array.from({ length: totalPages }, (_, i) => i + 1).filter(
    (n) => n === 1 || n === totalPages || Math.abs(n - safePage) <= 2,
  )
  return (
    <div className={`${position === 'top' ? 'mb-4' : 'mt-4'} flex flex-wrap items-center justify-between gap-3`}>
      <p className="text-xs text-text-muted">
        Showing {(safePage - 1) * pageSize + 1}–{Math.min(safePage * pageSize, total)} of {total}
      </p>
      {totalPages > 1 ? (
        <div className="flex flex-wrap items-center gap-1.5">
          <button type="button" disabled={safePage <= 1} onClick={() => onPageChange(safePage - 1)} className="rounded-lg border border-white/80 bg-white/80 px-3 py-1.5 text-xs font-semibold text-brand-deep disabled:opacity-40">Previous</button>
          {pageNumbers.map((n, i) => (
            <span key={n} className="flex items-center gap-1.5">
              {i > 0 && n - pageNumbers[i - 1] > 1 ? <span className="text-xs text-text-muted">…</span> : null}
              <button type="button" onClick={() => onPageChange(n)} className={`rounded-lg px-3 py-1.5 text-xs font-semibold ${n === safePage ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] text-white' : 'border border-white/80 bg-white/80 text-brand-deep'}`}>{n}</button>
            </span>
          ))}
          <button type="button" disabled={safePage >= totalPages} onClick={() => onPageChange(safePage + 1)} className="rounded-lg border border-white/80 bg-white/80 px-3 py-1.5 text-xs font-semibold text-brand-deep disabled:opacity-40">Next</button>
        </div>
      ) : null}
    </div>
  )
}
