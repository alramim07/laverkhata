import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

// Build output is served by Laravel from public/build, so built assets
// need the /build/ base. In dev, Vite serves the SPA itself at
// http://localhost:5173/ and proxies API/storage calls to the Laravel
// server started by `composer run dev` on port 8000, so relative
// /api/v1/... fetches work exactly as they do in the built version.
export default defineConfig(({ command }) => ({
  plugins: [react()],
  base: command === 'build' ? '/build/' : '/',
  build: {
    outDir: '../public/build',
    emptyOutDir: true,
    // All pages eager-load by design (instant page switching), so the
    // whole POS ships on first load. Vendor code is grouped into a few
    // chunks for browser caching; every chunk is still modulepreloaded
    // on first load, nothing becomes lazy.
    //
    // Do NOT add maxSize here: capping a group makes Rolldown split it
    // into many pieces, and splitting Recharts/reselect across pieces
    // broke module init order ("createSelector expects all
    // input-selectors to be functions, but received [function,
    // undefined]"). Recharts and ALL its deps (Redux Toolkit stack,
    // d3-*, victory-vendor, ...) must stay in ONE charts chunk even if
    // it passes 500 kB — a working POS beats a warning-free build, so
    // the warning limit is raised instead of splitting the group.
    chunkSizeWarningLimit: 650,
    rolldownOptions: {
      output: {
        codeSplitting: {
          groups: [
            {
              name: 'charts',
              test: /node_modules[\\/](recharts|@reduxjs[\\/]toolkit|@standard-schema[\\/](spec|utils)|react-redux|redux|redux-thunk|reselect|immer|es-toolkit|d3-[^\\/]+|internmap|victory-vendor|decimal\.js-light|eventemitter3|tiny-invariant|use-sync-external-store)[\\/]/,
              priority: 30,
            },
            {
              name: 'react',
              test: /node_modules[\\/](react|react-dom|react-router|react-router-dom|scheduler)[\\/]/,
              priority: 20,
            },
            {
              name: 'vendor',
              test: /node_modules[\\/]/,
              priority: 10,
            },
          ],
        },
      },
    },
  },
  server: {
    port: 5173,
    proxy: {
      '/api': 'http://127.0.0.1:8000',
      '/storage': 'http://127.0.0.1:8000',
    },
  },
}))
