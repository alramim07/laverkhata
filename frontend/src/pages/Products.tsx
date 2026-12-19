import { useState } from 'react'
import { getToken } from '../api/client'

type ImportResult = {
  created: number
  errors: Array<{ row: number; message: string }>
  dry_run: boolean
}

export default function Products() {
  const [storeId, setStoreId] = useState('')
  const [file, setFile] = useState<File | null>(null)
  const [result, setResult] = useState<ImportResult | null>(null)
  const [message, setMessage] = useState<string | null>(null)

  async function handleImport() {
    if (!file || !storeId) {
      setMessage('Store ID and file are required.')
      return
    }

    const body = new FormData()
    body.append('store_id', storeId)
    body.append('file', file)

    const headers = new Headers({ Accept: 'application/json' })
    const token = getToken()
    if (token) headers.set('Authorization', `Bearer ${token}`)

    const response = await fetch('/api/v1/products/import', { method: 'POST', headers, body })
    const data = (await response.json()) as ImportResult & { message?: string }
    if (!response.ok) {
      setMessage(data.message || 'Import failed.')
      return
    }

    setResult(data)
    setMessage(null)
  }

  async function handleExport() {
    if (!storeId) {
      setMessage('Store ID is required.')
      return
    }

    const headers = new Headers()
    const token = getToken()
    if (token) headers.set('Authorization', `Bearer ${token}`)

    const response = await fetch(`/api/v1/products/export?store_id=${encodeURIComponent(storeId)}`, { headers })
    if (!response.ok) {
      setMessage('Export failed.')
      return
    }

    const blob = await response.blob()
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = 'products-page-1.csv'
    link.click()
    URL.revokeObjectURL(url)
  }

  return (
    <main className="min-h-screen bg-navy px-4 py-8 text-white">
      <div className="mx-auto max-w-3xl rounded-3xl border border-white/10 bg-white/5 p-6">
        <h1 className="text-2xl font-semibold">Products import/export</h1>
        <p className="mt-2 text-sm text-white/70">CSV import reports row errors. Export is capped to 100 rows per page.</p>

        <label className="mt-6 block text-sm text-white/70">
          Store ID
          <input
            className="mt-2 w-full rounded-xl border border-white/10 bg-navy/60 px-3 py-2 text-white"
            value={storeId}
            onChange={(e) => setStoreId(e.target.value)}
          />
        </label>

        <label className="mt-4 block text-sm text-white/70">
          CSV file
          <input
            className="mt-2 block w-full text-sm"
            type="file"
            accept=".csv,.txt,.xlsx"
            onChange={(e) => setFile(e.target.files?.[0] ?? null)}
          />
        </label>

        {message ? <p className="mt-4 text-sm text-red-200">{message}</p> : null}

        <div className="mt-6 flex gap-3">
          <button type="button" onClick={() => void handleImport()} className="rounded-xl bg-primary px-4 py-2 text-sm font-semibold">
            Import
          </button>
          <button type="button" onClick={() => void handleExport()} className="rounded-xl border border-white/20 px-4 py-2 text-sm font-semibold">
            Export page 1
          </button>
        </div>

        {result ? (
          <div className="mt-6 rounded-2xl border border-white/10 bg-navy/40 p-4 text-sm">
            <p>Created: {result.created}</p>
            <p>Errors: {result.errors.length}</p>
            {result.errors.length > 0 ? (
              <ul className="mt-2 list-disc pl-5 text-red-200">
                {result.errors.map((err) => (
                  <li key={`${err.row}-${err.message}`}>
                    Row {err.row}: {err.message}
                  </li>
                ))}
              </ul>
            ) : null}
          </div>
        ) : null}
      </div>
    </main>
  )
}
