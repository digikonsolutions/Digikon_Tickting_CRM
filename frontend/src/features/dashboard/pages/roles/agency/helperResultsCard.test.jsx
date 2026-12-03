import { render, screen } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getHelperReport: vi.fn() }))
vi.mock('../../../../../auth/authService', () => ({ authService: api }))

const { HelperResultsCard } = await import('./HelperResultsCard')

beforeEach(() => api.getHelperReport.mockReset())

describe('helper results card', () => {
  it('says how the suggestions and drafts did, in counts', async () => {
    api.getHelperReport.mockResolvedValue({
      days: 30, has_data: true,
      projects: { decided: 8, accepted: 6, rate: 75 },
      drafts: { used: 4, unchanged: 1, changed: { title: 0, description: 3, priority: 0, hours: 2, checklist: 1 } },
      uses: [{ label: 'Ticket drafts', ok: 4, failed: 1 }],
      saved: { minutes: 90, parts: [{ label: 'ticket drafts used', count: 4, each: 6 }, { label: 'replies suggested', count: 33, each: 2 }] },
    })
    render(<HelperResultsCard />)

    expect(await screen.findByText('About 1 h 30 min saved')).toBeInTheDocument()
    expect(screen.getByText('33 replies suggested × 2 min')).toBeInTheDocument()
    expect(screen.getByText('An estimate from fixed averages, not a measurement.')).toBeInTheDocument()

    expect(await screen.findByText('The first suggested project was taken 6 of 8 times (75%).')).toBeInTheDocument()
    expect(screen.getByText(/4 drafted tickets used, 1 without changes\. Most edited: description, hours\./)).toBeInTheDocument()
    expect(screen.getByText('Ticket drafts: 4 worked, 1 could not be answered.')).toBeInTheDocument()
  })

  it('stays hidden when there is nothing to report', async () => {
    api.getHelperReport.mockResolvedValue({ days: 30, has_data: false, projects: { decided: 0, accepted: 0, rate: null }, drafts: { used: 0, unchanged: 0, changed: {} }, uses: [] })
    const { container } = render(<HelperResultsCard />)
    await vi.waitFor(() => expect(api.getHelperReport).toHaveBeenCalled())
    expect(container).toBeEmptyDOMElement()
  })

  it('is left out when there is no report', async () => {
    api.getHelperReport.mockResolvedValue(null)
    const { container } = render(<HelperResultsCard />)
    await vi.waitFor(() => expect(api.getHelperReport).toHaveBeenCalled())
    expect(container).toBeEmptyDOMElement()
  })
})
