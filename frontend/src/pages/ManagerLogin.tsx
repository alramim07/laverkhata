import { useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { api } from '../api/client'

export default function ManagerLogin() {
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const [login, setLogin] = useState(() => searchParams.get('login') ?? '')
  const [password, setPassword] = useState('')
  const [showPassword, setShowPassword] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(false)

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    setError(null)
    setLoading(true)

    try {
      const res = await api<{ token: string; store_id: string; store_slug: string }>('/api/v1/auth/manager-login', {
        method: 'POST',
        body: JSON.stringify({ login: login.trim(), password }),
      })
      if (typeof res.token !== 'string' || !res.token || !res.store_slug) {
        throw new Error('Login response was corrupted. Please try again.')
      }
      localStorage.setItem('laverkhata.token', res.token)
      localStorage.setItem('laverkhata.role', 'manager')
      localStorage.setItem('laverkhata.manager_store_id', res.store_id)
      localStorage.setItem('laverkhata.manager_store_slug', res.store_slug)
      navigate(`/${res.store_slug}/dashboard`, { replace: true })
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Invalid manager credentials.')
    } finally {
      setLoading(false)
    }
  }

  return (
    <div className="min-h-screen flex items-center justify-center bg-gradient-to-br from-[#eaf4fc] via-[#f4f9ff] to-[#dcecfb] px-4 py-12">
      <div className="w-full max-w-md rounded-2xl border border-white/80 bg-white/75 backdrop-blur-xl p-8 shadow-[0_8px_32px_rgba(22,137,216,0.12)]">
        <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Store POS</p>
        <h1 className="mt-1 text-2xl font-bold text-ink-dark">Store Manager Login</h1>
        <p className="mt-1 text-sm text-text-muted">Sign in with your manager email or username.</p>

        {error ? (
          <div className="mt-4 rounded-xl border border-accent-coral/30 bg-accent-coral/10 px-4 py-3 text-sm text-accent-coral">
            {error}
          </div>
        ) : null}

        <form onSubmit={(e) => void handleSubmit(e)} className="mt-6 space-y-4">
          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Email or Username</label>
            <input
              type="text"
              required
              value={login}
              onChange={(e) => setLogin(e.target.value)}
              placeholder="manager@shop.com"
              className="w-full rounded-xl border bg-white/80 px-4 py-3 text-sm text-ink-dark"
            />
          </div>

          <div>
            <label className="block text-sm font-medium text-ink-dark mb-1.5">Password</label>
            <div className="relative">
              <input
                type={showPassword ? 'text' : 'password'}
                required
                value={password}
                onChange={(e) => setPassword(e.target.value)}
                placeholder="••••••••"
                className="w-full rounded-xl border bg-white/80 px-4 py-3 pr-11 text-sm text-ink-dark"
              />
              <button
                type="button"
                onClick={() => setShowPassword((p) => !p)}
                className="absolute inset-y-0 right-0 flex items-center px-3.5 text-text-muted hover:text-ink-dark"
              >
                {showPassword ? 'Hide' : 'Show'}
              </button>
            </div>
          </div>

          <button
            type="submit"
            disabled={loading}
            className="w-full rounded-xl bg-gradient-to-r from-[#1689D8] to-[#0B4F8A] py-3 text-sm font-semibold text-white shadow-brand hover:opacity-95 disabled:opacity-50"
          >
            {loading ? 'Signing in...' : 'Sign In to Store POS'}
          </button>
        </form>
      </div>
    </div>
  )
}
