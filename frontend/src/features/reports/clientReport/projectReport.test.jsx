import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { authService } from '../../../auth/authService'
import { ProjectReportPage } from './ProjectReportPage'
import { SharedReportPage } from './SharedReportPage'

const who = { current: { role: 'agency_owner' } }
vi.mock('../../../auth/useAuth', () => ({ useAuth: () => ({ user: who.current }) }))
vi.mock('../../../components/ui/useToast', () => ({ useToast: () => ({ showToast: vi.fn() }) }))
vi.mock('../../../auth/authService', () => ({
  authService: { getProjectReport: vi.fn(), summarizeProjectReport: vi.fn(), shareProjectReport: vi.fn(), revokeClientReportShare: vi.fn(), getSharedClientReport: vi.fn() },
  getErrorMessage: (error) => error?.message ?? 'Something went wrong',
}))

const report = (summary = null) => ({
  kind: 'project',
  agency: { name: 'Northwind Studio', tagline: null, logo_url: null, color: '#0055AA', email: null },
  project: { id: 7, title: 'Website rebuild', status: 'in_progress', client: 'Cara Client', services: ['Web design'], start_date: '2026-12-01', due_date: '2026-12-20', completed_on: null, planned_finish: '2026-12-22', schedule: 'late' },
  numbers: { tasks_done: 1, tasks_total: 3, progress: 33, hours_logged: 1.5, hours_planned: 4, hours_estimated: 40, hours_left: 8 },
  tickets: {
    done: [{ key: 'NW-1', title: 'Home page', status: 'done', estimated_hours: 2, due_date: null, finished_on: '2026-12-10' }],
    in_progress: [{ key: 'NW-2', title: 'Contact form', status: 'in_progress', estimated_hours: 3, due_date: '2026-12-18', finished_on: null }],
    to_do: [],
  },
  hours_by_week: [{ week: '2026-12-07', hours: 1.5 }],
  facts: [{ key: 'progress', text: '1 of 3 tasks are finished (33%).' }],
  summary,
  generated_at: '2026-12-17T09:00:00Z',
  range: { from: '2026-12-01', to: '2026-12-17' },
})

const renderAt = (path, element, route) => render(<MemoryRouter initialEntries={[path]}><Routes><Route path={route} element={element} /></Routes></MemoryRouter>)

describe('Project report', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    who.current = { role: 'agency_owner' }
  })

  it('shows where the project stands and lets the owner summarise and share it', async () => {
    authService.getProjectReport.mockResolvedValue({ report: report(), ai: { available: true }, shares: [] })
    authService.summarizeProjectReport.mockResolvedValue({ report: report({ headline: 'Good progress so far.', points: [{ fact: 'progress', text: 'We finished 1 of 3 tasks.' }] }), ai: { available: true }, shares: [] })
    renderAt('/agency/projects/7/report', <ProjectReportPage />, '/agency/projects/:id/report')

    expect(await screen.findByRole('heading', { name: 'Website rebuild' })).toBeInTheDocument()
    expect(authService.getProjectReport).toHaveBeenCalledWith('7')
    expect(screen.getByText('Finish date at risk')).toBeInTheDocument()
    expect(screen.getByText('33%')).toBeInTheDocument()
    expect(screen.getByText('Home page')).toBeInTheDocument()
    expect(screen.getByText('Contact form')).toBeInTheDocument()
    expect(screen.getByText('No tasks are waiting.')).toBeInTheDocument()
    expect(screen.getByText('No links yet for this project.')).toBeInTheDocument()

    await userEvent.click(screen.getByRole('button', { name: /Summarize with AI/ }))
    expect(await screen.findByRole('heading', { name: 'Good progress so far.' })).toBeInTheDocument()
  })

  it('lets a client read and print it, without AI or sharing', async () => {
    who.current = { role: 'agency_client' }
    authService.getProjectReport.mockResolvedValue({ report: report(), ai: { available: false }, shares: [] })
    renderAt('/agency/projects/7/report', <ProjectReportPage />, '/agency/projects/:id/report')

    expect(await screen.findByRole('heading', { name: 'Website rebuild' })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: /Download/ }))
    expect(screen.getByRole('menuitem', { name: /PDF report/ })).toBeInTheDocument()
    expect(screen.queryByRole('menuitem', { name: /Share link/ })).not.toBeInTheDocument()
    expect(screen.queryByRole('button', { name: /Summarize with AI/ })).not.toBeInTheDocument()
    expect(screen.queryByText('Share with your client')).not.toBeInTheDocument()
  })

  it('opens a shared project report from its link', async () => {
    authService.getSharedClientReport.mockResolvedValue({ report: report() })
    renderAt('/report/tok', <SharedReportPage />, '/report/:token')
    expect(await screen.findByRole('heading', { name: 'Website rebuild' })).toBeInTheDocument()
  })
})
