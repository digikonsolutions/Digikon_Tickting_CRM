import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getOnCall: vi.fn(), addOnCallShift: vi.fn(), removeOnCallShift: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { AdminOnCallPage } = await import('./AdminOnCallPage')

const view = (changes = {}) => ({
  now: [{ id: 2, name: 'Bob' }, { id: 3, name: 'Cat' }],
  shifts: [{ id: 9, user: { id: 2, name: 'Bob' }, starts_at: '2026-11-30T01:00:00Z', ends_at: '2026-11-30T09:00:00Z', note: 'Night', active: true }],
  people: [{ id: 1, name: 'Ann' }, { id: 2, name: 'Bob' }],
  fallback: 'With nobody on shift, the managers are told.',
  ...changes,
})

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset())
  api.getOnCall.mockResolvedValue(view())
})

describe('the on-call rota', () => {
  it('shows who is first and who is backup, and the shifts', async () => {
    render(<AdminOnCallPage />)

    expect(await screen.findByText('With nobody on shift, the managers are told.')).toBeInTheDocument()
    const list = screen.getByRole('list', { name: 'On call now' })
    expect(list).toHaveTextContent(/Bob\s*First/)
    expect(list).toHaveTextContent(/Cat\s*Backup/)
    expect(screen.getByRole('list', { name: 'Shifts' })).toHaveTextContent('Night')
  })

  it('says the managers will be told when nobody is on shift', async () => {
    api.getOnCall.mockResolvedValue(view({ now: [], shifts: [] }))
    render(<AdminOnCallPage />)

    expect(await screen.findByText('Nobody is on shift. The managers will be told.')).toBeInTheDocument()
    expect(screen.getByText('No shifts yet.')).toBeInTheDocument()
  })

  it('adds a shift for a chosen person and reloads', async () => {
    api.addOnCallShift.mockResolvedValue({})
    render(<AdminOnCallPage />)
    fireEvent.change(await screen.findByLabelText(/^Person/), { target: { value: '1' } })
    fireEvent.click(screen.getByRole('button', { name: 'Add shift' }))

    await waitFor(() => expect(api.addOnCallShift).toHaveBeenCalledWith(expect.objectContaining({ user_id: 1, note: null })))
    await waitFor(() => expect(api.getOnCall).toHaveBeenCalledTimes(2))
  })

  it('removes a shift and shows an error when it cannot be saved', async () => {
    api.removeOnCallShift.mockResolvedValue({})
    api.addOnCallShift.mockRejectedValue(new Error('A shift can be at most 31 days long.'))
    render(<AdminOnCallPage />)
    fireEvent.click(await screen.findByRole('button', { name: /Remove the shift of Bob/ }))
    await waitFor(() => expect(api.removeOnCallShift).toHaveBeenCalledWith(9))

    fireEvent.change(screen.getByLabelText(/^Person/), { target: { value: '1' } })
    fireEvent.click(screen.getByRole('button', { name: 'Add shift' }))
    expect(await screen.findByText('A shift can be at most 31 days long.')).toBeInTheDocument()
  })
})
