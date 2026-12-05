import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = { getManagerDay: vi.fn(), getManagerWeek: vi.fn(), getManagerSalaries: vi.fn(), getAdminManagers: vi.fn(), getManagerProjects: vi.fn(), addManagerTicket: vi.fn(), orderManagerTickets: vi.fn() }
vi.mock('../../auth/authService', () => ({ authService: api }))
vi.mock('../../auth/useAuth', () => ({ useAuth: () => ({ user: { role: 'employee' } }) }))

const { ManagerDayPage } = await import('./ManagerDayPage')
const { AdminManagersPage } = await import('./AdminManagersPage')
const { shiftDate } = await import('./managerFormat')

const figures = { day: 6, booked: 3, given: 2, without_ticket: 1, free: 3, over: 0, worked: 1.5, state: 'room', away: null }
const detail = { tickets: [{ id: 9, key: 'AL-4', title: 'Landing page', hours: 2, status: 'in_progress', blocked: false, project: { id: 1, title: 'Website' } }], projects: [{ id: 1, title: 'Website', hours: 3 }], timer: null, overdue: 0, blocked: 0, in_review: 0 }
const day = {
  date: '2026-12-02', today: '2026-12-02', view: 'day', manager: { id: 2, name: 'Mona' }, agencies: [],
  own: { employee: { id: 2, name: 'Mona' }, agency: null, ...figures, ...detail, tickets: [], projects: [] },
  totals: { day: 6, booked: 3, given: 2, without_ticket: 1, free: 3, over: 0, worked: 1.5, people: 1, short: 1, clashes: 0, away: 0 },
  people: [{ employee: { id: 5, name: 'Sara' }, agency: { id: 1, name: 'Alpha' }, ...figures, ...detail }],
}

const open = (page) => render(<MemoryRouter>{page}</MemoryRouter>)

describe('manager screens', () => {
  beforeEach(() => Object.values(api).forEach((fn) => fn.mockReset()))

  it("shows the manager's own work apart from the team, with what is given, worked and free", async () => {
    api.getManagerDay.mockResolvedValue(day)
    open(<ManagerDayPage />)

    const team = await screen.findByRole('region', { name: 'Team' })
    expect(within(team).getByText('Sara')).toBeInTheDocument()
    expect(within(team).getByText('1 of 1')).toBeInTheDocument()
    expect(within(team).getByText('Landing page', { exact: false })).toBeInTheDocument()
    expect(within(screen.getByRole('region', { name: 'My own work' })).getByText('Mona')).toBeInTheDocument()
    expect(within(team).queryByRole('link', { name: 'Website' })).not.toBeInTheDocument()
  })

  it('asks for salaries only when the manager asks to see them', async () => {
    const user = userEvent.setup()
    api.getManagerDay.mockResolvedValue(day)
    api.getManagerSalaries.mockResolvedValue({ people: [{ employee: { id: 5, name: 'Sara' }, agency: { id: 1, name: 'Alpha' }, salary: { amount: 80000, currency: 'PKR' } }] })
    open(<ManagerDayPage />)
    await screen.findByRole('region', { name: 'Team' })
    expect(api.getManagerSalaries).not.toHaveBeenCalled()

    await user.click(screen.getByRole('button', { name: 'Show salaries' }))
    expect(await screen.findByText('PKR 80,000')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Hide salaries' }))
    expect(screen.queryByText('PKR 80,000')).not.toBeInTheDocument()
  })

  it('shows the admin each manager and the agencies nobody manages', async () => {
    api.getAdminManagers.mockResolvedValue({
      date: '2026-12-02', today: '2026-12-02', unmanaged: [{ id: 4, name: 'Nobody', people: 1 }],
      managers: [{ manager: { id: 2, name: 'Mona', can_open_screen: true }, agencies: [{ id: 1, name: 'Alpha' }], own: figures, totals: day.totals }],
    })
    open(<AdminManagersPage />)

    expect(await screen.findByRole('link', { name: /Mona/ })).toHaveAttribute('href', '/admin/managers/2')
    expect(screen.getByText('3 h of 6 h booked · 1.5 h worked')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Set a manager' })).toHaveAttribute('href', '/admin/agencies/4')
  })

  it('lists what needs the manager and adds a ticket for time that has none', async () => {
    const user = userEvent.setup()
    api.getManagerDay.mockResolvedValue(day)
    const ticket = (id, title) => ({ id, key: `AL-${id}`, title, hours: 1, status: 'todo', start_date: '2026-12-02', due_date: '2026-12-02', waiting_confirm: false })
    api.getManagerProjects.mockResolvedValue({ projects: [{ id: 1, title: 'Website', agency: { id: 1, name: 'Alpha' }, awaiting_schedule: false, hours: 6, room: 4, uncovered_from: '2026-12-02', to_cover: 1, tickets: [ticket(9, 'Landing page'), { ...ticket(10, 'Old one'), status: 'done' }, ticket(11, 'Footer')] }] })
    api.addManagerTicket.mockResolvedValue({ ticket: { key: 'AL-12', start_date: '2026-12-02', due_date: '2026-12-02' } })
    api.orderManagerTickets.mockResolvedValue({})
    open(<ManagerDayPage />)

    const needs = await screen.findByRole('region', { name: 'Needs you' })
    expect(needs).toHaveTextContent('1 h booked without a ticket')
    await user.click(within(needs).getByRole('button', { name: 'Add tickets for Sara' }))
    const panel = await screen.findByRole('dialog')
    expect(api.getManagerProjects).toHaveBeenCalledWith(5, '2026-12-02')

    // A finished ticket keeps its place while the two open ones swap.
    await user.click(await within(panel).findByRole('button', { name: 'Move Footer up' }))
    expect(api.orderManagerTickets).toHaveBeenCalledWith(1, [11, 10, 9])

    const form = await within(panel).findByRole('form', { name: 'New ticket in Website' })
    expect(within(form).getByLabelText(/Hours/)).toHaveValue(1)
    await user.type(within(form).getByLabelText(/Title/), 'Contact form')
    await user.type(within(form).getByLabelText(/What needs doing/), 'Build it')
    await user.click(within(form).getByRole('button', { name: 'Add ticket' }))
    expect(api.addManagerTicket).toHaveBeenCalledWith(1, { title: 'Contact form', description: 'Build it', estimated_hours: '1', priority: 'normal' })
    expect(await within(panel).findByText(/AL-12 added/)).toBeInTheDocument()
  })

  it('moves dates without slipping a day', () => {
    expect(shiftDate('2026-12-31', 1)).toBe('2027-01-01')
    expect(shiftDate('2026-12-02', -7)).toBe('2026-11-25')
  })
})
