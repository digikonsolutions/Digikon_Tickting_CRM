import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getProjectUpdateStatus: vi.fn(), writeProjectUpdate: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { ProjectUpdateDraft } = await import('./ProjectUpdateDraft')

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset())
  api.getProjectUpdateStatus.mockResolvedValue({ available: true, usage: { limit: 50, used: 1, left: 49, paused: false } })
})

describe('write the update for my client', () => {
  it('writes an update from the project on a press, to read and change, and sends nothing', async () => {
    api.writeProjectUpdate.mockResolvedValue({ text: 'The landing page is finished and the booking form is in progress.', message: null, reused: false, usage: { limit: 50, used: 2, left: 48, paused: false } })
    render(<ProjectUpdateDraft projectId={7} />)
    fireEvent.click(await screen.findByRole('button', { name: 'Write the update' }))

    expect(await screen.findByText('The landing page is finished and the booking form is in progress.')).toBeInTheDocument()
    expect(api.writeProjectUpdate).toHaveBeenCalledWith(7)
    expect(screen.getByText('AI help today: 2 used, 48 left.')).toBeInTheDocument()
    expect(screen.getByText('Read it and change it before you send it. It is not sent for you.')).toBeInTheDocument()
  })

  it('says why when there is nothing to report', async () => {
    api.writeProjectUpdate.mockResolvedValue({ text: null, message: 'This project has no tickets yet, so there is nothing to report.', reused: false })
    render(<ProjectUpdateDraft projectId={7} />)
    fireEvent.click(await screen.findByRole('button', { name: 'Write the update' }))

    expect(await screen.findByText('This project has no tickets yet, so there is nothing to report.')).toBeInTheDocument()
  })

  it('is not drawn unless the server offers it', async () => {
    api.getProjectUpdateStatus.mockResolvedValue({ available: false })
    const { container } = render(<ProjectUpdateDraft projectId={7} />)

    await waitFor(() => expect(api.getProjectUpdateStatus).toHaveBeenCalled())
    expect(container).toBeEmptyDOMElement()
  })
})
