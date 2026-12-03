import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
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

  it('says that triage does nothing while employee dispatch is off', async () => {
    const user = userEvent.setup()
    render(<PermissionsPanel employee={employee} onSaved={() => {}} />)
    await user.click(screen.getByRole('checkbox', { name: 'Triage' }))
    expect(screen.getByText(/only when employee dispatch is switched on/)).toBeInTheDocument()
  })
})
