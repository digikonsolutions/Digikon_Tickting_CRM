import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const authService = { attendanceAction: vi.fn(), getPunchChallenge: vi.fn(), getComputerChallenge: vi.fn(), getMyComputers: vi.fn(), verifyComputer: vi.fn() }
vi.mock('../../auth/authService', () => ({ authService }))
vi.mock('../../components/ui', async (original) => ({ ...(await original()), useToast: () => ({ showToast: vi.fn() }) }))

const { usePunch } = await import('./usePunch')
const { ComputerCard } = await import('./components/ComputerCard')

const bytes = (text) => new TextEncoder().encode(text).buffer
const signed = { id: 'abc', rawId: bytes('abc'), type: 'public-key', authenticatorAttachment: 'platform', response: { clientDataJSON: bytes('c'), authenticatorData: bytes('a'), signature: bytes('s'), userHandle: null } }
const challenge = (mode) => ({ needed: true, mode, challenge_id: 9, options: { challenge: 'AAAA', allowCredentials: [{ type: 'public-key', id: 'YWJj' }] } })

function Punch({ onError = () => {} }) {
  const { run, prompt } = usePunch({ onDone: () => {}, onError })
  return <><button type="button" onClick={() => run('check-in')}>Go</button>{prompt}</>
}

describe('work computer', () => {
  const credentials = { get: vi.fn(), create: vi.fn() }

  beforeEach(() => {
    Object.values(authService).forEach((fn) => fn.mockReset())
    credentials.get.mockReset()
    vi.stubGlobal('PublicKeyCredential', function PublicKeyCredential() {})
    Object.defineProperty(navigator, 'credentials', { value: credentials, configurable: true })
    authService.attendanceAction.mockResolvedValue({ state: 'working' })
    authService.getPunchChallenge.mockResolvedValue({ needed: false })
  })
  afterEach(() => vi.unstubAllGlobals())

  it('sends the computer confirmation with the check-in', async () => {
    authService.getComputerChallenge.mockResolvedValue(challenge('block'))
    credentials.get.mockResolvedValue(signed)
    render(<Punch />)
    fireEvent.click(screen.getByRole('button', { name: 'Go' }))
    await waitFor(() => expect(authService.attendanceAction).toHaveBeenCalled())
    expect(authService.getComputerChallenge).toHaveBeenCalledWith('check_in')
    expect(authService.attendanceAction.mock.calls[0][1].computer.challenge_id).toBe(9)
  })

  it('does not check in when a strict computer check is cancelled', async () => {
    authService.getComputerChallenge.mockResolvedValue(challenge('block'))
    credentials.get.mockRejectedValue(new Error('cancelled'))
    const onError = vi.fn()
    render(<Punch onError={onError} />)
    fireEvent.click(screen.getByRole('button', { name: 'Go' }))
    await waitFor(() => expect(onError).toHaveBeenCalled())
    expect(onError.mock.calls[0][0].message).toMatch(/work computer check was not completed/)
    expect(authService.attendanceAction).not.toHaveBeenCalled()
  })

  it('shows the rule and lets an approved computer be verified for this browser', async () => {
    authService.getMyComputers.mockResolvedValue({ mode: 'block', status: 'ready', session: false, exemption: null, limit: 1, computers: [{ id: 3, label: 'Windows laptop', state: 'approved', added_at: '2026-11-01T00:00:00Z', last_used_at: null }] })
    authService.getComputerChallenge.mockResolvedValue(challenge('block'))
    authService.verifyComputer.mockResolvedValue({ session: true })
    credentials.get.mockResolvedValue(signed)
    render(<ComputerCard />)
    expect(await screen.findByText(/only check in and start work from your registered work computer/)).toBeTruthy()
    fireEvent.click(screen.getByRole('button', { name: 'Verify this computer' }))
    await waitFor(() => expect(authService.verifyComputer).toHaveBeenCalled())
    expect(authService.getComputerChallenge).toHaveBeenCalledWith('work_session')
  })
})
