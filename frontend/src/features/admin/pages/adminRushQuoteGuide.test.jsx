import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../../components/ui'

const api = vi.hoisted(() => ({
  listAdminRushRequests: vi.fn(),
  listAdminAgencies: vi.fn(),
  listAdminCharges: vi.fn(),
  quoteRushRequest: vi.fn(),
  rejectRushRequest: vi.fn(),
  listAvailableEmployeesAsAdmin: vi.fn(),
}))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { AdminRushRequestsPage } = await import('./AdminRushRequestsPage')

const request = (guide) => ({
  id: 4, type: 'priority_insert', status: 'pending', title: 'Fix the checkout now', description: 'Orders are failing.', reason: 'Losing sales', estimated_hours: 5, needed_by: '2026-12-05',
  agency: { id: 1, name: 'Northwind' }, requested_by: { id: 9, name: 'Olive', role: 'agency_owner' }, employee: null, proposed_employee: null, quote_guide: guide,
})

const open = async (guide) => {
  api.listAdminRushRequests.mockResolvedValue({ rush_requests: [request(guide)], pagination: { current_page: 1, last_page: 1, total: 1 } })
  render(<MemoryRouter><ToastProvider><AdminRushRequestsPage /></ToastProvider></MemoryRouter>)
  fireEvent.click(await screen.findByRole('button', { name: 'Quote' }))
}

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset())
  api.listAdminAgencies.mockResolvedValue({ agencies: [] })
})

describe('the pricing guide in the quote form', () => {
  it('shows what past quotes of this kind came to and fills the middle on request, leaving the price to the admin', async () => {
    await open({
      samples: 6, enough: true, currency: 'USD', accepted_share: 83, note: 'A guide.',
      per_hour: { low: '40.00 USD', middle: '50.00 USD', high: '60.00 USD' },
      for_request: { low: '200.00 USD', middle: '250.00 USD', high: '300.00 USD', middle_minor: 25000 },
    })

    const note = await screen.findByRole('note', { name: 'Pricing guide' })
    expect(note).toHaveTextContent('Past quotes of this kind: 40.00 USD to 60.00 USD an hour.')
    expect(note).toHaveTextContent('about 200.00 USD to 300.00 USD')
    expect(note).toHaveTextContent('83% of such quotes were accepted.')
    expect(note).toHaveTextContent('A guide only. You set the price.')
    expect(screen.getByLabelText(/^Price/)).toHaveValue('')
    fireEvent.click(screen.getByRole('button', { name: 'Use the middle (250.00 USD)' }))
    expect(screen.getByLabelText(/^Price/)).toHaveValue('250.00')
  })

  it('says there are not enough past quotes instead of guessing', async () => {
    await open({ samples: 1, enough: false, currency: 'USD', per_hour: null, for_request: null, accepted_share: null, note: 'Not enough past quotes of this kind yet for a guide (at least 3 are needed).' })

    expect(await screen.findByText(/Not enough past quotes of this kind yet/)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Use the middle/ })).not.toBeInTheDocument()
  })
})
