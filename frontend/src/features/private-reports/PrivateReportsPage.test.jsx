import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../components/ui'

const api = vi.hoisted(() => ({ listPrivateReports: vi.fn(), getPrivateReportOptions: vi.fn(), sendPrivateReport: vi.fn(), getPrivateReport: vi.fn(), replyPrivateReport: vi.fn(), setPrivateReportStatus: vi.fn() }))
const session = vi.hoisted(() => ({ user: { id: 1, name: 'Eli', role: 'employee' } }))
vi.mock('../../auth/authService', () => ({ authService: api }))
vi.mock('../../auth/useAuth', () => ({ useAuth: () => session }))

const { PrivateReportsPage } = await import('./PrivateReportsPage')

function renderAt(path, role = 'employee') {
  session.user = { id: 1, name: 'Someone', role }
  return render(
    <MemoryRouter initialEntries={[path]}>
      <ToastProvider>
        <Routes>
          <Route path="/my-work/private-reports" element={<PrivateReportsPage />} />
          <Route path="/my-work/private-reports/:id" element={<PrivateReportsPage />} />
          <Route path="/admin/private-reports/:id" element={<PrivateReportsPage />} />
        </Routes>
      </ToastProvider>
    </MemoryRouter>,
  )
}

const report = { id: 4, subject: 'Late payments', category_label: 'Pay', status: 'new', hide_name: true, from: null, to: { id: 2, name: 'Ada Admin' }, updated_at: '2026-12-01T10:00:00Z', messages: [{ id: 1, from_admin: false, body: 'Please look.', created_at: '2026-12-01T10:00:00Z' }] }

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset().mockResolvedValue({}))
  api.listPrivateReports.mockResolvedValue({ reports: [] })
  api.getPrivateReportOptions.mockResolvedValue({ recipients: [{ id: 2, name: 'Ada Admin' }], categories: [{ value: 'pay', label: 'Pay' }] })
  api.sendPrivateReport.mockResolvedValue({ report })
  api.getPrivateReport.mockResolvedValue({ report })
})

describe('private reports', () => {
  it('sends a report to the chosen administrator, with the name hidden when asked', async () => {
    const user = userEvent.setup()
    renderAt('/my-work/private-reports')

    await user.click(await screen.findByRole('button', { name: 'New report' }))
    const send = screen.getByRole('button', { name: 'Send report' })
    expect(send).toBeDisabled()
    await screen.findByRole('option', { name: 'Ada Admin' })
    await user.selectOptions(screen.getByLabelText(/Send to/), '2')
    await user.selectOptions(screen.getByLabelText(/About/), 'pay')
    await user.type(screen.getByLabelText(/Subject/), 'Late payments')
    await user.type(screen.getByLabelText(/What happened/), 'My salary arrived late twice.')
    await user.click(screen.getByLabelText('Hide my name from the reader'))
    await user.click(send)

    await waitFor(() => expect(api.sendPrivateReport).toHaveBeenCalledWith({ recipient_id: 2, category: 'pay', subject: 'Late payments', body: 'My salary arrived late twice.', hide_name: true }))
  })

  it('shows the administrator no name when it is hidden, and lets them change the status', async () => {
    const user = userEvent.setup()
    renderAt('/admin/private-reports/4', 'admin')

    expect(await screen.findByText(/From Name hidden/)).toBeInTheDocument()
    await user.selectOptions(screen.getByLabelText('Status'), 'closed')

    await waitFor(() => expect(api.setPrivateReportStatus).toHaveBeenCalledWith(4, 'closed'))
  })
})
