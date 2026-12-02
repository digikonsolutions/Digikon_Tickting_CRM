import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../components/ui'

const api = vi.hoisted(() => ({ attendanceAction: vi.fn() }))
vi.mock('../../auth/authService', () => ({ authService: api }))

const { usePunch } = await import('./usePunch')
const { onTimerChanged } = await import('../time/timeEvents')

function Harness() {
  const { run, prompt } = usePunch({ onDone: () => {}, onError: () => {} })
  return <><button type="button" onClick={() => run('check-out')}>Leave</button>{prompt}</>
}

describe('punching and the header timer', () => {
  it('tells the header timer to look again after a punch, because checking out stops the ticket timer', async () => {
    api.attendanceAction.mockResolvedValue({ state: 'finished' })
    const changed = vi.fn()
    const off = onTimerChanged(changed)
    render(<MemoryRouter><ToastProvider><Harness /></ToastProvider></MemoryRouter>)

    await userEvent.click(screen.getByRole('button', { name: 'Leave' }))

    await waitFor(() => expect(changed).toHaveBeenCalledTimes(1))
    off()
  })

  it('does not announce a change when the punch failed', async () => {
    api.attendanceAction.mockRejectedValue({ message: 'No', errors: {} })
    const changed = vi.fn()
    const off = onTimerChanged(changed)
    render(<MemoryRouter><ToastProvider><Harness /></ToastProvider></MemoryRouter>)

    await userEvent.click(screen.getByRole('button', { name: 'Leave' }))
    await waitFor(() => expect(api.attendanceAction).toHaveBeenCalled())

    expect(changed).not.toHaveBeenCalled()
    off()
  })
})
