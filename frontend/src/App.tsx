import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom'
import Login from './pages/Login'
import ManagerLogin from './pages/ManagerLogin'
import Credentials from './pages/Credentials'
import OwnerLanding from './pages/OwnerLanding'
import Products from './pages/Products'
import Settings from './pages/Settings'
import StoreDashboard from './pages/StoreDashboard'
import StoreContacts from './pages/StoreContacts'
import StoreCategories from './pages/StoreCategories'
import StoreBrands from './pages/StoreBrands'
import StoreWarranties from './pages/StoreWarranties'
import StorePurchases from './pages/StorePurchases'
import ConfirmStorePurchase from './pages/ConfirmStorePurchase'
import StorePayments from './pages/StorePayments'
import StoreInvoices from './pages/StoreInvoices'
import AppShell from './components/AppShell'
import StorePOSLayout from './components/StorePOSLayout'

function PrivateRoute({ children }: { children: React.ReactNode }) {
  const token = localStorage.getItem('laverkhata.token')
  return token ? <AppShell>{children}</AppShell> : <Navigate to="/owner/login" replace />
}

function StoreRoute({ children }: { children: React.ReactNode }) {
  const token = localStorage.getItem('laverkhata.token')
  const isManager = localStorage.getItem('laverkhata.role') === 'manager'
  return token ? <StorePOSLayout>{children}</StorePOSLayout> : <Navigate to={isManager ? '/manager/login' : '/owner/login'} replace />
}

export default function App() {
  return (
    <BrowserRouter>
      <Routes>
        <Route path="/owner/login" element={<Login />} />
        <Route path="/login" element={<Navigate to="/owner/login" replace />} />
        <Route path="/manager/login" element={<ManagerLogin />} />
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
        <Route path="/confirm-purchases" element={
          <PrivateRoute>
            <ConfirmStorePurchase />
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
    </BrowserRouter>
  )
}