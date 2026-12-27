import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react'
import { NavLink, useLocation, useNavigate, useParams } from 'react-router-dom'
import { useEscapeClose } from '../hooks/useEscapeClose'
import { api, resolveStoreId, type OwnerSummary } from '../api/client'

interface StorePOSLayoutProps {
  children: ReactNode
}

interface StoredBranding {
  ownerName?: string
  storeName?: string
  logoPreview?: string | null
}

interface StoreNotification {
  id: string
  store_id?: string | null
  type?: string | null
  message?: string | null
  read_at?: string | null
  created_at?: string | null
}

function readBranding(): StoredBranding {
  try {
    const raw = localStorage.getItem('laverkhata.settings')
    return raw ? (JSON.parse(raw) as StoredBranding) : {}
  } catch {
    return {}
  }
}

const NAV_ICON_PATHS: Record<string, string> = {
  Dashboard: 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6',
  Contacts: 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z',
  Products: 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4',
  Categories: 'M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zm10 0a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zm10 0a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z',
  Brands: 'M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-5 5a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z',
  Warranties: 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z',
  'Stock Purchase': 'M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.3 4.6a1 1 0 00.9 1.4H19M9 22a1 1 0 100-2 1 1 0 000 2zm9 0a1 1 0 100-2 1 1 0 000 2z',
  'Payment Options': 'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z',
  Invoice: 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
  'Return Products': 'M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6',
  'Sell Report': 'M3 3v18h18M8 17v-6m5 6V7m5 10v-9',
  'Expense Report': 'M9 7h6m-6 4h6m-3 3h.01M5 3h14a1 1 0 011 1v16l-3-2-3 2-3-2-3 2-3-2-2 1.5V4a1 1 0 011-1z',
}

function NavIcon({ label }: { label: string }) {
  return (
    <svg className="h-5 w-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
      <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d={NAV_ICON_PATHS[label] || NAV_ICON_PATHS.Products} />
    </svg>
  )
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
  const [notifications, setNotifications] = useState<StoreNotification[]>([])
  const [notifLoading, setNotifLoading] = useState(false)
  const [notifError, setNotifError] = useState(false)
  const unreadCount = notifications.filter((n) => !n.read_at).length
  const notifRef = useRef<HTMLDivElement>(null)
  // Cache the resolved store id per slug so polling does not re-resolve
  // (for the owner that would mean an extra summary request every 30s).
  const storeIdCacheRef = useRef<{ slug: string; id: string }>({ slug: '', id: '' })
  const notifRequestRef = useRef(0)
  const [contactsOpen, setContactsOpen] = useState(true)
  const [branding, setBranding] = useState<StoredBranding>(() => readBranding())
  // Real Store Name from the store record (e.g. "Main Store"), never the
  // slug ("mainstore"). Cached per slug to avoid a slug flash on load;
  // refreshed from the server below.
  const [storeName, setStoreName] = useState<string>(() =>
    storeSlug ? localStorage.getItem(`laverkhata.store_name.${storeSlug}`) || '' : '',
  )
  const [collapsed, setCollapsed] = useState(() => localStorage.getItem('laverkhata.sidebar.collapsed.v2') !== '0')
  const [sidebarHover, setSidebarHover] = useState(false)
  const sidebarExpanded = !collapsed || sidebarHover

  function toggleSidebar() {
    setCollapsed((value) => {
      localStorage.setItem('laverkhata.sidebar.collapsed.v2', value ? '0' : '1')
      return !value
    })
  }

  useEscapeClose(mobileOpen, () => setMobileOpen(false))
  useEscapeClose(notifOpen, () => setNotifOpen(false))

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
    if (!storeSlug) return
    setStoreName(localStorage.getItem(`laverkhata.store_name.${storeSlug}`) || '')
    let cancelled = false
    void (async () => {
      try {
        let name = ''
        if (localStorage.getItem('laverkhata.role') === 'manager') {
          // Manager-accessible: /me carries the manager's own store name.
          const me = await api<{ store_name?: string | null; store_slug?: string | null }>('/api/v1/me')
          if (me.store_slug === storeSlug) name = me.store_name?.trim() || ''
        } else {
          const summary = await api<OwnerSummary>('/api/v1/owner/summary')
          name = summary.store_list.find((s) => s.slug === storeSlug)?.name?.trim() || ''
        }
        if (!cancelled && name) {
          setStoreName(name)
          localStorage.setItem(`laverkhata.store_name.${storeSlug}`, name)
        }
      } catch {
        // Keep cached name; header falls back to the slug only if none.
      }
    })()
    return () => {
      cancelled = true
    }
  }, [storeSlug])

  // Store notifications, wired like the owner AppShell bell but scoped to
  // this one store: GET /api/v1/notifications requires a store_id (the id,
  // not the slug). resolveStoreId covers both audiences — a manager gets
  // their own store id, the Super Admin viewing a store gets that store's
  // id (the backend then returns the owner-audience notifications for it).
  const loadNotifications = useCallback(async () => {
    if (!storeSlug) return
    const requestId = ++notifRequestRef.current
    setNotifLoading(true)
    try {
      let storeId =
        storeIdCacheRef.current.slug === storeSlug ? storeIdCacheRef.current.id : ''
      if (!storeId) {
        storeId = await resolveStoreId(storeSlug)
        if (storeId) storeIdCacheRef.current = { slug: storeSlug, id: storeId }
      }
      if (!storeId) throw new Error('Store not found')
      const res = await api<{ data?: StoreNotification[] } | StoreNotification[]>(
        `/api/v1/notifications?store_id=${encodeURIComponent(storeId)}`,
      )
      if (requestId !== notifRequestRef.current) return
      const list = (Array.isArray(res) ? res : (res.data ?? [])).map((n) => ({
        ...n,
        store_id: n.store_id || storeId,
      }))
      list.sort((a, b) =>
        String(b.created_at ?? '').localeCompare(String(a.created_at ?? '')),
      )
      setNotifications(list)
      setNotifError(false)
    } catch {
      if (requestId === notifRequestRef.current) setNotifError(true)
    } finally {
      if (requestId === notifRequestRef.current) setNotifLoading(false)
    }
  }, [storeSlug])

  useEffect(() => {
    setNotifications([])
    setNotifOpen(false)
    void loadNotifications()
    const timer = window.setInterval(() => void loadNotifications(), 30000)
    const onFocus = () => void loadNotifications()
    window.addEventListener('focus', onFocus)
    return () => {
      window.clearInterval(timer)
      window.removeEventListener('focus', onFocus)
    }
  }, [loadNotifications])

  // Close the dropdown on an outside click (Escape is handled above).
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

  async function openNotification(notification: StoreNotification) {
    if (!notification.read_at) {
      setNotifications((prev) =>
        prev.map((n) =>
          n.id === notification.id ? { ...n, read_at: new Date().toISOString() } : n,
        ),
      )
      const storeId = notification.store_id || storeIdCacheRef.current.id
      if (storeId) {
        try {
          await api(
            `/api/v1/notifications/${encodeURIComponent(notification.id)}/read?store_id=${encodeURIComponent(storeId)}`,
            { method: 'POST' },
          )
        } catch {
          // Keep the optimistic read state; next poll reconciles.
        }
      }
    }
    setNotifOpen(false)
    const storeBase = `/${storeSlug || 'store'}`
    const type = notification.type ?? ''
    if (type === 'purchase_approved' || type === 'purchase_rejected') {
      navigate(`${storeBase}/purchases`)
    } else if (type === 'purchase_pending') {
      // Owner-audience type (Super Admin in store view): confirm page.
      // A manager should not normally see it; keep them in their store.
      navigate(
        localStorage.getItem('laverkhata.role') === 'manager'
          ? `${storeBase}/purchases`
          : '/confirm-purchases',
      )
    } else if (type.includes('return')) {
      navigate(`${storeBase}/return-products`)
    } else if (type.includes('invoice') || type.includes('sale')) {
      navigate(`${storeBase}/invoices`)
    } else if (type.includes('payment')) {
      navigate(`${storeBase}/payments`)
    } else if (type.includes('expense')) {
      navigate(`${storeBase}/expenses`)
    } else if (
      type.includes('product') ||
      type.includes('stock') ||
      type.includes('purchase')
    ) {
      navigate(type.includes('purchase') ? `${storeBase}/purchases` : `${storeBase}/products`)
    } else if (
      type.includes('contact') ||
      type.includes('customer') ||
      type.includes('supplier')
    ) {
      navigate(`${storeBase}/contacts`)
    }
    // Unknown types: just mark read and close, like the owner bell.
  }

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
    { to: `${base}/return-products`, label: 'Return Products' },
    { to: `${base}/sell-report`, label: 'Sell Report' },
    { to: `${base}/expenses`, label: 'Expense Report' },
  ]

  const renderSidebar = (expanded: boolean) => (
    <div className="flex h-full flex-col justify-between p-4">
      <div>
        <div className={expanded ? 'flex items-center gap-3 px-3 py-3 mb-5 rounded-2xl bg-white/60 border border-white/80 shadow-sm' : 'mx-auto mb-5 flex h-12 w-12 items-center justify-center overflow-hidden rounded-2xl bg-white/60 border border-white/80 shadow-sm'} title={branding.storeName?.trim() || storeSlug || 'Store'}>
          {branding.logoPreview ? (
            <img src={branding.logoPreview} alt={branding.storeName?.trim() || 'Company Logo'} className={expanded ? 'h-10 w-10 shrink-0 rounded-xl border border-white object-cover shadow-brand' : 'h-full w-full object-contain p-1'} />
          ) : (
            <div className={expanded ? 'flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] text-white font-bold shadow-brand' : 'flex h-full w-full items-center justify-center bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] text-white font-bold'}>
              {(storeSlug || 'S').slice(0, 2).toUpperCase()}
            </div>
          )}
          {expanded ? (
            <div className="min-w-0">
              <p className="truncate text-base font-bold text-ink-dark capitalize">{branding.storeName?.trim() || storeSlug || 'Store'}</p>
              <p className="text-[11px] font-medium text-brand-primary">Store POS</p>
            </div>
          ) : null}
        </div>

        <nav className="space-y-1.5" aria-label="Store POS Navigation">
          <NavLink
            to={`${base}/dashboard`}
            onClick={() => setMobileOpen(false)}
            title="Dashboard"
            className={({ isActive }) =>
              [
                `flex items-center gap-3 rounded-xl py-2.5 text-base font-bold transition-all ${expanded ? 'px-3.5' : 'justify-center px-2'}`,
                isActive
                  ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                  : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
              ].join(' ')
            }
          >
            <NavIcon label="Dashboard" />
            {expanded ? <span className="whitespace-nowrap">Dashboard</span> : null}
          </NavLink>

          <div>
            <button
              type="button"
              onClick={() => setContactsOpen((o) => !o)}
              title="Contacts"
              className={`flex w-full items-center rounded-xl py-2.5 text-base font-bold text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep transition-all ${expanded ? 'justify-between px-3.5' : 'justify-center px-2'}`}
            >
              <span className="flex items-center gap-3">
                <NavIcon label="Contacts" />
                {expanded ? <span className="whitespace-nowrap">Contacts</span> : null}
              </span>
              {expanded ? (
              <svg
                className={`h-5 w-5 shrink-0 transition-transform ${contactsOpen ? 'rotate-180' : ''}`}
                fill="none"
                stroke="currentColor"
                viewBox="0 0 24 24"
                aria-hidden="true"
              >
                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2.5} d="M19 9l-7 7-7-7" />
              </svg>
              ) : null}
            </button>
            {expanded && contactsOpen ? (
              <div className="ml-4 mt-1 space-y-1 border-l border-brand-primary/20 pl-2.5">
                <NavLink
                  to={`${base}/contacts?tab=customers`}
                  onClick={() => setMobileOpen(false)}
                  className={[
                    'block rounded-lg px-3 py-2 text-sm font-bold transition-all',
                    isContactsPage && currentTab === 'customers'
                      ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                      : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
                  ].join(' ')}
                >
                  Customer List
                </NavLink>
                <NavLink
                  to={`${base}/contacts?tab=suppliers`}
                  onClick={() => setMobileOpen(false)}
                  className={[
                    'block rounded-lg px-3 py-2 text-sm font-bold transition-all',
                    isContactsPage && currentTab !== 'customers'
                      ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                      : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
                  ].join(' ')}
                >
                  Suppliers
                </NavLink>
              </div>
            ) : null}
          </div>

          {navItems.slice(2).map((item) => (
            <NavLink
              key={item.to}
              to={item.to}
              onClick={() => setMobileOpen(false)}
              title={item.label}
              className={({ isActive }) =>
                [
                  `flex items-center gap-3 rounded-xl py-2.5 text-base font-bold transition-all ${expanded ? 'px-3.5' : 'justify-center px-2'}`,
                  isActive
                    ? 'bg-gradient-to-r from-[#1689D8] to-[#52B6F2] text-white shadow-brand'
                    : 'text-ink-dark/80 hover:bg-white/70 hover:text-brand-deep',
                ].join(' ')
              }
            >
              <NavIcon label={item.label} />
              {expanded ? <span className="whitespace-nowrap">{item.label}</span> : null}
            </NavLink>
          ))}
        </nav>
      </div>

      <div className="space-y-2 pt-4">
        {localStorage.getItem('laverkhata.role') !== 'manager' ? (
          <NavLink
            to="/"
            title="Owner Dashboard"
            className="flex w-full items-center justify-center gap-2 rounded-xl border border-white/80 bg-white/70 px-3.5 py-2.5 text-sm font-bold text-brand-deep hover:bg-white transition"
          >
            <span aria-hidden="true">←</span>
            {expanded ? <span className="whitespace-nowrap">Owner Dashboard</span> : null}
          </NavLink>
        ) : null}
        <button
          type="button"
          onClick={handleLogout}
          title="Logout"
          className="flex w-full items-center justify-center gap-2 rounded-xl border border-white/70 bg-white/60 px-3.5 py-2.5 text-base font-bold text-accent-coral transition-all hover:bg-accent-coral hover:text-white"
        >
          <svg className="h-5 w-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={1.8} d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
          </svg>
          {expanded ? <span>Logout</span> : null}
        </button>
      </div>
    </div>
  )

  return (
    <div className="relative min-h-screen bg-gradient-to-br from-[#eaf4fc] via-[#f4f9ff] to-[#dcecfb] text-ink-dark">
      <div className="relative z-10 flex min-h-screen">
        <aside
          onMouseEnter={() => setSidebarHover(true)}
          onMouseLeave={() => setSidebarHover(false)}
          className={`hidden lg:block shrink-0 overflow-hidden border-r border-white/70 bg-white/55 backdrop-blur-xl shadow-[0_8px_32px_rgba(22,137,216,0.08)] transition-all duration-300 ${sidebarExpanded ? 'w-64' : 'w-20'}`}
        >
          <div className="sticky top-0 h-screen overflow-y-auto">{renderSidebar(sidebarExpanded)}</div>
        </aside>

        {mobileOpen ? (
          <div className="fixed inset-0 z-50 flex lg:hidden">
            <div className="fixed inset-0 bg-ink-dark/30 backdrop-blur-sm" onClick={() => setMobileOpen(false)} />
            <aside className="relative z-10 w-64 border-r border-white/70 bg-white/85 backdrop-blur-xl shadow-2xl">
              {renderSidebar(true)}
            </aside>
          </div>
        ) : null}

        <div className="flex flex-1 flex-col min-w-0">
          <header className="sticky top-0 z-30 border-b border-white/70 bg-white/55 backdrop-blur-xl px-4 sm:px-8 py-3.5">
            <div className="mx-auto flex max-w-6xl items-center justify-between gap-4">
              <div className="flex items-center gap-3">
                <button
                  type="button"
                  onClick={toggleSidebar}
                  className="hidden lg:inline-flex items-center justify-center rounded-xl border border-white/80 bg-white/70 p-2 text-ink-dark hover:bg-white"
                  aria-label={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
                  title={collapsed ? 'Expand sidebar' : 'Collapse sidebar'}
                >
                  <svg className="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M4 6h16M4 12h16M4 18h16" />
                  </svg>
                </button>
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
                  <p className="text-sm font-semibold text-ink-dark">{storeName || storeSlug}</p>
                </div>
              </div>

              <div className="flex items-center gap-3">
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
                      <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary mb-2">
                        Notifications{unreadCount > 0 ? ` (${unreadCount} unread)` : ''}
                      </p>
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
                                    {notification.created_at ? (
                                      <span className="mt-0.5 block text-[11px] text-text-muted">
                                        {new Date(notification.created_at).toLocaleString()}
                                      </span>
                                    ) : null}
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

                <div className="flex items-center gap-3 rounded-2xl border border-white/80 bg-white/65 px-4 py-2 shadow-sm">
                  <div className="text-right">
                    <p className="text-sm font-bold tabular-nums text-ink-dark leading-tight">{formatTime(now)}</p>
                    <p className="text-[11px] font-medium text-text-muted leading-tight">{formatDate(now)}</p>
                  </div>
                </div>

                {branding.logoPreview ? (
                  <img
                    src={branding.logoPreview}
                    alt={branding.storeName?.trim() || 'Company Logo'}
                    title={branding.storeName?.trim() || 'Company Logo'}
                    className="h-10 w-10 rounded-full border-2 border-white object-cover shadow-brand"
                  />
                ) : (
                  <div
                    className="flex h-10 w-10 items-center justify-center rounded-full border-2 border-white bg-gradient-to-br from-[#1689D8] to-[#0B4F8A] text-sm font-bold text-white shadow-brand"
                    title={branding.storeName?.trim() || storeSlug || 'Store'}
                  >
                    {(storeSlug || 'S').slice(0, 2).toUpperCase()}
                  </div>
                )}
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
