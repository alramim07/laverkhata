import { useCallback, useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api, getToken } from '../api/client'

type LicenseStatus = {
  active: boolean
  blocked: boolean
  status: string
  activation_state: 'inactive' | 'waiting' | 'rejected' | 'error' | 'approved'
  activation_required: boolean
  message: string | null
  domain: string | null
  expire_date: string | null
  store_slots: number | null
  activation_poll_seconds?: number
  contact_mobile?: string
  contact_email?: string
}

/**
 * Standalone blocked screen, shown while this POS is waiting for
 * activation, after an activation rejection / error, or when the
 * Laverkhata subscription is expired or disabled. It is not wrapped
 * in the POS shell, and the license-status, activation poll /
 * re-request and logout endpoints stay reachable while blocked.
 *
 * Polling runs only while waiting for activation: the SPA calls the
 * POS backend every 30 seconds and the backend polls the admin site
 * server-side with its stored poll token.
 */
export default function SubscriptionExpired() {
  const navigate = useNavigate()
  const [status, setStatus] = useState<LicenseStatus | null>(null)
  const [checking, setChecking] = useState(false)
  const [message, setMessage] = useState<string | null>(null)
  const polledForWaiting = useRef(false)

  const isManager = localStorage.getItem('laverkhata.role') === 'manager'

  const goHome = useCallback(() => {
    const slug = localStorage.getItem('laverkhata.manager_store_slug')
    const manager = localStorage.getItem('laverkhata.role') === 'manager'
    navigate(manager && slug ? `/${slug}/dashboard` : '/', { replace: true })
  }, [navigate])

  const applyStatus = useCallback(
    (next: LicenseStatus) => {
      setStatus(next)
      if (!next.blocked) {
        goHome()
      }
    },
    [goHome],
  )

  const loadStatus = useCallback(async () => {
    if (!getToken()) {
      navigate('/owner/login', { replace: true })
      return
    }
    try {
      applyStatus(await api<LicenseStatus>('/api/v1/license-status'))
    } catch {
      setMessage('Could not load your license status right now. Please try again in a moment.')
    }
  }, [applyStatus, navigate])

  useEffect(() => {
    void loadStatus()
  }, [loadStatus])

  const pollActivation = useCallback(async () => {
    try {
      applyStatus(
        await api<LicenseStatus>('/api/v1/license-activation-status', { method: 'POST' }),
      )
    } catch {
      // Keep waiting; the next poll retries automatically.
    }
  }, [applyStatus])

  const activationState = status?.activation_state
  const pollSeconds = Math.max(5, status?.activation_poll_seconds ?? 30)

  useEffect(() => {
    if (activationState !== 'waiting') {
      polledForWaiting.current = false
      return
    }
    // One immediate poll when the waiting screen opens (this also
    // sends the activation request if the queue has not run yet),
    // then poll every 30 seconds only while still waiting.
    if (!polledForWaiting.current) {
      polledForWaiting.current = true
      void pollActivation()
    }
    const timer = window.setInterval(() => {
      void pollActivation()
    }, pollSeconds * 1000)
    return () => window.clearInterval(timer)
  }, [activationState, pollActivation, pollSeconds])

  const checkNow = async () => {
    setChecking(true)
    setMessage(null)
    try {
      await pollActivation()
    } finally {
      setChecking(false)
    }
  }

  const reRequest = async () => {
    setChecking(true)
    setMessage(null)
    try {
      const next = await api<LicenseStatus>('/api/v1/license-activation-re-request', {
        method: 'POST',
      })
      applyStatus(next)
      if (next.activation_state === 'waiting') {
        setMessage('Activation request sent. Waiting for approval.')
      }
    } catch {
      setMessage('Could not send the activation request right now. Please try again in a moment.')
    } finally {
      setChecking(false)
    }
  }

  const checkAgain = async () => {
    if (!getToken()) {
      navigate('/owner/login', { replace: true })
      return
    }
    setChecking(true)
    setMessage(null)
    try {
      const next = await api<LicenseStatus>('/api/v1/license-status?force=1')
      applyStatus(next)
      if (next.blocked && next.activation_state === 'approved') {
        setMessage('Your subscription is still not active. Please contact Laverkhata to renew.')
      }
    } catch {
      setMessage('Could not check your subscription right now. Please try again in a moment.')
    } finally {
      setChecking(false)
    }
  }

  const logout = async () => {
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

  const contactMobile = status?.contact_mobile || '01590015140'
  const contactEmail = status?.contact_email || 'alramim@yahoo.com'

  const heading =
    activationState === 'waiting'
      ? 'Waiting for activation'
      : activationState === 'rejected'
        ? 'Activation rejected'
        : activationState === 'error'
          ? 'Activation error'
          : 'Your Laverkhata POS subscription has expired.'

  const description =
    activationState === 'waiting'
      ? 'Your activation request has been sent to Laverkhata. This POS will open automatically once it is approved. This page checks every 30 seconds.'
      : activationState === 'rejected'
        ? isManager
          ? 'Please ask the owner to contact Laverkhata, or to re-request activation.'
          : 'Please contact Laverkhata, or send a new activation request.'
        : activationState === 'error'
          ? status?.message || 'Activation could not be completed on this server. Please contact Laverkhata support.'
          : 'Please contact Laverkhata to renew your subscription and continue using your POS.'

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

          {!status ? (
            <p className="text-sm font-medium text-text-muted">Loading…</p>
          ) : (
            <>
              <h2 className="text-xl font-bold text-ink-dark">{heading}</h2>
              <p className="mt-3 text-sm leading-6 text-text-muted">{description}</p>

              {status.domain && (
                <p className="mt-3 text-sm text-ink-dark">
                  Domain: <span className="font-semibold">{status.domain}</span>
                </p>
              )}

              <div className="mt-6 space-y-2 rounded-xl bg-background px-4 py-4 text-sm">
                <p className="text-ink-dark">
                  Mobile:{' '}
                  <a className="font-semibold text-brand-primary hover:underline" href={`tel:${contactMobile}`}>
                    {contactMobile}
                  </a>
                </p>
                <p className="text-ink-dark">
                  E-mail:{' '}
                  <a className="font-semibold text-brand-primary hover:underline" href={`mailto:${contactEmail}`}>
                    {contactEmail}
                  </a>
                </p>
              </div>

              {message && (
                <p className="mt-5 text-sm text-accent-coral" role="alert">
                  {message}
                </p>
              )}

              {activationState === 'waiting' && (
                <button
                  type="button"
                  onClick={checkNow}
                  disabled={checking}
                  className="mt-6 w-full py-3 rounded-xl bg-brand-primary text-white font-semibold text-base hover:bg-brand-deep transition-all disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-brand-primary focus:ring-offset-2"
                >
                  {checking ? 'Checking...' : 'Check now'}
                </button>
              )}

              {(activationState === 'rejected' || activationState === 'error') && !isManager && (
                <button
                  type="button"
                  onClick={reRequest}
                  disabled={checking}
                  className="mt-6 w-full py-3 rounded-xl bg-brand-primary text-white font-semibold text-base hover:bg-brand-deep transition-all disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-brand-primary focus:ring-offset-2"
                >
                  {checking ? 'Sending...' : 'Re-request activation'}
                </button>
              )}

              {activationState === 'approved' && (
                <button
                  type="button"
                  onClick={checkAgain}
                  disabled={checking}
                  className="mt-6 w-full py-3 rounded-xl bg-brand-primary text-white font-semibold text-base hover:bg-brand-deep transition-all disabled:opacity-50 disabled:cursor-not-allowed focus:outline-none focus:ring-2 focus:ring-brand-primary focus:ring-offset-2"
                >
                  {checking ? 'Checking...' : 'I have renewed - Check again'}
                </button>
              )}
            </>
          )}

          {message && !status && (
            <p className="mt-5 text-sm text-accent-coral" role="alert">
              {message}
            </p>
          )}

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
