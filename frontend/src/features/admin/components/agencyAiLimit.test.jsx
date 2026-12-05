import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ setAgencyAiLimit: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { AgencyAiLimit } = await import('./AgencyAiLimit')

beforeEach(() => api.setAgencyAiLimit.mockReset())

describe('the agency AI limit', () => {
  it('saves the agency\'s own number and says what it is', async () => {
    api.setAgencyAiLimit.mockResolvedValue({ agency: { id: 5, ai_daily_limit: 120, general_limit: 50 } })
    render(<AgencyAiLimit agencyId={5} limit={null} general={50} />)

    expect(screen.getByText(/Leave empty for the standard 50 a day/)).toBeInTheDocument()
    fireEvent.change(screen.getByLabelText('AI requests per day'), { target: { value: '120' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))

    expect(await screen.findByText('Saved: 120 AI requests a day.')).toBeInTheDocument()
    expect(api.setAgencyAiLimit).toHaveBeenCalledWith(5, 120)
  })

  it('goes back to the general limit when emptied, and shows an error', async () => {
    api.setAgencyAiLimit.mockResolvedValueOnce({ agency: { id: 5, ai_daily_limit: null, general_limit: 50 } }).mockRejectedValueOnce(new Error('Too high.'))
    render(<AgencyAiLimit agencyId={5} limit={120} general={50} />)
    fireEvent.change(screen.getByLabelText('AI requests per day'), { target: { value: '' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))

    expect(await screen.findByText('Saved: the standard 50 AI requests a day.')).toBeInTheDocument()
    await waitFor(() => expect(api.setAgencyAiLimit).toHaveBeenCalledWith(5, null))
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    expect(await screen.findByText('Too high.')).toBeInTheDocument()
  })
})
