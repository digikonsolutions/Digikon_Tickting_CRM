import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../components/ui'

const api = vi.hoisted(() => ({
  listTicketComments: vi.fn(), createTicketComment: vi.fn(), getClientConversations: vi.fn(), decideClientMessage: vi.fn(),
}))
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))
const auth = vi.hoisted(() => ({ user: { id: 5, role: 'employee' } }))
vi.mock('../../auth/useAuth', () => ({ useAuth: () => auth }))

const { TicketComments } = await import('../comments/TicketComments')
const { ClientMessagesPage } = await import('./ClientMessagesPage')

const show = (element) => render(<MemoryRouter><ToastProvider>{element}</ToastProvider></MemoryRouter>)

describe('the conversation with the client', () => {
  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset())
    api.listTicketComments.mockResolvedValue({ comments: [{ id: 1, body: 'Team only', is_internal: true, user: { id: 9, name: 'Ali' } }], total: 1 })
    api.decideClientMessage.mockResolvedValue({})
  })

  it('leaves internal notes out, sends the reason and says when a message is held', async () => {
    api.createTicketComment.mockResolvedValue({ held: true, message: 'Waiting for the account manager.' })
    const user = userEvent.setup()
    show(<TicketComments ticketId={7} conversation />)

    await waitFor(() => expect(api.listTicketComments).toHaveBeenCalled())
    expect(screen.queryByText('Team only')).not.toBeInTheDocument()
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Need access' }))
    await user.type(screen.getByRole('textbox', { name: 'Your message' }), 'What is your number?')
    await user.click(screen.getByRole('button', { name: 'Send message' }))

    await waitFor(() => expect(api.createTicketComment).toHaveBeenCalledWith(7, 'What is your number?', { isInternal: false, topic: 'need_access' }))
    expect(await screen.findByText('Waiting for the account manager.')).toBeInTheDocument()
    expect(screen.getByText('Waiting for a check, not sent yet')).toBeInTheDocument()
  })

  it('lets the manager send or reject a held message', async () => {
    api.getClientConversations.mockResolvedValue({
      threads: [], blocked: [],
      held: [{ id: 3, ticket_id: 7, key: 'BRI-1', agency: 'Bright Co', author: 'Zainab', body: 'What is your number?', reasons: ['asking to talk outside the app'], own: false, at: '2027-02-09T10:00:00Z' }],
    })
    const user = userEvent.setup()
    show(<ClientMessagesPage />)

    await user.click(await screen.findByRole('button', { name: 'Send it' }))
    await waitFor(() => expect(api.decideClientMessage).toHaveBeenCalledWith(3, true))
  })
})
