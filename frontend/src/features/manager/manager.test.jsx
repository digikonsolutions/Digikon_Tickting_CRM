import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = { getManagerDay: vi.fn(), getManagerWeek: vi.fn(), getManagerSalaries: vi.fn(), getAdminManagers: vi.fn(), getManagerProjects: vi.fn(), addManagerTicket: vi.fn(), orderManagerTickets: vi.fn(), getLoanHelpers: vi.fn(), lendTicket: vi.fn(), takeBackLoan: vi.fn(), getAdminManagerFigures: vi.fn() }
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
      managers: [{
        manager: { id: 2, name: 'Mona', can_open_screen: true }, agencies: [{ id: 1, name: 'Alpha' }], own: figures, totals: { ...day.totals, people: 2, day: 12, clashes: 0 },
        attention: [{ employee: { id: 5, name: 'Sara' }, state: 'room', free: 3, without_ticket: 0, over: 0 }],
      }],
    })
    open(<AdminManagersPage />)

    expect((await screen.findAllByRole('link', { name: /Mona/ }))[0]).toHaveAttribute('href', '/admin/managers/2')
    expect(screen.getByRole('link', { name: 'Open their day' })).toHaveAttribute('href', '/admin/managers/2')
    expect(screen.getByText('1 of 2 people need attention today.')).toBeInTheDocument()
    expect(screen.getByText(/3 h with nothing booked/)).toBeInTheDocument()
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

  it('lets the manager approve a waiting ticket', async () => {
    const user = userEvent.setup()
    api.getManagerDay.mockResolvedValue(day)
    api.getManagerProjects.mockResolvedValue({ projects: [{ id: 1, title: 'Website', agency: { id: 1, name: 'Alpha' }, awaiting_schedule: false, hours: 6, room: 0, uncovered_from: null, to_cover: 0,
      tickets: [{ id: 9, key: 'AL-9', title: 'Landing page', hours: 1, status: 'todo', start_date: '2026-12-02', due_date: '2026-12-02', waiting_confirm: true }] }] })
    api.approveManagerTicket = vi.fn().mockResolvedValue({})
    open(<ManagerDayPage />)

    await user.click(within(await screen.findByRole('region', { name: 'Needs you' })).getByRole('button', { name: 'Add tickets for Sara' }))
    const panel = await screen.findByRole('dialog')
    expect(await within(panel).findByText('Waiting for approval')).toBeInTheDocument()
    expect(within(panel).queryByText(/goes to the admin/)).not.toBeInTheDocument()
    await user.click(within(panel).getByRole('button', { name: 'Approve Landing page' }))
    expect(api.approveManagerTicket).toHaveBeenCalledWith(9)
    expect(await within(panel).findByText('AL-9 is approved. Work on it can start.')).toBeInTheDocument()
  })

  it('lends an unstarted ticket to someone with time, and takes a lent one back', async () => {
    const user = userEvent.setup()
    api.getManagerDay.mockResolvedValue(day)
    const ticket = (id, title, more) => ({ id, key: `AL-${id}`, title, hours: 3, status: 'todo', start_date: '2026-12-02', due_date: '2026-12-02', waiting_confirm: false, lendable: false, loan: null, ...more })
    api.getManagerProjects.mockResolvedValue({ projects: [{ id: 1, title: 'Website', agency: { id: 1, name: 'Alpha' }, awaiting_schedule: false, hours: 6, room: 0, uncovered_from: null, to_cover: 0,
      tickets: [ticket(9, 'Booking form', { lendable: true }), ticket(10, 'Footer', { loan: { id: 4, helper: 'Bilal', reason: 'Sara is full', returnable: true, conflicts: ['2026-12-02'] } })] }] })
    api.getLoanHelpers.mockResolvedValue({ helpers: [{ employee: { id: 6, name: 'Max' }, agency: { id: 2, name: 'Beta' }, days: [{ date: '2026-12-02', hours: 3 }] }, { employee: { id: 7, name: 'Zed' }, agency: { id: 3, name: 'Gamma' }, days: null }] })
    api.lendTicket.mockResolvedValue({})
    api.takeBackLoan.mockResolvedValue({})
    open(<ManagerDayPage />)

    await user.click(within(await screen.findByRole('region', { name: 'Needs you' })).getByRole('button', { name: 'Add tickets for Sara' }))
    const panel = await screen.findByRole('dialog')
    expect(await within(panel).findByText('With Bilal')).toBeInTheDocument()
    expect(within(panel).getByText(/Needs moving: Bilal no longer has the time/)).toBeInTheDocument()
    expect(within(panel).getByRole('button', { name: 'Lend Footer to someone else' })).toBeInTheDocument()
    await user.click(within(panel).getByRole('button', { name: 'Take back Footer' }))
    expect(api.takeBackLoan).toHaveBeenCalledWith(4)

    await user.click(await within(panel).findByRole('button', { name: 'Lend Booking form' }))
    const form = within(panel).getByRole('form', { name: 'Lend Booking form' })
    expect(await within(form).findByRole('option', { name: /Zed.*not enough free time/ })).toBeDisabled()
    expect(within(form).getByRole('button', { name: 'Lend ticket' })).toBeDisabled()
    await user.selectOptions(within(form).getByLabelText(/Who helps/), '6')
    await user.type(within(form).getByLabelText(/Why/), 'Sara is full today')
    await user.click(within(form).getByRole('button', { name: 'Lend ticket' }))
    expect(api.lendTicket).toHaveBeenCalledWith(9, { helper_id: 6, from: '2026-12-02', reason: 'Sara is full today' })
    expect(await within(panel).findByText(/AL-9 lent to Max/)).toBeInTheDocument()
  })

  const week = {
    complete: true, to: '2026-11-28', hours: { day: 36, booked: 30, given: 24, worked: 20 }, short_days: { count: 3, of: 6 },
    on_time: { count: 4, of: 5 }, overdue: 1, rework: { count: 0, of: 0 }, lent: 2, balance: { most: { name: 'Bilal', percent: 100 }, least: { name: 'Sara', percent: 50 } },
    people: [{ employee: { id: 5, name: 'Sara' }, day: 36, booked: 18, given: 18, worked: 12, working_days: 6, short_days: 3 }],
  }

  it('shows how the week went under the days, with what each figure counts and no score', async () => {
    api.getManagerWeek.mockResolvedValue({ from: '2026-11-23', to: '2026-11-28', today: '2026-12-02', manager: { id: 2, name: 'Mona' }, agencies: [], own: null, totals: {}, figures: week,
      people: [{ employee: { id: 5, name: 'Sara' }, agency: { id: 1, name: 'Alpha' }, totals: figures, days: [{ date: '2026-11-23', ...figures }] }] })
    render(<MemoryRouter initialEntries={['/manager?view=week&date=2026-11-23']}><ManagerDayPage /></MemoryRouter>)

    const part = await screen.findByRole('region', { name: 'How the week went' })
    expect(part).toHaveTextContent('3 of 6')
    expect(part).toHaveTextContent('4 of 5')
    expect(part).toHaveTextContent('No reviews')
    expect(part).toHaveTextContent('Bilal 100% booked, Sara 50%')
    expect(api.getManagerWeek).toHaveBeenCalledWith('2026-11-23')
  })

  it("puts every manager's week side by side for the admin", async () => {
    api.getAdminManagerFigures.mockResolvedValue({ date: '2026-11-23', today: '2026-12-02', from: '2026-11-23', managers: [{ manager: { id: 2, name: 'Mona' }, figures: week }] })
    render(<MemoryRouter initialEntries={['/admin/managers?view=week&date=2026-11-23']}><AdminManagersPage /></MemoryRouter>)

    expect(await screen.findByRole('link', { name: /Mona/ })).toHaveAttribute('href', '/admin/managers/2?view=week&date=2026-11-23')
    expect(screen.getByText('20 h of 30 h')).toBeInTheDocument()
    expect(screen.getByText('3 of 6 working days had empty hours or hours without a ticket, and 1 ticket is overdue.')).toBeInTheDocument()
    expect(screen.getByText(/3 of 6 days short · 18 h booked of 36 h/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Employees' })).toHaveAttribute('href', '/admin/employees')
    expect(api.getAdminManagers).not.toHaveBeenCalled()
  })

  it('moves dates without slipping a day', () => {
    expect(shiftDate('2026-12-31', 1)).toBe('2027-01-01')
    expect(shiftDate('2026-12-02', -7)).toBe('2026-11-25')
  })
})
