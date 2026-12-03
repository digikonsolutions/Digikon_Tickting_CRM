import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getAssistantTurns: vi.fn() }))
vi.mock('../../../auth/authService', () => ({ authService: api }))

const { AdminAssistantLogPage } = await import('./AdminAssistantLogPage')

const turn = (extra) => ({ id: 1, at: '2026-12-01T10:00:00Z', role: 'employee', agency: null, person: 'Ed', message: 'what is stuck', understood: true, used_ai: false, answer_title: 'Needs attention', rating: null, comment: null, ...extra })

beforeEach(() => api.getAssistantTurns.mockReset())

describe('assistant chat log', () => {
  it('starts on the answers rated No and shows who wrote what and why', async () => {
    api.getAssistantTurns.mockResolvedValue({ days: 30, counts: { total: 5, missed: 2, up: 1, down: 1 }, turns: [turn({ rating: 'down', comment: 'Missed my ticket' })] })
    render(<AdminAssistantLogPage />)

    expect(await screen.findByText('5 messages, 2 not understood, 1 rated Yes, 1 rated No.')).toBeInTheDocument()
    expect(api.getAssistantTurns).toHaveBeenCalledWith('down')
    expect(screen.getByText(/what is stuck/)).toBeInTheDocument()
    expect(screen.getByText('Comment: Missed my ticket')).toBeInTheDocument()
    expect(screen.getByText(/Ed \(employee\)/)).toBeInTheDocument()
  })

  it('loads another filter and says so when nothing matches', async () => {
    api.getAssistantTurns.mockResolvedValue({ days: 30, counts: { total: 0, missed: 0, up: 0, down: 0 }, turns: [] })
    render(<AdminAssistantLogPage />)
    await screen.findByText('No messages match this filter.')

    await userEvent.click(screen.getByRole('button', { name: 'Not understood' }))
    expect(api.getAssistantTurns).toHaveBeenLastCalledWith('missed')
  })

  it('does not show a message that was not kept', async () => {
    api.getAssistantTurns.mockResolvedValue({ days: 30, counts: { total: 1, missed: 0, up: 0, down: 0 }, turns: [turn({ message: null })] })
    render(<AdminAssistantLogPage />)

    expect(await screen.findByText(/not kept/)).toBeInTheDocument()
  })
})
