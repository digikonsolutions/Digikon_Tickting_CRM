import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'

const form = {
  types: [{ key: 'technical_support', label: 'Technical support', example: 'Something is wrong', fields: [] }],
  services: [{ key: 'ghl', label: 'GoHighLevel' }, { key: 'web', label: 'Web development' }],
  service_questions: { web: [
    { key: 'web_new', label: 'New website', fields: [{ key: 'platform', label: 'Platform', type: 'select', options: { wordpress: 'WordPress' } }] },
    { key: 'web_changes', label: 'Website changes or fixes', fields: [{ key: 'change', label: 'What is wrong or wanted', type: 'text', required: true }] },
  ] },
  projects: [], end_clients: [],
}
const api = {
  getSupportForm: vi.fn(async () => form),
  suggestSupportPriority: vi.fn(async () => ({ priority: 'normal', label: 'P3 Normal' })),
  scanSupportText: vi.fn(async () => ({ found: [] })),
  findSimilarSupportTickets: vi.fn(async () => ({ similar: [] })),
}
vi.mock('../../auth/authService', () => ({ authService: api }))
vi.mock('../../auth/useAuth', () => ({ useAuth: () => ({ user: { id: 1 } }) }))
vi.mock('../../components/ui', async (original) => ({ ...(await original()), useToast: () => ({ showToast: () => {} }) }))

const { AgencySupportNewPage } = await import('./pages/AgencySupportNewPage')

describe('new support ticket', () => {
  it('asks the questions of a web service only once it is chosen', async () => {
    const user = userEvent.setup()
    render(<MemoryRouter><AgencySupportNewPage /></MemoryRouter>)
    await user.click(await screen.findByRole('radio', { name: /Technical support/ }))
    expect(screen.queryByLabelText('What do you need exactly?')).not.toBeInTheDocument()

    await user.selectOptions(screen.getByLabelText('Service'), 'web')
    await user.selectOptions(screen.getByLabelText('What do you need exactly?'), 'web_changes')
    expect(screen.getByLabelText('What is wrong or wanted')).not.toBeRequired()

    await user.selectOptions(screen.getByLabelText('Service'), 'ghl')
    expect(screen.queryByLabelText('What is wrong or wanted')).not.toBeInTheDocument()
  })
})
