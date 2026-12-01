import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { authService } from '../../../auth/authService'
import { ToastProvider } from '../../../components/ui'
import { toPayload } from './letterForm'
import { LettersPanel } from './LettersPanel'

// Every name and amount here is invented.
const details = {
  salutation: null, designation: null, reports_to: null, monthly_salary: null, currency: 'PKR', pay_day: 'on or before the 5th',
  work_location: 'Sample office', working_hours: '09:00 to 18:00', weekly_hours: 40, probation_months: 3, notice_probation_days: 7,
  notice_confirmed_days: 30, annual_leave: 18, casual_leave: 10, sick_leave: 8, non_solicit_months: 12, issue_date: null,
  accept_by: null, signatory_name: null, signatory_title: null, responsibilities: null,
  company_legal_name: null, company_registration_no: null, company_phone: null, company_email: null,
}
const view = (overrides = {}) => ({
  details, ready: false, blockers: [], warnings: [], team_lead_name: null, pay_rate: null, currencies: ['PKR', 'USD'],
  missing: [
    { field: 'cnic', label: 'CNIC', tab: 'personal' },
    { field: 'monthly_salary', label: 'Monthly salary', tab: 'letters' },
  ],
  ...overrides,
})
const ready = (overrides = {}) => view({ ready: true, missing: [], details: { ...details, designation: 'Developer', monthly_salary: 100000 }, ...overrides })

function show(props = {}) {
  const onGoToTab = vi.fn()
  render(
    <ToastProvider>
      <LettersPanel employeeId={7} employeeCode="EMP-0007" onGoToTab={onGoToTab} {...props} />
    </ToastProvider>,
  )
  return { onGoToTab, user: userEvent.setup() }
}

describe('LettersPanel', () => {
  beforeEach(() => {
    URL.createObjectURL = vi.fn(() => 'blob:sample')
    URL.revokeObjectURL = vi.fn()
  })
  afterEach(() => vi.restoreAllMocks())

  it('lists what is missing and keeps the documents locked', async () => {
    vi.spyOn(authService, 'getEmployeeLetters').mockResolvedValue(view())
    const { user, onGoToTab } = show()

    expect(await screen.findByText('2 details are still needed')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Preview Appointment letter' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Download Employment contract as Word' })).toBeDisabled()
    // The onboarding checklist does not wait for any of them.
    expect(screen.getByRole('button', { name: 'Download Employee onboarding as PDF' })).toBeEnabled()
    await user.click(screen.getByRole('button', { name: 'Add CNIC on the Personal tab' }))
    expect(onGoToTab).toHaveBeenCalledWith('personal')
  })

  it('shows who changed the salary, from what to what', async () => {
    const salary_history = [{ id: 2, from: { amount: 100000, currency: 'PKR' }, to: { amount: 120000, currency: 'PKR' }, changed_by: 'Ada Admin', changed_at: '2026-11-20T10:00:00Z' }]
    vi.spyOn(authService, 'getEmployeeLetters').mockResolvedValue(ready({ salary_history }))
    show()

    expect(await screen.findByText(/PKR 100,000 to PKR 120,000, by Ada Admin/)).toBeInTheDocument()
  })

  it('saves only what changed, then unlocks the documents', async () => {
    vi.spyOn(authService, 'getEmployeeLetters').mockResolvedValue(view())
    const save = vi.spyOn(authService, 'saveEmployeeLetterDetails').mockResolvedValue(ready())
    const { user } = show()

    await user.type(await screen.findByLabelText('Job title'), 'Developer')
    await user.type(screen.getByLabelText('Monthly salary'), '100,000{Enter}')

    await waitFor(() => expect(save).toHaveBeenCalledWith(7, { designation: 'Developer', monthly_salary: 100000 }))
    await waitFor(() => expect(screen.getByRole('button', { name: 'Preview Appointment letter' })).toBeEnabled())
  })

  it('saves roles and responsibilities one per line', async () => {
    vi.spyOn(authService, 'getEmployeeLetters').mockResolvedValue(ready())
    const save = vi.spyOn(authService, 'saveEmployeeLetterDetails').mockResolvedValue(ready())
    const { user } = show()

    await user.type(await screen.findByLabelText('List of responsibilities'), 'Build pages{Enter}Review code')
    expect(save).not.toHaveBeenCalled()
    await user.click(screen.getByRole('button', { name: 'Save letter details' }))

    await waitFor(() => expect(save).toHaveBeenCalledWith(7, { responsibilities: 'Build pages\nReview code' }))
  })

  it('locks the documents again while there are unsaved changes', async () => {
    vi.spyOn(authService, 'getEmployeeLetters').mockResolvedValue(ready())
    const { user } = show()

    await user.type(await screen.findByLabelText('Job title'), ' II')
    expect(screen.getByRole('button', { name: 'Download Appointment letter as PDF' })).toBeDisabled()
    expect(screen.getByText('Save the letter details first.')).toBeInTheDocument()
  })

  it('shows server validation next to the field', async () => {
    vi.spyOn(authService, 'getEmployeeLetters').mockResolvedValue(view())
    vi.spyOn(authService, 'saveEmployeeLetterDetails').mockRejectedValue(Object.assign(new Error('Invalid'), { status: 422, errors: { probation_months: ['Probation cannot be longer than 3 months.'] } }))
    const { user } = show()

    const months = await screen.findByLabelText('Probation (months)')
    await user.clear(months)
    await user.type(months, '6')
    await user.click(screen.getByRole('button', { name: 'Save letter details' }))
    expect(await screen.findByText('Probation cannot be longer than 3 months.')).toBeInTheDocument()
  })

  it('previews a document inside the page', async () => {
    vi.spyOn(authService, 'getEmployeeLetters').mockResolvedValue(ready())
    const fetch = vi.spyOn(authService, 'fetchEmployeeLetter').mockResolvedValue(new Blob(['%PDF'], { type: 'application/pdf' }))
    const { user } = show()

    await user.click(await screen.findByRole('button', { name: 'Preview Employment contract' }))
    expect(fetch).toHaveBeenCalledWith(7, 'employment-contract', 'pdf', { inline: true })
    expect(await screen.findByTitle('Employment contract preview')).toHaveAttribute('src', 'blob:sample')
    await user.click(screen.getByRole('button', { name: 'Close' }))
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:sample')
  })

  it('downloads Word and reports a refusal', async () => {
    vi.spyOn(authService, 'getEmployeeLetters').mockResolvedValue(ready())
    const fetch = vi.spyOn(authService, 'fetchEmployeeLetter').mockRejectedValue(new Error('Too many documents in a short time.'))
    const { user } = show()

    await user.click(await screen.findByRole('button', { name: 'Download Appointment letter as Word' }))
    expect(fetch).toHaveBeenCalledWith(7, 'appointment-letter', 'docx')
    expect(await screen.findByText('Too many documents in a short time.')).toBeInTheDocument()
  })

  it('sends a cleared field as empty and leaves bad numbers for the server to explain', () => {
    const saved = { designation: 'Developer', monthly_salary: '', annual_leave: '18' }
    expect(toPayload({ designation: '  ', monthly_salary: '1 20,000', annual_leave: 'ten' }, saved))
      .toEqual({ designation: null, monthly_salary: 120000, annual_leave: 'ten' })
  })
})
