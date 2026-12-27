// Print an invoice paper in a standalone window.
//
// Printing in-place clipped the invoice: the paper sits inside modal /
// scroll / transform ancestors, so the absolutely-positioned print copy
// was offset and only a middle slice landed on the page. A fresh window
// containing only the cloned paper has no ancestors to fight with.

// Full-screen window features: size features make browsers open a new
// window, not a tab, and availWidth/availHeight fill the usable screen.
function fullScreenFeatures(): string {
  return `left=0,top=0,width=${window.screen.availWidth},height=${window.screen.availHeight}`
}

function maximizeWindow(printWindow: Window) {
  try {
    printWindow.moveTo(0, 0)
    printWindow.resizeTo(window.screen.availWidth, window.screen.availHeight)
  } catch {
    // Some browsers ignore move/resize; the open features already sized it.
  }
}

// Write a simple standalone message (loading / error) into a print window.
export function writeInvoicePrintMessage(printWindow: Window, title: string, message: string) {
  if (printWindow.closed) return
  const esc = (v: string) => v.replace(/&/g, '&amp;').replace(/</g, '&lt;')
  printWindow.document.open()
  printWindow.document.write(`<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>${esc(title)}</title>
<style>body{font-family:Arial,sans-serif;margin:0;padding:48px;color:#1f2937}h1{font-size:20px}p{font-size:14px}</style>
</head>
<body><h1>${esc(title)}</h1><p>${esc(message)}</p></body>
</html>`)
  printWindow.document.close()
}

// Open the full-screen print window synchronously (call this directly in a
// click handler, before any await) so popup blockers allow it, then fetch
// the invoice and hand this window to printInvoicePaper.
export function openInvoicePrintWindow(): Window | null {
  const printWindow = window.open('', '_blank', fullScreenFeatures())
  if (!printWindow) return null
  maximizeWindow(printWindow)
  writeInvoicePrintMessage(printWindow, 'Invoice', 'Loading invoice...')
  printWindow.focus()
  return printWindow
}

// options.viewOnly: show the invoice in the full-screen window only —
// no print dialog, and the window stays open until the user closes it.
export function printInvoicePaper(
  elementId: string,
  existingWindow?: Window | null,
  options?: { viewOnly?: boolean },
) {
  const viewOnly = options?.viewOnly === true
  const host = document.getElementById(elementId)
  if (!host) return
  const paper = host.classList.contains('invoice-paper')
    ? host
    : host.querySelector<HTMLElement>('.invoice-paper') ?? host

  const printWindow =
    existingWindow && !existingWindow.closed
      ? existingWindow
      : window.open('', '_blank', fullScreenFeatures())
  if (printWindow) maximizeWindow(printWindow)
  if (!printWindow) {
    // View-only has no in-place fallback; the caller already told the
    // user to allow pop-ups.
    if (viewOnly) return
    // Popup blocked: fall back to the in-place print stylesheet.
    host.classList.add('invoice-printing')
    const cleanup = () => {
      host.classList.remove('invoice-printing')
      window.removeEventListener('afterprint', cleanup)
    }
    window.addEventListener('afterprint', cleanup)
    window.print()
    window.setTimeout(cleanup, 1000)
    return
  }

  // Reuse the app's built CSS so Tailwind classes in the clone render
  // exactly like the preview. Same-origin stylesheet links plus any
  // inline <style> blocks (dev mode injects styles that way).
  const stylesheetLinks = Array.from(document.styleSheets)
    .map((sheet) => sheet.href)
    .filter((href): href is string => Boolean(href))
    .map((href) => `<link rel="stylesheet" href="${href}">`)
    .join('\n')
  const inlineStyles = Array.from(document.querySelectorAll('style'))
    .map((style) => `<style>${(style.textContent ?? '').replace(/<\/style/gi, '<\\/style')}</style>`)
    .join('\n')

  const clone = paper.cloneNode(true) as HTMLElement
  clone.removeAttribute('id')
  clone.querySelectorAll('[id]').forEach((node) => node.removeAttribute('id'))

  printWindow.document.open()
  printWindow.document.write(`<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Invoice</title>
<base href="${window.location.origin}/">
${stylesheetLinks}
${inlineStyles}
<style>
  @page { size: A4 portrait; margin: 0; }
  /* The app print stylesheet hides body * for in-place printing; this
     window contains only the invoice, so everything stays visible. */
  body, body * { visibility: visible !important; }
  html, body { margin: 0; padding: 0; background: #fff; }
  body {
    height: 296mm;
    padding: 8mm 10mm;
    box-sizing: border-box;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  .invoice-paper {
    display: flex !important;
    flex-direction: column !important;
    width: 100% !important;
    height: 100% !important;
    max-height: 100% !important;
    overflow: hidden !important;
    box-shadow: none !important;
    border-radius: 0 !important;
    page-break-inside: avoid;
    break-inside: avoid;
  }
  .invoice-signatures { margin-top: auto !important; }
  .invoice-footer-note { text-align: center !important; padding-bottom: 0 !important; }
  img { max-width: 100%; }
${viewOnly ? `
  @media screen {
    html, body { background: #e5e7eb; }
    body { height: auto; min-height: 100vh; display: flex; justify-content: center; padding: 24px 16px; }
    .invoice-paper { width: 210mm !important; max-width: 100% !important; height: auto !important; min-height: 280mm; max-height: none !important; overflow: visible !important; background: #fff; box-shadow: 0 8px 32px rgba(0,0,0,0.18) !important; padding: 8mm 10mm; box-sizing: border-box; }
  }
` : ''}</style>
</head>
<body>${clone.outerHTML}</body>
</html>`)
  printWindow.document.close()

  if (viewOnly) {
    // Show only: no print dialog, no auto-close.
    printWindow.focus()
    return
  }

  const startPrint = () => {
    printWindow.focus()
    printWindow.onafterprint = () => printWindow.close()
    printWindow.print()
  }

  // Wait for stylesheets, fonts and the logo so the first print is complete,
  // but never hang forever if something fails to load.
  const imagesReady = Array.from(printWindow.document.images).map(
    (img) =>
      img.complete
        ? Promise.resolve()
        : new Promise<void>((resolve) => {
            img.onload = () => resolve()
            img.onerror = () => resolve()
          }),
  )
  const stylesReady = Array.from(
    printWindow.document.querySelectorAll<HTMLLinkElement>('link[rel="stylesheet"]'),
  ).map(
    (link) =>
      link.sheet
        ? Promise.resolve()
        : new Promise<void>((resolve) => {
            link.onload = () => resolve()
            link.onerror = () => resolve()
          }),
  )
  const fontsReady = printWindow.document.fonts?.ready ?? Promise.resolve()
  let printed = false
  const printOnce = () => {
    if (printed) return
    printed = true
    startPrint()
  }
  void Promise.all([...stylesReady, ...imagesReady, fontsReady]).then(() =>
    window.setTimeout(printOnce, 150),
  )
  window.setTimeout(printOnce, 1500)
}
