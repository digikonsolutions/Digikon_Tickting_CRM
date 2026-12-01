import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const authService = { askToWorkOnLeave: vi.fn(), listAttendanceMonths: vi.fn(), closeAttendanceMonth: vi.fn(), reopenAttendanceMonth: vi.fn(), getMonthInvoices: vi.fn(), issueMonthInvoices: vi.fn(), adminInvoiceUrl: (id) => `/x/invoice-${id}.pdf`, attendanceMonthExportUrl: (month, format) => `/x/${month}.${format}` }
vi.mock('../../auth/authService', () => ({ authService }))
vi.mock('../../components/ui', async (original) => ({ ...(await original()), useToast: () => ({ showToast: vi.fn() }) }))

const { UnsentPunch } = await import('./components/UnsentPunch')
const { LeaveWork } = await import('./components/LeaveWork')
const { AdminAttendanceMonthsPage } = await import('./pages/admin/AdminAttendanceMonthsPage')
const { readUnsent, rememberUnsent } = await import('./unsent')

const today = (next) => ({ work_date: '2026-11-16', next_actions: next })

describe('remaining attendance features', () => {
  beforeEach(() => { window.localStorage.clear(); Object.values(authService).forEach((fn) => fn.mockReset?.()) })

  it('keeps a lost punch until it is sent, and only while it can still be done', () => {
    rememberUnsent('check-in', '2026-11-16')
    const retry = vi.fn()
    const view = render(<UnsentPunch today={today(['check_in'])} onRetry={retry} />)
    fireEvent.click(screen.getByRole('button', { name: 'Send it now' }))
    expect(retry).toHaveBeenCalledWith('check-in')
    view.rerender(<UnsentPunch today={today(['check_out'])} onRetry={retry} />) // the server has it after all
    expect(view.container.textContent).toBe('')
    view.rerender(<UnsentPunch today={today(['check_in'])} onRetry={retry} />)
    fireEvent.click(screen.getByRole('button', { name: 'Dismiss' }))
    expect(readUnsent()).toBeNull()
  })

  it('asks to work on a leave day with a reason', async () => {
    authService.askToWorkOnLeave.mockResolvedValue({})
    const onSent = vi.fn()
    render(<LeaveWork leave={{ id: 4, work_requested: false }} onSent={onSent} />)
    fireEvent.click(screen.getByRole('button', { name: 'I am working today' }))
    fireEvent.change(screen.getByLabelText(/Why are you working/), { target: { value: 'Urgent work.' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send request' }))
    await waitFor(() => expect(onSent).toHaveBeenCalled())
    expect(authService.askToWorkOnLeave).toHaveBeenCalledWith(4, 'Urgent work.')
  })

  it('shows what blocks a month and offers files only once it is closed', async () => {
    authService.listAttendanceMonths.mockResolvedValue({ months: [
      { month: '2026-11', closed: false, blockers: ['The month has not ended yet.'] },
      { month: '2026-10', closed: true, closed_by: 'Ada', blockers: [] },
    ] })
    render(<MemoryRouter><AdminAttendanceMonthsPage /></MemoryRouter>)
    expect((await screen.findByRole('button', { name: 'Close month' })).disabled).toBe(true)
    expect(screen.getByRole('link', { name: 'CSV' }).getAttribute('href')).toBe('/x/2026-10.csv')
    expect(screen.getAllByRole('link')).toHaveLength(2)
  })

  it('shows who is held after closing, and issues only the person chosen', async () => {
    const month = (closed) => ({ months: [{ month: '2026-10', closed, closed_by: 'Ada', blockers: [] }] })
    authService.listAttendanceMonths.mockResolvedValueOnce(month(false)).mockResolvedValue(month(true))
    authService.closeAttendanceMonth.mockResolvedValue({})
    authService.getMonthInvoices.mockResolvedValue({ invoices: [], without_salary: [], held: [{ employee_id: 7, employee: 'Mo Missing', currency: 'PKR', net: 0, absent_days: 27 }] })
    authService.issueMonthInvoices.mockResolvedValue({ invoices: [{ id: 2, number: 'DK-202610-0007', employee: 'Mo Missing', currency: 'PKR', net: 0 }], without_salary: [], held: [] })
    render(<MemoryRouter><AdminAttendanceMonthsPage /></MemoryRouter>)
    fireEvent.click(await screen.findByRole('button', { name: 'Close month' }))
    expect(await screen.findByText('Held for review: no check-in all month')).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Issue the invoice for Mo Missing as calculated' }))
    expect(await screen.findByRole('link', { name: 'DK-202610-0007' })).toBeTruthy()
    expect(authService.issueMonthInvoices).toHaveBeenCalledWith('2026-10', [7])
    expect(screen.queryByText('Held for review: no check-in all month')).toBeNull()
  })

  it('names the employees who were not invoiced because they have not started', async () => {
    authService.listAttendanceMonths.mockResolvedValue({ months: [{ month: '2026-10', closed: true, closed_by: 'Ada', blockers: [] }] })
    authService.getMonthInvoices.mockResolvedValue({ invoices: [], held: [], without_salary: [], not_started: ['Nia New'] })
    render(<MemoryRouter><AdminAttendanceMonthsPage /></MemoryRouter>)
    fireEvent.click(await screen.findByRole('button', { name: 'Salary invoices' }))
    expect((await screen.findByText(/no joining date and no check-in/)).textContent).toContain('Nia New')
  })
})
