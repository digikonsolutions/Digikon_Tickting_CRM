import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getDailySummary: vi.fn() }))
vi.mock('../../../../../auth/authService', () => ({ authService: api }))

const { TodayCard } = await import('./TodayCard')

const summary = {
  total: 7,
  headline: '1 item is waiting on you, 6 more to keep an eye on.',
  sections: [
    { key: 'support_reply', severity: 'warning', waiting_on_you: true, title: 'Support tickets waiting for your reply', count: 1, items: [{ ref: 'DG-1', title: 'Forms are not sending', detail: 'Waiting 2 days', link: '/agency/support/DG-1' }] },
    { key: 'overdue', severity: 'danger', waiting_on_you: false, title: 'Tickets past their due date', count: 6, items: [{ ref: null, title: 'Late one', detail: 'Due 27 Nov', link: '/agency/projects/3' }] },
  ],
}
const open = () => render(<MemoryRouter><TodayCard /></MemoryRouter>)

beforeEach(() => {
  api.getDailySummary.mockReset()
  api.getDailySummary.mockResolvedValue(summary)
})

describe('today card', () => {
  it('shows the headline, opens what waits on the reader and links each ticket', async () => {
    open()

    expect(await screen.findByText('1 item is waiting on you, 6 more to keep an eye on.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'DG-1: Forms are not sending' })).toHaveAttribute('href', '/agency/support/DG-1')
    expect(screen.getByText('Support tickets waiting for your reply').closest('details')).toHaveAttribute('open')
    expect(screen.getByText('Tickets past their due date').closest('details')).not.toHaveAttribute('open')
    expect(screen.getByText('And 5 more.')).toBeInTheDocument()
  })

  it('starts with what waits on the reader, each one tap from its page, and never lists the rest there', async () => {
    open()

    const brief = await screen.findByRole('list', { name: 'Start here' })
    expect(brief).toHaveTextContent('Forms are not sending')
    expect(brief).toHaveTextContent('Support tickets waiting for your reply')
    expect(screen.getByRole('link', { name: 'Open DG-1: Forms are not sending' })).toHaveAttribute('href', '/agency/support/DG-1')
    expect(brief).not.toHaveTextContent('Late one')
  })

  it('says all clear with no lists', async () => {
    api.getDailySummary.mockResolvedValue({ total: 0, headline: 'All clear: nothing needs you right now.', sections: [] })
    open()

    expect(await screen.findByText('All clear: nothing needs you right now.')).toBeInTheDocument()
    expect(screen.queryByRole('list')).not.toBeInTheDocument()
  })

  it('offers another try when it cannot load', async () => {
    const user = userEvent.setup()
    api.getDailySummary.mockRejectedValueOnce(new Error('Down'))
    open()

    await user.click(await screen.findByRole('button', { name: 'Try again' }))
    expect(await screen.findByText('1 item is waiting on you, 6 more to keep an eye on.')).toBeInTheDocument()
  })
})
