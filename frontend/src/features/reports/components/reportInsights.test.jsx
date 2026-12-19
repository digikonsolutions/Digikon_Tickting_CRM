import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ReportInsights } from './ReportInsights'
import { authService } from '../../../auth/authService'

vi.mock('../../../auth/authService', () => ({
  authService: { getReportInsights: vi.fn(), summarizeReport: vi.fn() },
  getErrorMessage: (error) => error?.message ?? 'Something went wrong',
}))

const insights = (ai = { available: true, summary: null, message: null }) => ({
  tab: 'overview',
  range: { from: '2026-12-01', to: '2026-12-07' },
  previous_range: { from: '2026-11-24', to: '2026-11-30' },
  comparison: [
    { key: 'projects_completed', label: 'Projects completed', unit: 'count', better: 'up', current: 3, previous: 1, change_percent: 200 },
    { key: 'on_time_rate', label: 'Completed on time', unit: '%', better: 'up', current: 50, previous: 100, change_percent: -50 },
    { key: 'tickets_done', label: 'Tickets finished', unit: 'count', better: 'up', current: 4, previous: 0, change_percent: null },
    { key: 'hours_logged', label: 'Hours logged', unit: 'h', better: null, current: 12.5, previous: null, change_percent: null },
  ],
  forecasts: {
    hours: null,
    projects: [{ id: 7, title: 'Site rebuild', client_name: 'Cara', due_date: '2026-12-09', planned_finish: '2026-12-11', hours_left: 4, hours_unscheduled: 0, days_late: 2, verdict: 'late' }],
    next_week: { from: '2026-12-14', to: '2026-12-19', capacity: 36, booked: 12, free: 24, people: [{ id: 1, name: 'Ann', capacity: 36, booked: 12, free: 24 }] },
  },
  facts: [{ key: 'late_projects', severity: 'danger', text: '1 open project looks likely to finish late.' }],
  ai,
})

const renderIt = (tab = 'overview') => render(<MemoryRouter><ReportInsights tab={tab} params={{ from: '2026-12-01', to: '2026-12-07', page: 2 }} /></MemoryRouter>)

describe('ReportInsights', () => {
  beforeEach(() => vi.clearAllMocks())

  it('sets each number against the period before and lists what stands out', async () => {
    authService.getReportInsights.mockResolvedValue({ insights: insights() })
    renderIt()

    expect(await screen.findByText('▲ 200% vs 1')).toHaveClass('is-good')
    expect(screen.getByText('▼ 50% vs 100%')).toHaveClass('is-bad')
    expect(screen.getByText('Up from 0')).toBeInTheDocument()
    expect(screen.getByText('No earlier data')).toBeInTheDocument()
    expect(screen.getByText('1 open project looks likely to finish late.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Site rebuild' })).toHaveAttribute('href', '/agency/projects/7')
    expect(screen.getByText('Work booked 2 days past the due date')).toBeInTheDocument()
    expect(screen.getByText('24 h free')).toBeInTheDocument()
    expect(authService.getReportInsights).toHaveBeenCalledWith('overview', { from: '2026-12-01', to: '2026-12-07', employee_id: undefined, client_id: undefined })
  })

  it('writes the AI summary only when asked, and shows it in place of the plain facts', async () => {
    authService.getReportInsights.mockResolvedValue({ insights: insights() })
    authService.summarizeReport.mockResolvedValue({ insights: insights({ available: true, message: null, summary: { headline: 'One project is at risk.', points: [{ fact: 'late_projects', severity: 'danger', text: 'Site rebuild needs a new date.' }], written_at: new Date().toISOString() } }) })
    renderIt()

    await userEvent.click(await screen.findByRole('button', { name: /Summarize with AI/ }))

    expect(await screen.findByText('One project is at risk.')).toBeInTheDocument()
    expect(screen.getByText('Site rebuild needs a new date.')).toBeInTheDocument()
    expect(screen.queryByText('1 open project looks likely to finish late.')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Summarize with AI/ })).not.toBeInTheDocument()
    expect(authService.summarizeReport).toHaveBeenCalledTimes(1)
  })

  it('offers no AI button when it is not available, and shows only the tab’s forecasts', async () => {
    authService.getReportInsights.mockResolvedValue({ insights: { ...insights({ available: false, summary: null }), tab: 'tickets' } })
    renderIt('tickets')

    await waitFor(() => expect(screen.getByText('What this report says')).toBeInTheDocument())
    expect(screen.queryByRole('button', { name: /Summarize with AI/ })).not.toBeInTheDocument()
    expect(screen.queryByText('Projects at risk')).not.toBeInTheDocument()
    expect(screen.queryByText('Next week')).not.toBeInTheDocument()
  })
})
