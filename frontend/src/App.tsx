import { lazy, Suspense, useEffect, useState } from 'react'
import { BrowserRouter, Routes, Route, Navigate, useParams } from 'react-router-dom'
import AppShell from './components/AppShell'
import StorePOSLayout from './components/StorePOSLayout'
import { api } from './api/client'

// Route-level code-splitting: each page downloads only when opened,
// so heavy pages (e.g. dashboards with Recharts) stay out of the main bundle.
const Login = lazy(() => import('./pages/Login'))
const ManagerLogin = lazy(() => import('./pages/ManagerLogin'))
const Credentials = lazy(() => import('./pages/Credentials'))
const OwnerLanding = lazy(() => import('./pages/OwnerLanding'))
const OwnerBrands = lazy(() => import('./pages/OwnerBrands'))
const Products = lazy(() => import('./pages/Products'))
const DeletedProducts = lazy(() => import('./pages/DeletedProducts'))
const ReturnProducts = lazy(() => import('./pages/ReturnProducts'))
const SellReport = lazy(() => import('./pages/SellReport'))
const ExpenseReport = lazy(() => import('./pages/ExpenseReport'))
const SupplierReport = lazy(() => import('./pages/SupplierReport'))
const Settings = lazy(() => import('./pages/Settings'))
const StoreDashboard = lazy(() => import('./pages/StoreDashboard'))
const StoreContacts = lazy(() => import('./pages/StoreContacts'))
const StoreCategories = lazy(() => import('./pages/StoreCategories'))
const StoreBrands = lazy(() => import('./pages/StoreBrands'))
const StoreWarranties = lazy(() => import('./pages/StoreWarranties'))
const StorePurchases = lazy(() => import('./pages/StorePurchases'))
const ConfirmStorePurchase = lazy(() => import('./pages/ConfirmStorePurchase'))
const OwnerStockPurchase = lazy(() => import('./pages/OwnerStockPurchase'))
const OwnerDistribute = lazy(() => import('./pages/OwnerDistribute'))
const StorePayments = lazy(() => import('./pages/StorePayments'))
const StoreInvoices = lazy(() => import('./pages/StoreInvoices'))
const PublicInvoice = lazy(() => import('./pages/PublicInvoice'))
const SubscriptionExpired = lazy(() => import('./pages/SubscriptionExpired'))

function PageFallback() {
  return (
    <div className="flex min-h-[40vh] items-center justify-center">
      <p className="text-sm font-medium text-text-muted">Loading…</p>
    </div>
  )
}

// Subscription guard: checks license status on load / login and sends
// blocked owner or manager sessions to the renew page. The result is
// cached for a minute per token so page navigation stays fast; the
// backend middleware is the real enforcement either way. A failed
// status request never locks the UI by itself.
let licenseCache: { token: string; blocked: boolean; at: number } | null = null

function LicenseGuard({ children }: { children: React.ReactNode }) {
  const token = localStorage.getItem('laverkhata.token')
  const cached =
    token && licenseCache && licenseCache.token === token && Date.now() - licenseCache.at < 60_000
      ? licenseCache.blocked
      : null
  const [blocked, setBlocked] = useState<boolean | null>(token ? cached : false)

  useEffect(() => {
    if (!token || cached !== null) return
    let cancelled = false
    api<{ blocked: boolean }>('/api/v1/license-status')
      .then((status) => {
        licenseCache = { token, blocked: Boolean(status.blocked), at: Date.now() }
        if (!cancelled) setBlocked(Boolean(status.blocked))
      })
      .catch(() => {
        if (!cancelled) setBlocked(false)
      })
    return () => {
      cancelled = true
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [token])

  if (blocked === null) return <PageFallback />
  if (blocked) return <Navigate to="/subscription-expired" replace />
  return <>{children}</>
}

function PrivateRoute({ children }: { children: React.ReactNode }) {
  const token = localStorage.getItem('laverkhata.token')
  if (!token) return <Navigate to="/owner/login" replace />
  // Owner pages are Super Admin only — managers go to their own store.
  if (localStorage.getItem('laverkhata.role') === 'manager') {
    const slug = localStorage.getItem('laverkhata.manager_store_slug')
    return <Navigate to={slug ? `/${slug}/dashboard` : '/manager/login'} replace />
  }
  return (
    <LicenseGuard>
      <AppShell>{children}</AppShell>
    </LicenseGuard>
  )
}

function StoreRoute({ children }: { children: React.ReactNode }) {
  const token = localStorage.getItem('laverkhata.token')
  const isManager = localStorage.getItem('laverkhata.role') === 'manager'
  const { storeSlug } = useParams<{ storeSlug?: string }>()
  if (!token) return <Navigate to={isManager ? '/manager/login' : '/owner/login'} replace />
  // A manager can only open their own store.
  if (isManager) {
    const ownSlug = localStorage.getItem('laverkhata.manager_store_slug')
    if (ownSlug && storeSlug && storeSlug !== ownSlug) {
      return <Navigate to={`/${ownSlug}/dashboard`} replace />
    }
  }
  return (
    <LicenseGuard>
      <StorePOSLayout>{children}</StorePOSLayout>
    </LicenseGuard>
  )
}

export default function App() {
  return (
    <BrowserRouter>
      <Suspense fallback={<PageFallback />}>
        <Routes>
          <Route path="/owner/login" element={<Login />} />
          <Route path="/login" element={<Navigate to="/owner/login" replace />} />
          <Route path="/manager/login" element={<ManagerLogin />} />
          <Route path="/credentials" element={<LicenseGuard><Credentials /></LicenseGuard>} />
          <Route path="/subscription-expired" element={<SubscriptionExpired />} />
          <Route path="/invoice/:token" element={<PublicInvoice />} />
          {/* Public invoice by Receipt No, e.g. /INV-000001 (guarded in PublicInvoice) */}
          <Route path="/:invoiceNumber" element={<PublicInvoice />} />
          <Route path="/" element={
            <PrivateRoute>
              <OwnerLanding />
            </PrivateRoute>
          } />
          <Route path="/products" element={
            <PrivateRoute>
              <Products />
            </PrivateRoute>
          } />
          <Route path="/brands" element={
            <PrivateRoute>
              <OwnerBrands />
            </PrivateRoute>
          } />
          <Route path="/deleted-products" element={
            <PrivateRoute>
              <DeletedProducts />
            </PrivateRoute>
          } />
          <Route path="/return-products" element={
            <PrivateRoute>
              <ReturnProducts />
            </PrivateRoute>
          } />
          <Route path="/stock-purchase" element={
            <PrivateRoute>
              <OwnerStockPurchase />
            </PrivateRoute>
          } />
          <Route path="/distribute" element={
            <PrivateRoute>
              <OwnerDistribute />
            </PrivateRoute>
          } />
          <Route path="/confirm-purchases" element={
            <PrivateRoute>
              <ConfirmStorePurchase />
            </PrivateRoute>
          } />
          <Route path="/sell-report" element={
            <PrivateRoute>
              <SellReport />
            </PrivateRoute>
          } />
          <Route path="/supplier-report" element={
            <PrivateRoute>
              <SupplierReport />
            </PrivateRoute>
          } />
          <Route path="/settings" element={
            <PrivateRoute>
              <Settings />
            </PrivateRoute>
          } />
          <Route path="/:storeSlug/dashboard" element={
            <StoreRoute>
              <StoreDashboard />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/contacts" element={
            <StoreRoute>
              <StoreContacts />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/products" element={
            <StoreRoute>
              <Products />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/categories" element={
            <StoreRoute>
              <StoreCategories />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/brands" element={
            <StoreRoute>
              <StoreBrands />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/warranties" element={
            <StoreRoute>
              <StoreWarranties />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/return-products" element={
            <StoreRoute>
              <ReturnProducts />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/sell-report" element={
            <StoreRoute>
              <SellReport />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/expenses" element={
            <StoreRoute>
              <ExpenseReport />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/purchases" element={
            <StoreRoute>
              <StorePurchases />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/payments" element={
            <StoreRoute>
              <StorePayments />
            </StoreRoute>
          } />
          <Route path="/:storeSlug/invoices" element={
            <StoreRoute>
              <StoreInvoices />
            </StoreRoute>
          } />
          <Route path="*" element={<Navigate to="/" replace />} />
        </Routes>
      </Suspense>
    </BrowserRouter>
  )
}
