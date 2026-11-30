import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const authService = { attendanceAction: vi.fn(), getPunchChallenge: vi.fn(), getMyPhones: vi.fn(), getPhoneSetupOptions: vi.fn(), savePhone: vi.fn(), listAccessPhones: vi.fn() }
vi.mock('../../auth/authService', () => ({ authService }))
vi.mock('../../components/ui', async (original) => ({ ...(await original()), useToast: () => ({ showToast: vi.fn() }) }))

const { usePunch } = await import('./usePunch')
const { PhoneCard } = await import('./components/PhoneCard')
const { PhonesTab } = await import('./pages/admin/PhonesTab')

const bytes = (text) => new TextEncoder().encode(text).buffer
const signed = { id: 'abc', rawId: bytes('abc'), type: 'public-key', authenticatorAttachment: 'platform', response: { clientDataJSON: bytes('c'), authenticatorData: bytes('a'), signature: bytes('s'), userHandle: null } }
const challenge = (mode) => ({ needed: true, mode, challenge_id: 5, options: { challenge: 'AAAA', allowCredentials: [{ type: 'public-key', id: 'YWJj' }] } })

function Punch({ onDone = () => {}, onError = () => {} }) {
  const { run, prompt } = usePunch({ onDone, onError })
  return <><button type="button" onClick={() => run('check-in')}>Go</button>{prompt}</>
}

describe('phone check-in', () => {
  const credentials = { get: vi.fn(), create: vi.fn() }

  beforeEach(() => {
    Object.values(authService).forEach((fn) => fn.mockReset())
    credentials.get.mockReset()
    credentials.create.mockReset()
    vi.stubGlobal('PublicKeyCredential', function PublicKeyCredential() {})
    Object.defineProperty(navigator, 'credentials', { value: credentials, configurable: true })
    authService.attendanceAction.mockResolvedValue({ state: 'working' })
  })
  afterEach(() => vi.unstubAllGlobals())

  it('asks the phone first and sends its answer with the punch', async () => {
    authService.getPunchChallenge.mockResolvedValue(challenge('block'))
    credentials.get.mockResolvedValue(signed)
    render(<Punch />)
    fireEvent.click(screen.getByRole('button', { name: 'Go' }))
    await waitFor(() => expect(authService.attendanceAction).toHaveBeenCalled())
    expect(authService.getPunchChallenge).toHaveBeenCalledWith('check_in')
    const [, sent] = authService.attendanceAction.mock.calls[0]
    expect(sent.phone.challenge_id).toBe(5)
    expect(sent.phone.credential.response.signature).toBe('cw')
  })

  it('does not punch when a required check is cancelled, and offers no way round it', async () => {
    authService.getPunchChallenge.mockResolvedValue(challenge('block'))
    credentials.get.mockRejectedValue(new Error('cancelled'))
    render(<Punch />)
    fireEvent.click(screen.getByRole('button', { name: 'Go' }))
    expect(await screen.findByText('The phone check was not completed.')).toBeTruthy()
    expect(screen.queryByRole('button', { name: 'Continue without it' })).toBeNull()
    expect(authService.attendanceAction).not.toHaveBeenCalled()
  })

  it('lets a flagged punch continue without the phone', async () => {
    authService.getPunchChallenge.mockResolvedValue(challenge('flag'))
    credentials.get.mockRejectedValue(new Error('cancelled'))
    render(<Punch />)
    fireEvent.click(screen.getByRole('button', { name: 'Go' }))
    fireEvent.click(await screen.findByRole('button', { name: 'Continue without it' }))
    await waitFor(() => expect(authService.attendanceAction).toHaveBeenCalledWith('check-in', {}))
    expect(credentials.get).toHaveBeenCalledTimes(1)
  })

  it('tells the employee when nothing asks for the phone yet, and only then', async () => {
    const mine = (mode) => ({ mode, status: 'ready', phones_only: true, exemption: null, phones: [] })
    authService.getMyPhones.mockResolvedValue(mine('off'))
    const first = render(<PhoneCard />)
    expect(await screen.findByText(/not switched on yet/)).toBeTruthy()
    first.unmount()
    authService.getMyPhones.mockResolvedValue(mine('flag'))
    render(<PhoneCard />)
    await screen.findByRole('button', { name: 'Set up this phone' })
    expect(screen.queryByText(/not switched on yet/)).toBeNull()
  })

  it('warns the administrator about groups where the check is off', async () => {
    authService.listAccessPhones.mockResolvedValue({ phones: [], exemptions: [], employees: [], without: [] })
    const open = vi.fn()
    const groups = [{ id: 1, name: 'Everyone', member_count: 5, phone_mode: 'off' }, { id: 2, name: 'Office', member_count: 1, phone_mode: 'flag' }, { id: 3, name: 'Empty', member_count: 0, phone_mode: 'off' }]
    const view = render(<PhonesTab onChanged={() => {}} enabled groups={groups} onOpenGroups={open} />)
    expect(await screen.findByText('The phone check is Off')).toBeTruthy()
    expect(view.container.textContent).toContain('does not ask for a phone in Everyone.')
    fireEvent.click(screen.getByRole('button', { name: 'Open Groups' }))
    expect(open).toHaveBeenCalled()
    view.rerender(<PhonesTab onChanged={() => {}} enabled groups={groups.slice(1)} onOpenGroups={open} />)
    expect(screen.queryByText('The phone check is Off')).toBeNull()
    view.rerender(<PhonesTab onChanged={() => {}} enabled={false} groups={groups.slice(1)} onOpenGroups={open} />)
    expect(screen.getByText('All access rules are switched off')).toBeTruthy()
  })

  it('sets up a phone after the password, sending only what the phone answered', async () => {
    authService.getMyPhones.mockResolvedValue({ mode: 'flag', status: 'none', phones_only: true, exemption: null, phones: [] })
    authService.getPhoneSetupOptions.mockResolvedValue({ challenge_id: 9, options: { challenge: 'AAAA', user: { id: 'AAAA', name: 'e@x', displayName: 'E' }, excludeCredentials: [] } })
    credentials.create.mockResolvedValue({ ...signed, response: { clientDataJSON: bytes('c'), attestationObject: bytes('o'), getTransports: () => ['internal'] } })
    authService.savePhone.mockResolvedValue({})
    render(<PhoneCard />)
    fireEvent.click(await screen.findByRole('button', { name: 'Set up this phone' }))
    fireEvent.change(screen.getByLabelText(/Your password/), { target: { value: 'typed-by-the-user' } })
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
    await waitFor(() => expect(authService.savePhone).toHaveBeenCalled())
    const [saved] = authService.savePhone.mock.calls[0]
    expect(saved.challenge_id).toBe(9)
    expect(JSON.stringify(saved)).not.toContain('typed-by-the-user')
  })
})
