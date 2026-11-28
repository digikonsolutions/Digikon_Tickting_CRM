import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getAttendanceToday: vi.fn(), getActiveTimer: vi.fn(), attendanceAction: vi.fn(), stopTimer: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api }))

const { SignOutGuard } = await import('./SignOutGuard')

function open() {
  const onSignOut = vi.fn()
  const onClose = vi.fn()
  render(<SignOutGuard onSignOut={onSignOut} onClose={onClose} />)
  return { onSignOut, onClose }
}

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset().mockResolvedValue({}))
  api.getAttendanceToday.mockResolvedValue({ state: 'working' })
  api.getActiveTimer.mockResolvedValue({ entry: null })
})

describe('signing out', () => {
  it('goes straight out when nothing is open', async () => {
    api.getAttendanceToday.mockResolvedValue({ state: 'finished' })
    const { onSignOut } = open()

    await waitFor(() => expect(onSignOut).toHaveBeenCalledTimes(1))
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('never traps someone when the check itself fails', async () => {
    api.getAttendanceToday.mockRejectedValue(new Error('offline'))
    api.getActiveTimer.mockRejectedValue(new Error('offline'))
    const { onSignOut } = open()

    await waitFor(() => expect(onSignOut).toHaveBeenCalledTimes(1))
  })

  it('asks a checked-in person, and checks out before signing out', async () => {
    const user = userEvent.setup()
    const { onSignOut } = open()

    expect(await screen.findByText('You are still checked in')).toBeInTheDocument()
    expect(onSignOut).not.toHaveBeenCalled()
    await user.click(screen.getByRole('button', { name: 'Check out and sign out' }))

    await waitFor(() => expect(onSignOut).toHaveBeenCalledTimes(1))
    expect(api.attendanceAction).toHaveBeenCalledWith('check-out', {})
  })

  it('can sign out and stay checked in', async () => {
    const user = userEvent.setup()
    const { onSignOut } = open()

    await user.click(await screen.findByRole('button', { name: 'Sign out, stay checked in' }))

    expect(onSignOut).toHaveBeenCalledTimes(1)
    expect(api.attendanceAction).not.toHaveBeenCalled()
  })

  it('stays signed in and says why when the check-out is refused', async () => {
    const user = userEvent.setup()
    api.attendanceAction.mockRejectedValue(Object.assign(new Error('Refused'), { errors: { access: ['You are not on an approved network.'] } }))
    const { onSignOut } = open()

    await user.click(await screen.findByRole('button', { name: 'Check out and sign out' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('not on an approved network')
    expect(onSignOut).not.toHaveBeenCalled()
  })

  it('offers to stop a running timer', async () => {
    const user = userEvent.setup()
    api.getAttendanceToday.mockResolvedValue({ state: 'not_started' })
    api.getActiveTimer.mockResolvedValue({ entry: { id: 1 } })
    const { onSignOut } = open()

    await user.click(await screen.findByRole('button', { name: 'Stop timer and sign out' }))

    await waitFor(() => expect(onSignOut).toHaveBeenCalledTimes(1))
    expect(api.stopTimer).toHaveBeenCalled()
  })
})
