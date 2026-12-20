import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import './index.css'
import App from './App.tsx'

// Clear any stale auth tokens on app load (dev only)
if (import.meta.env.DEV) {
  const token = localStorage.getItem('laverkhata.token')
  if (token) {
    try {
      const payload = JSON.parse(atob(token.split('.')[1]))
      // Token older than 1 hour or malformed
      if (Date.now() / 1000 - payload.iat > 3600) {
        localStorage.removeItem('laverkhata.token')
      }
    } catch {
      localStorage.removeItem('laverkhata.token')
    }
  }
}

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
)