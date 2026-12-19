import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { authService } from '../../../auth/authService'
import { ClientReportsPage } from './ClientReportsPage'
import { SharedReportPage } from './SharedReportPage'

const user = { current: { role: 'agency_owner' } }
vi.mock('../../../auth/useAuth', () => ({ useAuth: () => ({ user: user.current }) }))
vi.mock('../../../components/ui/useToast', () => ({ useToast: () => ({ showToast: vi.fn() }) }))
vi.mock('../../../auth/authService', () => ({
  authService: {
    getClientReportOptions: vi.fn(), getClientReport: vi.fn(), summarizeClientReport: vi.fn(),
    shareClientReport: vi.fn(), revokeClientReportShare: vi.fn(), getSharedClientReport: vi.fn(),
  },
  getErrorMessage: (error) => error?.message ?? 'Something went wrong',
}))

const report = (summary = null) => ({
  month: '2026-11', label: 'November 2026', range: { from: '2026-11-01', to: '2026-11-30' }, partial: false, previous_label: 'October 2026',
  agency: { name: 'Northwind Studio', tagline: null, logo_url: null, color: '#0055AA', email: 'hello@northwind.test' },
  client: { id: 5, name: 'Cara Client' },
  numbers: [
    { key: 'tickets_done', label: 'Tasks completed', unit: 'count', current: 12, previous: 8 },
    { key: 'hours_logged', label: 'Hours worked', unit: 'h', current: 40.5, previous: null },
  ],
  finished: { total: 1, items: [{ key: 'NW-4', title: 'Home page', project: 'Website', finished_on: '2026-11-20' }] },
  projects_completed: [],
  hours_by_project: [{ project: 'Website', hours: 40.5 }],
  next: [{ id: 9, title: 'Shop', status: 'in_progress', due_date: '2026-12-20', tasks_done: 2, tasks_total: 5 }],
  facts: [{ key: 'tasks', text: 'Tasks completed in November 2026: 12, compared with 8 in October 2026.' }],
  summary,
  generated_at: '2026-12-01T09:00:00Z',
})

const renderPage = () => render(<MemoryRouter><ClientReportsPage /></MemoryRouter>)

describe('Client reports', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    user.current = { role: 'agency_owner' }
    authService.getClientReportOptions.mockResolvedValue({ clients: [{ id: 5, name: 'Cara Client', active: true }], months: [{ value: '2026-11', label: 'November 2026' }] })
  })

  it('shows the client’s month under the agency brand with numbers, work done and what comes next', async () => {
    authService.getClientReport.mockResolvedValue({ report: report(), ai: { available: true }, shares: [] })
    renderPage()

    expect(await screen.findByRole('heading', { name: 'November 2026' })).toBeInTheDocument()
    expect(authService.getClientReport).toHaveBeenCalledWith('5', '2026-11')
    expect(screen.getByText('Northwind Studio')).toBeInTheDocument()
    expect(screen.getByText('Prepared for Cara Client', { exact: false })).toBeInTheDocument()
    expect(screen.getByText('8 in October 2026')).toBeInTheDocument()
    expect(screen.getByText('No figure for October 2026')).toBeInTheDocument()
    expect(screen.getByText('Home page')).toBeInTheDocument()
    expect(screen.getByText('2 of 5 tasks done')).toBeInTheDocument()
    expect(screen.getByText('No links yet for this month.')).toBeInTheDocument()
  })

  it('lets the owner add an AI summary and create a share link', async () => {
    authService.getClientReport.mockResolvedValue({ report: report(), ai: { available: true }, shares: [] })
    authService.summarizeClientReport.mockResolvedValue({ report: report({ headline: 'A strong month for your website.', points: [{ fact: 'tasks', text: 'We completed 12 tasks for you.' }] }), ai: { available: true }, shares: [] })
    authService.shareClientReport.mockResolvedValue({ share: { id: 1, url: 'http://app.test/report/abc', live: true, views: 0, created_at: new Date().toISOString(), expires_at: '2027-03-01T00:00:00Z', revoked_at: null, last_viewed_at: null } })
    renderPage()

    await userEvent.click(await screen.findByRole('button', { name: /Summarize with AI/ }))
    expect(await screen.findByRole('heading', { name: 'A strong month for your website.' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Summarize with AI/ })).not.toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: /Create link/ }))
    expect(await screen.findByDisplayValue('http://app.test/report/abc')).toBeInTheDocument()
    expect(screen.getByText('Not opened yet', { exact: false })).toBeInTheDocument()
  })

  it('shows a client only their own month, with no picker, AI or sharing', async () => {
    user.current = { role: 'agency_client' }
    authService.getClientReport.mockResolvedValue({ report: report(), ai: { available: false }, shares: [] })
    renderPage()

    expect(await screen.findByRole('heading', { name: 'Monthly report' })).toBeInTheDocument()
    expect(await screen.findByRole('heading', { name: 'November 2026' })).toBeInTheDocument()
    expect(screen.queryByLabelText('Client')).not.toBeInTheDocument()
    expect(screen.queryByText('Share with your client')).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Summarize with AI/ })).not.toBeInTheDocument()
  })

  it('opens a shared link without signing in, and explains a stopped one', async () => {
    authService.getSharedClientReport.mockResolvedValueOnce({ report: report() })
    const { unmount } = render(<MemoryRouter initialEntries={['/report/tok']}><Routes><Route path="/report/:token" element={<SharedReportPage />} /></Routes></MemoryRouter>)
    expect(await screen.findByRole('heading', { name: 'November 2026' })).toBeInTheDocument()
    expect(authService.getSharedClientReport).toHaveBeenCalledWith('tok')
    unmount()

    authService.getSharedClientReport.mockRejectedValueOnce(Object.assign(new Error('Not found'), { status: 404 }))
    render(<MemoryRouter initialEntries={['/report/old']}><Routes><Route path="/report/:token" element={<SharedReportPage />} /></Routes></MemoryRouter>)
    expect(await screen.findByRole('alert')).toHaveTextContent('This report link is no longer available.')
  })
})
