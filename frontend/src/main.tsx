import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import './index.css'
import App from './App.tsx'

// NOTE: no token cleanup here. The POS token is a Sanctum personal
// access token ("id|hash"), not a JWT, so it cannot be expiry-checked
// in the browser; a previous dev-only block tried to parse it as a
// JWT, always threw, and deleted the token on every app load in dev,
// forcing a fresh login after every refresh. Session expiry is
// handled by the API client on a real 401 (see api/client.ts).

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <App />
  </StrictMode>,
)