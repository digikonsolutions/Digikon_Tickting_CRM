import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../components/ui'

const api = vi.hoisted(() => ({
  listTicketComments: vi.fn(), createTicketComment: vi.fn(), getClientConversations: vi.fn(), decideClientMessage: vi.fn(),
  listTicketAccess: vi.fn(), addTicketAccess: vi.fn(), removeTicketAccess: vi.fn(), attachmentUrl: vi.fn(),
}))
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))
const auth = vi.hoisted(() => ({ user: { id: 5, role: 'employee' } }))
vi.mock('../../auth/useAuth', () => ({ useAuth: () => auth }))

const { TicketComments } = await import('../comments/TicketComments')
const { ClientMessagesPage } = await import('./ClientMessagesPage')
const { AccessBox } = await import('./AccessBox')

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

  it('adds a login in set fields and keeps the password hidden until asked', async () => {
    api.listTicketAccess.mockResolvedValue({ can_edit: true, entries: [{ id: 1, service: 'Hosting', login: 'site@example.com', secret: 'not-a-real-secret' }] })
    api.addTicketAccess.mockResolvedValue({})
    const user = userEvent.setup()
    show(<AccessBox ticketId={7} />)

    expect(await screen.findByText('site@example.com')).toBeInTheDocument()
    expect(screen.queryByText('not-a-real-secret')).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Show' }))
    expect(screen.getByText('not-a-real-secret')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Add login' }))
    await user.type(screen.getByRole('textbox', { name: /Service/ }), 'Website')
    await user.type(screen.getByRole('textbox', { name: /Login/ }), 'admin')
    await user.click(screen.getByRole('button', { name: 'Save login' }))
    await waitFor(() => expect(api.addTicketAccess).toHaveBeenCalledWith(7, { service: 'Website', login: 'admin', secret: '', url: '' }))
  })
})
