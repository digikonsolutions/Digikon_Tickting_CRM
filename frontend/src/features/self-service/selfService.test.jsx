import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const authService = {
  getMyHome: vi.fn(), listEmployeeRequests: vi.fn(), getRequestOptions: vi.fn(), sendEmployeeRequest: vi.fn(),
  listAnnouncements: vi.fn(), acknowledgeAnnouncement: vi.fn(), getMyNotices: vi.fn(), explainPresence: vi.fn(), getMyData: vi.fn(),
}
vi.mock('../../auth/authService', () => ({ authService }))
vi.mock('../../auth/useAuth', () => ({ useAuth: () => ({ user: { role: 'employee' } }) }))
vi.mock('../../components/ui', async (original) => ({ ...(await original()), useToast: () => ({ showToast: vi.fn() }) }))

const { HomePanel } = await import('./HomePanel')
const { RequestDeskPage } = await import('./RequestDeskPage')
const { AnnouncementsPage } = await import('./AnnouncementsPage')
const { NoticesPage } = await import('./NoticesPage')
const { MyDataPage } = await import('./MyPages')

const at = (element, path = '/') => render(<MemoryRouter initialEntries={[path]}><Routes><Route path="*" element={element} /></Routes></MemoryRouter>)

describe('employee dashboard pages', () => {
  beforeEach(() => Object.values(authService).forEach((fn) => fn.mockReset()))

  it('home lists only what is waiting', async () => {
    authService.getMyHome.mockResolvedValue({ to_answer: { notices: 0, questions: 2, requests: 0, policies: 1 }, open_requests: [], announcements: [] })
    at(<HomePanel />)
    expect(await screen.findByRole('link', { name: /Questions to explain/ })).toBeTruthy()
    expect(screen.getByRole('link', { name: /Policies to confirm/ })).toBeTruthy()
    expect(screen.queryByRole('link', { name: /Notices to read/ })).toBeNull()
  })

  it('home stays empty when the server cannot answer', async () => {
    authService.getMyHome.mockRejectedValue(new Error('down'))
    const { container } = at(<HomePanel />)
    await waitFor(() => expect(authService.getMyHome).toHaveBeenCalled())
    expect(container.textContent).toBe('')
  })

  it('a request asks for the fields of its type before it can be sent', async () => {
    authService.listEmployeeRequests.mockResolvedValue({ requests: [] })
    authService.getRequestOptions.mockResolvedValue({ types: [{ value: 'expense', label: 'Expense claim', dates: 'one', amount: true }], max_files: 3, reply_working_days: 2 })
    authService.sendEmployeeRequest.mockResolvedValue({ request: { id: 7 } })
    at(<RequestDeskPage />)
    fireEvent.click(await screen.findByRole('button', { name: 'New request' }))
    await screen.findByRole('option', { name: 'Expense claim' })
    fireEvent.change(screen.getByLabelText(/What do you need/), { target: { value: 'expense' } })
    fireEvent.change(screen.getByLabelText(/^Subject/), { target: { value: 'Cable' } })
    fireEvent.change(screen.getByLabelText(/^Details/), { target: { value: 'Bought a cable.' } })
    const send = screen.getByRole('button', { name: 'Send request' })
    expect(send.disabled).toBe(true)
    fireEvent.change(screen.getByLabelText(/^Date/), { target: { value: '2026-11-09' } })
    fireEvent.change(screen.getByLabelText(/^Amount/), { target: { value: '500' } })
    fireEvent.click(send)
    await waitFor(() => expect(authService.sendEmployeeRequest).toHaveBeenCalledWith(expect.objectContaining({ type: 'expense', date_from: '2026-11-09', date_to: '', amount: '500' }), []))
  })

  it('an employee confirms a policy', async () => {
    authService.listAnnouncements.mockResolvedValue({ announcements: [{ id: 3, kind: 'policy', title: 'Leave policy', body: 'Ask early.', requires_ack: true, acknowledged_at: null, published_at: '2026-11-02T04:00:00Z' }] })
    authService.acknowledgeAnnouncement.mockResolvedValue({})
    at(<AnnouncementsPage />)
    fireEvent.click(await screen.findByRole('button', { name: 'I have read this' }))
    await waitFor(() => expect(authService.acknowledgeAnnouncement).toHaveBeenCalledWith(3))
    expect(screen.queryByText('Publish')).toBeNull()
  })

  it('my data keeps the records and the notice closed until asked for', async () => {
    authService.getMyData.mockResolvedValue({
      consent: { version: '5.1', accepted_at: '2026-11-02T04:00:00Z' },
      stored: [{ label: 'Work snapshots', count: 3, oldest: null, newest: null }],
      policy: { version: '5.1', title: 'Work activity notice', summary: 'Digikon records.', categories: [], not_collected: ['Keystrokes'], viewers: 'Administrators', retention: 'One year.' },
    })
    const { container } = at(<MyDataPage />)
    expect(await screen.findByText('What is stored about me')).toBeTruthy()
    const sections = [...container.querySelectorAll('details')]
    expect(sections).toHaveLength(2)
    expect(sections.every((section) => !section.open)).toBe(true)
  })

  it('a flagged day can be explained', async () => {
    authService.getMyNotices.mockResolvedValue({ notices: [], cases: [{ id: 9, kind_label: 'Active without a check-in', work_date: '2026-11-16', status: 'flagged', evidence: {}, explanation: null }] })
    authService.explainPresence.mockResolvedValue({})
    at(<NoticesPage />)
    fireEvent.change(await screen.findByLabelText(/What happened/), { target: { value: 'I forgot.' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send explanation' }))
    await waitFor(() => expect(authService.explainPresence).toHaveBeenCalledWith(9, 'I forgot.'))
  })
})
