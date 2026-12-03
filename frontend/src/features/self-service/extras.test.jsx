import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const authService = { getWorkStatus: vi.fn(), setWorkStatus: vi.fn(), clearWorkStatus: vi.fn(), returnStaffTicket: vi.fn() }
vi.mock('../../auth/authService', () => ({ authService }))

const { WorkStatus } = await import('./WorkStatus')
const { NotMine } = await import('../support/components/NotMine')

const state = (extra) => ({ checked_in: true, current: null, kinds: [{ value: 'meeting', label: 'In a meeting' }], minutes: [15, 30], ...extra })

describe('work status and "not mine"', () => {
  beforeEach(() => Object.values(authService).forEach((fn) => fn.mockReset()))

  it('shows no status control before check-in', async () => {
    authService.getWorkStatus.mockResolvedValue(state({ checked_in: false }))
    const { container } = render(<WorkStatus />)
    await waitFor(() => expect(authService.getWorkStatus).toHaveBeenCalled())
    expect(container.textContent).toBe('')
  })

  it('sets a status for a while', async () => {
    authService.getWorkStatus.mockResolvedValue(state())
    authService.setWorkStatus.mockResolvedValue({})
    render(<WorkStatus />)
    fireEvent.click(await screen.findByRole('button', { name: 'Set status' }))
    await waitFor(() => expect(authService.setWorkStatus).toHaveBeenCalledWith({ kind: 'meeting', minutes: 30, note: null }))
  })

  it('sends a ticket back only with a reason', async () => {
    authService.returnStaffTicket.mockResolvedValue({})
    const onDone = vi.fn()
    render(<NotMine ticketRef="SUP-1" onDone={onDone} />)
    fireEvent.click(screen.getByRole('button', { name: 'Not mine…' }))
    const send = screen.getByRole('button', { name: 'Send back' })
    expect(send.disabled).toBe(true)
    fireEvent.change(screen.getByLabelText(/Why is it not yours/), { target: { value: 'Belongs to billing.' } })
    fireEvent.click(send)
    await waitFor(() => expect(onDone).toHaveBeenCalled())
    expect(authService.returnStaffTicket).toHaveBeenCalledWith('SUP-1', 'Belongs to billing.')
  })
})
