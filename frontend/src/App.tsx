import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom'
import Login from './pages/Login'
import Credentials from './pages/Credentials'
import OwnerLanding from './pages/OwnerLanding'
import Products from './pages/Products'
import Settings from './pages/Settings'
import StoreDashboard from './pages/StoreDashboard'
import AppShell from './components/AppShell'
import StorePOSLayout from './components/StorePOSLayout'

function PrivateRoute({ children }: { children: React.ReactNode }) {
  const token = localStorage.getItem('laverkhata.token')
  return token ? <AppShell>{children}</AppShell> : <Navigate to="/login" replace />
}

function StoreRoute({ children }: { children: React.ReactNode }) {
  const token = localStorage.getItem('laverkhata.token')
  return token ? <StorePOSLayout>{children}</StorePOSLayout> : <Navigate to="/login" replace />
}

function StoreModuleStub({ title, description }: { title: string; description: string }) {
  return (
    <div className="rounded-2xl border border-white/80 bg-white/65 backdrop-blur-xl p-6 shadow-[0_8px_32px_rgba(22,137,216,0.08)]">
      <p className="text-xs font-semibold uppercase tracking-wider text-brand-primary">Store POS</p>
      <h1 className="mt-1 text-2xl font-bold text-ink-dark">{title}</h1>
      <p className="mt-2 text-sm text-text-muted">{description}</p>
    </div>
  )
}

export default function App() {
  return (
    <BrowserRouter>
      <Routes>
        <Route path="/login" element={<Login />} />
        <Route path="/credentials" element={<Credentials />} />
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
            <StoreModuleStub title="2. Contacts" description="Manage Suppliers & Customers, purchase history, and exports (CSV/Excel/PDF/Print)." />
          </StoreRoute>
        } />
        <Route path="/:storeSlug/products" element={
          <StoreRoute>
            <Products />
          </StoreRoute>
        } />
        <Route path="/:storeSlug/categories" element={
          <StoreRoute>
            <StoreModuleStub title="4. Categories" description="Manage product categories and view total quantities." />
          </StoreRoute>
        } />
        <Route path="/:storeSlug/brands" element={
          <StoreRoute>
            <StoreModuleStub title="5. Brands" description="Manage brands, total products, and category counts." />
          </StoreRoute>
        } />
        <Route path="/:storeSlug/warranties" element={
          <StoreRoute>
            <StoreModuleStub title="6. Warranties" description="Track warranty status (Available / Expired), customer details, and expiry dates." />
          </StoreRoute>
        } />
        <Route path="/:storeSlug/purchases" element={
          <StoreRoute>
            <StoreModuleStub title="7. Stock Purchase History" description="Create purchases, view Purchase List, and approve pending purchases." />
          </StoreRoute>
        } />
        <Route path="/:storeSlug/payments" element={
          <StoreRoute>
            <StoreModuleStub title="8. Payment Options" description="Configure cash, bank, and mobile payment accounts." />
          </StoreRoute>
        } />
        <Route path="/:storeSlug/invoices" element={
          <StoreRoute>
            <StoreModuleStub title="9. Invoice" description="Create POS invoices with IMEI/Barcode scan, split payments, and view Invoice List." />
          </StoreRoute>
        } />
        <Route path="*" element={<Navigate to="/" replace />} />
      </Routes>
    </BrowserRouter>
  )
}