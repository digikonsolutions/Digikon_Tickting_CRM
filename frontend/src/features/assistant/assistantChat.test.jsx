import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { AssistantWidget } from './AssistantWidget'

const api = vi.hoisted(() => ({
  getAssistantQuestions: vi.fn(),
  askAssistant: vi.fn(),
  sendAssistantMessage: vi.fn(),
  getAssistantAiStatus: vi.fn(),
  askAssistantAi: vi.fn(),
}))
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))
vi.mock('../../branding/useBranding', () => ({ useBranding: () => ({ displayName: 'Northwind' }) }))

const answer = (title) => ({ question_key: 'x', title, blocks: [{ type: 'text', text: `${title} body`, tone: 'info' }], empty_message: null })
const unknown = { understood: false, answer: null, reply: 'I did not understand that.', suggestions: [{ key: 'owner_today', label: 'What needs me today?' }] }

beforeEach(() => {
  vi.resetAllMocks()
  api.getAssistantQuestions.mockResolvedValue({ categories: [], chat: true })
  api.getAssistantAiStatus.mockResolvedValue({ available: true, test_mode: false, usage: { limit: 50, used: 2, left: 48, paused: false } })
})

async function open() {
  render(<MemoryRouter><AssistantWidget /></MemoryRouter>)
  fireEvent.click(screen.getByRole('button', { name: 'Ask the assistant' }))
  await screen.findByText('What would you like to know?')
}

async function type(text) {
  fireEvent.change(await screen.findByLabelText('Type your question'), { target: { value: text } })
  fireEvent.click(screen.getByRole('button', { name: 'Send' }))
}

describe('typed questions in the assistant', () => {
  it('has no text box and asks nothing about AI for someone who cannot chat', async () => {
    api.getAssistantQuestions.mockResolvedValue({ categories: [], chat: false })
    await open()

    expect(screen.queryByLabelText('Type your question')).not.toBeInTheDocument()
    expect(api.getAssistantAiStatus).not.toHaveBeenCalled()
  })

  it('shows the answer to a typed question without offering AI', async () => {
    api.sendAssistantMessage.mockResolvedValue({ understood: true, answer: answer('Overdue tickets'), reply: null, suggestions: [] })
    await open()
    await type('  overdue tickets  ')

    expect(await screen.findByText('Overdue tickets body')).toBeInTheDocument()
    expect(api.sendAssistantMessage).toHaveBeenCalledWith('overdue tickets')
    expect(screen.queryByRole('button', { name: 'Ask Claude to understand this' })).not.toBeInTheDocument()
    expect(api.askAssistantAi).not.toHaveBeenCalled()
    expect(screen.getByLabelText('Type your question')).toHaveValue('')
  })

  it('offers questions to pick and calls the AI only when its button is pressed', async () => {
    api.sendAssistantMessage.mockResolvedValue(unknown)
    api.askAssistantAi.mockResolvedValue({ understood: true, answer: answer('Your contract'), reply: null, suggestions: [], usage: { limit: 50, used: 3, left: 47, paused: false } })
    await open()
    await type('kitna time bacha hai')

    const button = await screen.findByRole('button', { name: 'Ask Claude to understand this' })
    expect(screen.getByText(/Sends only your typed question to Anthropic\. Uses 1 AI use; 48 left today\./)).toBeInTheDocument()
    expect(api.askAssistantAi).not.toHaveBeenCalled()

    fireEvent.click(button)
    expect(await screen.findByText('Your contract body')).toBeInTheDocument()
    expect(api.askAssistantAi).toHaveBeenCalledTimes(1)
    expect(api.askAssistantAi).toHaveBeenCalledWith('kitna time bacha hai')
    expect(screen.getAllByText('kitna time bacha hai')).toHaveLength(1)
  })

  it('runs a picked question for free', async () => {
    api.sendAssistantMessage.mockResolvedValue(unknown)
    api.askAssistant.mockResolvedValue(answer('What needs attention today'))
    await open()
    await type('banana')
    fireEvent.click(await screen.findByRole('button', { name: 'What needs me today?' }))

    expect(await screen.findByText('What needs attention today body')).toBeInTheDocument()
    expect(api.askAssistant).toHaveBeenCalledWith('owner_today', {})
    expect(api.askAssistantAi).not.toHaveBeenCalled()
  })

  it('does not offer a second AI try, and hides the button when no use is left or AI is off', async () => {
    api.sendAssistantMessage.mockResolvedValue(unknown)
    api.askAssistantAi.mockResolvedValue({ ...unknown, reply: 'Claude did not find a question.', usage: { limit: 50, used: 50, left: 0, paused: false } })
    await open()
    await type('banana')
    fireEvent.click(await screen.findByRole('button', { name: 'Ask Claude to understand this' }))

    expect(await screen.findByText('Claude did not find a question.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Ask Claude to understand this' })).not.toBeInTheDocument()

    await type('mango')
    expect(await screen.findByText('No AI uses are left today.')).toBeInTheDocument()
  })

  it('keeps working when the AI status cannot be read', async () => {
    api.getAssistantAiStatus.mockRejectedValue(new Error('no'))
    api.sendAssistantMessage.mockResolvedValue(unknown)
    await open()
    await type('banana')

    expect(await screen.findByText('I did not understand that.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Ask Claude to understand this' })).not.toBeInTheDocument()
  })

  it('lets a failed message be tried again', async () => {
    api.sendAssistantMessage.mockRejectedValueOnce(new Error('Network down.')).mockResolvedValueOnce({ understood: true, answer: answer('Today'), reply: null, suggestions: [] })
    await open()
    await type('today')
    expect(await screen.findByText('Network down.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }))

    expect(await screen.findByText('Today body')).toBeInTheDocument()
    await waitFor(() => expect(api.sendAssistantMessage).toHaveBeenCalledTimes(2))
  })
})
