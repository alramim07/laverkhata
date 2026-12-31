import { useEffect, useState } from 'react'
import { api } from '../api/client'
import { GlassyDatePicker as GlassyDatePickerLocal, GlassySelect } from './GlassyDatePicker'

/**
 * Shared payment-account picker (Cash + the store payment options).
 *
 * Existing endpoint: GET /api/v1/payment-accounts?store_id={id}
 *   -> { data: [{ id, name, account_no, type, opening_balance,
 *        currency, is_active, store_id }] } (cash rows excluded).
 *
 * The selected value is the payment account id, or '' for Cash.
 * Callers send `payment_account_id: value || null` — null means the
 * store Cash account on the backend — plus `method` (the display name)
 * where the endpoint accepts it, so old method-string reports keep
 * working.
 */
export interface PaymentAccountOption {
  id: string
  name: string
  type?: string | null
  account_no?: string | null
  /** Set when options were merged from several stores (owner screens). */
  storeName?: string
}

export function isCashPaymentAccount(option: PaymentAccountOption): boolean {
  const type = (option.type ?? '').trim().toLowerCase()
  const name = option.name.trim().toLowerCase()
  return type === 'cash' || name === 'cash' || name.startsWith('cash ')
}

export function paymentMethodName(
  options: PaymentAccountOption[],
  paymentAccountId: string,
): string {
  if (!paymentAccountId) return 'cash'
  return options.find((option) => option.id === paymentAccountId)?.name ?? 'cash'
}

async function fetchStorePaymentAccounts(
  storeId: string,
  storeName?: string,
): Promise<PaymentAccountOption[]> {
  const res = await api<{ data?: PaymentAccountOption[] } | PaymentAccountOption[]>(
    `/api/v1/payment-accounts?store_id=${encodeURIComponent(storeId)}`,
  )
  const list = Array.isArray(res) ? res : (res.data ?? [])
  return list
    .filter((option) => option && option.id && (option.name ?? '').trim() !== '')
    .map((option) => ({
      id: String(option.id),
      name: option.name.trim(),
      type: option.type ?? null,
      account_no: option.account_no ?? null,
      storeName,
    }))
}

/**
 * Loads payment accounts for one store, or merged across several stores
 * when `stores` is given (owner screens where the paid-from account may
 * belong to any store). Cash rows from the backend are dropped — Cash is
 * always the built-in default option with value ''.
 */
export function usePaymentAccounts(
  storeId: string,
  stores?: Array<{ id: string; name: string }>,
): { options: PaymentAccountOption[]; loading: boolean; error: string | null } {
  const [options, setOptions] = useState<PaymentAccountOption[]>([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const storesKey = (stores ?? []).map((store) => store.id).join(',')

  useEffect(() => {
    let cancelled = false
    const targets = stores && stores.length > 0
      ? stores
      : storeId
        ? [{ id: storeId, name: '' }]
        : []
    if (targets.length === 0) {
      setOptions([])
      return
    }
    setLoading(true)
    setError(null)
    void (async () => {
      try {
        const lists = await Promise.all(
          targets.map((store) =>
            fetchStorePaymentAccounts(store.id, targets.length > 1 ? store.name : undefined),
          ),
        )
        if (cancelled) return
        const seen = new Set<string>()
        const merged: PaymentAccountOption[] = []
        for (const option of lists.flat()) {
          if (isCashPaymentAccount(option) || seen.has(option.id)) continue
          seen.add(option.id)
          merged.push(option)
        }
        setOptions(merged)
      } catch (err) {
        if (cancelled) return
        setOptions([])
        setError(
          err instanceof Error
            ? `Could not load payment accounts: ${err.message}`
            : 'Could not load payment accounts.',
        )
      } finally {
        if (!cancelled) setLoading(false)
      }
    })()
    return () => {
      cancelled = true
    }
    // storesKey captures the store id list; store names only affect labels.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [storeId, storesKey])

  return { options, loading, error }
}

interface PaymentAccountSelectProps {
  /** Payment account id, or '' for Cash. */
  value: string
  onChange: (paymentAccountId: string) => void
  options: PaymentAccountOption[]
  loading?: boolean
  disabled?: boolean
  className?: string
  /** Label for the built-in Cash option. Default 'Cash'. */
  cashLabel?: string
}

export function PaymentAccountSelect({
  value,
  onChange,
  options,
  loading = false,
  disabled = false,
  className = '',
  cashLabel = 'Cash',
}: PaymentAccountSelectProps) {
  return (
    <GlassySelect
      value={value}
      onChange={onChange}
      disabled={disabled || loading}
      className={className}
      placeholder={loading ? 'Loading payment accounts…' : cashLabel}
      options={[
        { value: '', label: cashLabel },
        ...options.map((option) => ({
          value: option.id,
          label: [
            option.storeName ? `${option.name} — ${option.storeName}` : option.name,
            option.type ? `(${option.type})` : '',
            option.account_no ? `· ${option.account_no}` : '',
          ]
            .filter(Boolean)
            .join(' '),
        })),
      ]}
    />
  )
}

/** Local today as YYYY-MM-DD (never shifts by timezone). */
export function todayValue(): string {
  const now = new Date()
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`
}

export interface DuePaymentPayload {
  amount: number
  payment_account_id: string | null
  method: string
  payment_date: string
}

/**
 * POST /customers/{id}/due-payment and POST /suppliers/{id}/payment
 * both return { data: { ..., remaining_due, entry_no } }.
 */
export interface DuePaymentResponse {
  data?: {
    remaining_due?: string | number | null
    entry_no?: string | null
    opening_due_amount?: string | number | null
  } | null
  remaining_due?: string | number | null
}

/** Remaining due from a due/supplier payment response, or null if absent. */
export function remainingDueFromResponse(
  res: DuePaymentResponse | null | undefined,
): number | null {
  const value = res?.data?.remaining_due ?? res?.remaining_due
  if (value === null || value === undefined || value === '') return null
  const parsed = Number(value)
  return Number.isFinite(parsed) ? parsed : null
}

/**
 * Live due from a customer/supplier record, or null when the backend
 * does not send a live-due field. Deliberately ignores `opening_due`:
 * that is only the starting figure, not the current due (the supplier
 * list sends opening_due only, so supplier due stays blank there
 * instead of showing a wrong amount).
 */
export function dueAmountFromRecord(
  record:
    | {
        due_amount?: string | number | null
        total_due?: string | number | null
        remaining_due?: string | number | null
      }
    | null
    | undefined,
): number | null {
  const value = record?.due_amount ?? record?.total_due ?? record?.remaining_due
  if (value === null || value === undefined || value === '') return null
  const parsed = Number(value)
  return Number.isFinite(parsed) ? parsed : null
}

/**
 * Shared due-payment modal (customer due collection / supplier payment).
 * Amount defaults to the full due when known; paying more than the due
 * is blocked in the UI when `dueAmount` is provided (including a known
 * zero). `dueAmount` null/undefined means the live due is unknown —
 * the due row stays blank and the backend validates the amount. Cash
 * is the default payment account (payment_account_id null).
 */
export function DuePaymentModal({
  title,
  subtitle,
  dueAmount,
  storeId,
  stores,
  submitLabel,
  onClose,
  onSubmit,
}: {
  title: string
  subtitle: string
  dueAmount?: number | null
  storeId: string
  stores?: Array<{ id: string; name: string }>
  submitLabel: string
  onClose: () => void
  onSubmit: (payload: DuePaymentPayload) => Promise<void>
}) {
  const { options, loading, error: optionsError } = usePaymentAccounts(storeId, stores)
  const [amount, setAmount] = useState(
    dueAmount && dueAmount > 0 ? String(dueAmount) : '',
  )
  const [paymentAccountId, setPaymentAccountId] = useState('')
  const [paymentDate, setPaymentDate] = useState(todayValue())
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState<string | null>(null)

  const amountValue = Number(amount) || 0
  const overDue =
    dueAmount !== null && dueAmount !== undefined && amountValue > dueAmount
  const canSave = amountValue > 0 && !overDue && paymentDate !== '' && !saving

  async function handleSubmit(event: React.FormEvent) {
    event.preventDefault()
    if (!canSave) return
    setSaving(true)
    setError(null)
    try {
      await onSubmit({
        amount: amountValue,
        payment_account_id: paymentAccountId || null,
        method: paymentMethodName(options, paymentAccountId),
        payment_date: paymentDate,
      })
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Could not save the payment.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className="fixed inset-0 z-[60] flex items-start justify-center overflow-y-auto bg-ink-dark/40 p-4 backdrop-blur-sm">
      <div
        role="dialog"
        aria-modal="true"
        aria-label={title}
        className="my-8 w-full max-w-lg rounded-3xl border border-white/80 bg-white/90 p-6 shadow-2xl backdrop-blur-xl"
      >
        <div className="mb-4 flex items-center justify-between gap-3">
          <h3 className="text-lg font-bold text-ink-dark">{title}</h3>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close"
            className="rounded-lg border border-white/80 bg-white/80 px-2.5 py-1 text-sm font-bold text-text-muted hover:text-ink-dark"
          >
            ✕
          </button>
        </div>
        <form onSubmit={(event) => void handleSubmit(event)} className="space-y-4">
          <p className="text-sm text-text-muted">{subtitle}</p>
          {dueAmount !== null && dueAmount !== undefined ? (
            <div
              className={`rounded-xl px-4 py-3 text-sm font-semibold ${
                dueAmount > 0
                  ? 'bg-accent-coral/10 text-accent-coral'
                  : 'bg-emerald-500/10 text-emerald-700'
              }`}
            >
              Current Due: {dueAmount.toFixed(2)}
            </div>
          ) : null}
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <label className="mb-1 block text-xs font-bold text-text-muted">
                Amount *
              </label>
              <input
                type="number"
                min={0}
                step="0.01"
                value={amount}
                onChange={(event) => setAmount(event.target.value)}
                placeholder="0.00"
                required
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
              />
              {overDue ? (
                <p className="mt-1 text-xs font-medium text-accent-coral">
                  Amount cannot be more than the current due.
                </p>
              ) : null}
            </div>
            <div>
              <label className="mb-1 block text-xs font-bold text-text-muted">
                Payment Date *
              </label>
              <GlassyDatePickerLocal value={paymentDate} onChange={setPaymentDate} />
            </div>
          </div>
          <div>
            <label className="mb-1 block text-xs font-bold text-text-muted">
              Paid Via (Payment Account)
            </label>
            <PaymentAccountSelect
              value={paymentAccountId}
              onChange={setPaymentAccountId}
              options={options}
              loading={loading}
            />
            {optionsError ? (
              <p className="mt-1 text-xs font-medium text-accent-coral">{optionsError} Cash is still available.</p>
            ) : null}
          </div>
          {error ? (
            <div className="rounded-xl border border-accent-coral/30 bg-accent-coral/10 px-4 py-3 text-sm font-medium text-accent-coral">
              {error}
            </div>
          ) : null}
          <div className="flex justify-end gap-2">
            <button
              type="button"
              onClick={onClose}
              className="rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm font-semibold text-brand-deep hover:bg-white"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={!canSave}
              className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand disabled:opacity-50"
            >
              {saving ? 'Saving…' : submitLabel}
            </button>
          </div>
        </form>
      </div>
    </div>
  )
}
