import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../../components/ui'

const api = vi.hoisted(() => ({
  getServiceCatalog: vi.fn(),
  listAgencyProjects: vi.fn(),
  listProjectTickets: vi.fn(),
  createProjectTicket: vi.fn(),
  suggestTicketProject: vi.fn(),
}))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { TicketFormModal } = await import('./TicketFormModal')

const answer = {
  clear: true,
  message: null,
  priority: 'high',
  work_type: { key: 'calendar_setup', label: 'Calendar setup', acceptance: '- A test booking works', checklist: ['Create the calendar', 'Make a test booking'] },
  suggestions: [
    { project: { id: 7, title: 'Dentist site' }, employee: { id: 5, name: 'Alice Able' }, reasons: ['The project mentions: booking.'], warnings: [], can_create: true },
    { project: { id: 8, title: 'Gym newsletter' }, employee: { id: 6, name: 'Bob Baker' }, reasons: ['No open tickets on your projects.'], warnings: ['No hours left on this project.'], can_create: false },
  ],
}

const open = (props = {}) => render(<MemoryRouter><ToastProvider><TicketFormModal onClose={() => {}} onSaved={() => {}} {...props} /></ToastProvider></MemoryRouter>)
const askButton = () => screen.findByRole('button', { name: 'Suggest who should do this' })

async function fill(user) {
  await user.type(await screen.findByLabelText(/^Title/), 'Booking is broken')
  await user.type(screen.getByLabelText(/^Description/), 'Nobody can book.')
  await user.type(screen.getByLabelText(/Estimated hours/), '2')
}

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset())
  api.getServiceCatalog.mockResolvedValue({ types: [] })
  api.listAgencyProjects.mockResolvedValue({ projects: [
    { id: 7, title: 'Dentist site', status: 'in_progress', estimated_hours: '12.00' },
    { id: 8, title: 'Gym newsletter', status: 'in_progress', estimated_hours: '4.00' },
  ] })
  api.listProjectTickets.mockResolvedValue({ tickets: [] })
  api.createProjectTicket.mockResolvedValue({ ticket: { id: 1 } })
  api.suggestTicketProject.mockResolvedValue(answer)
})

describe('projects with no hours left', () => {
  const withHours = [
    { id: 7, title: 'Dentist site', status: 'in_progress', estimated_hours: '12.00', hours: { total: 12, allocated: 4, remaining: 8 } },
    { id: 8, title: 'Gym newsletter', status: 'in_progress', estimated_hours: '4.00', hours: { total: 4, allocated: 4, remaining: 0 } },
  ]

  it('shows what each project has left and does not let a full one be picked', async () => {
    api.listAgencyProjects.mockResolvedValue({ projects: withHours })
    open()

    const full = await screen.findByRole('option', { name: 'Gym newsletter · no hours left' })
    expect(full).toBeDisabled()
    expect(screen.getByRole('option', { name: 'Dentist site · 8 h left' })).toBeEnabled()
  })

  it('warns at once, and keeps Create ticket off, when a full project is already chosen', async () => {
    api.listAgencyProjects.mockResolvedValue({ projects: withHours })
    api.listProjectTickets.mockResolvedValue({ tickets: [{ id: 1, status: 'todo', estimated_hours: '4.00' }] })
    open({ projectId: 8 })

    expect(await screen.findByText(/This project has no hours left for another ticket/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Create ticket' })).toBeDisabled()
  })
})

describe('similar tickets', () => {
  it('warns about open tickets that may already say the same, with links', async () => {
    const user = userEvent.setup()
    api.suggestTicketProject.mockResolvedValueOnce({ ...answer, similar: [{ key: 'ALPH-4', title: 'Fix the booking form', status: 'todo', link: '/tickets/ALPH-4', shared: ['booking', 'form'] }] })
    open()
    await fill(user)
    await user.click(await askButton())

    expect(await screen.findByText('This may already be asked.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'ALPH-4: Fix the booking form' })).toHaveAttribute('href', '/tickets/ALPH-4')
  })

  it('shows no warning when nothing is similar', async () => {
    const user = userEvent.setup()
    api.suggestTicketProject.mockResolvedValueOnce({ ...answer, similar: [] })
    open()
    await fill(user)
    await user.click(await askButton())

    expect(await screen.findByText('Alice Able')).toBeInTheDocument()
    expect(screen.queryByText('This may already be asked.')).not.toBeInTheDocument()
  })
})

describe('usual hours', () => {
  it('says what the agency\'s own finished tickets usually take, or the general figure when it has too few', async () => {
    const user = userEvent.setup()
    api.suggestTicketProject.mockResolvedValueOnce({ ...answer, usual_hours: { hours: 1.5, tickets: 6, source: 'agency' } })
    open()
    await fill(user)
    await user.click(await askButton())

    expect(await screen.findByTestId('usual-hours')).toHaveTextContent('Your finished Calendar setup usually take about 1.5 h (from 6 of your tickets).')

    api.suggestTicketProject.mockResolvedValueOnce({ ...answer, usual_hours: { hours: 2, tickets: null, source: 'general' } })
    await user.click(await askButton())
    await waitFor(() => expect(screen.getByTestId('usual-hours')).toHaveTextContent('Work like this usually takes about 2 h.'))
  })

  it('shows nothing when no figure is known', async () => {
    const user = userEvent.setup()
    api.suggestTicketProject.mockResolvedValueOnce({ ...answer, usual_hours: null })
    open()
    await fill(user)
    await user.click(await askButton())

    expect(await screen.findByText('Alice Able')).toBeInTheDocument()
    expect(screen.queryByTestId('usual-hours')).not.toBeInTheDocument()
  })
})

describe('ticket suggestions', () => {
  it('waits for a title, then shows who suits the ticket and why without creating anything', async () => {
    const user = userEvent.setup()
    open()
    expect(await askButton()).toBeDisabled()
    await fill(user)
    await user.click(await askButton())

    expect(await screen.findByText('Alice Able')).toBeInTheDocument()
    expect(screen.getByText('Best match')).toBeInTheDocument()
    expect(screen.getByText('The project mentions: booking.')).toBeInTheDocument()
    expect(screen.getByText('No hours left on this project.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Use Bob Baker, Gym newsletter' })).toBeDisabled()
    expect(api.suggestTicketProject).toHaveBeenCalledWith({ title: 'Booking is broken', description: 'Nobody can book.', estimated_hours: 2 })
    expect(screen.getByLabelText(/^Project/)).toHaveValue('')
    expect(api.createProjectTicket).not.toHaveBeenCalled()
  })

  it('fills the form when a suggestion is accepted and creates the ticket only on Create', async () => {
    const user = userEvent.setup()
    open()
    await fill(user)
    await user.click(await askButton())
    await user.click(await screen.findByRole('button', { name: 'Use Alice Able, Dentist site' }))

    expect(screen.getByLabelText(/^Project/)).toHaveValue('7')
    expect(screen.getByLabelText(/^Priority/)).toHaveValue('high')
    expect(screen.getByRole('checkbox', { name: 'Add the starting checklist for Calendar setup' })).toBeChecked()
    expect(screen.getByText('Make a test booking')).toBeInTheDocument()
    expect(api.createProjectTicket).not.toHaveBeenCalled()

    await user.click(screen.getByRole('button', { name: 'Create ticket' }))
    await waitFor(() => expect(api.createProjectTicket).toHaveBeenCalled())
    expect(api.createProjectTicket).toHaveBeenCalledWith('7', expect.objectContaining({
      priority: 'high',
      work_order: { work_type: 'calendar_setup', requirements: { acceptance_criteria: '- A test booking works' }, checklist: [{ text: 'Create the calendar' }, { text: 'Make a test booking' }] },
    }))
  })

  it('lets the person change the choice and leave the checklist out', async () => {
    const user = userEvent.setup()
    open()
    await fill(user)
    await user.click(await askButton())
    await user.click(await screen.findByRole('button', { name: 'Use Alice Able, Dentist site' }))
    await user.selectOptions(screen.getByLabelText(/^Project/), '8')
    await user.selectOptions(screen.getByLabelText(/^Priority/), 'low')
    await user.click(screen.getByRole('checkbox', { name: /starting checklist/ }))
    await user.click(screen.getByRole('button', { name: 'Create ticket' }))

    await waitFor(() => expect(api.createProjectTicket).toHaveBeenCalled())
    const [projectId, payload] = api.createProjectTicket.mock.calls[0]
    expect(projectId).toBe('8')
    expect(payload.priority).toBe('low')
    expect(payload).not.toHaveProperty('work_order')
  })

  it('sends the offer with the ticket, even when another project is chosen, and shows the score', async () => {
    const user = userEvent.setup()
    api.suggestTicketProject.mockResolvedValue({ ...answer, suggestion_id: 41, record: { decided: 5, accepted: 4 } })
    open()
    await fill(user)
    await user.click(await askButton())
    expect(await screen.findByText('Your first suggestion was taken 4 of 5 times so far.')).toBeInTheDocument()
    await user.selectOptions(screen.getByLabelText(/^Project/), '8')
    await user.click(screen.getByRole('button', { name: 'Create ticket' }))

    await waitFor(() => expect(api.createProjectTicket).toHaveBeenCalled())
    expect(api.createProjectTicket.mock.calls[0][1]).toMatchObject({ suggestion_id: 41 })
    expect(api.createProjectTicket.mock.calls[0][1]).not.toHaveProperty('draft_id')
  })

  it('says when the answer no longer matches what is written', async () => {
    const user = userEvent.setup()
    open()
    await fill(user)
    await user.click(await askButton())
    await screen.findByText('Alice Able')
    expect(screen.queryByText(/Ask again to refresh/)).not.toBeInTheDocument()
    await user.type(screen.getByLabelText(/^Title/), ' today')
    expect(screen.getByText(/Ask again to refresh/)).toBeInTheDocument()
  })

  it('shows a problem and leaves the form usable', async () => {
    const user = userEvent.setup()
    api.suggestTicketProject.mockRejectedValue(Object.assign(new Error('Too many requests.'), { status: 429 }))
    open()
    await fill(user)
    await user.click(await askButton())

    expect(await screen.findByRole('alert')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Suggest who should do this' })).toBeEnabled()
  })

  it('is not offered when a ticket is being edited', async () => {
    open({ ticket: { id: 4, work_item_id: 7, title: 'Old', description: 'Old', estimated_hours: '1.00', priority: 'normal' } })
    await screen.findByLabelText(/^Title/)
    expect(screen.queryByRole('button', { name: 'Suggest who should do this' })).not.toBeInTheDocument()
  })
})
