import { useEffect, useState } from 'react'
import { api, type OwnerSummary } from '../api/client'
import { useEscapeClose } from '../hooks/useEscapeClose'
import Pagination, { PAGE_SIZE } from '../components/Pagination'

interface ManagerItem {
  id: string
  name: string
  email: string
  storeId: string
  storeName: string
}

function toSlug(value: string): string {
  return value
    .toLowerCase()
    .trim()
    .replace(/[^a-z0-9\s-]/g, '')
    .replace(/\s+/g, '-')
    .replace(/-+/g, '-')
}

export default function Settings() {
  // 1. Company Name & Logo
  const [companyName, setCompanyName] = useState('')
  const [logoPreview, setLogoPreview] = useState<string | null>(null)

  // 2. Super Admin (Owner) Email & Password
  const [adminEmail, setAdminEmail] = useState('')
  const [currentPassword, setCurrentPassword] = useState('')
  const [adminPassword, setAdminPassword] = useState('')
  const [confirmPassword, setConfirmPassword] = useState('')
  const [notificationNumber, setNotificationNumber] = useState('')
  const [smsAlertsEnabled, setSmsAlertsEnabled] = useState(true)
  const [notificationSaving, setNotificationSaving] = useState(false)

  // 3. Store Name & Slug
  const [stores, setStores] = useState<OwnerSummary['store_list']>([])
  const [selectedStoreId, setSelectedStoreId] = useState('')
  const [storeNameInput, setStoreNameInput] = useState('')
  const [storeSlugPreview, setStoreSlugPreview] = useState('')
  const [storeRetailAddress, setStoreRetailAddress] = useState('')
  const [storeEmail, setStoreEmail] = useState('')
  const [storePhone, setStorePhone] = useState('')

  // 4. Store Manager Credentials
  const [managers, setManagers] = useState<ManagerItem[]>(() => {
    try {
      const saved = localStorage.getItem('laverkhata.managers')
      const parsed = saved ? JSON.parse(saved) : []
      return Array.isArray(parsed) ? (parsed as ManagerItem[]) : []
    } catch {
      return []
    }
  })
  const [editingId, setEditingId] = useState<string | null>(null)
  const [mgrName, setMgrName] = useState('')
  const [mgrUsername, setMgrUsername] = useState('')
  const [mgrEmail, setMgrEmail] = useState('')
  const [mgrPassword, setMgrPassword] = useState('')
  const [managersPage, setManagersPage] = useState(1)

  // 5. SMS Settings
  const [smsEnabled, setSmsEnabled] = useState(false)
  const [smsProvider, setSmsProvider] = useState<'bulksmsbd' | 'alphasms' | 'custom'>('bulksmsbd')
  const [smsApiKey, setSmsApiKey] = useState('')
  const [smsHasApiKey, setSmsHasApiKey] = useState(false)
  const [smsApiKeyLast4, setSmsApiKeyLast4] = useState('')
  const [smsSenderId, setSmsSenderId] = useState('')
  const [smsApiUrl, setSmsApiUrl] = useState('')
  const [smsTemplate, setSmsTemplate] = useState(
    'Thank you for shopping at {store}. Your invoice {invoice_no} total {total}. View invoice: {link}',
  )
  const [smsSaving, setSmsSaving] = useState(false)

  const [statusMessage, setStatusMessage] = useState<string | null>(null)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

  useEscapeClose(statusMessage !== null || errorMessage !== null, () => {
    setStatusMessage(null)
    setErrorMessage(null)
  })

  useEffect(() => {
    if (!statusMessage && !errorMessage) return
    const timer = window.setTimeout(() => {
      setStatusMessage(null)
      setErrorMessage(null)
    }, 4000)
    return () => window.clearTimeout(timer)
  }, [statusMessage, errorMessage])

  useEffect(() => {
    const savedProfile = localStorage.getItem('laverkhata.settings')
    if (savedProfile) {
      try {
        const parsed = JSON.parse(savedProfile) as {
          storeName?: string
          logoPreview?: string | null
        }
        if (parsed.storeName) setCompanyName(parsed.storeName)
        if (parsed.logoPreview) setLogoPreview(parsed.logoPreview)
      } catch {
        // ignore invalid local cache
      }
    }

    void (async () => {
      try {
        const [me, summary, mgrList] = await Promise.all([
          api<{ user?: { name?: string; email?: string } }>('/api/v1/me'),
          api<OwnerSummary>('/api/v1/owner/summary'),
          api<ManagerItem[] | { data?: ManagerItem[] }>('/api/v1/managers').catch(() => null),
        ])
        if (mgrList) {
          const list = Array.isArray(mgrList) ? mgrList : (mgrList.data ?? [])
          setManagers(list)
          localStorage.setItem('laverkhata.managers', JSON.stringify(list))
        }
        if (me.user?.email) {
          setAdminEmail(me.user.email)
        }
        setStores(summary.store_list)
        if (summary.store_list.length > 0) {
          const first = summary.store_list[0]
          setSelectedStoreId(String(first.id))
          setStoreNameInput(first.name)
          setStoreSlugPreview(first.slug || toSlug(first.name))
          setStoreRetailAddress(first.retail_address ?? '')
          setStoreEmail(first.email ?? '')
          setStorePhone(first.phone ?? '')
        }
      } catch {
        // keep local state if API is unavailable
      }
    })()

    void (async () => {
      try {
        const res = await api<{
          data?: {
            enabled?: boolean
            provider?: string
            api_url?: string | null
            has_api_key?: boolean
            api_key_last4?: string | null
            sender_id?: string | null
            message_template?: string | null
          }
        }>('/api/v1/sms-settings')
        const sms = res.data ?? {}
        setSmsEnabled(Boolean(sms.enabled))
        if (sms.provider === 'bulksmsbd' || sms.provider === 'alphasms' || sms.provider === 'custom') {
          setSmsProvider(sms.provider)
        }
        setSmsApiUrl(sms.api_url ?? '')
        setSmsHasApiKey(Boolean(sms.has_api_key))
        setSmsApiKeyLast4(sms.api_key_last4 ?? '')
        setSmsSenderId(sms.sender_id ?? '')
        if (sms.message_template) setSmsTemplate(sms.message_template)
      } catch {
        // SMS settings endpoint unavailable; keep defaults
      }
    })()

    void (async () => {
      try {
        const res = await api<{
          data?: { company_name?: string | null; logo_url?: string | null; notification_number?: string | null; sms_alerts_enabled?: boolean }
          company_name?: string | null
          logo_url?: string | null
          notification_number?: string | null
          sms_alerts_enabled?: boolean
        }>('/api/v1/branding')
        const branding = res.data ?? res
        setNotificationNumber(branding.notification_number ?? '')
        setSmsAlertsEnabled(branding.sms_alerts_enabled !== false)
        const serverName = branding.company_name?.trim() ? branding.company_name : ''
        const serverLogo = branding.logo_url?.trim() ? branding.logo_url : null

        let localName = ''
        let localLogo: string | null = null
        try {
          const saved = localStorage.getItem('laverkhata.settings')
          if (saved) {
            const parsed = JSON.parse(saved) as {
              storeName?: string
              logoPreview?: string | null
            }
            localName = parsed.storeName ?? ''
            localLogo = parsed.logoPreview ?? null
          }
        } catch {
          // ignore invalid local cache
        }

        const serverEmpty = !serverName && !serverLogo
        const localEmpty = !localName && !localLogo

        if (serverEmpty && !localEmpty) {
          // One-time migration: push existing local branding to the server
          await api('/api/v1/branding', {
            method: 'PUT',
            body: JSON.stringify({ company_name: localName, logo_url: localLogo }),
          })
        } else if (!serverEmpty && localEmpty) {
          setCompanyName(serverName)
          setLogoPreview(serverLogo)
          localStorage.setItem(
            'laverkhata.settings',
            JSON.stringify({ storeName: serverName, logoPreview: serverLogo }),
          )
          window.dispatchEvent(new Event('laverkhata:settings-updated'))
        }
      } catch {
        // Branding endpoint unavailable; keep local branding
      }
    })()
  }, [])

  function handleLogoChange(e: React.ChangeEvent<HTMLInputElement>) {
    const file = e.target.files?.[0]
    if (!file) return
    const reader = new FileReader()
    reader.onload = () => {
      if (typeof reader.result === 'string') {
        setLogoPreview(reader.result)
      }
    }
    reader.readAsDataURL(file)
  }

  function handleSaveCompany(e: React.FormEvent) {
    e.preventDefault()
    setErrorMessage(null)
    setStatusMessage(null)

    localStorage.setItem(
      'laverkhata.settings',
      JSON.stringify({ storeName: companyName, logoPreview }),
    )
    window.dispatchEvent(new Event('laverkhata:settings-updated'))
    void api('/api/v1/branding', {
      method: 'PUT',
      body: JSON.stringify({ company_name: companyName, logo_url: logoPreview }),
    }).catch(() => {
      // Branding endpoint unavailable; local save already done
    })
    setStatusMessage('Company name & logo saved.') 
  }

  async function handleSaveAdminCredentials(e: React.FormEvent) {
    e.preventDefault()
    setErrorMessage(null)
    setStatusMessage(null)

    if (!currentPassword || !adminPassword.trim() || !confirmPassword.trim()) {
      setErrorMessage('Current password, new password, and confirm password are required.')
      return
    }

    if (adminPassword !== confirmPassword) {
      setErrorMessage('New password and confirm password do not match.')
      return
    }

    try {
      await api('/api/v1/auth/credentials', {
        method: 'POST',
        body: JSON.stringify({
          email: adminEmail.trim(),
          current_password: currentPassword,
          password: adminPassword,
          password_confirmation: confirmPassword,
        }),
      })
      setCurrentPassword('')
      setAdminPassword('')
      setConfirmPassword('')
      setStatusMessage('Super Admin credentials updated.')
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Could not update credentials.')
    }
  }

  async function handleSaveNotification() {
    setErrorMessage(null); setStatusMessage(null); setNotificationSaving(true)
    try {
      await api('/api/v1/branding', { method: 'PUT', body: JSON.stringify({ notification_number: notificationNumber.trim(), sms_alerts_enabled: smsAlertsEnabled }) })
      setStatusMessage('Notification settings saved.')
    } catch (err) { setErrorMessage(err instanceof Error ? err.message : 'Could not save notification settings.') } finally { setNotificationSaving(false) }
  }

  function handleStoreSelect(id: string) {
    setSelectedStoreId(id)
    const found = stores.find((s) => String(s.id) === id)
    if (found) {
      setStoreNameInput(found.name)
      setStoreSlugPreview(found.slug || toSlug(found.name))
      setStoreRetailAddress(found.retail_address ?? '')
      setStoreEmail(found.email ?? '')
      setStorePhone(found.phone ?? '')
    }
  }

  function handleStoreNameChange(val: string) {
    setStoreNameInput(val)
    setStoreSlugPreview(toSlug(val))
  }

  async function handleSaveStoreName(e: React.FormEvent) {
    e.preventDefault()
    setErrorMessage(null)
    setStatusMessage(null)

    if (!storeNameInput.trim()) {
      setErrorMessage('Store name is required.')
      return
    }

    const updatedStores = stores.map((s) =>
      String(s.id) === selectedStoreId
        ? { ...s, name: storeNameInput.trim(), slug: storeSlugPreview, retail_address: storeRetailAddress.trim(), email: storeEmail.trim(), phone: storePhone.trim() }
        : s,
    )
    setStores(updatedStores)

    if (selectedStoreId) {
      try {
        await api(`/api/v1/stores/${selectedStoreId}`, {
          method: 'PUT',
          body: JSON.stringify({ retail_address: storeRetailAddress.trim(), email: storeEmail.trim(), phone: storePhone.trim() }),
        })
      } catch (err) {
        setErrorMessage(err instanceof Error ? err.message : 'Could not save store details.')
        return
      }
    }

    setStatusMessage(`Store updated: ${storeNameInput.trim()} (${storeSlugPreview})`)
  }

  function persistManagers(next: ManagerItem[]) {
    setManagers(next)
    localStorage.setItem('laverkhata.managers', JSON.stringify(next))
  }

  async function refreshManagers() {
    try {
      const mgrList = await api<ManagerItem[] | { data?: ManagerItem[] }>('/api/v1/managers')
      const list = Array.isArray(mgrList) ? mgrList : (mgrList.data ?? [])
      persistManagers(list)
    } catch {
      // keep current list if refresh fails
    }
  }

  async function handleSaveManager(e: React.FormEvent) {
    e.preventDefault()
    setErrorMessage(null)
    setStatusMessage(null)

    if (!mgrName.trim() || !mgrEmail.trim()) {
      setErrorMessage('Manager name and email are required.')
      return
    }

    const storeObj = stores.find((s) => String(s.id) === selectedStoreId)

    if (editingId) {
      const updated = managers.map((m) =>
        m.id === editingId
          ? {
              ...m,
              name: mgrName.trim(),
              email: mgrEmail.trim(),
              storeId: selectedStoreId,
              storeName: storeObj?.name ?? m.storeName,
            }
          : m,
      )
      persistManagers(updated)
      setEditingId(null)
      setMgrName('')
      setMgrEmail('')
      setMgrPassword('')
      setStatusMessage('Manager credentials updated.')
      return
    }

    if (!mgrPassword.trim()) {
      setErrorMessage('Password is required when creating a manager.')
      return
    }

    let createdId = String(Date.now())
    if (selectedStoreId) {
      try {
        const username =
          mgrUsername.trim() ||
          mgrEmail
            .trim()
            .split('@')[0]
            .replace(/[^a-zA-Z0-9_]/g, '')
        const res = await api<{ id?: number | string }>('/api/v1/managers', {
          method: 'POST',
          body: JSON.stringify({
            store_id: selectedStoreId,
            name: mgrName.trim(),
            username,
            email: mgrEmail.trim(),
            password: mgrPassword,
          }),
        })
        if (res.id !== undefined) {
          createdId = String(res.id)
        }
      } catch (err) {
        const msg = err instanceof Error ? err.message : 'Could not create manager on server.'
        setErrorMessage(msg)
        return
      }
    }

    persistManagers([
      ...managers,
      {
        id: createdId,
        name: mgrName.trim(),
        email: mgrEmail.trim(),
        storeId: selectedStoreId,
        storeName: storeObj?.name ?? 'Main Store',
      },
    ])
    setMgrName('')
    setMgrUsername('')
    setMgrEmail('')
    setMgrPassword('')
    await refreshManagers()
    setStatusMessage('Manager credential created.')
  }

  function handleEditManager(m: ManagerItem) {
    setEditingId(m.id)
    setMgrName(m.name)
    setMgrEmail(m.email)
    setMgrPassword('')
    if (m.storeId) setSelectedStoreId(m.storeId)
  }

  async function handleDeleteManager(id: string) {
    try {
      await api(`/api/v1/managers/${id}`, { method: 'DELETE' })
    } catch {
      // remove from local list regardless
    }
    persistManagers(managers.filter((m) => m.id !== id))
    if (editingId === id) {
      setEditingId(null)
      setMgrName('')
      setMgrEmail('')
      setMgrPassword('')
    }
    setStatusMessage('Manager removed.')
  }

  async function handleSaveSmsSettings(e: React.FormEvent) {
    e.preventDefault()
    setErrorMessage(null)
    setStatusMessage(null)
    setSmsSaving(true)
    try {
      const res = await api<{
        data?: { has_api_key?: boolean; api_key_last4?: string | null }
      }>('/api/v1/sms-settings', {
        method: 'PUT',
        body: JSON.stringify({
          enabled: smsEnabled,
          provider: smsProvider,
          api_key: smsApiKey.trim(),
          sender_id: smsSenderId.trim(),
          api_url: smsProvider === 'custom' ? smsApiUrl.trim() : '',
          message_template: smsTemplate.trim(),
        }),
      })
      if (res.data) {
        setSmsHasApiKey(Boolean(res.data.has_api_key))
        setSmsApiKeyLast4(res.data.api_key_last4 ?? '')
      } else if (smsApiKey.trim()) {
        setSmsHasApiKey(true)
        setSmsApiKeyLast4(smsApiKey.trim().slice(-4))
      }
      setSmsApiKey('')
      setStatusMessage('SMS settings saved.')
    } catch (err) {
      setErrorMessage(err instanceof Error ? err.message : 'Could not save SMS settings.')
    } finally {
      setSmsSaving(false)
    }
  }

  const managersTotalPages = Math.max(1, Math.ceil(managers.length / PAGE_SIZE))
  const safeManagersPage = Math.min(Math.max(1, managersPage), managersTotalPages)
  const paginatedManagers = managers.slice((safeManagersPage - 1) * PAGE_SIZE, safeManagersPage * PAGE_SIZE)

  return (
    <div className="space-y-6">
      <div>
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Settings</p>
        <h1 className="mt-1 text-3xl font-bold text-ink-dark">Account & Store Settings</h1>
      </div>

      {statusMessage || errorMessage ? (
        <div className="fixed top-20 right-6 z-50 flex max-w-sm items-center gap-3 rounded-2xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-3.5 text-sm font-medium text-white shadow-brand backdrop-blur-xl">
          <span className="flex-1">{errorMessage || statusMessage}</span>
          <button
            type="button"
            onClick={() => {
              setStatusMessage(null)
              setErrorMessage(null)
            }}
            className="rounded-lg px-1.5 py-0.5 text-white/80 hover:bg-white/15 hover:text-white"
            aria-label="Close alert"
          >
            ✕
          </button>
        </div>
      ) : null}

      {/* 1. Company Name & Logo */}
      <form
        onSubmit={handleSaveCompany}
        className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-5"
      >
        <h2 className="text-lg font-semibold text-ink-dark">Company Branding</h2>

        <div className="grid gap-5 sm:grid-cols-2 items-center">
          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Company Name</label>
            <input
              type="text"
              value={companyName}
              onChange={(e) => setCompanyName(e.target.value)}
              placeholder="Enter company name"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Company Logo</label>
            <div className="flex items-center gap-4">
              <div className="flex h-14 w-14 items-center justify-center overflow-hidden rounded-2xl border border-white/80 bg-white/80 shadow-sm">
                {logoPreview ? (
                  <img src={logoPreview} alt="Company Logo" className="h-full w-full object-cover" />
                ) : (
                  <span className="text-xs font-semibold text-text-muted">No Logo</span>
                )}
              </div>
              <label className="cursor-pointer rounded-xl border border-brand-primary/30 bg-white/80 px-4 py-2 text-sm font-medium text-brand-deep hover:bg-white transition">
                Upload Logo
                <input type="file" accept="image/*" onChange={handleLogoChange} className="hidden" />
              </label>
            </div>
          </div>
        </div>

        <div>
          <button
            type="submit"
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand hover:opacity-95 transition"
          >
            Save Branding
          </button>
        </div>
      </form>

      {/* 2. Super Admin Email & Password */}
      <form
        onSubmit={(e) => void handleSaveAdminCredentials(e)}
        className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-5"
      >
        <h2 className="text-lg font-semibold text-ink-dark">Super Admin Credentials</h2>

        <div className="grid gap-5 sm:grid-cols-2">
          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Email</label>
            <input
              type="email"
              value={adminEmail}
              onChange={(e) => setAdminEmail(e.target.value)}
              placeholder="admin@example.com"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Current Password</label>
            <input
              type="password"
              value={currentPassword}
              onChange={(e) => setCurrentPassword(e.target.value)}
              placeholder="Enter current password"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">New Password</label>
            <input
              type="password"
              value={adminPassword}
              onChange={(e) => setAdminPassword(e.target.value)}
              placeholder="Enter new password"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Confirm New Password</label>
            <input
              type="password"
              value={confirmPassword}
              onChange={(e) => setConfirmPassword(e.target.value)}
              placeholder="Confirm new password"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>
        </div>

        <div className="grid gap-5 sm:grid-cols-2">
          <div>
            <label className="mb-1.5 flex items-center gap-1.5 text-sm font-medium text-ink-dark">Notification Number
              <span className="group relative inline-flex">
                <button type="button" aria-label="What is Notification Number?" className="flex h-5 w-5 items-center justify-center rounded-full bg-brand-primary/15 text-xs font-bold text-brand-deep">?</button>
                <span className="pointer-events-none absolute bottom-full left-1/2 z-20 mb-2 w-64 -translate-x-1/2 rounded-xl bg-ink-dark px-3 py-2 text-xs font-normal text-white opacity-0 shadow-lg transition group-hover:opacity-100">Enter the mobile number where you want to receive subscription expiry SMS alerts before your POS expires.</span>
              </span>
            </label>
            <input type="tel" value={notificationNumber} onChange={(e) => setNotificationNumber(e.target.value)} placeholder="e.g. 01XXXXXXXXX" className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary" />
          </div>
          <div>
            <label className="mb-1.5 block text-sm font-medium text-ink-dark">SMS Alerts</label>
            <label className="flex items-center gap-3 cursor-pointer pt-1">
              <button type="button" role="switch" aria-checked={smsAlertsEnabled} onClick={() => setSmsAlertsEnabled(!smsAlertsEnabled)} className={`relative h-7 w-12 shrink-0 rounded-full transition-colors ${smsAlertsEnabled ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A]' : 'bg-silver-muted/70'}`}>
                <span className={`absolute top-0.5 h-6 w-6 rounded-full bg-white shadow transition-all ${smsAlertsEnabled ? 'left-[22px]' : 'left-0.5'}`} />
              </button>
              <span className="text-sm text-ink-dark">{smsAlertsEnabled ? 'On — expiry SMS will be sent' : 'Off — no expiry SMS'}</span>
            </label>
          </div>
        </div>
        <div className="flex flex-wrap gap-3">
          <button type="submit" className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand hover:opacity-95 transition">Update Credentials</button>
          <button type="button" disabled={notificationSaving} onClick={() => void handleSaveNotification()} className="rounded-xl border border-brand-primary/40 bg-white/80 px-5 py-2.5 text-sm font-semibold text-brand-deep hover:bg-white transition disabled:opacity-60">{notificationSaving ? 'Saving…' : 'Save Notification Settings'}</button>
        </div>
      </form>

      {/* 3. Store Name & Auto Slug */}
      <form
        onSubmit={(e) => void handleSaveStoreName(e)}
        className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-5"
      >
        <h2 className="text-lg font-semibold text-ink-dark">Store Name & Slug</h2>

        <div className="grid gap-5 sm:grid-cols-3">
          {stores.length > 0 ? (
            <div>
              <label className="block text-sm font-medium text-ink-dark mb-1.5">Select Store</label>
              <select
                value={selectedStoreId}
                onChange={(e) => handleStoreSelect(e.target.value)}
                className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
              >
                {stores.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name}
                  </option>
                ))}
              </select>
            </div>
          ) : null}

          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Store Name</label>
            <input
              type="text"
              value={storeNameInput}
              onChange={(e) => handleStoreNameChange(e.target.value)}
              placeholder="Enter store name"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Slug (Auto)</label>
            <input
              type="text"
              value={storeSlugPreview}
              readOnly
              className="w-full rounded-xl border border-white/80 bg-white/50 px-4 py-2.5 text-sm text-text-muted outline-none"
            />
          </div>
        </div>

        <div className="grid gap-5 sm:grid-cols-3">
          <div className="sm:col-span-3 lg:col-span-1">
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Retail Address</label>
            <input type="text" value={storeRetailAddress} onChange={(e) => setStoreRetailAddress(e.target.value)} placeholder="e.g. Level: 04, Block: C, Shop: 18B, Jamuna Future Park, Dhaka" className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary" />
          </div>
          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Store Email</label>
            <input type="email" value={storeEmail} onChange={(e) => setStoreEmail(e.target.value)} placeholder="store@example.com" className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary" />
          </div>
          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Store Phone (Hotline)</label>
            <input type="tel" value={storePhone} onChange={(e) => setStorePhone(e.target.value)} placeholder="e.g. 01XXXXXXXXX" className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary" />
          </div>
        </div>
        <p className="text-xs text-text-muted">Retail Address, Email and Hotline appear on the invoice header.</p>
        <div>
          <button type="submit" className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand hover:opacity-95 transition">Update Store</button>
        </div>
      </form>

      {/* 4. Store Manager Credentials: Create / Edit / Update */}
      <section className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-5">
        <div>
          <h2 className="text-lg font-semibold text-ink-dark">Store Manager Credentials</h2>
          <p className="text-xs text-text-muted mt-0.5">
            Create, edit, or update login credentials for your store managers.
          </p>
        </div>

        <form onSubmit={(e) => void handleSaveManager(e)} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          {stores.length > 0 ? (
            <div>
              <label className="block text-xs font-medium text-text-muted mb-1">Store</label>
              <select
                value={selectedStoreId}
                onChange={(e) => setSelectedStoreId(e.target.value)}
                className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
              >
                {stores.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name}
                  </option>
                ))}
              </select>
            </div>
          ) : null}

          <div>
            <label className="block text-xs font-medium text-text-muted mb-1">Manager Name</label>
            <input
              type="text"
              value={mgrName}
              onChange={(e) => setMgrName(e.target.value)}
              placeholder="e.g. Rahim Uddin"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          <div>
            <label className="block text-xs font-medium text-text-muted mb-1">Username</label>
            <input
              type="text"
              value={mgrUsername}
              onChange={(e) => setMgrUsername(e.target.value)}
              placeholder="e.g. rahim_mgr"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          <div>
            <label className="block text-xs font-medium text-text-muted mb-1">Email</label>
            <input
              type="email"
              value={mgrEmail}
              onChange={(e) => setMgrEmail(e.target.value)}
              placeholder="manager@shop.com"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          <div>
            <label className="block text-xs font-medium text-text-muted mb-1">
              {editingId ? 'New Password (optional)' : 'Password'}
            </label>
            <input
              type="password"
              value={mgrPassword}
              onChange={(e) => setMgrPassword(e.target.value)}
              placeholder="••••••••"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-3 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          <div className="sm:col-span-2 lg:col-span-4 flex items-center gap-3">
            <button
              type="submit"
              className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand hover:opacity-95 transition"
            >
              {editingId ? 'Update Manager' : 'Create Manager'}
            </button>
            {editingId ? (
              <button
                type="button"
                onClick={() => {
                  setEditingId(null)
                  setMgrName('')
                  setMgrEmail('')
                  setMgrPassword('')
                }}
                className="rounded-xl border border-silver-muted bg-white/70 px-4 py-2.5 text-sm font-medium text-ink-dark hover:bg-white"
              >
                Cancel
              </button>
            ) : null}
          </div>
        </form>

        <div className="pt-2 space-y-3">
          <h3 className="text-sm font-semibold text-ink-dark">Manager's List</h3>
          <Pagination position="top" page={safeManagersPage} total={managers.length} pageSize={PAGE_SIZE} onPageChange={setManagersPage} />
          <div className="overflow-x-auto">
          <table className="min-w-full text-left text-sm">
            <thead className="text-text-muted border-b border-silver-muted/60">
              <tr>
                <th className="pb-2.5 pr-4 font-medium">Name</th>
                <th className="pb-2.5 pr-4 font-medium">Email</th>
                <th className="pb-2.5 pr-4 font-medium">Store</th>
                <th className="pb-2.5 font-medium text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-silver-muted/40">
              {managers.length === 0 ? (
                <tr>
                  <td colSpan={4} className="py-4 text-center text-text-muted">
                    No store managers found.
                  </td>
                </tr>
              ) : (
                paginatedManagers.map((m) => (
                  <tr key={m.id}>
                    <td className="py-3 pr-4 font-medium text-ink-dark">{m.name}</td>
                    <td className="py-3 pr-4 text-text-muted">{m.email}</td>
                    <td className="py-3 pr-4 text-text-muted">{m.storeName}</td>
                    <td className="py-3 text-right space-x-2">
                      <button
                        type="button"
                        onClick={() => handleEditManager(m)}
                        className="rounded-lg bg-brand-primary/10 px-3 py-1 text-xs font-semibold text-brand-deep hover:bg-brand-primary/20"
                      >
                        Edit
                      </button>
                      <button
                        type="button"
                        onClick={() => void handleDeleteManager(m.id)}
                        className="rounded-lg bg-accent-coral/10 px-3 py-1 text-xs font-semibold text-accent-coral hover:bg-accent-coral/20"
                      >
                        Delete
                      </button>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
          <Pagination page={safeManagersPage} total={managers.length} pageSize={PAGE_SIZE} onPageChange={setManagersPage} />
          </div>
        </div>
      </section>

      {/* 5. SMS Settings */}
      <form
        onSubmit={(e) => void handleSaveSmsSettings(e)}
        className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)] space-y-5"
      >
        <div>
          <h2 className="text-lg font-semibold text-ink-dark">SMS Settings</h2>
          <p className="text-xs text-text-muted mt-0.5">
            When an invoice is created, the customer receives an SMS with the invoice link.
          </p>
        </div>

        <label className="flex items-center gap-3 cursor-pointer">
          <button
            type="button"
            role="switch"
            aria-checked={smsEnabled}
            onClick={() => setSmsEnabled(!smsEnabled)}
            className={`relative h-7 w-12 shrink-0 rounded-full transition-colors ${smsEnabled ? 'bg-gradient-to-r from-[#1689D8] to-[#0B4F8A]' : 'bg-silver-muted/70'}`}
          >
            <span
              className={`absolute top-0.5 h-6 w-6 rounded-full bg-white shadow transition-all ${smsEnabled ? 'left-[22px]' : 'left-0.5'}`}
            />
          </button>
          <span className="text-sm font-medium text-ink-dark">Enable SMS</span>
          <span className="text-xs text-text-muted">{smsEnabled ? 'On' : 'Off'}</span>
        </label>

        <div className="grid gap-5 sm:grid-cols-2">
          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">SMS Provider</label>
            <select
              value={smsProvider}
              onChange={(e) => setSmsProvider(e.target.value as 'bulksmsbd' | 'alphasms' | 'custom')}
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            >
              <option value="bulksmsbd">BulkSMS BD</option>
              <option value="alphasms">Alpha SMS</option>
              <option value="custom">Custom API</option>
            </select>
          </div>

          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">API Key</label>
            <input
              type="password"
              value={smsApiKey}
              onChange={(e) => setSmsApiKey(e.target.value)}
              placeholder={smsHasApiKey ? `Saved ••••${smsApiKeyLast4} — leave blank to keep` : 'Enter gateway API key'}
              autoComplete="off"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Sender ID (Masking Name, Optional)</label>
            <input
              type="text"
              value={smsSenderId}
              onChange={(e) => setSmsSenderId(e.target.value)}
              placeholder="e.g. TechAsia"
              className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
            />
          </div>

          {smsProvider === 'custom' ? (
            <div>
              <label className="block text-sm font-medium text-ink-dark mb-1.5">API URL</label>
              <input
                type="text"
                value={smsApiUrl}
                onChange={(e) => setSmsApiUrl(e.target.value)}
                placeholder="gateway.example.com/send?key={api_key}&sender={sender}&to={number}&msg={message}"
                className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
              />
              <p className="mt-1 text-xs text-text-muted">
                Enter the full URL including the https scheme. Use placeholders {'{api_key}'} {'{sender}'} {'{number}'} {'{message}'} in the URL.
              </p>
            </div>
          ) : null}
        </div>

        <div>
          <label className="block text-sm font-medium text-ink-dark mb-1.5">Message Template</label>
          <textarea
            value={smsTemplate}
            onChange={(e) => setSmsTemplate(e.target.value)}
            rows={3}
            className="w-full rounded-xl border border-white/80 bg-white/80 px-4 py-2.5 text-sm text-ink-dark outline-none focus:border-brand-primary"
          />
          <div className="mt-1 flex flex-wrap items-center justify-between gap-2">
            <p className="text-xs text-text-muted">
              Placeholders: {'{store}'} {'{invoice_no}'} {'{link}'} {'{total}'} {'{customer}'}
            </p>
            <p className="text-xs font-medium text-text-muted">
              {smsTemplate.length} characters · {Math.max(1, Math.ceil(smsTemplate.length / 160))} SMS
              {Math.ceil(smsTemplate.length / 160) > 1 ? ' parts' : ' part'} (160 characters per part)
            </p>
          </div>
        </div>

        <div>
          <button
            type="submit"
            disabled={smsSaving}
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand hover:opacity-95 transition disabled:opacity-60"
          >
            {smsSaving ? 'Saving…' : 'Save SMS Settings'}
          </button>
        </div>
      </form>
    </div>
  )
}
