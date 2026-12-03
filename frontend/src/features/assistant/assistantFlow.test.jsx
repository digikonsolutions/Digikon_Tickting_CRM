import { fireEvent, render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { AssistantWidget } from './AssistantWidget'

const api = vi.hoisted(() => ({
  getAssistantQuestions: vi.fn(),
  askAssistant: vi.fn(),
  sendAssistantMessage: vi.fn(),
  getAssistantAiStatus: vi.fn(),
  askAssistantAi: vi.fn(),
  listAgencyProjects: vi.fn(),
  createProjectTicket: vi.fn(),
  getServiceCatalog: vi.fn(),
  listMyAssignments: vi.fn(),
  createAgencyProject: vi.fn(),
  getSupportForm: vi.fn(),
  createSupportTicket: vi.fn(),
  sendAgencyRequest: vi.fn(),
  scanSupportText: vi.fn(),
}))
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))
vi.mock('../../branding/useBranding', () => ({ useBranding: () => ({ displayName: 'Northwind' }) }))

const actions = [
  { key: 'ticket', title: 'Create a ticket', hint: 'Work on one of your projects' },
  { key: 'project', title: 'Start a project', hint: 'Something new to be built' },
  { key: 'support', title: 'Get help from support', hint: 'Something is broken' },
  { key: 'request', title: 'Ask for more', hint: 'Hours or an employee' },
]
const bot = (changes = {}) => ({ name: 'Northwind assistant', support: { open: true, note: 'The support team is working now.' }, actions, agency: null, cannot: ['Delete work'], ...changes })
const catalogue = {
  types: [{ key: 'funnel', label: 'Funnel', fields: [
    { key: 'funnel_type', label: 'Type', type: 'select', required: true, options: { lead: 'Lead capture' } },
    { key: 'pages', label: 'Pages', type: 'text', max: 200 },
  ] }],
  employee_request: { roles: { automation: 'Automation specialist' }, max_hours_per_week: 36, max_duration_weeks: 52 },
}

beforeEach(() => {
  vi.resetAllMocks()
  api.getAssistantQuestions.mockResolvedValue({ categories: [], chat: true, bot: bot() })
  api.getAssistantAiStatus.mockResolvedValue({ available: false })
  api.scanSupportText.mockResolvedValue({ found: [] })
  api.listAgencyProjects.mockResolvedValue({ projects: [{ id: 4, title: 'Dentist site' }, { id: 5, title: 'Gym newsletter' }] })
  api.getServiceCatalog.mockResolvedValue(catalogue)
  api.listMyAssignments.mockResolvedValue({ assignments: [{ id: 9, employee: { name: 'Alice Able' } }] })
})

async function open() {
  render(<MemoryRouter><AssistantWidget /></MemoryRouter>)
  fireEvent.click(screen.getByRole('button', { name: 'Ask the assistant' }))
  await screen.findByText('What can I do for you?')
}

const press = async (name) => fireEvent.click(await screen.findByRole('button', { name }))

async function answer(question, text) {
  await screen.findByText(question, { selector: '.as-slip-question' })
  fireEvent.change(screen.getByLabelText('Your answer'), { target: { value: text } })
  fireEvent.click(screen.getByRole('button', { name: 'Send' }))
}

async function fillTicket() {
  await press(/Create a ticket/)
  await press('Dentist site')
  await answer('What is needed, in a few words?', 'Fix the booking form')
  await answer('Describe it. What should happen when it is done?', 'Bookings must send an email.')
  await answer('How many hours do you think it needs?', '2.5')
  await press('High')
}

describe('the assistant home', () => {
  it('says it is always on, what it can create and what it does not do', async () => {
    api.getAssistantQuestions.mockResolvedValue({ categories: [], chat: true, bot: bot({ support: { open: false, note: 'The support team is away. Back Thu 10:00.' }, agency: { name: 'Northwind', away: true } }) })
    await open()

    expect(screen.getByRole('dialog', { name: 'Northwind assistant' })).toBeInTheDocument()
    expect(screen.getByText('Always on. Support is away.')).toBeInTheDocument()
    expect(screen.getByText('The support team is away. Back Thu 10:00.')).toBeInTheDocument()
    for (const action of actions) expect(screen.getByRole('button', { name: new RegExp(action.title) })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Message Northwind/ })).toHaveAttribute('href', '/agency/messages')
    expect(screen.getByText('Delete work')).toBeInTheDocument()
  })
})

describe('creating a ticket', () => {
  it('asks one question at a time and creates only when the person presses the button', async () => {
    api.createProjectTicket.mockResolvedValue({ ticket: { id: 1, key: 'NW-7' } })
    await open()
    await fillTicket()

    const slip = screen.getByRole('region', { name: 'New ticket' })
    expect(within(slip).getByText('Check, then send')).toBeInTheDocument()
    expect(within(slip).getByRole('button', { name: 'Change Project: Dentist site' })).toBeInTheDocument()
    expect(api.createProjectTicket).not.toHaveBeenCalled()

    await press('Create ticket')
    expect(await screen.findByText('Ticket NW-7 is created.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Open the ticket' })).toHaveAttribute('href', '/tickets/NW-7')
    expect(api.createProjectTicket).toHaveBeenCalledTimes(1)
    expect(api.createProjectTicket).toHaveBeenCalledWith('4', { title: 'Fix the booking form', description: 'Bookings must send an email.', estimated_hours: 2.5, priority: 'high' })
    expect(screen.queryByRole('region', { name: 'New ticket' })).not.toBeInTheDocument()
    expect(api.askAssistantAi).not.toHaveBeenCalled()
  })

  it('lets an answer be changed before sending', async () => {
    await open()
    await fillTicket()
    await press('Change Title: Fix the booking form')
    await answer('What is needed, in a few words?', 'Repair the form')

    expect(await screen.findByRole('button', { name: 'Change Title: Repair the form' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Create ticket' })).toBeInTheDocument()
  })

  it('refuses a number that is not one and text that holds a password', async () => {
    await open()
    await press(/Create a ticket/)
    await press('Dentist site')
    api.scanSupportText.mockResolvedValueOnce({ found: ['password'] })
    await answer('What is needed, in a few words?', 'password: hunter22')
    expect(await screen.findByText(/looks like it holds a password or key/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Change Title/ })).not.toBeInTheDocument()

    await answer('What is needed, in a few words?', 'Fix the form')
    await answer('Describe it. What should happen when it is done?', 'It sends.')
    await answer('How many hours do you think it needs?', 'many')
    expect(await screen.findByText('Type a number above zero.')).toBeInTheDocument()
  })

  it('shows why the server refused and keeps every answer', async () => {
    api.createProjectTicket.mockRejectedValue({ errors: { estimated_hours: ['Only 1 hour is left on this project.'] } })
    await open()
    await fillTicket()
    await press('Create ticket')

    expect(await screen.findByText('Only 1 hour is left on this project.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Change Hours: 2.5' }).className).toContain('is-wrong')
    expect(screen.getByRole('link', { name: 'use the full form' })).toHaveAttribute('href', '/agency/tickets')
    expect(screen.getByRole('button', { name: 'Create ticket' })).toBeEnabled()
  })

  it('can be cancelled by button or by typing, creating nothing', async () => {
    await open()
    await press(/Create a ticket/)
    await press('Cancel')
    expect(screen.queryByRole('region', { name: 'New ticket' })).not.toBeInTheDocument()

    await press(/Create a ticket/)
    await press('Dentist site')
    await answer('What is needed, in a few words?', 'cancel')
    expect(screen.queryByRole('region', { name: 'New ticket' })).not.toBeInTheDocument()
    expect(api.createProjectTicket).not.toHaveBeenCalled()
  })

  it('offers a project first when there is none to put a ticket in', async () => {
    api.listAgencyProjects.mockResolvedValue({ projects: [] })
    await open()
    await press(/Create a ticket/)

    expect(await screen.findByText(/you have no open project yet/)).toBeInTheDocument()
    await press('Start a project')
    expect(await screen.findByText('What do you want to achieve?', { selector: '.as-slip-question' })).toBeInTheDocument()
  })

  it('starts from a typed message and carries the subject over', async () => {
    api.sendAssistantMessage.mockResolvedValue({ understood: true, answer: null, reply: 'Let us do it.', suggestions: [], flow: { key: 'ticket', title: 'Create a ticket', prefill: { title: 'The booking form' } } })
    await open()
    fireEvent.change(screen.getByLabelText('Type your question'), { target: { value: 'create a ticket for the booking form' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send' }))

    expect(await screen.findByRole('button', { name: 'Change Title: The booking form' })).toBeInTheDocument()
    expect(screen.getByText('Which project is it for?', { selector: '.as-slip-question' })).toBeInTheDocument()
  })

  it('offers to start from a how-to answer without starting by itself', async () => {
    api.sendAssistantMessage.mockResolvedValue({ understood: true, reply: null, suggestions: [], flow: { key: 'ticket', title: 'Create a ticket', prefill: {} }, answer: { title: 'How to create a ticket', blocks: [{ type: 'text', text: 'Choose the project.' }] } })
    await open()
    fireEvent.change(screen.getByLabelText('Type your question'), { target: { value: 'how do I create a ticket' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send' }))
    await screen.findByText('Choose the project.')
    expect(api.listAgencyProjects).not.toHaveBeenCalled()

    fireEvent.click(within(screen.getByRole('list', { name: 'Conversation' })).getByRole('button', { name: 'Create a ticket' }))
    expect(await screen.findByRole('region', { name: 'New ticket' })).toBeInTheDocument()
  })
})

describe('the other flows', () => {
  it('starts a project with the questions its service needs', async () => {
    api.createAgencyProject.mockResolvedValue({ project: { id: 31 } })
    await open()
    await press(/Start a project/)
    await answer('What do you want to achieve?', 'More booked calls')
    await press('Funnel')
    await press('Lead capture')
    await answer('Give the project a short name.', 'Lead funnel')
    // The only employee is filled in already.
    await press('Normal')
    expect(screen.getByRole('button', { name: 'Change Employee: Alice Able' })).toBeInTheDocument()
    await press('Send project request')

    await waitFor(() => expect(api.createAgencyProject).toHaveBeenCalledWith({
      title: 'Lead funnel', description: 'More booked calls', assignment_id: 9, brief_priority: 'normal',
      ghl_brief: { scope: { goal: 'More booked calls' } }, services: [{ key: 'funnel', details: { funnel_type: 'lead' } }],
    }))
    expect(await screen.findByRole('link', { name: 'Open the project' })).toHaveAttribute('href', '/agency/projects/31')
  })

  it('sends a support ticket, saying when support is away', async () => {
    api.getAssistantQuestions.mockResolvedValue({ categories: [], chat: true, bot: bot({ support: { open: false, note: 'Back Thu 10:00.' } }) })
    api.getSupportForm.mockResolvedValue({ types: [{ key: 'technical_support', label: 'Technical support', fields: [{ key: 'goal', label: 'What are you trying to do?', required: true, input: 'textarea' }] }] })
    api.createSupportTicket.mockResolvedValue({ ticket: { ref: 'DG-1200' } })
    await open()
    await press(/Get help from support/)
    await press('Technical support')
    await answer('Say it in one line.', 'Emails stopped')
    await answer('What is happening? Add a link if there is one. Never type a password.', 'No email since noon.')
    await answer('What should happen when it is solved?', 'Emails arrive again.')
    await answer('What are you trying to do?', 'Send reminders')
    await press('Yes')
    expect(screen.getByText('Back Thu 10:00.', { selector: '.as-slip-note' })).toBeInTheDocument()
    await press('Send to support')

    await waitFor(() => expect(api.createSupportTicket).toHaveBeenCalledWith({
      type: 'technical_support', title: 'Emails stopped', description: 'No email since noon.', expected_result: 'Emails arrive again.',
      details: { goal: 'Send reminders' }, impact: { live_broken: true },
    }))
    expect(await screen.findByRole('link', { name: 'Open the ticket' })).toHaveAttribute('href', '/agency/support/DG-1200')
  })

  it('asks for an employee with a role, hours and weeks, and a note that can be skipped', async () => {
    api.sendAgencyRequest.mockResolvedValue({})
    await open()
    await press(/Ask for more/)
    await press('Another employee')
    await press('Automation specialist')
    await answer('How many hours a week?', '40')
    expect(await screen.findByText('Type 36 or less.')).toBeInTheDocument()
    await press('20 h')
    await press('8')
    await press('Skip')
    await press('Send request')

    await waitFor(() => expect(api.sendAgencyRequest).toHaveBeenCalledWith({ type: 'employee', message: undefined, details: { role: 'automation', hours_per_week: 20, duration_weeks: 8 } }))
  })
})
