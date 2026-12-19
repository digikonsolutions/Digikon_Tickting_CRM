import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getAgencyBrief: vi.fn(), writeAgencyBrief: vi.fn() }))
vi.mock('../../../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { TodaysBrief } = await import('./TodaysBrief')

const facts = [
  { key: 'overdue', severity: 'danger', text: '1 project is past the due date.', link: '/agency/projects?health=overdue' },
  { key: 'waiting', severity: 'warning', text: '2 tickets wait for your review or answer.', link: '/agency/tickets?waiting=you' },
  { key: 'free_time', severity: 'info', text: 'Your team still has about 20 h free this week.', link: '/agency/employees' },
]
const base = { date: '2026-12-17', headline: '1 thing needs you today, and 1 more to watch.', facts }
const written = {
  headline: 'One late project and two answers to give: start there.',
  points: [{ fact: 'overdue', text: 'One project is late: agree a new date with the client.', severity: 'danger', link: '/agency/projects?health=overdue' }],
  written_at: '2026-12-17T05:00:00Z',
  stale: false,
}

const show = () => render(<MemoryRouter><TodaysBrief /></MemoryRouter>)

describe("today's brief", () => {
  beforeEach(() => vi.clearAllMocks())

  it('shows the rules’ facts when the AI is off, with a link to each, and never calls the AI', async () => {
    api.getAgencyBrief.mockResolvedValue({ brief: { ...base, ai: { available: false, brief: null, message: null } } })
    show()

    expect(await screen.findByText(base.headline)).toBeInTheDocument()
    expect(screen.getByText('1 project is past the due date.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Open: 1 project is past the due date.' })).toHaveAttribute('href', '/agency/projects?health=overdue')
    expect(screen.getByText(/Turn on the AI helpers in Settings/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Refresh/ })).toBeNull()
    expect(api.writeAgencyBrief).not.toHaveBeenCalled()
  })

  it('asks the AI once on the first visit of the day, then shows its wording and keeps the other facts folded', async () => {
    api.getAgencyBrief.mockResolvedValue({ brief: { ...base, ai: { available: true, brief: null, message: null, allowance: { left: 5 } } } })
    api.writeAgencyBrief.mockResolvedValue({ brief: { ...base, ai: { available: true, brief: written, message: null, allowance: { left: 4 } } } })
    show()

    expect(await screen.findByText(written.headline)).toBeInTheDocument()
    expect(api.writeAgencyBrief).toHaveBeenCalledTimes(1)
    expect(api.writeAgencyBrief).toHaveBeenCalledWith({ refresh: false })
    expect(screen.getByText('One project is late: agree a new date with the client.')).toBeInTheDocument()
    expect(screen.getByText('2 more facts')).toBeInTheDocument()
    expect(screen.getByText(/Every number comes from your dashboard/)).toBeInTheDocument()
  })

  it('reads a brief written earlier today without asking again, and Refresh writes a new one', async () => {
    const user = userEvent.setup()
    api.getAgencyBrief.mockResolvedValue({ brief: { ...base, ai: { available: true, brief: { ...written, stale: true }, message: null, allowance: { left: 3 } } } })
    api.writeAgencyBrief.mockResolvedValue({ brief: { ...base, ai: { available: true, brief: { ...written, headline: 'Fresh headline.' }, message: null, allowance: { left: 2 } } } })
    show()

    expect(await screen.findByText(/Some numbers have changed since/)).toBeInTheDocument()
    expect(api.writeAgencyBrief).not.toHaveBeenCalled()
    await user.click(screen.getByRole('button', { name: /Refresh/ }))
    await waitFor(() => expect(api.writeAgencyBrief).toHaveBeenCalledWith({ refresh: true }))
    expect(await screen.findByText('Fresh headline.')).toBeInTheDocument()
  })

  it('turns Refresh off when no AI uses are left today', async () => {
    api.getAgencyBrief.mockResolvedValue({ brief: { ...base, ai: { available: true, brief: written, message: null, allowance: { left: 0 } } } })
    show()

    expect(await screen.findByRole('button', { name: /Refresh/ })).toBeDisabled()
  })
})
