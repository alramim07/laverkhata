import { useEffect, useMemo, useRef, useState } from 'react'

/**
 * Glassy calendar / month / select pickers matching the dashboard UI:
 * frosted-glass panels (backdrop blur, translucent white gradient, soft
 * border, deep soft shadow) with the blue-gradient selected state used by
 * the sidebar and primary buttons. Replaces the native browser date/month
 * popups, which cannot be styled.
 *
 * Values keep the exact native formats so backend payloads are unchanged:
 * date = YYYY-MM-DD, month = YYYY-MM.
 */

const MONTH_NAMES = [
  'January', 'February', 'March', 'April', 'May', 'June',
  'July', 'August', 'September', 'October', 'November', 'December',
]
const MONTH_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
const WEEKDAYS = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa']

function pad2(value: number): string {
  return String(value).padStart(2, '0')
}

function toDateValue(year: number, monthIndex: number, day: number): string {
  return `${year}-${pad2(monthIndex + 1)}-${pad2(day)}`
}

function parseDateValue(value: string): { year: number; monthIndex: number; day: number } | null {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value || '')
  if (!match) return null
  const year = Number(match[1])
  const monthIndex = Number(match[2]) - 1
  const day = Number(match[3])
  if (monthIndex < 0 || monthIndex > 11 || day < 1 || day > 31) return null
  return { year, monthIndex, day }
}

function parseMonthValue(value: string): { year: number; monthIndex: number } | null {
  const match = /^(\d{4})-(\d{2})$/.exec(value || '')
  if (!match) return null
  const monthIndex = Number(match[2]) - 1
  if (monthIndex < 0 || monthIndex > 11) return null
  return { year: Number(match[1]), monthIndex }
}

function formatDateLabel(value: string): string {
  const parsed = parseDateValue(value)
  if (!parsed) return ''
  return `${parsed.day} ${MONTH_SHORT[parsed.monthIndex]} ${parsed.year}`
}

function formatMonthLabel(value: string): string {
  const parsed = parseMonthValue(value)
  if (!parsed) return ''
  return `${MONTH_NAMES[parsed.monthIndex]} ${parsed.year}`
}

const triggerClass =
  'flex w-full items-center justify-between gap-2 rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-left text-sm font-medium text-ink-dark shadow-sm outline-none backdrop-blur-xl transition hover:bg-white focus:border-brand-primary focus:ring-2 focus:ring-brand-primary/20 disabled:cursor-not-allowed disabled:opacity-50'

const panelClass =
  'absolute left-0 top-[calc(100%+8px)] z-50 w-[300px] max-w-[calc(100vw-2rem)] origin-top-left animate-[glassy-pop_160ms_ease-out] rounded-3xl border border-white/70 bg-gradient-to-br from-white/85 via-white/70 to-sky-100/60 p-4 shadow-[0_24px_60px_rgba(11,79,138,0.25)] backdrop-blur-2xl'

const navButtonClass =
  'flex h-8 w-8 items-center justify-center rounded-full border border-white/80 bg-white/70 text-brand-deep shadow-sm transition hover:bg-white focus:outline-none focus:ring-2 focus:ring-brand-primary/30'

function usePopover() {
  const [open, setOpen] = useState(false)
  const rootRef = useRef<HTMLDivElement | null>(null)

  useEffect(() => {
    if (!open) return
    function onPointerDown(event: MouseEvent) {
      if (rootRef.current && !rootRef.current.contains(event.target as Node)) {
        setOpen(false)
      }
    }
    function onKeyDown(event: KeyboardEvent) {
      if (event.key === 'Escape') setOpen(false)
    }
    document.addEventListener('mousedown', onPointerDown)
    document.addEventListener('keydown', onKeyDown)
    return () => {
      document.removeEventListener('mousedown', onPointerDown)
      document.removeEventListener('keydown', onKeyDown)
    }
  }, [open])

  return { open, setOpen, rootRef }
}

function CalendarIcon() {
  return (
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className="h-4 w-4 shrink-0 text-brand-primary" aria-hidden="true">
      <rect x="3" y="4" width="18" height="18" rx="3" />
      <path d="M16 2v4M8 2v4M3 10h18" />
    </svg>
  )
}

function ChevronIcon({ open }: { open: boolean }) {
  return (
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" className={`h-4 w-4 shrink-0 text-brand-primary transition-transform duration-200 ${open ? 'rotate-180' : ''}`} aria-hidden="true">
      <path d="m6 9 6 6 6-6" />
    </svg>
  )
}

function ArrowIcon({ direction }: { direction: 'left' | 'right' }) {
  return (
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" className="h-4 w-4" aria-hidden="true">
      {direction === 'left' ? <path d="m15 18-6-6 6-6" /> : <path d="m9 18 6-6-6-6" />}
    </svg>
  )
}

export interface GlassyDatePickerProps {
  value: string
  onChange: (value: string) => void
  placeholder?: string
  className?: string
  disabled?: boolean
  allowClear?: boolean
}

export function GlassyDatePicker({
  value,
  onChange,
  placeholder = 'Select date',
  className = '',
  disabled = false,
  allowClear = false,
}: GlassyDatePickerProps) {
  const { open, setOpen, rootRef } = usePopover()
  const selected = parseDateValue(value)
  const today = useMemo(() => new Date(), [])
  const [viewYear, setViewYear] = useState(selected?.year ?? today.getFullYear())
  const [viewMonth, setViewMonth] = useState(selected?.monthIndex ?? today.getMonth())
  const [yearGridOpen, setYearGridOpen] = useState(false)

  useEffect(() => {
    if (open && selected) {
      setViewYear(selected.year)
      setViewMonth(selected.monthIndex)
    }
    if (open) setYearGridOpen(false)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open])

  const firstWeekday = new Date(viewYear, viewMonth, 1).getDay()
  const daysInMonth = new Date(viewYear, viewMonth + 1, 0).getDate()
  const daysInPrevMonth = new Date(viewYear, viewMonth, 0).getDate()
  const cells: { day: number; monthOffset: -1 | 0 | 1 }[] = []
  for (let i = firstWeekday - 1; i >= 0; i -= 1) {
    cells.push({ day: daysInPrevMonth - i, monthOffset: -1 })
  }
  for (let day = 1; day <= daysInMonth; day += 1) {
    cells.push({ day, monthOffset: 0 })
  }
  while (cells.length % 7 !== 0) {
    cells.push({ day: cells.length - firstWeekday - daysInMonth + 1, monthOffset: 1 })
  }

  function moveMonth(delta: number) {
    const next = new Date(viewYear, viewMonth + delta, 1)
    setViewYear(next.getFullYear())
    setViewMonth(next.getMonth())
  }

  function pick(cell: { day: number; monthOffset: -1 | 0 | 1 }) {
    const date = new Date(viewYear, viewMonth + cell.monthOffset, cell.day)
    onChange(toDateValue(date.getFullYear(), date.getMonth(), date.getDate()))
    setOpen(false)
  }

  const todayValue = toDateValue(today.getFullYear(), today.getMonth(), today.getDate())
  const yearGridStart = viewYear - (viewYear % 12)

  return (
    <div ref={rootRef} className={`relative ${className}`}>
      <style>{`@keyframes glassy-pop { from { opacity: 0; transform: translateY(-6px) scale(0.98); } to { opacity: 1; transform: translateY(0) scale(1); } }`}</style>
      <button
        type="button"
        disabled={disabled}
        aria-haspopup="dialog"
        aria-expanded={open}
        onClick={() => setOpen(!open)}
        className={triggerClass}
      >
        <span className={value ? 'truncate' : 'truncate text-text-muted'}>
          {value ? formatDateLabel(value) : placeholder}
        </span>
        <CalendarIcon />
      </button>
      {open ? (
        <div role="dialog" aria-label="Choose date" className={panelClass}>
          <div className="mb-3 flex items-center justify-between">
            <button type="button" aria-label="Previous month" onClick={() => moveMonth(-1)} className={navButtonClass}>
              <ArrowIcon direction="left" />
            </button>
            <button
              type="button"
              onClick={() => setYearGridOpen(!yearGridOpen)}
              aria-expanded={yearGridOpen}
              className="flex items-center gap-1.5 rounded-full px-3 py-1.5 text-sm font-bold text-ink-dark transition hover:bg-white/80 focus:outline-none focus:ring-2 focus:ring-brand-primary/30"
            >
              {MONTH_NAMES[viewMonth]} {viewYear}
              <ChevronIcon open={yearGridOpen} />
            </button>
            <button type="button" aria-label="Next month" onClick={() => moveMonth(1)} className={navButtonClass}>
              <ArrowIcon direction="right" />
            </button>
          </div>

          {yearGridOpen ? (
            <div>
              <div className="mb-2 flex items-center justify-between px-1">
                <button type="button" aria-label="Previous years" onClick={() => setViewYear(viewYear - 12)} className={navButtonClass}>
                  <ArrowIcon direction="left" />
                </button>
                <span className="text-xs font-bold uppercase tracking-wider text-text-muted">
                  {yearGridStart} – {yearGridStart + 11}
                </span>
                <button type="button" aria-label="Next years" onClick={() => setViewYear(viewYear + 12)} className={navButtonClass}>
                  <ArrowIcon direction="right" />
                </button>
              </div>
              <div className="grid grid-cols-3 gap-2">
                {Array.from({ length: 12 }, (_, index) => yearGridStart + index).map((year) => (
                  <button
                    key={year}
                    type="button"
                    onClick={() => {
                      setViewYear(year)
                      setYearGridOpen(false)
                    }}
                    className={`rounded-xl px-2 py-2.5 text-sm font-bold transition focus:outline-none focus:ring-2 focus:ring-brand-primary/40 ${
                      year === viewYear
                        ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                        : 'border border-white/70 bg-white/60 text-ink-dark hover:bg-white'
                    }`}
                  >
                    {year}
                  </button>
                ))}
              </div>
            </div>
          ) : (
            <>
              <div className="mb-1 grid grid-cols-7 text-center">
                {WEEKDAYS.map((day) => (
                  <span key={day} className="py-1 text-[11px] font-bold uppercase tracking-wider text-text-muted">
                    {day}
                  </span>
                ))}
              </div>
              <div className="grid grid-cols-7 gap-1">
                {cells.map((cell, index) => {
                  const date = new Date(viewYear, viewMonth + cell.monthOffset, cell.day)
                  const cellValue = toDateValue(date.getFullYear(), date.getMonth(), date.getDate())
                  const isSelected = cellValue === value
                  const isToday = cellValue === todayValue
                  return (
                    <button
                      key={`${cellValue}-${index}`}
                      type="button"
                      onClick={() => pick(cell)}
                      aria-label={formatDateLabel(cellValue)}
                      aria-pressed={isSelected}
                      className={`relative flex h-9 items-center justify-center rounded-full text-sm transition focus:outline-none focus:ring-2 focus:ring-brand-primary/40 ${
                        isSelected
                          ? 'bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] font-bold text-white shadow-brand'
                          : cell.monthOffset !== 0
                            ? 'text-text-muted/50 hover:bg-white/80 hover:text-ink-dark'
                            : 'font-medium text-ink-dark hover:bg-white hover:shadow-sm'
                      }`}
                    >
                      {cell.day}
                      {isToday && !isSelected ? (
                        <span className="absolute bottom-1 h-1 w-1 rounded-full bg-brand-primary" />
                      ) : null}
                    </button>
                  )
                })}
              </div>
            </>
          )}

          <div className="mt-3 flex items-center justify-between border-t border-white/70 pt-3">
            {allowClear ? (
              <button
                type="button"
                onClick={() => {
                  onChange('')
                  setOpen(false)
                }}
                className="rounded-lg px-2 py-1 text-sm font-bold text-brand-deep transition hover:bg-white/80 focus:outline-none focus:ring-2 focus:ring-brand-primary/30"
              >
                Clear
              </button>
            ) : (
              <span />
            )}
            <button
              type="button"
              onClick={() => {
                onChange(todayValue)
                setOpen(false)
              }}
              className="rounded-lg px-2 py-1 text-sm font-bold text-brand-deep transition hover:bg-white/80 focus:outline-none focus:ring-2 focus:ring-brand-primary/30"
            >
              Today
            </button>
          </div>
        </div>
      ) : null}
    </div>
  )
}

export interface GlassyMonthPickerProps {
  value: string
  onChange: (value: string) => void
  placeholder?: string
  className?: string
  disabled?: boolean
  allowClear?: boolean
}

export function GlassyMonthPicker({
  value,
  onChange,
  placeholder = 'Select month',
  className = '',
  disabled = false,
  allowClear = false,
}: GlassyMonthPickerProps) {
  const { open, setOpen, rootRef } = usePopover()
  const selected = parseMonthValue(value)
  const today = useMemo(() => new Date(), [])
  const [viewYear, setViewYear] = useState(selected?.year ?? today.getFullYear())

  useEffect(() => {
    if (open && selected) setViewYear(selected.year)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open])

  const currentMonthValue = `${today.getFullYear()}-${pad2(today.getMonth() + 1)}`

  return (
    <div ref={rootRef} className={`relative ${className}`}>
      <style>{`@keyframes glassy-pop { from { opacity: 0; transform: translateY(-6px) scale(0.98); } to { opacity: 1; transform: translateY(0) scale(1); } }`}</style>
      <button
        type="button"
        disabled={disabled}
        aria-haspopup="dialog"
        aria-expanded={open}
        onClick={() => setOpen(!open)}
        className={triggerClass}
      >
        <span className={value ? 'truncate' : 'truncate text-text-muted'}>
          {value ? formatMonthLabel(value) : placeholder}
        </span>
        <CalendarIcon />
      </button>
      {open ? (
        <div role="dialog" aria-label="Choose month" className={panelClass}>
          <div className="mb-3 flex items-center justify-between">
            <button type="button" aria-label="Previous year" onClick={() => setViewYear(viewYear - 1)} className={navButtonClass}>
              <ArrowIcon direction="left" />
            </button>
            <span className="text-sm font-bold text-ink-dark">{viewYear}</span>
            <button type="button" aria-label="Next year" onClick={() => setViewYear(viewYear + 1)} className={navButtonClass}>
              <ArrowIcon direction="right" />
            </button>
          </div>
          <div className="grid grid-cols-3 gap-2">
            {MONTH_SHORT.map((name, monthIndex) => {
              const monthValue = `${viewYear}-${pad2(monthIndex + 1)}`
              const isSelected = monthValue === value
              const isCurrent = monthValue === currentMonthValue
              return (
                <button
                  key={name}
                  type="button"
                  aria-pressed={isSelected}
                  onClick={() => {
                    onChange(monthValue)
                    setOpen(false)
                  }}
                  className={`relative rounded-2xl px-2 py-3 text-sm transition focus:outline-none focus:ring-2 focus:ring-brand-primary/40 ${
                    isSelected
                      ? 'bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] font-bold text-white shadow-brand'
                      : 'border border-white/70 bg-white/60 font-medium text-ink-dark hover:bg-white hover:shadow-sm'
                  }`}
                >
                  {name}
                  {isCurrent && !isSelected ? (
                    <span className="absolute bottom-1.5 left-1/2 h-1 w-1 -translate-x-1/2 rounded-full bg-brand-primary" />
                  ) : null}
                </button>
              )
            })}
          </div>
          <div className="mt-3 flex items-center justify-between border-t border-white/70 pt-3">
            {allowClear ? (
              <button
                type="button"
                onClick={() => {
                  onChange('')
                  setOpen(false)
                }}
                className="rounded-lg px-2 py-1 text-sm font-bold text-brand-deep transition hover:bg-white/80 focus:outline-none focus:ring-2 focus:ring-brand-primary/30"
              >
                Clear
              </button>
            ) : (
              <span />
            )}
            <button
              type="button"
              onClick={() => {
                onChange(currentMonthValue)
                setOpen(false)
              }}
              className="rounded-lg px-2 py-1 text-sm font-bold text-brand-deep transition hover:bg-white/80 focus:outline-none focus:ring-2 focus:ring-brand-primary/30"
            >
              This Month
            </button>
          </div>
        </div>
      ) : null}
    </div>
  )
}

export interface GlassySelectProps {
  value: string
  onChange: (value: string) => void
  options: { value: string; label: string }[]
  placeholder?: string
  className?: string
  disabled?: boolean
}

export function GlassySelect({
  value,
  onChange,
  options,
  placeholder = 'Select',
  className = '',
  disabled = false,
}: GlassySelectProps) {
  const { open, setOpen, rootRef } = usePopover()
  const selectedOption = options.find((option) => option.value === value)

  return (
    <div ref={rootRef} className={`relative ${className}`}>
      <style>{`@keyframes glassy-pop { from { opacity: 0; transform: translateY(-6px) scale(0.98); } to { opacity: 1; transform: translateY(0) scale(1); } }`}</style>
      <button
        type="button"
        disabled={disabled}
        aria-haspopup="listbox"
        aria-expanded={open}
        onClick={() => setOpen(!open)}
        className={triggerClass}
      >
        <span className={selectedOption ? 'truncate' : 'truncate text-text-muted'}>
          {selectedOption ? selectedOption.label : placeholder}
        </span>
        <ChevronIcon open={open} />
      </button>
      {open ? (
        <div
          role="listbox"
          className="absolute left-0 top-[calc(100%+8px)] z-50 max-h-64 w-full min-w-[180px] origin-top-left animate-[glassy-pop_160ms_ease-out] overflow-y-auto rounded-3xl border border-white/70 bg-gradient-to-br from-white/85 via-white/70 to-sky-100/60 p-2 shadow-[0_24px_60px_rgba(11,79,138,0.25)] backdrop-blur-2xl"
        >
          {options.map((option) => {
            const isSelected = option.value === value
            return (
              <button
                key={option.value || '__empty'}
                type="button"
                role="option"
                aria-selected={isSelected}
                onClick={() => {
                  onChange(option.value)
                  setOpen(false)
                }}
                className={`flex w-full items-center justify-between gap-2 rounded-2xl px-3.5 py-2.5 text-left text-sm transition focus:outline-none focus:ring-2 focus:ring-brand-primary/40 ${
                  isSelected
                    ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] font-bold text-white shadow-brand'
                    : 'font-medium text-ink-dark hover:bg-white/90'
                }`}
              >
                <span className="truncate">{option.label}</span>
                {isSelected ? (
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" className="h-4 w-4 shrink-0" aria-hidden="true">
                    <path d="M20 6 9 17l-5-5" />
                  </svg>
                ) : null}
              </button>
            )
          })}
        </div>
      ) : null}
    </div>
  )
}

export default GlassyDatePicker
