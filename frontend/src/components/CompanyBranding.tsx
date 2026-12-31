import { useEffect, useState } from 'react'
import { api } from '../api/client'

export interface CompanyBranding {
  companyName: string
  logoUrl: string | null
}

interface StoredBranding {
  storeName?: string
  companyName?: string
  logoPreview?: string | null
  logoUrl?: string | null
}

function readStoredBranding(): CompanyBranding {
  try {
    const raw = localStorage.getItem('laverkhata.settings')
    const parsed = raw ? (JSON.parse(raw) as StoredBranding) : {}
    return {
      companyName: (parsed.storeName || parsed.companyName || '').trim(),
      logoUrl: parsed.logoPreview || parsed.logoUrl || null,
    }
  } catch {
    return { companyName: '', logoUrl: null }
  }
}

/**
 * Company name/logo for the sidebar and header, for owner and manager.
 *
 * The server copy (GET /api/v1/branding) is the source of truth: a
 * manager, or the owner on a new browser/origin, has no logo in
 * localStorage, which is why the layouts used to fall back to slug
 * initials. localStorage is only the instant first paint and the
 * fallback while the server copy is still empty (pre-migration).
 */
export function useCompanyBranding(): CompanyBranding {
  const [branding, setBranding] = useState<CompanyBranding>(() => readStoredBranding())

  useEffect(() => {
    const syncFromStorage = () => setBranding(readStoredBranding())
    window.addEventListener('laverkhata:settings-updated', syncFromStorage)
    window.addEventListener('storage', syncFromStorage)

    let cancelled = false
    void (async () => {
      try {
        const res = await api<{
          data?: { company_name?: string | null; logo_url?: string | null }
          company_name?: string | null
          logo_url?: string | null
        }>('/api/v1/branding', { background: true })
        const server = res.data ?? res
        const serverName = server.company_name?.trim() || ''
        const serverLogo = server.logo_url?.trim() || null
        if (cancelled || (!serverName && !serverLogo)) return

        setBranding((prev) => {
          const next = {
            companyName: serverName || prev.companyName,
            logoUrl: serverLogo || prev.logoUrl,
          }
          try {
            const raw = localStorage.getItem('laverkhata.settings')
            const parsed = raw ? (JSON.parse(raw) as Record<string, unknown>) : {}
            localStorage.setItem(
              'laverkhata.settings',
              JSON.stringify({ ...parsed, storeName: next.companyName, logoPreview: next.logoUrl }),
            )
          } catch {
            // Cache is best-effort; the server copy above already applied.
          }
          return next
        })
      } catch {
        // Keep the local fallback; initials render if there is none.
      }
    })()

    return () => {
      cancelled = true
      window.removeEventListener('laverkhata:settings-updated', syncFromStorage)
      window.removeEventListener('storage', syncFromStorage)
    }
  }, [])

  return branding
}

function getInitials(name?: string) {
  if (!name?.trim()) return 'LV'
  const parts = name.trim().split(/\s+/)
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase()
  return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase()
}

interface CompanyLogoProps {
  branding: CompanyBranding
  /** Used for the title and the initials fallback when no logo is set. */
  fallbackName?: string
  /** Size/shape classes shared by the logo image and the initials box. */
  className: string
}

/** Company logo image, or initials only when no logo is set / it fails. */
export function CompanyLogo({ branding, fallbackName, className }: CompanyLogoProps) {
  const [failed, setFailed] = useState(false)
  const name = branding.companyName || fallbackName?.trim() || 'Company Logo'

  useEffect(() => {
    setFailed(false)
  }, [branding.logoUrl])

  if (branding.logoUrl && !failed) {
    return (
      <img
        src={branding.logoUrl}
        alt={name}
        title={name}
        onError={() => setFailed(true)}
        className={`${className} bg-white object-contain p-0.5`}
      />
    )
  }

  return (
    <div
      title={name}
      className={`${className} flex items-center justify-center bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] font-bold text-white`}
    >
      {getInitials(name)}
    </div>
  )
}

/** Header logout button; the caller passes its existing logout handler. */
export function HeaderLogoutButton({ onLogout }: { onLogout: () => void }) {
  return (
    <button
      type="button"
      onClick={onLogout}
      title="Logout"
      aria-label="Logout"
      className="flex h-10 shrink-0 items-center gap-2 rounded-full border border-white/80 bg-white/70 px-3 text-sm font-bold text-accent-coral shadow-sm transition hover:bg-accent-coral hover:text-white"
    >
      <svg className="h-5 w-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
      </svg>
      <span className="hidden sm:inline">Logout</span>
    </button>
  )
}
