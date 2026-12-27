import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import UpgradeModal from './UpgradeModal'

afterEach(cleanup)

describe('UpgradeModal', () => {
  it('shows the exact upgrade message, contact number and a close button', () => {
    const onClose = vi.fn()
    render(<UpgradeModal contactNumber="+8801712345678" onClose={onClose} />)

    expect(screen.getByText('Upgrade your plan to get an extra store')).toBeTruthy()
    expect(screen.getByText('+8801712345678')).toBeTruthy()

    const closeButton = screen.getByRole('button', { name: 'Close' })
    fireEvent.click(closeButton)

    expect(onClose).toHaveBeenCalledOnce()
  })
})
