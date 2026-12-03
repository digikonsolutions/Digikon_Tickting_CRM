import { fireEvent, render, screen } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ ticketsFromEmail: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { EmailToTickets } = await import('./EmailToTickets')

const EMAIL = '1. The booking form stopped sending emails\n2. Change the footer hours'

const status = { available: true, email: true, usage: { limit: 50, used: 2, left: 48, paused: false } }

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset())
})

const open = async (onUse = vi.fn()) => {
  render(<EmailToTickets status={status} onUse={onUse} />)
  fireEvent.click(await screen.findByText("Paste a client's email"))
  fireEvent.change(await screen.findByLabelText('Email or message'), { target: { value: EMAIL } })
  return onUse
}

describe('paste an email, get the work', () => {
  it('turns an email into drafts and fills only the title and description of the one chosen', async () => {
    api.ticketsFromEmail.mockResolvedValue({
      tickets: [{ title: 'Fix booking emails', description: 'The booking form sends no emails.' }, { title: 'Change footer hours', description: 'Update the opening hours.' }],
      message: null, reused: false, usage: { limit: 50, used: 3, left: 47, paused: false },
    })
    const onUse = await open()
    fireEvent.click(screen.getByRole('button', { name: 'Turn it into tickets' }))

    expect(await screen.findByRole('list', { name: 'Tickets found in the email' })).toBeInTheDocument()
    expect(screen.getByText('AI help today: 3 used, 47 left.')).toBeInTheDocument()
    fireEvent.click(screen.getByRole('button', { name: 'Use: Change footer hours' }))

    expect(api.ticketsFromEmail).toHaveBeenCalledWith(EMAIL)
    expect(onUse).toHaveBeenCalledWith({ title: 'Change footer hours', description: 'Update the opening hours.' })
  })

  it('says so when there is nothing to do in the email, and when an answer was saved', async () => {
    api.ticketsFromEmail.mockResolvedValueOnce({ tickets: [], message: 'I did not find any work to do in this email.', reused: false })
    await open()
    fireEvent.click(screen.getByRole('button', { name: 'Turn it into tickets' }))
    expect(await screen.findByText('I did not find any work to do in this email.')).toBeInTheDocument()

    api.ticketsFromEmail.mockResolvedValueOnce({ tickets: [{ title: 'Fix it', description: 'x' }], message: null, reused: true })
    fireEvent.click(screen.getByRole('button', { name: 'Turn it into tickets' }))
    expect(await screen.findByText('Saved answer from before: nothing was used.')).toBeInTheDocument()
  })

  it('lists what the email asked for that no ticket covers, so nothing is forgotten', async () => {
    api.ticketsFromEmail.mockResolvedValue({ tickets: [{ title: 'Fix it', description: 'x' }], left_out: ['add a thank-you page', 'test everything'], message: null, reused: false })
    await open()
    fireEvent.click(screen.getByRole('button', { name: 'Turn it into tickets' }))

    const list = await screen.findByRole('list', { name: 'Left out of the tickets' })
    expect(list).toHaveTextContent('add a thank-you page')
    expect(list).toHaveTextContent('test everything')
    expect(screen.getByText('Not turned into tickets:')).toBeInTheDocument()
  })

  it('is not drawn unless the server offers it', async () => {
    const { container } = render(<EmailToTickets status={{ available: true, email: false }} onUse={() => {}} />)

    expect(container).toBeEmptyDOMElement()
  })

  it('keeps the button off until there is something to read', async () => {
    render(<EmailToTickets status={status} onUse={() => {}} />)
    fireEvent.click(await screen.findByText("Paste a client's email"))

    expect(screen.getByRole('button', { name: 'Turn it into tickets' })).toBeDisabled()
  })
})
