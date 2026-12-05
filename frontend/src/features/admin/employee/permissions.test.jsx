import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = { setStaffCapabilities: vi.fn() }
vi.mock('../../../auth/authService', () => ({ authService: api }))

const { PermissionsPanel } = await import('./PermissionsPanel')

const employee = { id: 7, staff_capabilities: ['builder'], employee_dispatch: false }

describe('PermissionsPanel', () => {
  beforeEach(() => api.setStaffCapabilities.mockReset())

  it('shows what is held and saves a change', async () => {
    const user = userEvent.setup()
    const onSaved = vi.fn()
    api.setStaffCapabilities.mockResolvedValue({ person: { id: 7, capabilities: ['builder', 'qa'] } })
    render(<PermissionsPanel employee={employee} onSaved={onSaved} />)

    expect(screen.getByRole('checkbox', { name: 'Builder' })).toBeChecked()
    expect(screen.getByRole('button', { name: 'Save permissions' })).toBeDisabled()
    await user.click(screen.getByRole('checkbox', { name: 'QA' }))
    await user.click(screen.getByRole('button', { name: 'Save permissions' }))

    expect(api.setStaffCapabilities).toHaveBeenCalledWith(7, ['builder', 'qa'])
    expect(onSaved).toHaveBeenCalledWith(['builder', 'qa'])
  })

  it('lists the agencies they manage and the departments they lead, with links', () => {
    const work = { managed_agencies: [{ id: 3, name: 'Alpha' }], team_spaces: [{ id: 5, name: 'Design', is_lead: true, archived: false }, { id: 6, name: 'Web', is_lead: false, archived: false }] }
    render(<MemoryRouter><PermissionsPanel employee={{ ...employee, work }} onSaved={() => {}} /></MemoryRouter>)

    const roles = screen.getByRole('region', { name: 'What they look after' })
    expect(within(roles).getByRole('link', { name: 'Alpha' })).toHaveAttribute('href', '/admin/agencies/3')
    expect(within(roles).getByRole('link', { name: 'Design' })).toHaveAttribute('href', '/team/spaces/5')
    expect(within(roles).queryByRole('link', { name: 'Web' })).not.toBeInTheDocument()
    expect(within(roles).getByText(/the Agency manager permission is off/)).toBeInTheDocument()
  })

  it('says that triage does nothing while employee dispatch is off', async () => {
    const user = userEvent.setup()
    render(<PermissionsPanel employee={employee} onSaved={() => {}} />)
    await user.click(screen.getByRole('checkbox', { name: 'Triage' }))
    expect(screen.getByText(/only when employee dispatch is switched on/)).toBeInTheDocument()
  })
})
