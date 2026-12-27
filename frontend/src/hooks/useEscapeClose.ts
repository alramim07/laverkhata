import { useEffect, useRef } from 'react'

// Stack of open modals: Escape closes only the top-most one.
const stack: Array<() => void> = []
let listening = false

function ensureListener() {
  if (listening) return
  listening = true
  document.addEventListener('keydown', (e: KeyboardEvent) => {
    if (e.key !== 'Escape') return
    const closeTop = stack[stack.length - 1]
    if (closeTop) {
      e.preventDefault()
      closeTop()
    }
  })
}

/**
 * Close a modal with the Escape key. Every modal in the app uses this so
 * Esc always closes the top-most open modal (e.g. a confirmation modal
 * closes first, the modal under it stays open).
 */
export function useEscapeClose(active: boolean, onClose: () => void) {
  const onCloseRef = useRef(onClose)
  onCloseRef.current = onClose

  useEffect(() => {
    if (!active) return
    ensureListener()
    const close = () => onCloseRef.current()
    stack.push(close)
    return () => {
      const index = stack.lastIndexOf(close)
      if (index >= 0) stack.splice(index, 1)
    }
  }, [active])
}
