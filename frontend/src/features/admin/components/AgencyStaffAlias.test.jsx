import { fireEvent, render, screen } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ setAgencyStaffAlias: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { AgencyStaffAlias } = await import('./AgencyStaffAlias')

beforeEach(() => api.setAgencyStaffAlias.mockReset())

describe('the name shown to employees', () => {
  it('saves the alias and says what employees now see', async () => {
    api.setAgencyStaffAlias.mockResolvedValue({ agency: { id: 5, staff_alias: 'Maple Co', shown_to_staff: 'Maple Co' } })
    render(<AgencyStaffAlias agencyId={5} alias={null} shown="Client ZEPH" />)

    fireEvent.change(screen.getByLabelText('Alias'), { target: { value: ' Maple Co ' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))

    expect(await screen.findByText(/employees now see “Maple Co”/)).toBeInTheDocument()
    expect(api.setAgencyStaffAlias).toHaveBeenCalledWith(5, 'Maple Co')
  })

  it('sends null when emptied and shows an error', async () => {
    api.setAgencyStaffAlias.mockRejectedValueOnce(new Error('Too long.'))
    render(<AgencyStaffAlias agencyId={5} alias="Maple Co" shown="Maple Co" />)
    fireEvent.change(screen.getByLabelText('Alias'), { target: { value: '' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))

    expect(await screen.findByText('Too long.')).toBeInTheDocument()
    expect(api.setAgencyStaffAlias).toHaveBeenCalledWith(5, null)
  })
})
