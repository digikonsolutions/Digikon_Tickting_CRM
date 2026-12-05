import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../../components/ui'

const api = vi.hoisted(() => ({ getEmployeeAssistantStatus: vi.fn(), askEmployeeAssistant: vi.fn(), createEmployee: vi.fn(), listAdminUsers: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { AdminCreateEmployeePage } = await import('../pages/AdminCreateEmployeePage')

const open = () => render(<MemoryRouter><ToastProvider><AdminCreateEmployeePage /></ToastProvider></MemoryRouter>)
const usage = { limit: 50, used: 1, left: 49, paused: false }

describe('the employee assistant on Create employee', () => {
  beforeEach(() => {
    Object.values(api).forEach((fn) => fn.mockReset())
    api.getEmployeeAssistantStatus.mockResolvedValue({ available: true, test_mode: false, usage })
    api.createEmployee.mockResolvedValue({ employee: { id: 4 } })
  })

  it('fills the form only when asked to, and creates only with the form button', async () => {
    const user = userEvent.setup()
    api.askEmployeeAssistant.mockResolvedValue({
      fields: { name: 'Sara Khan', email: 'sara@demo.test', department: 'design', skills: [{ name: 'Figma', level: 'expert' }] },
      missing: [], problems: [], questions: [], message: null, usage: { ...usage, used: 2, left: 48 },
    })
    open()

    await user.type(await screen.findByRole('textbox', { name: 'Who are you adding?' }), 'Add Sara')
    await user.click(screen.getByRole('button', { name: 'Prepare the form' }))
    expect(await screen.findByRole('region', { name: 'What was understood' })).toHaveTextContent('Skills: Figma (expert)')
    expect(screen.getByRole('button', { name: 'Create employee' })).toBeDisabled()

    await user.click(screen.getByRole('button', { name: 'Use these details' }))
    expect(api.createEmployee).not.toHaveBeenCalled()
    // The count stays the latest one after the preview is gone.
    expect(screen.getByText(/2 used, 48 left/)).toBeInTheDocument()
    expect(screen.getByRole('textbox', { name: /Full name|Name/ })).toHaveValue('Sara Khan')

    await user.click(screen.getByRole('button', { name: 'Create employee' }))
    expect(api.createEmployee).toHaveBeenCalledWith(expect.objectContaining({
      name: 'Sara Khan', email: 'sara@demo.test', department: 'design', skills: [{ name: 'Figma', level: 'expert', years_experience: null }],
    }))
  })

  it('shows why a description was refused', async () => {
    const user = userEvent.setup()
    api.askEmployeeAssistant.mockRejectedValue({ status: 422, message: 'Invalid', errors: { prompt: ['This looks like it holds CNIC, bank or pay details, so nothing was sent.'] } })
    open()

    await user.type(await screen.findByRole('textbox', { name: 'Who are you adding?' }), 'salary 90000')
    await user.click(screen.getByRole('button', { name: 'Prepare the form' }))
    expect(await screen.findByText(/nothing was sent/)).toBeInTheDocument()
  })

  it('is not drawn where it is switched off', async () => {
    api.getEmployeeAssistantStatus.mockResolvedValue({ available: false })
    open()
    expect(screen.queryByRole('textbox', { name: 'Who are you adding?' })).not.toBeInTheDocument()
  })
})
