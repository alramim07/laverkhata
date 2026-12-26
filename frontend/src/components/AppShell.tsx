import { useEffect, useState, type ReactNode } from 'react'
import { NavLink, useNavigate } from 'react-router-dom'

interface AppShellProps {
  children: ReactNode
}

interface StoredBranding {
  ownerName?: string
  storeName?: string
  logoPreview?: string | null
}

function readBranding(): StoredBranding {
  try {
    const raw = localStorage.getItem('laverkhata.settings')
    return raw ? (JSON.parse(raw) as StoredBranding) : {}
  } catch {
    return {}
  }
}

function getInitials(name?: string) {
  if (!name?.trim()) return 'OW'
  const parts = name.trim().split(/\s+/)
  if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase()
  return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase()
}

function formatTime(date: Date) {
  return date.toLocaleTimeString([], {
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hour12: true,
  })
}

function formatDate(date: Date) {
  return date.toLocaleDateString([], {
    weekday: 'short',
    year: 'numeric',
    month: 'short',
    day: 'numeric',
  })
}

export default function AppShell({ children }: AppShellProps) {
  const navigate = useNavigate()
  const [now, setNow] = useState(() => new Date())
  const [mobileOpen, setMobileOpen] = useState(false)
  const [notifOpen, setNotifOpen] = useState(false)
  const [branding, setBranding] = useState<StoredBranding>(() => readBranding())

  useEffect(() => {
    const timer = window.setInterval(() => setNow(new Date()), 1000)
    const syncBranding = () => setBranding(readBranding())
    window.addEventListener('laverkhata:settings-updated', syncBranding)
    window.addEventListener('storage', syncBranding)
    return () => {
      window.clearInterval(timer)
      window.removeEventListener('laverkhata:settings-updated', syncBranding)
      window.removeEventListener('storage', syncBranding)
    }
  }, [])

  useEffect(() => {
    const timer = window.setInterval(() => setNow(new Date()), 1000)
    return () => window.clearInterval(timer)
  }, [])

  function handleLogout() {
    localStorage.removeItem('laverkhata.token')
    navigate('/owner/login', { replace: true })
  }

  const navItems = [
    {
      to: '/',
      label: 'Dashboard',
      end: true,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6" />
        </svg>
      ),
    },
    {
      to: '/products',
      label: 'Stock Management',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
        </svg>
      ),
    },
    {
      to: '/confirm-purchases',
      label: 'Confirm Store Purchase',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
        </svg>
      ),
    },
    {
      to: '/settings',
      label: 'Settings',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
        </svg>
      ),
    },
  ]

  const sidebarContent = (
    <div className="flex h-full flex-col justify-between p-4">
      <div>
        <div className="flex items-center gap-3 px-3 py-3 mb-6 rounded-2xl bg-white/60 border border-white/80 shadow-sm">
          {branding.logoPreview ? (
            <img
              src={branding.logoPreview}
              alt={branding.storeName || 'Shop Logo'}
              className="h-10 w-10 rounded-xl object-cover shadow-brand border border-white"
            />
          ) : (
            <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] text-white shadow-brand">
              <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
              </svg>
            </div>
          )}
          <div className="min-w-0">
            <p className="truncate text-base font-bold tracking-tight text-ink-dark">
              {branding.storeName?.trim() || 'Laverkhata'}
            </p>
            <p className="text-[11px] font-medium text-brand-primary">Owner Portal</p>
          </div>
        </div>

        <nav className="space-y-1.5" aria-label="Sidebar Navigation">
          {navItems.map((item) => (
            <NavLink
              key={item.to}
              to={item.to}
              end={item.end}
              onClick={() => setMobileOpen(false)}
              className={({ isActive }) =>
                [
                  'flex items-center gap-3 rounded-xl px-3.5 py-2.5 text-sm font-medium transition-all',
                  isActive
                    ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                    : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
                ].join(' ')
              }
            >
              {item.icon}
              <span>{item.label}</span>
            </NavLink>
          ))}
        </nav>
      </div>

      <button
        type="button"
        onClick={handleLogout}
        className="flex w-full items-center gap-3 rounded-xl border border-white/70 bg-white/60 px-3.5 py-2.5 text-sm font-semibold text-accent-coral transition-all hover:bg-accent-coral hover:text-white"
      >
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
        </svg>
        <span>Logout</span>
      </button>
    </div>
  )

  return (
    <div className="relative min-h-screen bg-gradient-to-br from-[#eaf4fc] via-[#f4f9ff] to-[#dcecfb] text-ink-dark">
      {/* Subtle ambient background blobs for glassmorphism */}
      <div className="pointer-events-none fixed inset-0 overflow-hidden">
        <div className="absolute -top-24 -left-24 h-80 w-80 rounded-full bg-[#52B6F2]/25 blur-3xl" />
        <div className="absolute top-1/3 -right-24 h-96 w-96 rounded-full bg-[#1689D8]/20 blur-3xl" />
        <div className="absolute -bottom-24 left-1/3 h-80 w-80 rounded-full bg-[#0B4F8A]/10 blur-3xl" />
      </div>

      <div className="relative z-10 flex min-h-screen">
        {/* Desktop Sidebar */}
        <aside className="hidden lg:block w-64 shrink-0 border-r border-white/70 bg-white/55 backdrop-blur-xl shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
          <div className="sticky top-0 h-screen">{sidebarContent}</div>
        </aside>

        {/* Mobile Sidebar Drawer */}
        {mobileOpen ? (
          <div className="fixed inset-0 z-50 flex lg:hidden">
            <div
              className="fixed inset-0 bg-ink-dark/30 backdrop-blur-sm"
              onClick={() => setMobileOpen(false)}
            />
            <aside className="relative z-10 w-64 border-r border-white/70 bg-white/85 backdrop-blur-xl shadow-2xl">
              {sidebarContent}
            </aside>
          </div>
        ) : null}

        {/* Main Column */}
        <div className="flex flex-1 flex-col min-w-0">
          {/* Top Header */}
          <header className="sticky top-0 z-30 border-b border-white/70 bg-white/55 backdrop-blur-xl px-4 sm:px-8 py-3.5 shadow-[0_4px_20px_rgba(22,137,216,0.06)]">
            <div className="mx-auto flex max-w-6xl items-center justify-between gap-4">
              <div className="flex items-center gap-3">
                <button
                  type="button"
                  onClick={() => setMobileOpen(true)}
                  className="inline-flex lg:hidden items-center justify-center rounded-xl border border-white/80 bg-white/70 p-2 text-ink-dark hover:bg-white"
                  aria-label="Open navigation menu"
                >
                  <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 6h16M4 12h16M4 18h16" />
                  </svg>
                </button>
                <div className="hidden sm:block">
                  <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
                    Welcome back
                  </p>
                  <p className="text-sm font-semibold text-ink-dark">Owner Workspace</p>
                </div>
              </div>

              <div className="flex items-center gap-4">
                {/* Notification Bell */}
                <div className="relative">
                  <button
                    type="button"
                    onClick={() => setNotifOpen((o) => !o)}
                    className="flex h-10 w-10 items-center justify-center rounded-full border border-white/80 bg-white/70 text-brand-deep shadow-sm hover:bg-white transition"
                    aria-label="Notifications"
                  >
                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                    </svg>
                  </button>
                  {notifOpen ? (
                    <div className="absolute right-0 mt-2 w-72 rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-4 shadow-xl z-50">
                      <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary mb-2">Notifications</p>
                      <p className="text-xs text-text-muted">No new notifications.</p>
                    </div>
                  ) : null}
                </div>

                {/* Date & Time Pill */}
                <div className="flex items-center gap-3 rounded-2xl border border-white/80 bg-white/65 px-4 py-2 shadow-sm backdrop-blur-md">
                  <div className="text-right">
                    <p className="text-sm font-bold tabular-nums text-ink-dark leading-tight">
                      {formatTime(now)}
                    </p>
                    <p className="text-[11px] font-medium text-text-muted leading-tight">
                      {formatDate(now)}
                    </p>
                  </div>
                </div>

                {/* Owner Profile Picture Circle */}
                <div
                  className="flex h-10 w-10 items-center justify-center rounded-full border-2 border-white bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] text-sm font-bold text-white shadow-brand"
                  title={branding.ownerName?.trim() || 'Owner Profile'}
                >
                  {getInitials(branding.ownerName)}
                </div>
              </div>
            </div>
          </header>

          <main className="flex-1 px-4 sm:px-8 py-8">
            <div className="mx-auto max-w-6xl">{children}</div>
          </main>
        </div>
      </div>
    </div>
  )
}
