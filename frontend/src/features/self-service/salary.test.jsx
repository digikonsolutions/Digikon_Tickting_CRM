import { fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it, vi } from 'vitest'

const authService = { getMyPay: vi.fn(), myInvoiceUrl: (id) => `/x/${id}.pdf` }
vi.mock('../../auth/authService', () => ({ authService }))

const { SalarySection } = await import('./SalarySection')

const statement = (extra) => ({
  month: '2026-11', currency: 'PKR', monthly_salary: 50000, working_days: 25, daily_rate: 2000, period: { from: '2026-11-17', to: '2026-11-30' }, complete: true,
  deductions: [{ key: 'absent', label: 'Absent', days: 2, amount: 4000 }], total_deductions: 4000, net: 46000,
  attendance: { present: 9, late: 1, paid_leave: 0, holidays: 0, worked_minutes: 3000, overtime_minutes: 0 }, incomplete_days: [], ...extra,
})

describe('salary section', () => {
  it('keeps amounts hidden until asked, and names an unfinished month as not final', async () => {
    authService.getMyPay.mockResolvedValue({ salary_on_record: true, started: '2026-11-17', months: [{ ...statement(), state: 'in_progress' }], invoices: [{ id: 3, number: 'DK-202610-0001', month: '2026-10', issued_at: '2026-11-02T05:00:00Z', statement: statement({ month: '2026-10', net: 50000, deductions: [] }) }] })
    const { container } = render(<MemoryRouter><SalarySection /></MemoryRouter>)
    expect(await screen.findByText('Net so far, if nothing else changes')).toBeTruthy()
    expect(container.textContent).not.toContain('46,000')
    expect(screen.getByRole('link', { name: 'Download PDF' }).getAttribute('href')).toBe('/x/3.pdf')
    fireEvent.click(screen.getByRole('button', { name: 'Show amounts' }))
    // Intl puts a no-break space between the currency code and the amount.
    expect(container.textContent.replace(/ /g, ' ')).toContain('PKR 46,000.00')
    expect(screen.getByText('Net salary')).toBeTruthy()
  })

  it('says when an invoice is on hold, and does not call that month an estimate in progress', async () => {
    authService.getMyPay.mockResolvedValue({ salary_on_record: true, started: '2026-11-02', months: [{ ...statement(), state: 'held' }], invoices: [] })
    render(<MemoryRouter><SalarySection /></MemoryRouter>)
    expect(await screen.findByText('Invoice on hold')).toBeTruthy()
    expect(screen.getByText(/No check-in is recorded for this month/)).toBeTruthy()
    expect(screen.getByText('Net salary (not final yet)')).toBeTruthy()
  })

  it('says why there is nothing to calculate without a salary', async () => {
    authService.getMyPay.mockResolvedValue({ salary_on_record: false, started: '2026-11-17', months: [], invoices: [] })
    render(<MemoryRouter><SalarySection /></MemoryRouter>)
    expect(await screen.findByText(/Your salary is not recorded yet/)).toBeTruthy()
  })
})
