import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api, getToken } from '../api/client'

type LicenseStatus = {
  active: boolean
  blocked: boolean
  status: string
  expire_date: string | null
  store_slots: number | null
}

/**
 * Standalone renew page shown when the Laverkhata subscription is
 * expired or disabled. It is not wrapped in the POS shell, and the
 * license-status / logout endpoints stay reachable while blocked.
 */
export default function SubscriptionExpired() {
  const navigate = useNavigate()
  const [checking, setChecking] = useState(false)
  const [message, setMessage] = useState<string | null>(null)

  const checkAgain = async () => {
    if (!getToken()) {
      navigate('/owner/login', { replace: true })
      return
    }
    setChecking(true)
    setMessage(null)
    try {
      const status = await api<LicenseStatus>('/api/v1/license-status?force=1')
      if (!status.blocked) {
        const isManager = localStorage.getItem('laverkhata.role') === 'manager'
        const slug = localStorage.getItem('laverkhata.manager_store_slug')
        navigate(isManager && slug ? `/${slug}/dashboard` : '/', { replace: true })
        return
      }
      setMessage('Your subscription is still not active. Please contact Laverkhata to renew.')
    } catch {
      setMessage('Could not check your subscription right now. Please try again in a moment.')
    } finally {
      setChecking(false)
    }
  }

  const logout = async () => {
    const isManager = localStorage.getItem('laverkhata.role') === 'manager'
    try {
      await api(isManager ? '/api/v1/auth/manager-logout' : '/api/v1/auth/logout', {
        method: 'POST',
      })
    } catch {
      // Clear the local session either way.
    }
    localStorage.removeItem('laverkhata.token')
    localStorage.removeItem('laverkhata.role')
    localStorage.removeItem('laverkhata.manager_store_id')
    localStorage.removeItem('laverkhata.manager_store_slug')
    navigate(isManager ? '/manager/login' : '/owner/login', { replace: true })
  }

  return (
    <div className="min-h-screen flex items-center justify-center bg-background px-4 py-10">
      <div className="w-full max-w-md">
        <div className="text-center mb-8">
          <h1 className="text-3xl font-bold text-ink-dark">Laverkhata</h1>
        </div>

        <div className="bg-surface-light rounded-2xl shadow-card p-8 border border-silver-muted text-center">
          <div className="mx-auto mb-5 flex h-14 w-14 items-center justify-center rounded-full bg-accent-coral/10">
            <svg className="h-7 w-7 text-accent-coral" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" />
            </svg>
          </div>

          <h2 className="text-xl font-bold text-ink-dark">
            Your Laverkhata POS subscription has expired.
          </h2>
          <p className="mt-3 text-sm leading-6 text-text-muted">
            Please contact Laverkhata to renew your subscription and continue using your POS.
          </p>

          <div className="mt-6 space-y-2 rounded-xl bg-background px-4 py-4 text-sm">
            <p className="text-ink-dark">
              Mobile:{' '}
              <a className="font-semibold text-brand-primary hover:underline" href="tel:01590015140">
                01590015140
              </a>
            </p>
            <p className="text-ink-dark">
              E-mail:{' '}
              <a className="font-semibold text-brand-primary hover:underline" href="mailto:alramim@yahoo.com">
                alramim@yahoo.com
              </a>
            </p>
          </div>

          {message && (
            <p className="mt-5 text-sm text-accent-coral" role="alert">
              {message}
            </p>
          )}

          <button
            type="button"
            onClick={checkAgain}
            disabled={checking}
            className="mt-6 w-full py-3 rounded-xl bg-brand-primary text-white font-semibold text-base hover:bg-brand-deep transition-all disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-brand-primary focus:ring-offset-2"
          >
            {checking ? 'Checking...' : 'I have renewed - Check again'}
          </button>
          <button
            type="button"
            onClick={logout}
            className="mt-3 w-full py-3 rounded-xl border border-silver-muted text-ink-dark font-semibold text-base hover:bg-background transition-all focus:outline-none focus:ring-2 focus:ring-brand-primary focus:ring-offset-2"
          >
            Log out
          </button>
        </div>
      </div>
    </div>
  )
}
