import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ClientDesk } from './ClientDesk'
import { OwnerDesk } from './OwnerDesk'

const api = vi.hoisted(() => ({
  getDesk: vi.fn(),
  sendDeskMessage: vi.fn(),
  getDeskInbox: vi.fn(),
  getDeskThread: vi.fn(),
  replyDeskThread: vi.fn(),
  finishDeskThread: vi.fn(),
  saveDeskSettings: vi.fn(),
  suggestDeskReply: vi.fn(),
  getDeskSupportDraft: vi.fn(),
  askSupportAboutDeskThread: vi.fn(),
}))
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const message = (id, from, text, extra = {}) => ({ id, from, name: from === 'bot' ? 'Assistant' : 'Carl One', text, answer: null, suggestions: [], at: '2026-03-04T02:00:00Z', ...extra })
const desk = (changes = {}) => ({
  enabled: true, away: true, team: 'Northwind', retention_days: 90, starters: [{ key: 'client_today', label: 'What needs me today?' }], messages: [], ...changes,
})
const settings = { enabled: true, away_now: false, email_urgent: false, work_days: [1, 2, 3, 4, 5], work_start: '09:00', work_end: '18:00', timezone: 'Asia/Karachi', saved: true, away: true }
const inbox = {
  settings,
  report: { waiting: 1, urgent: 1, messages_24h: 2, answered_24h: 0 },
  threads: [{ id: 7, client: 'Carl One', needs_owner: true, urgent: true, bot_quiet_until: null, last_message_at: '2026-03-04T02:00:00Z', last_text: 'Our site is down' }],
}
const conversation = (changes = {}) => ({ thread: { ...inbox.threads[0], ...changes }, messages: [message(1, 'client', 'Our site is down')] })

const open = (page, path = '/agency/messages') => render(<MemoryRouter initialEntries={[path]}>{page}</MemoryRouter>)

beforeEach(() => {
  vi.resetAllMocks()
  api.getDesk.mockResolvedValue(desk())
  api.getDeskInbox.mockResolvedValue(inbox)
  api.getDeskThread.mockResolvedValue(conversation())
})

describe('a client at the away desk', () => {
  it('is told an assistant is replying, and sends a message', async () => {
    api.sendDeskMessage.mockResolvedValue(desk({ messages: [message(1, 'client', 'I need a logo'), message(2, 'bot', 'I saved your request for Northwind.')] }))
    open(<ClientDesk />)

    expect(await screen.findByText('Northwind is away')).toBeInTheDocument()
    expect(screen.getByText(/It is not a person/)).toBeInTheDocument()
    expect(screen.getByText(/Northwind can read this conversation\. Messages are kept for 90 days/)).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('Your message'), { target: { value: '  I need a logo ' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send' }))

    expect(await screen.findByText('I saved your request for Northwind.')).toBeInTheDocument()
    expect(api.sendDeskMessage).toHaveBeenCalledWith('I need a logo')
    expect(screen.getByLabelText('Your message')).toHaveValue('')
  })

  it('can pick a suggested question', async () => {
    api.sendDeskMessage.mockResolvedValue(desk())
    open(<ClientDesk />)
    fireEvent.click(await screen.findByRole('button', { name: 'What needs me today?' }))

    await waitFor(() => expect(api.sendDeskMessage).toHaveBeenCalledWith('What needs me today?'))
  })

  it('keeps what was typed when sending fails', async () => {
    api.sendDeskMessage.mockRejectedValue(new Error('Network down.'))
    open(<ClientDesk />)
    fireEvent.change(await screen.findByLabelText('Your message'), { target: { value: 'hello' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send' }))

    expect(await screen.findByText('Network down.')).toBeInTheDocument()
    expect(screen.getByLabelText('Your message')).toHaveValue('hello')
  })

  it('has no message box while messages are off, and no assistant note while the team is available', async () => {
    api.getDesk.mockResolvedValue(desk({ enabled: false, away: false }))
    const { unmount } = open(<ClientDesk />)
    expect(await screen.findByText('Northwind has not switched on messages yet.')).toBeInTheDocument()
    expect(screen.queryByLabelText('Your message')).not.toBeInTheDocument()
    unmount()

    api.getDesk.mockResolvedValue(desk({ away: false }))
    open(<ClientDesk />)
    expect(await screen.findByText('Northwind is available')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'What needs me today?' })).not.toBeInTheDocument()
  })
})

describe('the owner at the away desk', () => {
  it('sees the report and the conversations, and replies to one', async () => {
    api.replyDeskThread.mockResolvedValue({ thread: { ...inbox.threads[0], needs_owner: false, urgent: false, bot_quiet_until: '2026-03-04T14:00:00Z' }, messages: [message(1, 'client', 'Our site is down'), message(2, 'owner', 'Looking now.', { name: 'Olive' })] })
    open(<OwnerDesk />)

    expect(await screen.findByText('You are away now: the assistant replies to clients.')).toBeInTheDocument()
    expect(screen.getByText('Waiting for you').nextSibling).toHaveTextContent('1')
    expect(api.getDeskThread).not.toHaveBeenCalled()
    fireEvent.click(screen.getByRole('button', { name: /Carl One/ }))
    fireEvent.change(await screen.findByLabelText('Reply to Carl One'), { target: { value: 'Looking now.' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send' }))

    expect(await screen.findByText('Looking now.')).toBeInTheDocument()
    expect(api.replyDeskThread).toHaveBeenCalledWith(7, 'Looking now.')
    expect(screen.getByText('You replied, so the assistant stays quiet here for now.')).toBeInTheDocument()
    await waitFor(() => expect(api.getDeskInbox).toHaveBeenCalledTimes(2))
  })

  it('opens the conversation named in the address and marks it done', async () => {
    api.finishDeskThread.mockResolvedValue(conversation({ needs_owner: false, urgent: false }))
    open(<OwnerDesk />, '/agency/messages?thread=7')
    fireEvent.click(await screen.findByRole('button', { name: 'Mark as done' }))

    await waitFor(() => expect(api.finishDeskThread).toHaveBeenCalledWith(7))
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Mark as done' })).not.toBeInTheDocument())
  })

  it('asks support about a conversation: checks the draft, sends it and shows where it stands', async () => {
    api.getDeskSupportDraft.mockResolvedValue({ title: 'A client asked: Our site is down', description: 'One of our clients wrote:\n- Our site is down', expected_result: 'A clear answer I can give to the client.', urgent: true })
    api.askSupportAboutDeskThread.mockResolvedValue({
      ticket: { ref: 'ALPH-7001', title: 'x', link: '/agency/support/ALPH-7001' },
      ...conversation({ handover: 'support', support: { ref: 'ALPH-7001', link: '/agency/support/ALPH-7001', status: 'new' } }),
    })
    open(<OwnerDesk />, '/agency/messages?thread=7')
    fireEvent.click(await screen.findByRole('button', { name: 'Ask support about this' }))

    const subject = await screen.findByLabelText(/^Subject/)
    expect(subject).toHaveValue('A client asked: Our site is down')
    expect(screen.getByLabelText('Something is broken for the client right now')).toBeChecked()
    fireEvent.change(subject, { target: { value: 'Site is down for a client' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send to support' }))

    expect(await screen.findByText('Waiting for support')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Support ticket ALPH-7001' })).toHaveAttribute('href', '/agency/support/ALPH-7001')
    expect(api.askSupportAboutDeskThread).toHaveBeenCalledWith(7, expect.objectContaining({ title: 'Site is down for a client', urgent: true }))
    expect(screen.queryByRole('button', { name: 'Ask support about this' })).not.toBeInTheDocument()
  })

  it('has no suggest button unless the server offers it', async () => {
    open(<OwnerDesk />, '/agency/messages?thread=7')

    expect(await screen.findByLabelText('Reply to Carl One')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Suggest a reply' })).not.toBeInTheDocument()
  })

  it('puts a suggested reply in the box to read and change, and sends nothing by itself', async () => {
    api.getDeskThread.mockResolvedValue({ ...conversation(), suggest: { available: true, usage: { limit: 50, used: 0, left: 50, paused: false } } })
    api.suggestDeskReply.mockResolvedValue({ reply: 'Thanks. Which page is down, and since when?', message: null, reused: false })
    open(<OwnerDesk />, '/agency/messages?thread=7')
    fireEvent.click(await screen.findByRole('button', { name: 'Suggest a reply' }))

    await waitFor(() => expect(screen.getByLabelText('Reply to Carl One')).toHaveValue('Thanks. Which page is down, and since when?'))
    expect(screen.getByText('Suggested reply added below. Read it and change it before you send.')).toBeInTheDocument()
    expect(api.suggestDeskReply).toHaveBeenCalledWith(7)
    expect(api.replyDeskThread).not.toHaveBeenCalled()
  })

  it('says why when no reply could be suggested and leaves the box alone', async () => {
    api.getDeskThread.mockResolvedValue({ ...conversation(), suggest: { available: true, usage: null } })
    api.suggestDeskReply.mockResolvedValue({ reply: null, message: 'The AI helper has reached its limit for today. Please fill in the ticket yourself.', reused: false })
    open(<OwnerDesk />, '/agency/messages?thread=7')
    fireEvent.change(await screen.findByLabelText('Reply to Carl One'), { target: { value: 'My own words' } })
    fireEvent.click(screen.getByRole('button', { name: 'Suggest a reply' }))

    expect(await screen.findByText(/has reached its limit for today/)).toBeInTheDocument()
    expect(screen.getByLabelText('Reply to Carl One')).toHaveValue('My own words')
  })

  it('saves the away settings', async () => {
    // Never saved before: the message must still show after the first save turns them into saved settings.
    api.getDeskInbox.mockResolvedValueOnce({ ...inbox, settings: { ...settings, saved: false, timezone: Intl.DateTimeFormat().resolvedOptions().timeZone } })
    api.saveDeskSettings.mockResolvedValue({ settings })
    open(<OwnerDesk />)
    fireEvent.click(await screen.findByLabelText('I am away now'))
    fireEvent.click(screen.getByLabelText('Sat'))
    fireEvent.click(screen.getByRole('button', { name: 'Save settings' }))

    expect(await screen.findByText('Saved.')).toBeInTheDocument()
    await waitFor(() => expect(api.getDeskInbox).toHaveBeenCalledTimes(2))
    expect(screen.getByText('Saved.')).toBeInTheDocument()
    expect(api.saveDeskSettings).toHaveBeenCalledWith({
      enabled: true, away_now: true, email_urgent: false, work_days: [1, 2, 3, 4, 5, 6], work_start: '09:00', work_end: '18:00', timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
    })
  })
})
