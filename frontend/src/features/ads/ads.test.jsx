import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { accountBody } from './ads'

const account = {
  id: 1, platform: 'meta', platform_label: 'Meta ads', name: 'Acme store', account_ref: '123', access_status: 'waiting', access_label: 'Invitation needed', monthly_budget: 400, currency: 'USD',
  reports: [{ id: 9, month: '2027-02', spend: 450, impressions: 20000, clicks: 400, leads: 30, conversions: null, cost_per_lead: 15, cost_per_click: 1.13, click_rate: 2, summary: 'A good month.', next_steps: null, published: true }],
}
const api = {
  getAgencyAds: vi.fn(async () => ({ invite_email: 'ads@example.test', accounts: [account] })),
  setAgencyAdAccess: vi.fn(async () => ({})),
  createAgencyAdAccount: vi.fn(async () => ({})),
}
vi.mock('../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))
vi.mock('../../components/ui', async (original) => ({ ...(await original()), useToast: () => ({ showToast: () => {} }) }))

const { AgencyAdsPage } = await import('./AgencyAdsPage')

describe('ad results', () => {
  beforeEach(() => vi.clearAllMocks())

  it('shows the owner how to invite, the results, and no password field', async () => {
    const user = userEvent.setup()
    const { container } = render(<AgencyAdsPage />)
    expect(await screen.findByText(/invite ads@example.test/)).toBeInTheDocument()
    expect(screen.getByText('February 2027')).toBeInTheDocument()
    expect(screen.getByText('USD 450 of USD 400 (over budget)')).toBeInTheDocument()
    expect(container.querySelector('input[type="password"]')).toBeNull()
    await user.click(screen.getByRole('button', { name: 'I sent the invitation' }))
    await waitFor(() => expect(api.setAgencyAdAccess).toHaveBeenCalledWith(1, 'invited'))
  })

  it('sends numbers as numbers and leaves empty ones out', () => {
    expect(accountBody({ platform: 'google', name: ' Search ', account_ref: '', monthly_budget: '250', currency: '' }))
      .toEqual({ platform: 'google', name: 'Search', account_ref: null, monthly_budget: 250, currency: 'USD' })
  })
})
