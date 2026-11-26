import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { authService } from '../../../auth/authService'
import { AssignTicketModal } from './AssignTicketModal'

vi.mock('../../../auth/authService', () => ({ authService: { listAgencyProjects: vi.fn(), assignTicket: vi.fn() } }))

const project = (id, title, employee, extra = {}) => ({ id, title, employee: { name: employee }, status: 'scheduled', assignment_status: 'active', ...extra })

describe('AssignTicketModal', () => {
  beforeEach(() => vi.resetAllMocks())

  it('offers only the other open projects, by employee, and moves the ticket to the chosen one', async () => {
    authService.listAgencyProjects.mockResolvedValue({ projects: [project(1, 'Current', 'Alice'), project(2, 'Site build', 'Bob'), project(3, 'Old', 'Cara', { status: 'completed' }), project(4, 'Ended', 'Dan', { assignment_status: 'ended' })] })
    authService.assignTicket.mockResolvedValue({ ticket: { id: 9 } })
    const onAssigned = vi.fn()
    render(<AssignTicketModal ticket={{ id: 9, key: 'DG-9' }} currentProjectId={1} onClose={() => {}} onAssigned={onAssigned} />)

    const select = await screen.findByLabelText(/employee and project/i)
    await waitFor(() => expect(select).not.toBeDisabled())
    expect(screen.getByRole('option', { name: 'Bob · Site build' })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: /Alice|Cara|Dan/ })).toBeNull()

    await userEvent.selectOptions(select, '2')
    await userEvent.click(screen.getByRole('button', { name: /give ticket/i }))
    await waitFor(() => expect(authService.assignTicket).toHaveBeenCalledWith(9, 2))
    expect(onAssigned).toHaveBeenCalledWith('Bob')
  })

  it('explains when no other employee has an open project', async () => {
    authService.listAgencyProjects.mockResolvedValue({ projects: [project(1, 'Current', 'Alice')] })
    render(<AssignTicketModal ticket={{ id: 9, key: 'DG-9' }} currentProjectId={1} onClose={() => {}} onAssigned={() => {}} />)

    expect(await screen.findByText(/no other employee has an open project/i)).toBeInTheDocument()
  })
})
