import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react'
import { NavLink, useNavigate } from 'react-router-dom'
import { api, type OwnerSummary } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import { CompanyLogo, HeaderLogoutButton, useCompanyBranding } from './CompanyBranding'

interface AppShellProps {
  children: ReactNode
}

interface OwnerNotification {
  id: string
  store_id?: string | null
  type?: string | null
  message?: string | null
  read_at?: string | null
  created_at?: string | null
  // Added on the client when merging the per-store responses.
  storeName?: string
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

const sidebarLabelClass = (expanded: boolean) =>
  `whitespace-nowrap transition-[opacity,transform] duration-200 ease-out ${
    expanded ? 'translate-x-0 opacity-100 delay-75' : 'pointer-events-none -translate-x-1 opacity-0'
  }`

const sidebarScrollClass =
  'min-h-0 flex-1 overflow-y-auto overflow-x-hidden pr-1 [scrollbar-width:thin] [scrollbar-color:rgba(22,137,216,0.35)_transparent] [&::-webkit-scrollbar]:w-1.5 [&::-webkit-scrollbar-track]:bg-transparent [&::-webkit-scrollbar-thumb]:rounded-full [&::-webkit-scrollbar-thumb]:bg-[#1689D8]/30'

export default function AppShell({ children }: AppShellProps) {
  const navigate = useNavigate()
  const [now, setNow] = useState(() => new Date())
  const [mobileOpen, setMobileOpen] = useState(false)
  const [notifOpen, setNotifOpen] = useState(false)
  const [notifications, setNotifications] = useState<OwnerNotification[]>([])
  const [notifLoading, setNotifLoading] = useState(false)
  const [notifError, setNotifError] = useState(false)
  const [markingAllRead, setMarkingAllRead] = useState(false)
  const notifRef = useRef<HTMLDivElement>(null)
  const unreadCount = notifications.filter((n) => !n.read_at).length
  const [collapsed, setCollapsed] = useState(() => localStorage.getItem('laverkhata.sidebar.collapsed.v2') !== '0')
  const [sidebarHover, setSidebarHover] = useState(false)
  const sidebarExpanded = !collapsed || sidebarHover

  function toggleSidebar() {
    setCollapsed((value) => {
      localStorage.setItem('laverkhata.sidebar.collapsed.v2', value ? '0' : '1')
      return !value
    })
  }
  const branding = useCompanyBranding()

  useEffect(() => {
    const timer = window.setInterval(() => setNow(new Date()), 1000)
    return () => window.clearInterval(timer)
  }, [])

  // Owner notifications: GET /api/v1/notifications requires a store_id
  // (one store per call), so load the owner's stores from the summary
  // and merge every store's notifications, newest first. The backend
  // already filters to the owner audience (e.g. purchase_pending).
  const loadNotifications = useCallback(async () => {
    setNotifLoading(true)
    try {
      const summary = await api<OwnerSummary>('/api/v1/owner/summary', { background: true })
      const perStore = await Promise.all(
        (summary.store_list ?? []).map(async (store) => {
          try {
            const res = await api<{ data?: OwnerNotification[] } | OwnerNotification[]>(
              `/api/v1/notifications?store_id=${encodeURIComponent(store.id)}`,
              { background: true },
            )
            const list = Array.isArray(res) ? res : (res.data ?? [])
            return list.map((n) => ({
              ...n,
              store_id: n.store_id || store.id,
              storeName: store.name,
            }))
          } catch {
            return [] as OwnerNotification[]
          }
        }),
      )
      const merged = perStore.flat().sort((a, b) =>
        String(b.created_at ?? '').localeCompare(String(a.created_at ?? '')),
      )
      setNotifications(merged)
      setNotifError(false)
    } catch {
      setNotifError(true)
    } finally {
      setNotifLoading(false)
    }
  }, [])

  useEffect(() => {
    void loadNotifications()
    const timer = window.setInterval(() => void loadNotifications(), 30000)
    const onFocus = () => void loadNotifications()
    window.addEventListener('focus', onFocus)
    return () => {
      window.clearInterval(timer)
      window.removeEventListener('focus', onFocus)
    }
  }, [loadNotifications])

  async function markAllNotificationsRead() {
    if (unreadCount === 0 || markingAllRead) return
    setMarkingAllRead(true)
    const nowIso = new Date().toISOString()
    setNotifications((prev) => prev.map((n) => (n.read_at ? n : { ...n, read_at: nowIso })))
    try {
      await api('/api/v1/notifications/read-all', { method: 'POST' })
    } catch {
      // Reconcile with the server if the bulk update failed.
      void loadNotifications()
    } finally {
      setMarkingAllRead(false)
    }
  }

  async function openNotification(notification: OwnerNotification) {
    if (!notification.read_at) {
      setNotifications((prev) =>
        prev.map((n) =>
          n.id === notification.id ? { ...n, read_at: new Date().toISOString() } : n,
        ),
      )
      if (notification.store_id) {
        try {
          await api(
            `/api/v1/notifications/${encodeURIComponent(notification.id)}/read?store_id=${encodeURIComponent(notification.store_id)}`,
            { method: 'POST' },
          )
        } catch {
          // Keep the optimistic read state; next poll reconciles.
        }
      }
    }
    setNotifOpen(false)
    if (notification.type === 'purchase_pending') {
      navigate('/confirm-purchases')
    } else if (notification.type?.includes('return')) {
      navigate('/return-products')
    }
  }

  // Close the notification dropdown on an outside click (Escape below).
  useEffect(() => {
    if (!notifOpen) return
    const onPointerDown = (event: MouseEvent) => {
      if (notifRef.current && !notifRef.current.contains(event.target as Node)) {
        setNotifOpen(false)
      }
    }
    document.addEventListener('mousedown', onPointerDown)
    return () => document.removeEventListener('mousedown', onPointerDown)
  }, [notifOpen])

  useEscapeClose(mobileOpen, () => setMobileOpen(false))
  useEscapeClose(notifOpen, () => setNotifOpen(false))

  function handleLogout() {
    // Clear every auth key, not just the token: a stale manager role
    // left behind would bounce the next owner login to a store page.
    localStorage.removeItem('laverkhata.token')
    localStorage.removeItem('laverkhata.role')
    localStorage.removeItem('laverkhata.manager_store_id')
    localStorage.removeItem('laverkhata.manager_store_slug')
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
      to: '/brands',
      label: 'Brands',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-5 5a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z" />
        </svg>
      ),
    },
    {
      to: '/stock-purchase',
      label: 'Stock Purchase',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.3 4.6a1 1 0 00.9 1.4H19M9 22a1 1 0 100-2 1 1 0 000 2zm9 0a1 1 0 100-2 1 1 0 000 2z" />
        </svg>
      ),
    },
    {
      to: '/distribute',
      label: 'Distribute',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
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
      to: '/deleted-products',
      label: 'Deleted Products',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
        </svg>
      ),
    },
    {
      to: '/return-products',
      label: 'Return Products',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6" />
        </svg>
      ),
    },
    {
      to: '/sell-report',
      label: 'Sell Report',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M3 3v18h18M8 17v-6m5 6V7m5 10v-9" />
        </svg>
      ),
    },
    {
      to: '/supplier-report',
      label: 'Supplier Report',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M9 17a2 2 0 11-4 0 2 2 0 014 0zM19 17a2 2 0 11-4 0 2 2 0 014 0zM13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1" />
        </svg>
      ),
    },
    {
      to: '/accounting',
      label: 'Journal & Accounts',
      section: 'Accounting',
      end: false,
      icon: (
        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M12 3v18m0 0l-4-4m4 4l4-4M5 7h4M5 12h4M5 17h4m6-10h4m-4 5h4m-4 5h4" />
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

  const renderSidebar = (expanded: boolean) => (
    // Fixed inner width: content never reflows while the aside width
    // animates, the aside simply clips it. Header/footer stay put,
    // only the nav between them scrolls.
    <div className="flex h-full min-h-0 w-72 flex-col p-4">
      <div
        className={`mb-6 flex shrink-0 items-center gap-3 overflow-hidden rounded-2xl border border-white/80 bg-white/60 py-3 shadow-sm transition-[width,padding] duration-[280ms] ease-[cubic-bezier(0.22,1,0.36,1)] ${expanded ? 'w-full px-3' : 'w-12 px-1'}`}
        title={branding.companyName || 'Laverkhata'}
      >
        <CompanyLogo
          branding={branding}
          fallbackName="Laverkhata"
          className="h-10 w-10 shrink-0 rounded-xl border border-white shadow-brand text-sm"
        />
        <div className={`min-w-0 ${sidebarLabelClass(expanded)}`}>
          <p className="whitespace-nowrap text-base font-bold tracking-tight text-ink-dark">
            {branding.companyName || 'Laverkhata'}
          </p>
          <p className="whitespace-nowrap text-[11px] font-medium text-brand-primary">Owner Portal</p>
        </div>
      </div>

      <nav className={sidebarScrollClass} aria-label="Sidebar Navigation">
        <div className="space-y-1.5 pb-1">
          {navItems.map((item) => (
            <div key={item.to}>
              {'section' in item && item.section ? (
                <p
                  className={`px-3.5 pb-1 pt-4 text-[11px] font-bold uppercase tracking-wider text-brand-primary ${sidebarLabelClass(expanded)}`}
                >
                  {item.section}
                </p>
              ) : null}
            <NavLink
              to={item.to}
              end={item.end}
              onClick={() => setMobileOpen(false)}
              title={item.label}
              className={({ isActive }) =>
                [
                  'flex items-center gap-3 overflow-hidden rounded-xl px-3.5 py-2.5 text-base font-bold transition-colors duration-200',
                  isActive
                    ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                    : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
                ].join(' ')
              }
            >
              <span className="shrink-0">{item.icon}</span>
              <span className={sidebarLabelClass(expanded)}>{item.label}</span>
            </NavLink>
            </div>
          ))}
        </div>
      </nav>

      <button
        type="button"
        onClick={handleLogout}
        title="Logout"
        className="mt-4 flex w-full shrink-0 items-center gap-3 overflow-hidden rounded-xl border border-white/70 bg-white/60 px-3.5 py-2.5 text-sm font-semibold text-accent-coral transition-colors duration-200 hover:bg-accent-coral hover:text-white"
      >
        <svg className="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
        </svg>
        <span className={sidebarLabelClass(expanded)}>Logout</span>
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
        {/* Fixed to the viewport: page scroll never moves the sidebar.
            Hover-expand overlays the content (no layout jump); the main
            column margin below follows only the pinned collapsed state. */}
        <aside
          onMouseEnter={() => setSidebarHover(true)}
          onMouseLeave={() => setSidebarHover(false)}
          className={`fixed left-0 top-0 z-40 hidden h-dvh overflow-hidden border-r border-white/70 bg-white/55 backdrop-blur-xl shadow-[0_8px_32px_rgba(22,137,216,0.08)] transition-[width] duration-[280ms] ease-[cubic-bezier(0.22,1,0.36,1)] will-change-[width] lg:block ${sidebarExpanded ? 'w-72' : 'w-20'}`}
        >
          <div className="h-full overflow-hidden">{renderSidebar(sidebarExpanded)}</div>
        </aside>

        {/* Mobile Sidebar Drawer */}
        {mobileOpen ? (
          <div className="fixed inset-0 z-50 flex lg:hidden">
            <div
              className="fixed inset-0 bg-ink-dark/30 backdrop-blur-sm"
              onClick={() => setMobileOpen(false)}
            />
            <aside className="relative z-10 h-full w-72 max-w-[85vw] overflow-hidden border-r border-white/70 bg-white/85 backdrop-blur-xl shadow-2xl">
              {renderSidebar(true)}
            </aside>
          </div>
        ) : null}

        {/* Main Column — left padding reserves the pinned sidebar width;
            hover-expand floats over it instead of pushing content. */}
        <div
          className={`flex min-w-0 flex-1 flex-col transition-[padding] duration-[280ms] ease-[cubic-bezier(0.22,1,0.36,1)] ${collapsed ? 'lg:pl-20' : 'lg:pl-72'}`}
        >
          {/* Top Header */}
          <header className="sticky top-0 z-30 border-b border-white/70 bg-white/55 backdrop-blur-xl px-4 sm:px-8 py-3.5 shadow-[0_4px_20px_rgba(22,137,216,0.06)]">
            <div className="mx-auto flex max-w-6xl items-center justify-between gap-4">
              <div className="flex items-center gap-3">
                <button
                  type="button"
                  onClick={toggleSidebar}
                  className="hidden lg:inline-flex items-center justify-center rounded-xl border border-white/80 bg-white/70 p-2 text-ink-dark hover:bg-white"
                  aria-label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
                  title={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
                >
                  <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 6h16M4 12h16M4 18h16" />
                  </svg>
                </button>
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

              <div className="flex items-center gap-2 sm:gap-4">
                {/* Notification Bell */}
                <div className="relative" ref={notifRef}>
                  <button
                    type="button"
                    onClick={() => {
                      setNotifOpen((o) => !o)
                      if (!notifOpen) void loadNotifications()
                    }}
                    className="relative flex h-10 w-10 items-center justify-center rounded-full border border-white/80 bg-white/70 text-brand-deep shadow-sm hover:bg-white transition"
                    aria-label={unreadCount > 0 ? `Notifications, ${unreadCount} unread` : 'Notifications'}
                    aria-expanded={notifOpen}
                  >
                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                    </svg>
                    {unreadCount > 0 ? (
                      <span className="absolute -right-1 -top-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-accent-coral px-1 text-[11px] font-bold text-white shadow">
                        {unreadCount > 99 ? '99+' : unreadCount}
                      </span>
                    ) : null}
                  </button>
                  {notifOpen ? (
                    <div className="absolute right-0 mt-2 w-80 max-w-[calc(100vw-2rem)] rounded-2xl border border-white/80 bg-white/95 backdrop-blur-xl p-4 shadow-xl z-50">
                      <div className="mb-2 flex items-center justify-between gap-2">
                        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">
                          Notifications{unreadCount > 0 ? ` (${unreadCount} unread)` : ''}
                        </p>
                        <button
                          type="button"
                          onClick={() => void markAllNotificationsRead()}
                          disabled={unreadCount === 0 || markingAllRead}
                          className="shrink-0 text-[11px] font-semibold text-brand-primary transition hover:underline disabled:cursor-not-allowed disabled:opacity-40 disabled:no-underline"
                        >
                          {markingAllRead ? 'Marking…' : 'Mark all as read'}
                        </button>
                      </div>
                      {notifications.length === 0 ? (
                        <p className="text-xs text-text-muted">
                          {notifLoading
                            ? 'Loading notifications…'
                            : notifError
                              ? 'Could not load notifications.'
                              : 'No new notifications.'}
                        </p>
                      ) : (
                        <ul className="max-h-96 space-y-1 overflow-y-auto">
                          {notifications.map((notification) => (
                            <li key={`${notification.store_id ?? ''}-${notification.id}`}>
                              <button
                                type="button"
                                onClick={() => void openNotification(notification)}
                                className={`block w-full rounded-xl px-3 py-2 text-left transition hover:bg-brand-primary/10 ${
                                  notification.read_at ? '' : 'bg-brand-primary/10'
                                }`}
                              >
                                <span className="flex items-start gap-2">
                                  {!notification.read_at ? (
                                    <span className="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-accent-coral" aria-hidden="true" />
                                  ) : null}
                                  <span className="min-w-0">
                                    <span className="block text-sm text-ink-dark">
                                      {notification.message || 'Notification'}
                                    </span>
                                    <span className="mt-0.5 block text-[11px] text-text-muted">
                                      {[notification.storeName, notification.created_at ? new Date(notification.created_at).toLocaleString() : '']
                                        .filter(Boolean)
                                        .join(' · ')}
                                    </span>
                                  </span>
                                </span>
                              </button>
                            </li>
                          ))}
                        </ul>
                      )}
                    </div>
                  ) : null}
                </div>

                {/* Date & Time Pill */}
                <div className="hidden sm:flex items-center gap-3 rounded-2xl border border-white/80 bg-white/65 px-4 py-2 shadow-sm backdrop-blur-md">
                  <div className="text-right">
                    <p className="text-sm font-bold tabular-nums text-ink-dark leading-tight">
                      {formatTime(now)}
                    </p>
                    <p className="text-[11px] font-medium text-text-muted leading-tight">
                      {formatDate(now)}
                    </p>
                  </div>
                </div>

                {/* Company Logo Circle */}
                <CompanyLogo
                  branding={branding}
                  fallbackName="Laverkhata"
                  className="h-10 w-10 shrink-0 rounded-full border-2 border-white shadow-brand text-sm"
                />
                <HeaderLogoutButton onLogout={handleLogout} />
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
