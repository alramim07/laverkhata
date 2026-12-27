// Print an invoice paper in a standalone window.
//
// Printing in-place clipped the invoice: the paper sits inside modal /
// scroll / transform ancestors, so the absolutely-positioned print copy
// was offset and only a middle slice landed on the page. A fresh window
// containing only the cloned paper has no ancestors to fight with.

export function printInvoicePaper(elementId: string) {
  const host = document.getElementById(elementId)
  if (!host) return
  const paper = host.classList.contains('invoice-paper')
    ? host
    : host.querySelector<HTMLElement>('.invoice-paper') ?? host

  // Size features make browsers open a new window, not a tab.
  const printWindow = window.open('', '_blank', 'width=900,height=1100')
  if (!printWindow) {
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
</style>
</head>
<body>${clone.outerHTML}</body>
</html>`)
  printWindow.document.close()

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
