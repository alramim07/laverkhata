import { useEffect, useState } from 'react'
import { api, type OwnerSummary } from '../api/client'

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

  // 3. Store Name & Slug
  const [stores, setStores] = useState<OwnerSummary['store_list']>([])
  const [selectedStoreId, setSelectedStoreId] = useState('')
  const [storeNameInput, setStoreNameInput] = useState('')
  const [storeSlugPreview, setStoreSlugPreview] = useState('')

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

  const [statusMessage, setStatusMessage] = useState<string | null>(null)
  const [errorMessage, setErrorMessage] = useState<string | null>(null)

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
        }
      } catch {
        // keep local state if API is unavailable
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

  function handleStoreSelect(id: string) {
    setSelectedStoreId(id)
    const found = stores.find((s) => String(s.id) === id)
    if (found) {
      setStoreNameInput(found.name)
      setStoreSlugPreview(found.slug || toSlug(found.name))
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
        ? { ...s, name: storeNameInput.trim(), slug: storeSlugPreview }
        : s,
    )
    setStores(updatedStores)

    if (selectedStoreId) {
      try {
        await api('/api/v1/settings', {
          method: 'POST',
          body: JSON.stringify({
            store_id: Number(selectedStoreId),
            store_name: storeNameInput.trim(),
            slug: storeSlugPreview,
          }),
        })
      } catch {
        // local state updated even if backend settings keys differ
      }
    }

    setStatusMessage(`Store updated: ${storeNameInput.trim()} (${storeSlugPreview})`)
  }

  function persistManagers(next: ManagerItem[]) {
    setManagers(next)
    localStorage.setItem('laverkhata.managers', JSON.stringify(next))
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

        <div>
          <button
            type="submit"
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand hover:opacity-95 transition"
          >
            Update Credentials
          </button>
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

        <div>
          <button
            type="submit"
            className="rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] px-5 py-2.5 text-sm font-semibold text-white shadow-brand hover:opacity-95 transition"
          >
            Update Store
          </button>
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
                managers.map((m) => (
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
          </div>
        </div>
      </section>
    </div>
  )
}
