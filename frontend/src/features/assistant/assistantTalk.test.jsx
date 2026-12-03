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
  talkToAssistant: vi.fn(),
  listAgencyProjects: vi.fn(),
  createProjectTicket: vi.fn(),
  getServiceCatalog: vi.fn(),
  listMyAssignments: vi.fn(),
  createAgencyProject: vi.fn(),
  scanSupportText: vi.fn(),
}))
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))
vi.mock('../../branding/useBranding', () => ({ useBranding: () => ({ displayName: 'Northwind' }) }))

const actions = [
  { key: 'ticket', title: 'Create a ticket', hint: 'Work on one of your projects' },
  { key: 'project', title: 'Start a project', hint: 'Something new to be built' },
]
const usage = { limit: 50, used: 2, left: 48, paused: false }
const reply = (changes = {}) => ({ understood: true, answer: null, answers: [], reply: 'Done.', suggestions: [], flow: null, notice: null, ai: true, usage, ...changes })
const filled = (prefill, key = 'ticket') => reply({ reply: 'I filled in what I could.', flow: { key, title: 'Create a ticket', prefill } })

beforeEach(() => {
  vi.resetAllMocks()
  api.getAssistantQuestions.mockResolvedValue({ categories: [], chat: true, bot: { name: 'Northwind assistant', support: { open: true, note: '' }, actions, agency: null, cannot: [] } })
  api.getAssistantAiStatus.mockResolvedValue({ available: true, talk: true, test_mode: false, usage })
  api.scanSupportText.mockResolvedValue({ found: [] })
  api.listAgencyProjects.mockResolvedValue({ projects: [{ id: 4, title: 'Dentist site' }, { id: 5, title: 'Gym newsletter' }] })
  api.getServiceCatalog.mockResolvedValue({ types: [{ key: 'campaign', label: 'Email / SMS campaign', fields: [{ key: 'campaign_type', label: 'Campaign', type: 'select', required: true, options: { email: 'Email', sms: 'Text message' } }] }] })
  api.listMyAssignments.mockResolvedValue({ assignments: [{ id: 9, employee: { name: 'Alice Able' } }, { id: 10, employee: { name: 'Bob Baker' } }] })
})

async function open() {
  render(<MemoryRouter><AssistantWidget /></MemoryRouter>)
  fireEvent.click(screen.getByRole('button', { name: 'Ask the assistant' }))
  await screen.findByText(/AI chat: what you write, and details looked up for it, go to Anthropic/)
}

const press = async (name) => fireEvent.click(await screen.findByRole('button', { name }))

function type(label, text) {
  fireEvent.change(screen.getByLabelText(label), { target: { value: text } })
  fireEvent.click(screen.getByRole('button', { name: 'Send' }))
}

describe('smart fill', () => {
  it('fills a ticket from one sentence, and creates it only on the button', async () => {
    api.talkToAssistant.mockResolvedValue(filled({ project: '4', title: 'Fix reminders', description: 'Texts are not sent.', hours: 1.5, priority: 'high' }))
    api.createProjectTicket.mockResolvedValue({ ticket: { key: 'NW-9' } })
    await open()
    await press(/Create a ticket/)
    expect(api.talkToAssistant).not.toHaveBeenCalled()
    type('Describe what you need', 'reminders broke on the dentist site')

    expect(await screen.findByRole('button', { name: 'Change Project: Dentist site' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Change Hours: 1.5' })).toBeInTheDocument()
    expect(api.talkToAssistant).toHaveBeenCalledWith({ message: 'reminders broke on the dentist site', history: [], draft: { form: 'ticket', filled: {} } })
    expect(api.createProjectTicket).not.toHaveBeenCalled()

    await press('Create ticket')
    expect(await screen.findByText('Ticket NW-9 is created.')).toBeInTheDocument()
    expect(api.createProjectTicket).toHaveBeenCalledWith('4', { title: 'Fix reminders', description: 'Texts are not sent.', estimated_hours: 1.5, priority: 'high' })
    expect(api.talkToAssistant).toHaveBeenCalledTimes(1)
  })

  it('asks only for what is missing and drops what a question will not take', async () => {
    api.talkToAssistant.mockResolvedValue(filled({ description: 'Manage leads', service: 'campaign', 'detail:campaign_type': 'email', assignment: '999', priority: 'normal' }, 'project'))
    await open()
    await press(/Start a project/)
    type('Describe what you need', 'email campaign to manage leads')

    expect(await screen.findByRole('button', { name: 'Change Campaign: Email' })).toBeInTheDocument()
    expect(screen.getByText('Give the project a short name.', { selector: '.as-slip-question' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Change Employee/ })).not.toBeInTheDocument()
  })

  it('takes a plain answer for free, and sends a typed change to the AI with the form', async () => {
    api.talkToAssistant.mockResolvedValueOnce(filled({ project: '4', title: 'Fix reminders', description: 'Broken.' })).mockResolvedValueOnce(filled({ priority: 'urgent', hours: 3 }))
    await open()
    await press(/Create a ticket/)
    type('Describe what you need', 'reminders broke')
    await screen.findByText('How many hours do you think it needs?', { selector: '.as-slip-question' })

    type('Your answer', '2')
    expect(await screen.findByRole('button', { name: 'Change Hours: 2 h' })).toBeInTheDocument()
    expect(api.talkToAssistant).toHaveBeenCalledTimes(1)

    type('Your answer', 'make it urgent and three hours')
    expect(await screen.findByRole('button', { name: 'Change Priority: Urgent' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Change Hours: 3' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Change Title: Fix reminders' })).toBeInTheDocument()
    const sent = api.talkToAssistant.mock.calls[1][0]
    expect(sent.draft).toEqual({ form: 'ticket', filled: { Project: 'Dentist site', Title: 'Fix reminders', Details: 'Broken.', Hours: '2 h' } })
    expect(sent.history).toEqual([{ role: 'user', text: 'reminders broke' }, { role: 'assistant', text: 'I filled in what I could.' }])
  })

  it('can be asked step by step instead, using no AI', async () => {
    await open()
    await press(/Create a ticket/)
    await press('Ask me step by step')

    expect(await screen.findByText('Which project is it for?', { selector: '.as-slip-question' })).toBeInTheDocument()
    await press('Dentist site')
    expect(api.talkToAssistant).not.toHaveBeenCalled()
  })

  it('asks step by step when the AI could not be used', async () => {
    api.talkToAssistant.mockResolvedValue(reply({ ai: false, reply: 'I did not understand that.', understood: false, notice: 'AI chat has reached its limit for today.' }))
    await open()
    await press(/Create a ticket/)
    type('Describe what you need', 'reminders broke')

    expect(await screen.findByText('AI chat has reached its limit for today. Answered without AI.')).toBeInTheDocument()
    expect(await screen.findByText('Which project is it for?', { selector: '.as-slip-question' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Ask Claude to understand this' })).not.toBeInTheDocument()
  })
})

describe('the conversation', () => {
  it('shows the reply with what was looked up and the uses left', async () => {
    api.talkToAssistant.mockResolvedValue(reply({
      reply: 'Alice has the most room.', usage: { ...usage, left: 47 },
      answers: [{ question_key: 'owner_employee_capacity', title: 'Your employees this week', blocks: [{ type: 'text', text: 'Alice 6 h', tone: 'info' }] }],
    }))
    await open()
    type('Type your question', 'who is least busy?')

    expect(await screen.findByText('Alice has the most room.')).toBeInTheDocument()
    const thread = screen.getByRole('list', { name: 'Conversation' })
    expect(within(thread).getByText('Alice 6 h')).toBeInTheDocument()
    expect(screen.getByText(/47 AI replies left today/)).toBeInTheDocument()
    expect(api.sendAssistantMessage).not.toHaveBeenCalled()
  })

  it('keeps preset questions free', async () => {
    api.getAssistantQuestions.mockResolvedValue({ categories: [{ name: 'Today', questions: [{ key: 'owner_today', label: 'What needs me today?', params: [] }] }], chat: true, bot: { name: 'Northwind assistant', support: { open: true, note: '' }, actions, agency: null, cannot: [] } })
    api.askAssistant.mockResolvedValue({ question_key: 'owner_today', title: 'What needs attention today', blocks: [] })
    await open()
    await press('What needs me today?')

    expect(await screen.findByText('What needs attention today')).toBeInTheDocument()
    expect(api.talkToAssistant).not.toHaveBeenCalled()
  })

  it('shows why a message was refused', async () => {
    api.talkToAssistant.mockRejectedValue(new Error('This looks like it contains a password or key, so it was not sent.'))
    await open()
    type('Type your question', 'password: hunter22')

    expect(await screen.findByText(/looks like it contains a password/)).toBeInTheDocument()
    await waitFor(() => expect(api.talkToAssistant).toHaveBeenCalledTimes(1))
  })
})
