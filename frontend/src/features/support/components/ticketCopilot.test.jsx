import { fireEvent, render, screen } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ askTicketCopilot: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { TicketCopilot } = await import('./TicketCopilot')

beforeEach(() => api.askTicketCopilot.mockReset())

describe('the support copilot', () => {
  it('summarises on a press and shows the text without sending anything', async () => {
    api.askTicketCopilot.mockResolvedValue({ text: 'The customer says the form sends no emails since Monday.', message: null, reused: false })
    render(<TicketCopilot ticketRef="DG-7" />)
    fireEvent.click(screen.getByRole('button', { name: 'Summarise' }))

    expect(await screen.findByText('The customer says the form sends no emails since Monday.')).toBeInTheDocument()
    expect(screen.getByText('Summary')).toBeInTheDocument()
    expect(api.askTicketCopilot).toHaveBeenCalledWith('DG-7', 'summary')
    expect(screen.getByRole('button', { name: /Copy summary/ })).toBeInTheDocument()
  })

  it('offers a draft reply with a reminder to read it first, and says when an answer was saved', async () => {
    api.askTicketCopilot.mockResolvedValue({ text: 'Hello, which page is it on?', message: null, reused: true })
    render(<TicketCopilot ticketRef="DG-7" />)
    fireEvent.click(screen.getByRole('button', { name: 'Suggest a reply' }))

    expect(await screen.findByText('Hello, which page is it on?')).toBeInTheDocument()
    expect(screen.getByText('Draft reply')).toBeInTheDocument()
    expect(screen.getByText('Read it and change it before you post it. It is not sent for you.')).toBeInTheDocument()
    expect(screen.getByText(/saved answer, nothing used/)).toBeInTheDocument()
    expect(api.askTicketCopilot).toHaveBeenCalledWith('DG-7', 'reply')
  })

  it('shows why when nothing could be made', async () => {
    api.askTicketCopilot.mockResolvedValue({ text: null, message: 'There is no message from the customer to answer yet.', reused: false })
    render(<TicketCopilot ticketRef="DG-7" />)
    fireEvent.click(screen.getByRole('button', { name: 'Suggest a reply' }))

    expect(await screen.findByText('There is no message from the customer to answer yet.')).toBeInTheDocument()
    expect(screen.queryByText('Draft reply')).not.toBeInTheDocument()
  })
})
