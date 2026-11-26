import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../components/ui'
import { RoleRoute } from '../../auth/RouteGuards'
import { scheduleSummary } from './scheduleDraft'

const api = vi.hoisted(() => ({ getTimeline: vi.fn(), saveTimeline: vi.fn(), confirmTimeline: vi.fn(), startTimelineReview: vi.fn(), requestTimelineChanges: vi.fn() }))
const session = vi.hoisted(() => ({ user: { id: 1, name: 'Ada Admin', role: 'admin' } }))
vi.mock('../../auth/authService', () => ({ authService: { ...api, projectAttachmentUrl: () => '#' } }))
vi.mock('../../auth/useAuth', () => ({ useAuth: () => session }))

const { TimelineReviewPage } = await import('./pages/TimelineReviewPage')

const day = (date, hours, extra = {}) => ({ date, hours, other_booked_hours: 0, free_hours: 6, working_day: true, reason: null, past: false, ...extra })
const ticket = (id, hours, extra = {}) => ({ id, key: `NW-${id}`, title: `Ticket ${id}`, status: 'todo', timeline_status: 'confirmed', service: null, estimated_hours: hours, logged_hours: 0, start_date: null, due_date: null, ...extra })
const data = () => ({
  project: { id: 13, title: 'Website build', description: 'Build it.', status: 'scheduled', estimated_hours: 8, awaiting_schedule: false, start_date: '2026-12-07', due_date: '2026-12-09', agency: { name: 'Northwind' }, client: null, employee: { name: 'Ed' }, services: [], hours: { total: 10, allocated: 7, remaining: 3 } },
  timeline: { status: 'in_review', pending: false, can_edit: true, can_edit_days: true, can_confirm: true, can_request_changes: true, requester: null, age_hours: 2, project_manager: null },
  capacity: { daily_hours: 6, weekly_hours: 36 },
  days: [day('2026-12-07', 5, { past: true }), day('2026-12-08', 5), day('2026-12-09', 0), day('2026-12-10', 0)],
  tickets: [ticket(1, 4), ticket(2, 3, { status: 'done' })],
  attachments: [], events: [],
})

function renderAs(role) {
  session.user = { id: 1, name: 'Someone', role }
  return render(
    <MemoryRouter initialEntries={['/admin/timeline-reviews/13']}>
      <ToastProvider>
        <Routes>
          <Route element={<RoleRoute allowedRoles={['admin']} />}>
            <Route path="/admin/timeline-reviews/:id" element={<TimelineReviewPage />} />
          </Route>
          <Route path="/unauthorized" element={<p>Not allowed here</p>} />
        </Routes>
      </ToastProvider>
    </MemoryRouter>,
  )
}

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset().mockResolvedValue({}))
  api.getTimeline.mockImplementation(() => Promise.resolve(data()))
})

describe('scheduling screen', () => {
  it('is not shown to an employee, and nothing is requested for them', async () => {
    renderAs('employee')

    expect(await screen.findByText('Not allowed here')).toBeInTheDocument()
    expect(api.getTimeline).not.toHaveBeenCalled()
  })

  it('shows one project total and what the tickets leave over', async () => {
    renderAs('admin')

    expect(await screen.findByTestId('total-hours')).toHaveTextContent('10 h')
    expect(screen.getByTestId('remaining-hours')).toHaveTextContent('3 h')
    expect(screen.getByLabelText('Hours for NW-1')).toHaveValue(4)
    expect(screen.getByLabelText('Hours for NW-2')).toBeDisabled()
    expect(screen.getByLabelText('Hours on Mon, Dec 7')).toBeDisabled()
    // Days after the due date are not listed.
    expect(screen.queryByLabelText('Hours on Thu, Dec 10')).not.toBeInTheDocument()
  })

  it('saves changed ticket hours with a reason, without resending the days', async () => {
    const user = userEvent.setup()
    renderAs('admin')
    const input = await screen.findByLabelText('Hours for NW-1')
    const save = screen.getByRole('button', { name: 'Save draft' })

    await user.clear(input)
    await user.type(input, '6')
    expect(screen.getByTestId('remaining-hours')).toHaveTextContent('1 h')
    expect(save).toBeDisabled()
    await user.type(screen.getByLabelText(/Reason for the changes/), 'More work found')
    await user.click(save)

    await waitFor(() => expect(api.saveTimeline).toHaveBeenCalledWith('13', { days: undefined, dueDate: undefined, tickets: [{ id: 1, hours: 6 }], note: 'More work found' }))
  })

  it('shows hours over the total and holds the save until the days cover them', async () => {
    const user = userEvent.setup()
    renderAs('admin')
    const input = await screen.findByLabelText('Hours for NW-1')

    await user.clear(input)
    await user.type(input, '9')
    await user.type(screen.getByLabelText(/Reason for the changes/), 'More work found')
    expect(screen.getByText('Over the total')).toBeInTheDocument()
    expect(screen.getByTestId('remaining-hours')).toHaveTextContent('2 h')
    expect(screen.getByRole('button', { name: 'Save draft' })).toBeDisabled()

    await user.type(screen.getByLabelText('Hours on Wed, Dec 9'), '2')
    expect(screen.getByTestId('total-hours')).toHaveTextContent('12 h')
    await user.click(screen.getByRole('button', { name: 'Save draft' }))

    await waitFor(() => expect(api.saveTimeline).toHaveBeenCalled())
    expect(api.saveTimeline.mock.calls[0][1].days).toEqual([{ date: '2026-12-07', hours: 5 }, { date: '2026-12-08', hours: 5 }, { date: '2026-12-09', hours: 2 }])
  })

  it('adds hours in hundredths so rounding never reads as over', () => {
    const source = data()
    source.project.hours.total = 0.3
    source.days = []
    source.timeline.can_edit_days = false
    source.tickets = [ticket(1, 0.1), ticket(2, 0.2)]

    expect(scheduleSummary(source, { hours: {}, dueDate: '', ticketHours: {}, note: '' })).toMatchObject({ remaining: 0, over: false, dirty: false })
  })
})
