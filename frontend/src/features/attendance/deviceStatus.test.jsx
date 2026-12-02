import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({ getBrowserTrackingStatus: vi.fn() }))
vi.mock('../../auth/authService', () => ({ authService: api }))

const { DeviceStatus } = await import('./components/DeviceStatus')

const open = (access) => render(<MemoryRouter><DeviceStatus access={access} /></MemoryRouter>)

beforeEach(() => api.getBrowserTrackingStatus.mockResolvedValue({ extension_required: false }))

describe('My devices on the home page', () => {
  it('shows what is missing with a button to the right set-up card', async () => {
    open({ computer: { mode: 'flag', status: 'none', session: false }, phone: { mode: 'off', status: 'ready' } })

    expect(await screen.findByText('1 to fix')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Turn it on' })).toHaveAttribute('href', '/my-work/attendance#work-computer')
    expect(screen.getByText('Not set up')).toBeInTheDocument()
    expect(screen.getByText('Connected')).toBeInTheDocument()
  })

  it('says a device waits for approval and asks for nothing more', async () => {
    open({ computer: { mode: 'block', status: 'pending', session: false }, phone: { mode: 'block', status: 'ready' } })

    expect(await screen.findByText('Waiting for approval')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Turn it on' })).toBeNull()
  })

  it('says all set when everything is connected, and keeps a device that is not required yet quiet', async () => {
    open({ computer: { mode: 'block', status: 'ready', session: true }, phone: { mode: 'off', status: 'none' } })

    expect(await screen.findByText('All set')).toBeInTheDocument()
    expect(screen.getByText(/It is not required yet/)).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Turn it on' })).toHaveAttribute('href', '/my-work/attendance#my-phone')
  })

  it('shows the browser extension when the company requires it', async () => {
    api.getBrowserTrackingStatus.mockResolvedValue({ extension_required: true, consented: true, extension_connected: false, extension_install_url: 'https://example.test/ext' })
    open({ computer: { mode: 'off', status: 'ready', session: false }, phone: { mode: 'off', status: 'ready' } })

    expect(await screen.findByText('Not connected')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Install the extension' })).toHaveAttribute('href', 'https://example.test/ext')
  })

  it('shows nothing when there is no device information', () => {
    const { container } = open(undefined)
    expect(container).toBeEmptyDOMElement()
  })
})
