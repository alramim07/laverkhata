import { useEscapeClose } from '../hooks/useEscapeClose'

type Props = {
  contactNumber: string | null
  onClose: () => void
}

export default function UpgradeModal({ contactNumber, onClose }: Props) {
  useEscapeClose(true, onClose)

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center bg-navy/70 p-4 backdrop-blur-sm"
      role="dialog"
      aria-modal="true"
      aria-label="Upgrade plan"
    >
      <div className="w-full max-w-md rounded-2xl border border-white/10 bg-slate/95 p-6 shadow-2xl">
        <p className="text-xs font-semibold uppercase tracking-[0.2em] text-accent">Store limit reached</p>
        <h2 className="mt-3 text-2xl font-semibold text-white">Upgrade your plan to get an extra store</h2>
        <p className="mt-4 text-sm text-white/70">
          Contact the platform operator to increase your store limit.
        </p>
        {contactNumber ? (
          <p className="mt-3 rounded-xl border border-white/10 bg-white/5 px-4 py-3 text-sm text-white">
            Contact: <span className="font-semibold text-accent">{contactNumber}</span>
          </p>
        ) : null}
        <div className="mt-6 flex justify-end">
          <button
            type="button"
            onClick={onClose}
            className="rounded-xl bg-primary px-4 py-2 text-sm font-semibold text-white transition hover:bg-primary/90"
          >
            Close
          </button>
        </div>
      </div>
    </div>
  )
}
