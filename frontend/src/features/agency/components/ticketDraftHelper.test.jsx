import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../../../components/ui'

const api = vi.hoisted(() => ({
  getServiceCatalog: vi.fn(),
  listAgencyProjects: vi.fn(),
  listProjectTickets: vi.fn(),
  createProjectTicket: vi.fn(),
  getTicketDraftStatus: vi.fn(),
  draftTicket: vi.fn(),
}))
vi.mock('../../../auth/authService', () => ({ authService: api, getErrorMessage: (error) => error.message }))

const { TicketFormModal } = await import('./TicketFormModal')

const draft = {
  title: 'Booking calendar is broken', description: 'What is needed: nobody can book.', work_type: 'calendar_setup', work_type_label: 'Calendar setup',
  acceptance: '- A test booking works', priority: 'high', checklist: ['Create the calendar', 'Make a test booking'], questions: ['Which page is this about?'],
  estimated_hours: 2.5, hours_reason: 'The usual time for Calendar setup work.',
}

const open = (props = {}) => render(<MemoryRouter><ToastProvider><TicketFormModal projectId={7} onClose={() => {}} onSaved={() => {}} {...props} /></ToastProvider></MemoryRouter>)
const helpButton = () => screen.findByRole('button', { name: 'Help me fill this ticket' })

beforeEach(() => {
  Object.values(api).forEach((fn) => fn.mockReset())
  api.getServiceCatalog.mockResolvedValue({ types: [] })
  api.listAgencyProjects.mockResolvedValue({ projects: [{ id: 7, title: 'Dentist site', status: 'in_progress', estimated_hours: '12.00' }] })
  api.listProjectTickets.mockResolvedValue({ tickets: [] })
  api.createProjectTicket.mockResolvedValue({ ticket: { id: 1 } })
  api.getTicketDraftStatus.mockResolvedValue({ available: true, test_mode: true })
  api.draftTicket.mockResolvedValue({ draft, draft_id: 77, message: null, test_mode: true })
})

describe('ticket draft helper', () => {
  it('is not shown when the server does not offer it', async () => {
    api.getTicketDraftStatus.mockResolvedValue({ available: false, test_mode: false })
    open()
    await screen.findByRole('button', { name: 'Suggest who should do this' })
    await waitFor(() => expect(api.getTicketDraftStatus).toHaveBeenCalled())
    expect(screen.queryByRole('button', { name: 'Help me fill this ticket' })).not.toBeInTheDocument()
  })

  it('shows the draft first and changes nothing until it is used', async () => {
    const user = userEvent.setup()
    open()
    expect(await helpButton()).toBeDisabled()
    expect(screen.getByText(/Test mode/)).toBeInTheDocument()
    expect(api.draftTicket).not.toHaveBeenCalled()
    await user.type(screen.getByLabelText(/^Title/), 'booking broken')
    await user.click(await helpButton())

    expect(await screen.findByText('Which page is this about?')).toBeInTheDocument()
    expect(api.draftTicket).toHaveBeenCalledTimes(1)
    expect(api.draftTicket).toHaveBeenCalledWith({ title: 'booking broken', description: '' })
    expect(screen.getByLabelText(/^Title/)).toHaveValue('booking broken')

    await user.click(screen.getByRole('button', { name: 'Dismiss' }))
    expect(screen.queryByText('Which page is this about?')).not.toBeInTheDocument()
    expect(api.createProjectTicket).not.toHaveBeenCalled()
  })

  it('fills the form when used, and the ticket is made only on Create', async () => {
    const user = userEvent.setup()
    open()
    await user.type(await screen.findByLabelText(/^Title/), 'booking broken')
    await user.click(await helpButton())
    await user.click(await screen.findByRole('button', { name: 'Use this draft' }))

    expect(screen.getByLabelText(/^Title/)).toHaveValue('Booking calendar is broken')
    expect(screen.getByLabelText(/^Description/)).toHaveValue('What is needed: nobody can book.')
    expect(screen.getByLabelText(/^Priority/)).toHaveValue('high')
    expect(screen.getByRole('checkbox', { name: 'Add the starting checklist for Calendar setup' })).toBeChecked()
    expect(api.createProjectTicket).not.toHaveBeenCalled()

    await user.type(screen.getByLabelText(/Estimated hours/), '2')
    await user.click(screen.getByRole('button', { name: 'Create ticket' }))
    await waitFor(() => expect(api.createProjectTicket).toHaveBeenCalled())
    expect(api.createProjectTicket).toHaveBeenCalledWith('7', expect.objectContaining({
      title: 'Booking calendar is broken',
      draft_id: 77,
      work_order: { work_type: 'calendar_setup', requirements: { acceptance_criteria: '- A test booking works' }, checklist: [{ text: 'Create the calendar' }, { text: 'Make a test booking' }] },
    }))
  })

  it('sends a checklist alone when the draft names no work type', async () => {
    const user = userEvent.setup()
    api.draftTicket.mockResolvedValue({ draft: { ...draft, work_type: null, work_type_label: null, acceptance: null }, message: null })
    open()
    await user.type(await screen.findByLabelText(/^Title/), 'booking')
    await user.click(await helpButton())
    await user.click(await screen.findByRole('button', { name: 'Use this draft' }))
    await user.type(screen.getByLabelText(/Estimated hours/), '1')
    await user.click(screen.getByRole('button', { name: 'Create ticket' }))

    await waitFor(() => expect(api.createProjectTicket).toHaveBeenCalled())
    expect(api.createProjectTicket.mock.calls[0][1].work_order).toEqual({ checklist: [{ text: 'Create the calendar' }, { text: 'Make a test booking' }] })
  })

  it('shows the estimated hours and fills them only when none were typed', async () => {
    const user = userEvent.setup()
    open()
    await user.type(await screen.findByLabelText(/^Title/), 'booking')
    await user.click(await helpButton())

    expect(await screen.findByText('Estimated time: 2.5 h.')).toBeInTheDocument()
    expect(screen.getByText(/The usual time for Calendar setup work\./)).toBeInTheDocument()
    expect(screen.getByLabelText(/Estimated hours/)).toHaveValue(null)

    await user.click(screen.getByRole('button', { name: 'Use this draft' }))
    expect(screen.getByLabelText(/Estimated hours/)).toHaveValue(2.5)
    await user.click(screen.getByRole('button', { name: 'Create ticket' }))
    await waitFor(() => expect(api.createProjectTicket).toHaveBeenCalled())
    expect(api.createProjectTicket.mock.calls[0][1].estimated_hours).toBe(2.5)
  })

  it('keeps the hours the person typed', async () => {
    const user = userEvent.setup()
    open()
    await user.type(await screen.findByLabelText(/^Title/), 'booking')
    await user.type(screen.getByLabelText(/Estimated hours/), '4')
    await user.click(await helpButton())

    expect(await screen.findByText(/Your 4 h stays unless you change it\./)).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Use this draft' }))
    expect(screen.getByLabelText(/Estimated hours/)).toHaveValue(4)
  })

  it('says when there is no estimate', async () => {
    const user = userEvent.setup()
    api.draftTicket.mockResolvedValue({ draft: { ...draft, estimated_hours: null, hours_reason: null }, message: null })
    open()
    await user.type(await screen.findByLabelText(/^Title/), 'booking')
    await user.click(await helpButton())

    expect(await screen.findByText('No time estimate. Enter the hours yourself.')).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Use this draft' }))
    expect(screen.getByLabelText(/Estimated hours/)).toHaveValue(null)
  })

  it('shows what was used and what is left, and updates it from the answer without asking again', async () => {
    const user = userEvent.setup()
    api.getTicketDraftStatus.mockResolvedValue({ available: true, test_mode: false, usage: { limit: 50, used: 2, left: 48, paused: false } })
    api.draftTicket.mockResolvedValue({ draft, message: null, reused: false, usage: { limit: 50, used: 3, left: 47, paused: false } })
    open()

    expect(await screen.findByText('AI help today: 2 used, 48 left (limit 50 a day).')).toBeInTheDocument()
    expect(screen.getByText(/to Anthropic, an AI company/)).toBeInTheDocument()
    expect(screen.queryByText(/Test mode/)).not.toBeInTheDocument()
    // Opening the form and typing never calls the AI.
    await user.type(screen.getByLabelText(/^Title/), 'booking')
    expect(api.draftTicket).not.toHaveBeenCalled()

    await user.click(await helpButton())
    expect(await screen.findByText('AI help today: 3 used, 47 left (limit 50 a day).')).toBeInTheDocument()
    expect(api.draftTicket).toHaveBeenCalledTimes(1)
    expect(api.getTicketDraftStatus).toHaveBeenCalledTimes(1)
  })

  it('says when the day is used up or the help is paused, and when an answer was a saved one', async () => {
    const user = userEvent.setup()
    api.getTicketDraftStatus.mockResolvedValue({ available: true, test_mode: false, usage: { limit: 3, used: 3, left: 0, paused: false } })
    api.draftTicket.mockResolvedValue({ draft, message: null, reused: true, usage: { limit: 3, used: 3, left: 0, paused: true } })
    open()
    expect(await screen.findByText(/3 used, 0 left .* It starts again tomorrow\./)).toBeInTheDocument()

    await user.type(screen.getByLabelText(/^Title/), 'booking')
    await user.click(await helpButton())
    expect(await screen.findByText('Saved answer from before: nothing was used.')).toBeInTheDocument()
    expect(screen.getByText('AI help is paused for now. Please fill in the ticket yourself.')).toBeInTheDocument()
  })

  it('says why there is no draft, such as the daily limit', async () => {
    const user = userEvent.setup()
    api.draftTicket.mockResolvedValue({ draft: null, message: 'The AI helper has reached its limit for today.' })
    open()
    await user.type(await screen.findByLabelText(/^Title/), 'booking')
    await user.click(await helpButton())

    expect(await screen.findByText('The AI helper has reached its limit for today.')).toBeInTheDocument()
    expect(screen.getByLabelText(/^Title/)).toHaveValue('booking')
  })
})
