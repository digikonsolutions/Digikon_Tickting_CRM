import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getAgencyHealth: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api }))

const { AdminAgencyHealthPage } = await import('./AdminAgencyHealthPage')

beforeEach(() => api.getAgencyHealth.mockReset())

const open = () => render(<MemoryRouter><AdminAgencyHealthPage /></MemoryRouter>)

describe('agency health', () => {
  it('lists the agencies that need a look with their reasons, serious first', async () => {
    api.getAgencyHealth.mockResolvedValue({
      counts: { attention: 1, watch: 1 },
      agencies: [
        { id: 2, name: 'Busy Co', level: 'attention', signals: [{ key: 'overdue', severity: 'serious', text: '3 projects are overdue.' }, { key: 'critical', severity: 'serious', text: '1 critical support ticket is open.' }] },
        { id: 3, name: 'Watch Co', level: 'watch', signals: [{ key: 'overdue', severity: 'mild', text: '1 project is overdue.' }] },
      ],
    })
    open()

    expect(await screen.findByText('1 need attention, 1 to watch.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Busy Co' })).toHaveAttribute('href', '/admin/agencies/2')
    expect(screen.getByRole('list', { name: 'Reasons for Busy Co' })).toHaveTextContent('3 projects are overdue.')
    expect(screen.getByRole('list', { name: 'Reasons for Busy Co' })).toHaveTextContent('1 critical support ticket is open.')
    expect(screen.getByText('Needs attention')).toBeInTheDocument()
    expect(screen.getByText('Watch')).toBeInTheDocument()
  })

  it('says all clear when no agency needs a look', async () => {
    api.getAgencyHealth.mockResolvedValue({ counts: { attention: 0, watch: 0 }, agencies: [] })
    open()

    expect(await screen.findByText('No agency needs a look right now.')).toBeInTheDocument()
  })
})
