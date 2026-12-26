import { useEffect, useState, type ReactNode } from 'react'
import { NavLink, useLocation, useNavigate, useParams } from 'react-router-dom'

interface StorePOSLayoutProps {
  children: ReactNode
}

function formatTime(date: Date) {
  return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: true })
}

function formatDate(date: Date) {
  return date.toLocaleDateString([], { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric' })
}

export default function StorePOSLayout({ children }: StorePOSLayoutProps) {
  const { storeSlug } = useParams<{ storeSlug: string }>()
  const location = useLocation()
  const navigate = useNavigate()
  const currentTab = new URLSearchParams(location.search).get('tab')
  const isContactsPage = location.pathname.endsWith('/contacts')
  const [now, setNow] = useState(() => new Date())
  const [mobileOpen, setMobileOpen] = useState(false)
  const [notifOpen, setNotifOpen] = useState(false)
  const [contactsOpen, setContactsOpen] = useState(true)

  useEffect(() => {
    const timer = window.setInterval(() => setNow(new Date()), 1000)
    return () => window.clearInterval(timer)
  }, [])

  function handleLogout() {
    const isManager = localStorage.getItem('laverkhata.role') === 'manager'
    localStorage.removeItem('laverkhata.token')
    localStorage.removeItem('laverkhata.role')
    localStorage.removeItem('laverkhata.manager_store_id')
    localStorage.removeItem('laverkhata.manager_store_slug')
    navigate(isManager ? '/manager/login' : '/login', { replace: true })
  }

  const base = `/${storeSlug || 'store'}`
  const navItems = [
    { to: `${base}/dashboard`, label: 'Dashboard' },
    { to: `${base}/contacts`, label: 'Contacts' },
    { to: `${base}/products`, label: 'Products' },
    { to: `${base}/categories`, label: 'Categories' },
    { to: `${base}/brands`, label: 'Brands' },
    { to: `${base}/warranties`, label: 'Warranties' },
    { to: `${base}/purchases`, label: 'Stock Purchase' },
    { to: `${base}/payments`, label: 'Payment Options' },
    { to: `${base}/invoices`, label: 'Invoice' },
  ]

  const sidebarContent = (
    <div className="flex h-full flex-col justify-between p-4">
      <div>
        <div className="flex items-center gap-3 px-3 py-3 mb-5 rounded-2xl bg-white/60 border border-white/80 shadow-sm">
          <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] text-white font-bold shadow-brand">
            {(storeSlug || 'S').slice(0, 2).toUpperCase()}
          </div>
          <div className="min-w-0">
            <p className="truncate text-base font-bold text-ink-dark capitalize">{storeSlug || 'Store'}</p>
            <p className="text-[11px] font-medium text-brand-primary">Store POS</p>
          </div>
        </div>

        <nav className="space-y-1" aria-label="Store POS Navigation">
          <NavLink
            to={`${base}/dashboard`}
            onClick={() => setMobileOpen(false)}
            className={({ isActive }) =>
              [
                'flex items-center rounded-xl px-3.5 py-2 text-sm font-medium transition-all',
                isActive
                  ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                  : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
              ].join(' ')
            }
          >
            Dashboard
          </NavLink>

          <div>
            <button
              type="button"
              onClick={() => setContactsOpen((o) => !o)}
              className="flex w-full items-center justify-between rounded-xl px-3.5 py-2 text-sm font-medium text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep transition-all"
            >
              <span>Contacts</span>
              <span className="text-xs">{contactsOpen ? '▾' : '▸'}</span>
            </button>
            {contactsOpen ? (
              <div className="ml-4 mt-1 space-y-1 border-l border-brand-primary/20 pl-2.5">
                <NavLink
                  to={`${base}/contacts?tab=customers`}
                  onClick={() => setMobileOpen(false)}
                  className={[
                    'block rounded-lg px-3 py-1.5 text-xs font-medium transition-all',
                    isContactsPage && currentTab === 'customers'
                      ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                      : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
                  ].join(' ')}
                >
                  Customer List
                </NavLink>
                {localStorage.getItem('laverkhata.role') !== 'manager' ? (
                  <NavLink
                    to={`${base}/contacts?tab=add`}
                    onClick={() => setMobileOpen(false)}
                    className={[
                      'block rounded-lg px-3 py-1.5 text-xs font-medium transition-all',
                      isContactsPage && currentTab !== 'customers'
                        ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                        : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
                    ].join(' ')}
                  >
                    Suppliers
                  </NavLink>
                ) : null}
              </div>
            ) : null}
          </div>

          {navItems.slice(2).map((item) => (
            <NavLink
              key={item.to}
              to={item.to}
              onClick={() => setMobileOpen(false)}
              className={({ isActive }) =>
                [
                  'flex items-center rounded-xl px-3.5 py-2 text-sm font-medium transition-all',
                  isActive
                    ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                    : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
                ].join(' ')
              }
            >
              {item.label}
            </NavLink>
          ))}
        </nav>
      </div>

      <div className="space-y-2 pt-4">
        {localStorage.getItem('laverkhata.role') !== 'manager' ? (
          <NavLink
            to="/"
            className="flex w-full items-center justify-center rounded-xl border border-white/80 bg-white/70 px-3.5 py-2 text-xs font-semibold text-brand-deep hover:bg-white transition"
          >
            ← Owner Dashboard
          </NavLink>
        ) : null}
        <button
          type="button"
          onClick={handleLogout}
          className="flex w-full items-center justify-center rounded-xl border border-white/70 bg-white/60 px-3.5 py-2 text-sm font-semibold text-accent-coral transition-all hover:bg-accent-coral hover:text-white"
        >
          Logout
        </button>
      </div>
    </div>
  )

  return (
    <div className="relative min-h-screen bg-gradient-to-br from-[#eaf4fc] via-[#f4f9ff] to-[#dcecfb] text-ink-dark">
      <div className="relative z-10 flex min-h-screen">
        <aside className="hidden lg:block w-64 shrink-0 border-r border-white/70 bg-white/55 backdrop-blur-xl shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
          <div className="sticky top-0 h-screen overflow-y-auto">{sidebarContent}</div>
        </aside>

        {mobileOpen ? (
          <div className="fixed inset-0 z-50 flex lg:hidden">
            <div className="fixed inset-0 bg-ink-dark/30 backdrop-blur-sm" onClick={() => setMobileOpen(false)} />
            <aside className="relative z-10 w-64 border-r border-white/70 bg-white/85 backdrop-blur-xl shadow-2xl">
              {sidebarContent}
            </aside>
          </div>
        ) : null}

        <div className="flex flex-1 flex-col min-w-0">
          <header className="sticky top-0 z-30 border-b border-white/70 bg-white/55 backdrop-blur-xl px-4 sm:px-8 py-3.5">
            <div className="mx-auto flex max-w-6xl items-center justify-between gap-4">
              <div className="flex items-center gap-3">
                <button
                  type="button"
                  onClick={() => setMobileOpen(true)}
                  className="inline-flex lg:hidden items-center justify-center rounded-xl border border-white/80 bg-white/70 p-2 text-ink-dark"
                  aria-label="Open menu"
                >
                  ☰
                </button>
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Store POS</p>
                  <p className="text-sm font-semibold text-ink-dark capitalize">{storeSlug}</p>
                </div>
              </div>

              <div className="flex items-center gap-3">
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

                <div className="flex items-center gap-3 rounded-2xl border border-white/80 bg-white/65 px-4 py-2 shadow-sm">
                  <div className="text-right">
                    <p className="text-sm font-bold tabular-nums text-ink-dark leading-tight">{formatTime(now)}</p>
                    <p className="text-[11px] font-medium text-text-muted leading-tight">{formatDate(now)}</p>
                  </div>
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
