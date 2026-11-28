import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../components/ui'

const api = vi.hoisted(() => ({ attendanceAction: vi.fn() }))
vi.mock('../../auth/authService', () => ({ authService: api }))

const { PunchCard } = await import('./components/PunchCard')
const { usePunch } = await import('./usePunch')
const { extraText } = await import('./attendanceFormat')

const schedule = { timezone: 'UTC', start_time: '10:00', end_time: '17:00', expected_minutes: 360, break_allowed_minutes: 60 }
const record = { check_in_at: '2026-12-14T10:00:00Z', check_out_at: '2026-12-14T18:00:00Z', status: 'present', worked_minutes: 480, break_minutes: 0, breaks: [], auto_closed: false, off_day_work: false, extra_minutes: 120, extra_status: 'pending' }

function CheckOut() {
  const { run, prompt } = usePunch({ onDone: () => {}, onError: () => {} })
  return <><button type="button" onClick={() => run('check-out')}>Leave</button>{prompt}</>
}

describe('work rules on screen', () => {
  it('offers to check in again and says the extra time is waiting', async () => {
    const onAction = vi.fn()
    const user = userEvent.setup()
    render(<MemoryRouter><ToastProvider><PunchCard today={{ state: 'finished', next_actions: ['check_in'], record, schedule, timezone: 'UTC', work_date: '2026-12-14', server_time: '2026-12-14T19:00:00Z', day_kind: 'workday', day_note: null }} now={Date.parse('2026-12-14T19:00:00Z')} busy={null} onAction={onAction} /></ToastProvider></MemoryRouter>)

    expect(screen.getByText('2h overtime, waiting for approval')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Check in again' }))
    expect(onAction).toHaveBeenCalledWith('check-in')
  })

  it('asks before recording a very long day, then sends the confirmation', async () => {
    const user = userEvent.setup()
    api.attendanceAction.mockReset()
      .mockRejectedValueOnce(Object.assign(new Error('Long'), { errors: { confirm_long_day: ['This would record 13h 00m of work.'] } }))
      .mockResolvedValue({})
    render(<CheckOut />)

    await user.click(screen.getByRole('button', { name: 'Leave' }))
    expect(await screen.findByText('Did you work until now?')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Yes, check me out now' }))

    await waitFor(() => expect(api.attendanceAction).toHaveBeenLastCalledWith('check-out', { confirm_long_day: true }))
  })

  it('names day-off work and its decision', () => {
    expect(extraText({ extra_minutes: 90, off_day_work: true, extra_status: 'approved' })).toBe('1h 30m day off, approved')
    expect(extraText({ extra_minutes: 0 })).toBeNull()
  })
})
