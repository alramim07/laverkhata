export type OwnerBusinessReport = {
  period: 'daily' | 'monthly' | 'yearly'
  period_start: string
  period_end: string
  stock_purchased_amount: string
  stock_purchase_count?: number
  stock_purchased_source?: string
  sales_amount: string
  expenses_amount: string
  cogs_amount?: string
  total_profit: string
  profit_method?: string
  profit_note?: string
}

export type OwnerSummary = {
  period?: 'daily' | 'monthly' | 'yearly'
  period_start?: string
  period_end?: string
  stores: number
  stock_items: number
  brands: number
  sales?: string
  expenses?: string
  deleted_products?: number
  report?: OwnerBusinessReport
  stock_purchased_amount?: string
  sales_amount?: string
  expenses_amount?: string
  cogs_amount?: string
  total_profit?: string
  profit_method?: string
  profit_note?: string
  today_sales: string
  today_expenses: string
  today_deleted_products?: number
  store_limit: number
  store_count: number
  store_list: Array<{
    id: string
    name: string
    slug: string
    status: string
    retail_address?: string | null
    email?: string | null
    phone?: string | null
    manager_count: number
    managers?: Array<{
      id: string
      name: string
      username?: string | null
      email: string
    }>
  }>
}

export type ApiError = {
  code?: string
  message?: string
  contact_number?: string | null
  count?: number
  limit?: number
}

const TOKEN_KEY = 'laverkhata.token'

export function getToken(): string | null {
  return localStorage.getItem(TOKEN_KEY)
}

export function setToken(token: string): void {
  localStorage.setItem(TOKEN_KEY, token)
}

export type ApiInit = RequestInit & {
  // Background polling (notifications/branding/license): a 401 here
  // must never delete the session or bounce to login — the poll may
  // race a fresh login or another tab. Only foreground calls expire.
  background?: boolean
}

export async function api<T>(path: string, init: ApiInit = {}): Promise<T> {
  const { background, ...requestInit } = init
  const headers = new Headers(requestInit.headers)
  headers.set('Accept', 'application/json')
  if (requestInit.body && !headers.has('Content-Type')) {
    headers.set('Content-Type', 'application/json')
  }
  // Login endpoints are public: never attach a stale token from a
  // previous session to them, and never treat their 401 (invalid
  // credentials) as a session expiry below.
  const isLoginRequest =
    path.endsWith('/auth/login') || path.endsWith('/auth/manager-login')
  const token = isLoginRequest ? null : getToken()
  if (token) headers.set('Authorization', `Bearer ${token}`)

  const response = await fetch(path, { ...requestInit, headers })
  const data = (await response.json().catch(() => ({}))) as T & ApiError

  if (!response.ok) {
    // Temporary-credential change is owner (Super Admin) only. A manager
    // must never see that message; send owners to the credentials page.
    // License blocked: waiting / rejected / activation error go to
    // the waiting-for-activation screen; expired/disabled go to the
    // renew page. Owner and manager alike. The public invoice link
    // never calls this API with a POS token, so customer receipts
    // stay viewable.
    const onBlockedPage =
      window.location.pathname.endsWith('/subscription-expired') ||
      window.location.pathname.endsWith('/waiting-activation')
    if (
      data.code === 'ACTIVATION_WAITING' ||
      data.code === 'ACTIVATION_REJECTED' ||
      data.code === 'ACTIVATION_ERROR'
    ) {
      if (!onBlockedPage) {
        window.location.href = '/waiting-activation'
      }
    }
    if (data.code === 'SUBSCRIPTION_EXPIRED') {
      if (!onBlockedPage) {
        window.location.href = '/subscription-expired'
      }
    }
    if (data.code === 'MUST_CHANGE_PASSWORD') {
      if (localStorage.getItem('laverkhata.role') === 'manager') {
        data.message = 'Request failed'
      } else if (!window.location.pathname.endsWith('/credentials')) {
        window.location.href = '/credentials'
      }
    }
    // Only a true session expiry logs out. A 403 (authenticated but not
    // allowed, e.g. manager on an owner-only endpoint) must never redirect
    // to login; neither must any non-auth 401.
    //
    // The token check matters: a slow request sent with the previous
    // (expired) token can land after a fresh login has already stored
    // a new token — notification polling does exactly this, including
    // from another tab sharing localStorage. That stale 401 must not
    // delete the new session and bounce the user back to the login
    // page, which is what forced a second login. Only expire the
    // session when the token this request used is still current.
    if (
      response.status === 401 &&
      !background &&
      !isLoginRequest &&
      token !== null &&
      getToken() === token &&
      (!data.message || data.message === 'Unauthenticated.')
    ) {
      localStorage.removeItem(TOKEN_KEY)
      if (!window.location.pathname.endsWith('/login')) {
        const isManager = localStorage.getItem('laverkhata.role') === 'manager'
        window.location.href = isManager ? '/manager/login' : '/owner/login'
      }
    }
    const error = new Error(data.message || 'Request failed') as Error & { status: number; data: ApiError }
    error.status = response.status
    error.data = data
    throw error
  }

  return data
}

export async function resolveStoreId(storeSlug?: string): Promise<string> {
  const isManager = localStorage.getItem('laverkhata.role') === 'manager'
  if (isManager) {
    const mgrStoreId = localStorage.getItem('laverkhata.manager_store_id')
    const mgrSlug = localStorage.getItem('laverkhata.manager_store_slug')
    const validId = mgrStoreId && mgrStoreId !== 'undefined' && mgrStoreId !== 'null'
    if (validId && (!storeSlug || mgrSlug === storeSlug)) return mgrStoreId
    // Stale/missing local store info (e.g. session from an older build):
    // ask the server which store this manager belongs to and refresh it.
    try {
      const me = await api<{ store_id?: string; store_slug?: string }>('/api/v1/me')
      if (me.store_id) {
        localStorage.setItem('laverkhata.manager_store_id', me.store_id)
        if (me.store_slug) localStorage.setItem('laverkhata.manager_store_slug', me.store_slug)
        if (!storeSlug || me.store_slug === storeSlug) return me.store_id
      }
    } catch {
      // fall through to empty; backend still blocks other stores
    }
    return ''
  }
  if (!storeSlug) return ''
  const summary = await api<OwnerSummary>('/api/v1/owner/summary')
  return summary.store_list.find((s) => s.slug === storeSlug)?.id ?? ''
}
