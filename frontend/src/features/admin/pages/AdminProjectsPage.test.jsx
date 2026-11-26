import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ listAdminProjects: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api }))

const { AdminProjectsPage } = await import('./AdminProjectsPage')

const project = (id, extra = {}) => ({
  id, title: `Project ${id}`, agency_name: 'Northwind', client: { id: 2, name: 'Cal' }, employee: { id: 3, name: 'Eli' },
  services: [], status: 'in_progress', schedule_state: 'confirmed', estimated_hours: '6.00', due_date: '2027-01-08',
  tickets_total: 3, tickets_done: 1, schedule: [{ work_date: '2027-01-04', hours: '3.00' }], ...extra,
})
const respond = (projects, pagination = {}) => ({ projects, pagination: { current_page: 1, last_page: 1, total: projects.length, ...pagination } })
const lastCall = () => api.listAdminProjects.mock.calls.at(-1)[0]

function renderAt(url = '/admin/projects') {
  return render(<MemoryRouter initialEntries={[url]}><AdminProjectsPage /></MemoryRouter>)
}

beforeEach(() => {
  api.listAdminProjects.mockReset().mockResolvedValue(respond([project(1)], { last_page: 2, total: 26 }))
})

describe('AdminProjectsPage', () => {
  it('shows each project as a card that links to its page', async () => {
    renderAt()

    expect(await screen.findByRole('link', { name: 'Project 1' })).toHaveAttribute('href', '/admin/projects/1')
    expect(screen.getByText('Northwind · Cal')).toBeInTheDocument()
    expect(screen.getByRole('progressbar', { name: 'Ticket progress for Project 1' })).toHaveAttribute('aria-valuetext', '1/3 tickets done')
    expect(screen.getByText('Estimate 6 h')).toBeInTheDocument()
    expect(screen.getByText('Daily hours')).toBeInTheDocument()
  })

  it('says so when the schedule is not confirmed yet', async () => {
    api.listAdminProjects.mockResolvedValue(respond([project(2, { schedule_state: 'in_review', employee: null })]))
    renderAt()

    expect(await screen.findByText('Schedule to be confirmed')).toBeInTheDocument()
    expect(screen.getByText('Due date to be confirmed')).toBeInTheDocument()
    expect(screen.getByText('Unassigned')).toBeInTheDocument()
  })

  it('sends the page, search and status filter, returning to page 1 when filtering', async () => {
    const user = userEvent.setup()
    renderAt()
    await screen.findByRole('link', { name: 'Project 1' })

    await user.click(screen.getByRole('button', { name: 'Next' }))
    await waitFor(() => expect(lastCall()).toMatchObject({ page: 2 }))

    await waitFor(() => expect(screen.getByRole('button', { name: 'Completed' })).toBeEnabled())
    await user.click(screen.getByRole('button', { name: 'Completed' }))
    await waitFor(() => expect(lastCall()).toMatchObject({ page: 1, status: 'completed' }))

    await user.type(screen.getByRole('searchbox', { name: 'Search projects' }), '  northwind ')
    await user.click(screen.getByRole('button', { name: 'Search' }))
    await waitFor(() => expect(lastCall()).toMatchObject({ page: 1, search: 'northwind', status: 'completed' }))
  })

  it('opens filtered from the address and can clear an empty result', async () => {
    api.listAdminProjects.mockResolvedValue(respond([]))
    const user = userEvent.setup()
    renderAt('/admin/projects?status=cancelled')

    expect(await screen.findByText('No matching projects')).toBeInTheDocument()
    expect(lastCall()).toMatchObject({ status: 'cancelled' })
    await user.click(screen.getByRole('button', { name: 'Clear search and filters' }))
    await waitFor(() => expect(lastCall()).toMatchObject({ page: 1, search: '', status: undefined }))
  })
})
