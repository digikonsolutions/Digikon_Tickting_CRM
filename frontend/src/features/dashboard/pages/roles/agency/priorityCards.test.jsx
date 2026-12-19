import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getDailySummary: vi.fn(), agencyContractDocumentUrl: () => '/contract.pdf' }))
vi.mock('../../../../../auth/authService', () => ({ authService: api }))

const { NeedsActionCard, PlanUsageCard } = await import('./PriorityCards')

const summary = {
  headline: 'unused here',
  sections: [
    { key: 'support_reply', severity: 'warning', waiting_on_you: true, title: 'Support tickets waiting for your reply', count: 1, items: [{ ref: 'DG-1', title: 'Forms are not sending', detail: 'Waiting 2 days', link: '/agency/support/DG-1' }] },
    { key: 'overdue', severity: 'danger', waiting_on_you: false, title: 'Tickets past their due date', count: 6, items: [{ ref: null, title: 'Late one', detail: 'Due 27 Nov', link: '/agency/projects/3' }] },
  ],
}
const alerts = [
  { type: 'due_soon_projects', severity: 'warning', label: '1 project due this week', action: { to: '/agency/projects', label: 'View' } },
  { type: 'overdue_projects', severity: 'danger', label: '2 projects are overdue', action: { to: '/agency/projects?health=overdue', label: 'Review' } },
]

beforeEach(() => {
  api.getDailySummary.mockReset()
  api.getDailySummary.mockResolvedValue(summary)
})

describe('needs action card', () => {
  it('lists alerts urgent first, then the tickets waiting on the owner, then what to watch', async () => {
    render(<MemoryRouter><NeedsActionCard items={alerts} onRequest={() => {}} /></MemoryRouter>)

    expect(await screen.findByText('2 alerts (1 urgent) · 1 waiting on you')).toBeInTheDocument()
    const rows = within(screen.getByRole('list', { name: 'Items that need attention' })).getAllByRole('listitem')
    expect(rows[0]).toHaveTextContent('2 projects are overdue')
    expect(rows[0]).toHaveTextContent('Urgent')
    expect(within(screen.getByRole('list', { name: 'Tickets waiting on you' })).getByRole('link', { name: 'Forms are not sending' })).toHaveAttribute('href', '/agency/support/DG-1')
    expect(screen.getByText('Tickets past their due date').closest('details')).not.toHaveAttribute('open')
  })

  it('says nothing needs action when everything is clear', async () => {
    api.getDailySummary.mockResolvedValue({ headline: '', sections: [] })
    render(<MemoryRouter><NeedsActionCard items={[]} onRequest={() => {}} /></MemoryRouter>)

    expect(await screen.findByText('No items need action.')).toBeInTheDocument()
    expect(screen.queryByRole('list')).not.toBeInTheDocument()
  })

  it('keeps the alerts and offers another try when the ticket list cannot load', async () => {
    const user = userEvent.setup()
    api.getDailySummary.mockRejectedValueOnce(new Error('Down'))
    render(<MemoryRouter><NeedsActionCard items={alerts} onRequest={() => {}} /></MemoryRouter>)

    await user.click(await screen.findByRole('button', { name: 'Try again' }))
    expect(await screen.findByRole('link', { name: 'Forms are not sending' })).toBeInTheDocument()
    expect(screen.getByText('2 projects are overdue')).toBeInTheDocument()
  })
})

describe('plan and usage card', () => {
  const dashboard = {
    contract: { plan_name: 'Growth', status: 'active', days_remaining: 12, renews_on: '2027-01-01', document_available: true },
    limits: { hours: { allowed: 160, used: 120, remaining: 40, period_start: '2026-12-01', period_end: '2026-12-31' } },
    seats: { seats: 3, used: 2 },
  }

  it('shows the plan, hours, seats and a coloured renewal inside the last 30 days', async () => {
    const onRequest = vi.fn()
    const user = userEvent.setup()
    render(<MemoryRouter><PlanUsageCard dashboard={dashboard} onRequest={onRequest} /></MemoryRouter>)

    expect(screen.getByText('Growth')).toBeInTheDocument()
    expect(screen.getByText('120 h / 160 h')).toBeInTheDocument()
    expect(screen.getByText('2 / 3')).toBeInTheDocument()
    expect(screen.getByText(/12 days left/)).toHaveClass('is-warning')

    await user.click(screen.getByRole('button', { name: 'Request more hours' }))
    expect(onRequest).toHaveBeenCalledWith('more_hours')
  })

  it('lets the agency pay for its renewal itself when the plan has a checkout link', () => {
    const paid = { ...dashboard, contract: { ...dashboard.contract, payment_url: 'https://whop.com/checkout/plan_PcMMVNaRrteqG' } }
    render(<MemoryRouter><PlanUsageCard dashboard={paid} onRequest={() => {}} /></MemoryRouter>)

    const pay = screen.getByRole('link', { name: /Pay to renew/ })
    expect(pay).toHaveAttribute('href', 'https://whop.com/checkout/plan_PcMMVNaRrteqG')
    expect(pay).toHaveAttribute('target', '_blank')
    expect(pay).toHaveAttribute('rel', 'noopener noreferrer')
    expect(screen.queryByRole('button', { name: 'Request renewal' })).not.toBeInTheDocument()
  })

  it('offers the next plan up as a checkout the owner pays for themselves', () => {
    const upgrade = { name: 'Agency AI Automation Partner', price: 1499, currency: 'USD', billing_cycle: 'monthly', employees: 2, payment_url: 'https://whop.com/checkout/plan_bQmBCjDJJgT7P' }
    const full = { ...dashboard, contract: { ...dashboard.contract, upgrade }, limits: { ...dashboard.limits, employees: { reached: true } } }
    render(<MemoryRouter><PlanUsageCard dashboard={full} onRequest={() => {}} /></MemoryRouter>)

    const link = screen.getByRole('link', { name: /Upgrade to Agency AI Automation Partner · \$1,499\/mo/ })
    expect(link).toHaveAttribute('href', upgrade.payment_url)
    expect(link).toHaveAttribute('target', '_blank')
    expect(link).toHaveClass('ui-button-primary')
    expect(screen.getByText(/includes 2 employees/)).toBeInTheDocument()
  })

  it('keeps the renewal request for a plan without a checkout link, such as a custom plan', async () => {
    const onRequest = vi.fn()
    const user = userEvent.setup()
    render(<MemoryRouter><PlanUsageCard dashboard={dashboard} onRequest={onRequest} /></MemoryRouter>)

    expect(screen.queryByRole('link', { name: /Pay to renew/ })).not.toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Request renewal' }))
    expect(onRequest).toHaveBeenCalledWith('renewal')
  })

  it('says so when there is no contract', () => {
    render(<MemoryRouter><PlanUsageCard dashboard={{ ...dashboard, contract: null, limits: { hours: { allowed: null, used: 5 } }, seats: { seats: null, used: 1 } }} onRequest={() => {}} /></MemoryRouter>)

    expect(screen.getByText('No contract on file')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Request renewal' })).not.toBeInTheDocument()
  })
})
