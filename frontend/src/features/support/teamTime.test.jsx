import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = { getStaffTicketTime: vi.fn(), logStaffTicketTime: vi.fn(), getActiveTimer: vi.fn() }
vi.mock('../../auth/authService', () => ({ authService: api }))
vi.mock('../../components/ui', async (original) => ({ ...(await original()), useToast: () => ({ showToast: () => {} }) }))

const { TimeTab } = await import('./components/TimeTab')
const { TimerPill } = await import('../time/components/TimerPill')

const time = { actual_minutes: 90, billable_minutes: 0, estimate_hours: null, uses_plan_hours: true, entries: [{ id: 'timer-3', date: '2026-12-02', minutes: 90, activity: 'timer', billable: false, note: null, user: 'Ada Ads' }] }

describe('time on a shared team ticket', () => {
  beforeEach(() => Object.values(api).forEach((mock) => mock.mockReset()))

  it('lists timer time and says whether it uses plan hours', async () => {
    api.getStaffTicketTime.mockResolvedValue({ time })
    render(<TimeTab ticket={{ ref: 'DG-1001' }} closed={false} />)
    expect(await screen.findByRole('cell', { name: 'Timer' })).toBeInTheDocument()
    expect(screen.getByText('Time on this ticket uses the agency’s monthly plan hours.')).toBeInTheDocument()
  })

  it('opens a running support ticket in the support console', async () => {
    api.getActiveTimer.mockResolvedValue({ entry: { started_at: new Date().toISOString(), ticket: { id: 5, key: 'DG-1001', title: 'Leads campaign', support: true } } })
    render(<MemoryRouter><TimerPill /></MemoryRouter>)
    expect(await screen.findByRole('link', { name: /DG-1001/ })).toHaveAttribute('href', '/staff/tickets/DG-1001')
  })
})
