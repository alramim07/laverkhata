import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api, getToken } from '../api/client'

export default function Credentials() {
  const navigate = useNavigate()
  const [currentPassword, setCurrentPassword] = useState('')
  const [newEmail, setNewEmail] = useState('')
  const [newPassword, setNewPassword] = useState('')
  const [confirmPassword, setConfirmPassword] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(false)

  if (!getToken()) {
    navigate('/login', { replace: true })
    return null
  }

  // Temporary credentials are owner (Super Admin) only — managers never
  // change credentials here; theirs are set by the Super Admin.
  if (localStorage.getItem('laverkhata.role') === 'manager') {
    const slug = localStorage.getItem('laverkhata.manager_store_slug')
    navigate(slug ? `/${slug}/dashboard` : '/manager/login', { replace: true })
    return null
  }

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    setError(null)

    if (newPassword && newPassword !== confirmPassword) {
      setError('Passwords do not match')
      return
    }
    if (newPassword && newPassword.length < 8) {
      setError('Password must be at least 8 characters')
      return
    }
    if (newEmail && !newEmail.includes('@')) {
      setError('Please enter a valid email address')
      return
    }

    setLoading(true)
    try {
      await api('/api/v1/auth/credentials', {
        method: 'POST',
        body: JSON.stringify({
          current_password: currentPassword,
          email: newEmail || undefined,
          password: newPassword || undefined,
        }),
      })
      navigate('/', { replace: true })
    } catch (err: any) {
      setError(err.data?.message || err.message || 'Failed to update credentials')
    } finally {
      setLoading(false)
    }
  }

  return (
    <div className="min-h-screen flex items-center justify-center bg-background px-4">
      <div className="w-full max-w-md">
        <div className="text-center mb-8">
          <h1 className="text-3xl font-bold text-ink-dark flex items-center justify-center gap-2">
            <svg className="w-10 h-10 text-brand-primary" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2V5a2 2 0 00-2-2H6a2 2 0 00-2 2v2H4a2 2 0 00-2 2v12a2 2 0 002 2h12a2 2 0 002-2v-1z" />
            </svg>
            Update Credentials
          </h1>
          <p className="text-text-muted mt-2">Set your permanent email and password</p>
        </div>

        <div className="bg-surface-light rounded-2xl shadow-card p-8 border border-silver-muted">
          {error && (
            <div className="mb-6 p-4 bg-accent-coral/10 border border-accent-coral/30 text-accent-coral rounded-xl text-sm" role="alert">
              {error}
            </div>
          )}

          <form onSubmit={handleSubmit} className="space-y-5">
            <div>
              <label htmlFor="currentPassword" className="block text-sm font-medium text-ink-dark mb-1.5">
                Current Temporary Password
              </label>
              <input
                id="currentPassword"
                name="currentPassword"
                type="password"
                autoComplete="current-password"
                required
                value={currentPassword}
                onChange={(e) => setCurrentPassword(e.target.value)}
                className="w-full px-4 py-3 rounded-xl border border-silver-muted bg-background focus:outline-none focus:ring-2 focus:ring-brand-primary focus:border-transparent transition-all"
                placeholder="••••••••"
              />
            </div>

            <div>
              <label htmlFor="newEmail" className="block text-sm font-medium text-ink-dark mb-1.5">
                New Email (optional)
              </label>
              <input
                id="newEmail"
                name="newEmail"
                type="email"
                autoComplete="email"
                value={newEmail}
                onChange={(e) => setNewEmail(e.target.value)}
                className="w-full px-4 py-3 rounded-xl border border-silver-muted bg-background focus:outline-none focus:ring-2 focus:ring-brand-primary focus:border-transparent transition-all"
                placeholder="new@email.com"
              />
            </div>

            <div>
              <label htmlFor="newPassword" className="block text-sm font-medium text-ink-dark mb-1.5">
                New Password (min 8 chars, optional if keeping current)
              </label>
              <input
                id="newPassword"
                name="newPassword"
                type="password"
                autoComplete="new-password"
                value={newPassword}
                onChange={(e) => setNewPassword(e.target.value)}
                className="w-full px-4 py-3 rounded-xl border border-silver-muted bg-background focus:outline-none focus:ring-2 focus:ring-brand-primary focus:border-transparent transition-all"
                placeholder="••••••••"
              />
            </div>

            <div>
              <label htmlFor="confirmPassword" className="block text-sm font-medium text-ink-dark mb-1.5">
                Confirm New Password
              </label>
              <input
                id="confirmPassword"
                name="confirmPassword"
                type="password"
                autoComplete="new-password"
                value={confirmPassword}
                onChange={(e) => setConfirmPassword(e.target.value)}
                className="w-full px-4 py-3 rounded-xl border border-silver-muted bg-background focus:outline-none focus:ring-2 focus:ring-brand-primary focus:border-transparent transition-all"
                placeholder="••••••••"
              />
            </div>

            <button
              type="submit"
              disabled={loading}
              className="w-full py-3 rounded-xl bg-brand-primary text-white font-semibold text-base hover:bg-brand-deep active:bg-brand-deep/90 transition-all disabled:opacity-50 disabled:cursor-not-allowed shadow-brand hover:shadow-brand-hover focus:outline-none focus:ring-2 focus:ring-brand-primary focus:ring-offset-2"
            >
              {loading ? (
                <span className="flex items-center justify-center gap-2">
                  <svg className="animate-spin h-5 w-5" fill="none" viewBox="0 0 24 24">
                    <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                    <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
                  </svg>
                  Updating...
                </span>
              ) : (
                'Save & Continue to Dashboard'
              )}
            </button>
          </form>
        </div>
      </div>
    </div>
  )
}