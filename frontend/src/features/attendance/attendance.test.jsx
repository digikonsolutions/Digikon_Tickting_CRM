import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../components/ui'
import { addDays, clockLabel, describeDay, minutesLabel, monthRange, shiftMonth, weekStart } from './attendanceFormat'
import { liveMinutes } from './liveMinutes'

const api = vi.hoisted(() => ({ requestAttendanceCorrection: vi.fn(), requestLeave: vi.fn(), attendanceAction: vi.fn() }))
vi.mock('../../auth/authService', () => ({ authService: api }))

const { PunchCard } = await import('./components/PunchCard')
const { MonthCalendar, StatusPill, SummaryTiles } = await import('./components/AttendanceParts')
const { CorrectionModal, LeaveModal } = await import('./components/RequestModals')
const { AccessLine } = await import('./components/AccessParts')
const { usePunch } = await import('./usePunch')

const schedule = { timezone: 'UTC', workdays: [1, 2, 3, 4, 5], start_time: '09:00', end_time: '18:00', expected_minutes: 480, grace_minutes: 15, half_day_minutes: 240, break_allowed_minutes: 60, correction_window_days: 14 }
const base = { server_time: '2026-12-14T10:00:00Z', timezone: 'UTC', work_date: '2026-12-14', schedule, day_kind: 'workday', day_note: null, tracked_minutes: 0, repeated: false }
const record = (extra = {}) => ({ id: 1, work_date: '2026-12-14', check_in_at: '2026-12-14T09:00:00Z', check_out_at: null, status: 'present', is_late: false, late_minutes: 0, span_minutes: 60, break_minutes: 0, worked_minutes: 60, overtime_minutes: 0, expected_minutes: 480, auto_closed: false, adjusted: false, off_day_work: false, note: null, breaks: [], ...extra })
const wrap = (node) => render(<MemoryRouter><ToastProvider>{node}</ToastProvider></MemoryRouter>)

describe('formatting', () => {
  it('writes minutes and clocks the same way everywhere', () => {
    expect(minutesLabel(450)).toBe('7h 30m')
    expect(minutesLabel(45)).toBe('45m')
    expect(minutesLabel(120)).toBe('2h')
    expect(minutesLabel(0)).toBe('0m')
    expect(clockLabel(3725)).toBe('01:02:05')
  })

  it('does date arithmetic on whole days, with Monday-first weeks', () => {
    expect(weekStart('2026-12-16')).toBe('2026-12-14')
    expect(weekStart('2026-12-13')).toBe('2026-12-07')
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01')
    expect(shiftMonth('2026-01', -1)).toBe('2025-12')
    expect(monthRange('2028-02')).toEqual({ from: '2028-02-01', to: '2028-02-29' })
  })

  it('explains a day in words', () => {
    expect(describeDay({ status: 'absent', record: null })).toMatch(/request a correction/i)
    expect(describeDay({ status: 'holiday', record: null, holiday: 'Founders day' })).toBe('Founders day')
    expect(describeDay({ status: 'late', record: { is_late: true, late_minutes: 20, off_day_work: false, adjusted: true } })).toMatch(/20m.*Adjusted/s)
  })

  it('keeps counting an open day and uses the stored numbers once it is closed', () => {
    const open = record({ breaks: [{ id: 1, started_at: '2026-12-14T10:00:00Z', ended_at: '2026-12-14T10:30:00Z', minutes: 30 }] })
    expect(liveMinutes(open, new Date('2026-12-14T12:00:00Z').getTime())).toEqual({ worked: 150, breaks: 30 })
    expect(liveMinutes(record({ check_out_at: '2026-12-14T17:00:00Z', worked_minutes: 450, break_minutes: 30 }), Date.now())).toEqual({ worked: 450, breaks: 30 })
  })
})

describe('PunchCard', () => {
  const now = new Date('2026-12-14T10:00:00Z').getTime()

  it('offers only check in before the day starts', async () => {
    const onAction = vi.fn()
    wrap(<PunchCard today={{ ...base, state: 'not_started', next_actions: ['check_in'], record: null }} now={now} busy={null} onAction={onAction} />)

    await userEvent.click(screen.getByRole('button', { name: 'Check in' }))
    expect(onAction).toHaveBeenCalledWith('check-in')
    expect(screen.queryByRole('button', { name: 'Check out' })).not.toBeInTheDocument()
    expect(screen.getByRole('timer')).toHaveTextContent('00:00:00')
  })

  it('shows the live counter and break and check out while working', async () => {
    const onAction = vi.fn()
    wrap(<PunchCard today={{ ...base, state: 'working', next_actions: ['break_start', 'check_out'], record: record() }} now={now} busy={null} onAction={onAction} />)

    expect(screen.getByRole('timer')).toHaveTextContent('01:00:00')
    await userEvent.click(screen.getByRole('button', { name: 'Start break' }))
    expect(onAction).toHaveBeenCalledWith('break/start')
    expect(screen.getByRole('button', { name: 'Check out' })).toBeInTheDocument()
  })

  it('pauses the counter on a break and makes ending it the main action', async () => {
    const onAction = vi.fn()
    const onBreak = record({ breaks: [{ id: 1, started_at: '2026-12-14T09:30:00Z', ended_at: null, minutes: 30 }] })
    wrap(<PunchCard today={{ ...base, state: 'on_break', next_actions: ['break_end', 'check_out'], record: onBreak }} now={now} busy={null} onAction={onAction} />)

    expect(screen.getByRole('timer')).toHaveTextContent('00:30:00')
    expect(screen.getByText(/Break 00:30:00/)).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'End break' }))
    expect(onAction).toHaveBeenCalledWith('break/end')
  })

  it('disables every action while one is running, so a double click sends once', () => {
    wrap(<PunchCard today={{ ...base, state: 'working', next_actions: ['break_start', 'check_out'], record: record() }} now={now} busy="check-out" onAction={() => {}} />)

    expect(screen.getByRole('button', { name: /Start break/ })).toBeDisabled()
  })

  it('shows the totals once finished and explains an automatically closed day', () => {
    const finished = record({ check_out_at: '2026-12-14T17:00:00Z', worked_minutes: 450, break_minutes: 30, auto_closed: true, status: 'incomplete' })
    wrap(<PunchCard today={{ ...base, state: 'finished', next_actions: [], record: finished }} now={now} busy={null} onAction={() => {}} />)

    expect(screen.getByText('7h 30m')).toBeInTheDocument()
    expect(screen.getByText(/closed automatically/i)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Check in' })).not.toBeInTheDocument()
  })

  it('says why check-in is off on leave', () => {
    wrap(<PunchCard today={{ ...base, state: 'not_started', next_actions: [], day_kind: 'leave', day_note: 'Sick leave', record: null }} now={now} busy={null} onAction={() => {}} />)

    expect(screen.getByText(/approved leave today/i)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Check in' })).not.toBeInTheDocument()
  })
})

describe('access rules on the punch controls', () => {
  beforeEach(() => { Object.values(api).forEach((fn) => fn.mockReset()) })
  const access = (network, device = { mode: 'off', status: 'exempt' }) => ({ enabled: true, group: 'Office', network, device, require_day_note: false })

  it('says nothing when no rule is on, and names the situation in words when one is', () => {
    const { container, rerender } = wrap(<AccessLine access={access({ mode: 'off', status: 'exempt' })} />)
    expect(container.querySelector('.att-access-lines')).toBeNull()

    rerender(<MemoryRouter><ToastProvider><AccessLine access={access({ mode: 'flag', status: 'outside' })} /></ToastProvider></MemoryRouter>)
    expect(screen.getByText(/outside the approved networks/i)).toBeInTheDocument()
    rerender(<MemoryRouter><ToastProvider><AccessLine access={access({ mode: 'block', status: 'inside' }, { mode: 'block', status: 'unregistered' })} /></ToastProvider></MemoryRouter>)
    expect(screen.getByText(/on an approved network/i)).toBeInTheDocument()
    expect(screen.getByText(/not approved yet/i)).toBeInTheDocument()
  })

  function Harness({ onDone }) {
    const { run, prompt } = usePunch({ onDone, onError: () => {} })
    return <><button type="button" onClick={() => run('check-in')}>go</button>{prompt}</>
  }

  it('asks for a reason when the server wants one, then repeats the punch with it', async () => {
    api.attendanceAction.mockRejectedValueOnce(Object.assign(new Error('The given data was invalid.'), { errors: { reason: ['Tell us briefly why you are punching from here.'] } }))
    api.attendanceAction.mockResolvedValueOnce({ state: 'working' })
    const onDone = vi.fn()
    wrap(<Harness onDone={onDone} />)

    await userEvent.click(screen.getByRole('button', { name: 'go' }))
    await userEvent.type(await screen.findByLabelText(/Reason/), 'Client site')
    await userEvent.click(screen.getByRole('button', { name: 'Continue' }))

    await waitFor(() => expect(onDone).toHaveBeenCalled())
    expect(api.attendanceAction).toHaveBeenLastCalledWith('check-in', { reason: 'Client site' })
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('does not ask for anything when the punch is refused outright', async () => {
    const onError = vi.fn()
    api.attendanceAction.mockRejectedValueOnce(Object.assign(new Error('x'), { errors: { access: ['You are not on an approved network.'] } }))
    function Blocked() {
      const { run, prompt } = usePunch({ onDone: () => {}, onError })
      return <><button type="button" onClick={() => run('check-in')}>go</button>{prompt}</>
    }
    wrap(<Blocked />)

    await userEvent.click(screen.getByRole('button', { name: 'go' }))
    await waitFor(() => expect(onError).toHaveBeenCalled())
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })
})

describe('calendar and tiles', () => {
  const days = Array.from({ length: 7 }, (_, index) => ({ date: addDays('2026-12-14', index), status: index < 2 ? 'present' : index === 2 ? 'late' : null, is_today: index === 3, is_future: index > 3, record: index < 3 ? record({ work_date: addDays('2026-12-14', index) }) : null }))

  it('lays the month on a Monday-first grid and selects a day', async () => {
    const onSelect = vi.fn()
    wrap(<MonthCalendar month="2026-12" days={days} today="2026-12-17" selected={null} onSelect={onSelect} onMonth={() => {}} />)

    const grid = screen.getByRole('grid')
    expect(within(grid).getAllByRole('columnheader').map((node) => node.textContent)).toEqual(['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'])
    await userEvent.click(screen.getByRole('gridcell', { name: /Wednesday, December 16: Late/ }))
    expect(onSelect).toHaveBeenCalledWith('2026-12-16')
  })

  it('always names a status in words, not only in colour', () => {
    wrap(<><StatusPill status="late" /><StatusPill status="incomplete" /><StatusPill status={null} /></>)
    expect(screen.getByText('Late')).toBeInTheDocument()
    expect(screen.getByText('Incomplete')).toBeInTheDocument()
    expect(screen.getByText('Not yet')).toBeInTheDocument()
  })

  it('shows the attendance rate against scheduled days', () => {
    wrap(<SummaryTiles summary={{ scheduled_days: 10, present: 9, present_scheduled: 8, on_time: 7, late: 2, half_day: 0, incomplete: 0, absent: 1, on_leave: 1, holidays: 0, weekly_off: 8, worked_minutes: 3600, break_minutes: 300, overtime_minutes: 0, tracked_minutes: 0, expected_minutes: 4800 }} />)
    expect(screen.getByText('80% of 10 days')).toBeInTheDocument()
    expect(screen.getByText('60h')).toBeInTheDocument()
  })
})

describe('request forms', () => {
  beforeEach(() => { Object.values(api).forEach((fn) => fn.mockReset()) })

  it('sends a correction with the times and reason, and shows the server error next to the field', async () => {
    api.requestAttendanceCorrection.mockRejectedValueOnce(Object.assign(new Error('The given data was invalid.'), { errors: { check_out: ['The finish time must be after the start time.'] } }))
    api.requestAttendanceCorrection.mockResolvedValueOnce({})
    const onDone = vi.fn()
    wrap(<CorrectionModal open onClose={() => {}} onDone={onDone} schedule={schedule} timezone="UTC" today="2026-12-15" initial={{ work_date: '2026-12-14' }} />)

    await userEvent.type(screen.getByLabelText(/Started at/), '09:00')
    await userEvent.type(screen.getByLabelText(/Finished at/), '08:00')
    await userEvent.type(screen.getByLabelText(/^Reason/), 'My laptop crashed')
    await userEvent.click(screen.getByRole('button', { name: 'Send request' }))
    expect(await screen.findByText('The finish time must be after the start time.')).toBeInTheDocument()

    await userEvent.clear(screen.getByLabelText(/Finished at/))
    await userEvent.type(screen.getByLabelText(/Finished at/), '17:00')
    await userEvent.click(screen.getByRole('button', { name: 'Send request' }))
    await waitFor(() => expect(onDone).toHaveBeenCalled())
    expect(api.requestAttendanceCorrection).toHaveBeenLastCalledWith({ work_date: '2026-12-14', kind: 'missed_day', check_in: '09:00', check_out: '17:00', check_out_next_day: false, reason: 'My laptop crashed' })
  })

  it('a half day is a single date and leave shows the balance left', async () => {
    api.requestLeave.mockResolvedValue({})
    wrap(<LeaveModal open onClose={() => {}} onDone={() => {}} today="2026-12-14" types={[{ value: 'annual', label: 'Annual leave' }]} balances={[{ type: 'annual', label: 'Annual leave', remaining: 10, allowance: 14, used: 4, pending: 0 }]} />)

    expect(screen.getByText('10 days left this year.')).toBeInTheDocument()
    await userEvent.click(screen.getByLabelText(/Half day/))
    expect(screen.getByLabelText(/^To/)).toBeDisabled()
    await userEvent.type(screen.getByLabelText(/^Reason/), 'Appointment')
    await userEvent.click(screen.getByRole('button', { name: 'Send request' }))
    await waitFor(() => expect(api.requestLeave).toHaveBeenCalledWith(expect.objectContaining({ type: 'annual', half_day: true, start_date: '2026-12-14', end_date: '2026-12-14' })))
  })
})
