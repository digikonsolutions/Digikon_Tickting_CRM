import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({
  listPerformance: vi.fn(), getPerformance: vi.fn(), draftPerformanceReview: vi.fn(), savePerformanceReview: vi.fn(), publishPerformanceReview: vi.fn(), decideBonus: vi.fn(),
}))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { AdminPerformancePage, AdminPerformanceDetailPage } = await import('./AdminPerformancePage')

const list = {
  period: '2026-11',
  employees: [
    { id: 3, name: 'Ann Able', score: 84, confidence: 'medium', points: 21, note: null, review: 'draft', bonus: { label: 'review', decision: 'pending' } },
    { id: 4, name: 'Zed Quiet', score: null, confidence: 'none', points: 0, note: 'Not enough data to give a score this month.', review: null, bonus: null },
  ],
  summary: { scored: 1, not_scored: 1, average: 84, lowest: 84, highest: 84, by_confidence: { high: 0, medium: 1, low: 0, none: 1 } },
  ai_available: true,
}

const detail = (changes = {}) => ({
  employee: { id: 3, name: 'Ann Able' },
  card: { period: '2026-11', score: 84, confidence: 'medium', points: 21, note: null, parts: [
    { key: 'reliability', label: 'Reliability', score: 85, points: 10, detail: '10 days attended, 3 late, 0 absent.' },
    { key: 'delivery', label: 'On-time delivery', score: null, points: 1, detail: '1 of 1 tickets due this month were finished by their date.' },
  ] },
  trend: [{ period: '2026-08', score: null }, { period: '2026-09', score: 80 }, { period: '2026-10', score: 82 }],
  bonus: { label: 'review', reasons: ['Scores of the last 2 months: 84, 82.'], tier: null, suggested_amount_minor: null, currency: null, decision: 'pending', note: null, policy_version: 'v1' },
  review: null,
  ai_available: true,
  ...changes,
})

beforeEach(() => Object.values(api).forEach((fn) => fn.mockReset()))

const openList = () => render(<MemoryRouter initialEntries={['/admin/performance?period=2026-11']}><AdminPerformancePage /></MemoryRouter>)
const openDetail = () => render(<MemoryRouter initialEntries={['/admin/performance/3?period=2026-11']}><Routes><Route path="/admin/performance/:id" element={<AdminPerformanceDetailPage />} /></Routes></MemoryRouter>)

describe('performance list', () => {
  it('shows scores with confidence, review and bonus advice, and how the scores are spread', async () => {
    api.listPerformance.mockResolvedValue(list)
    openList()

    expect(await screen.findByText('84 / 100')).toBeInTheDocument()
    expect(screen.getByText('No score')).toBeInTheDocument()
    expect(screen.getByText('Medium')).toBeInTheDocument()
    expect(screen.getByText('Bonus advice: Needs a look')).toBeInTheDocument()
    expect(screen.getByText('Review draft')).toBeInTheDocument()
    expect(screen.getByText(/1 scored, 1 without enough data\. Average 84, from 84 to 84\./)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Ann Able' })).toHaveAttribute('href', '/admin/performance/3?period=2026-11')
  })

  it('says the feature is switched off instead of failing', async () => {
    api.listPerformance.mockRejectedValue(Object.assign(new Error('Not found'), { status: 404 }))
    openList()

    expect(await screen.findByText('Performance reviews are switched off')).toBeInTheDocument()
  })
})

describe('performance detail', () => {
  it('shows each part with what was counted, and says when a part was not scored', async () => {
    api.getPerformance.mockResolvedValue(detail())
    openDetail()

    const parts = await screen.findByRole('list', { name: 'Scorecard parts' })
    expect(parts).toHaveTextContent('Reliability: 85 / 100')
    expect(parts).toHaveTextContent('On-time delivery: not scored (too little data)')
    expect(screen.getByText(/Last months: 2026-08 none, 2026-09 80, 2026-10 82/)).toBeInTheDocument()
  })

  it('writes a draft, lets the reviewer change it and save, and publishes only after saving', async () => {
    api.getPerformance.mockResolvedValue(detail())
    api.draftPerformanceReview.mockResolvedValue({ message: null })
    openDetail()
    fireEvent.click(await screen.findByRole('button', { name: 'Write a draft' }))
    await waitFor(() => expect(api.draftPerformanceReview).toHaveBeenCalledWith('3', '2026-11'))

    expect(screen.queryByRole('button', { name: 'Publish to the employee' })).not.toBeInTheDocument()
    api.getPerformance.mockResolvedValue(detail({ review: { status: 'draft', ai_draft: { strengths: ['Attendance was strong.'], concerns: ['Three late days.'], suggestions: [], questions: ['What would help?'] }, edited: null } }))
    fireEvent.click(screen.getByRole('button', { name: 'Write a draft' }))
    expect(await screen.findByDisplayValue('Attendance was strong.')).toBeInTheDocument()
    expect(screen.getByText(/Questions for the conversation: What would help\?/)).toBeInTheDocument()

    api.savePerformanceReview.mockResolvedValue({})
    fireEvent.change(screen.getByLabelText('Strengths (one per line)'), { target: { value: 'Attendance was strong.\nCalm with clients.' } })
    api.getPerformance.mockResolvedValue(detail({ review: { status: 'reviewed', ai_draft: null, edited: { strengths: ['Attendance was strong.', 'Calm with clients.'], concerns: [], suggestions: [], goals: '' } } }))
    fireEvent.click(screen.getByRole('button', { name: 'Save my review' }))
    await waitFor(() => expect(api.savePerformanceReview).toHaveBeenCalledWith('3', '2026-11', { strengths: ['Attendance was strong.', 'Calm with clients.'], concerns: ['Three late days.'], suggestions: [], goals: null }))

    api.publishPerformanceReview.mockResolvedValue({})
    fireEvent.click(await screen.findByRole('button', { name: 'Publish to the employee' }))
    await waitFor(() => expect(api.publishPerformanceReview).toHaveBeenCalledWith('3', '2026-11', 4))
  })

  it('shows bonus advice with its reasons and lets a person approve or decline it', async () => {
    api.getPerformance.mockResolvedValue(detail())
    api.decideBonus.mockResolvedValue({})
    openDetail()

    expect(await screen.findByText('Needs a look')).toBeInTheDocument()
    expect(screen.getByRole('list', { name: 'Reasons' })).toHaveTextContent('Scores of the last 2 months: 84, 82.')
    fireEvent.click(screen.getByRole('button', { name: 'Decline' }))
    await waitFor(() => expect(api.decideBonus).toHaveBeenCalledWith('3', '2026-11', 'declined'))
  })

  it('offers no AI draft when it is not switched on, and a published review is read only', async () => {
    api.getPerformance.mockResolvedValue(detail({ ai_available: false, review: { status: 'published', ai_draft: null, edited: { strengths: ['Good.'], concerns: [], suggestions: [], goals: 'Be on time.' } } }))
    openDetail()

    expect(await screen.findByText('Published to the employee.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Write a draft/ })).not.toBeInTheDocument()
    expect(screen.getByLabelText('Strengths (one per line)')).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Save my review' })).not.toBeInTheDocument()
  })
})
