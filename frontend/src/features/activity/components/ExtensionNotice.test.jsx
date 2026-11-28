import { render, screen, waitFor } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const authService = { getBrowserTrackingStatus: vi.fn() }
vi.mock('../../../auth/authService', () => ({ authService }))

const { ExtensionNotice } = await import('./ExtensionNotice')

const status = (extra) => ({ consented: true, extension_required: true, extension_connected: false, extension_install_url: null, ...extra })

describe('ExtensionNotice', () => {
  beforeEach(() => authService.getBrowserTrackingStatus.mockReset())

  it('says how to connect, with the install link, while the required extension is missing', async () => {
    authService.getBrowserTrackingStatus.mockResolvedValue(status({ extension_install_url: 'https://store.example.com/digikon' }))
    render(<ExtensionNotice />)
    expect(await screen.findByText('Connect the browser extension to start work')).toBeTruthy()
    expect(screen.getByRole('link', { name: 'Install the extension' }).getAttribute('href')).toBe('https://store.example.com/digikon')
  })

  it.each([
    ['it is connected', { extension_connected: true }],
    ['it is not required', { extension_required: false }],
  ])('shows nothing when %s', async (_, extra) => {
    authService.getBrowserTrackingStatus.mockResolvedValue(status(extra))
    const { container } = render(<ExtensionNotice />)
    await waitFor(() => expect(authService.getBrowserTrackingStatus).toHaveBeenCalled())
    expect(container.textContent).toBe('')
  })

  it('asks for the notice first when it was not accepted', async () => {
    authService.getBrowserTrackingStatus.mockResolvedValue(status({ consented: false }))
    render(<ExtensionNotice />)
    expect(await screen.findByText('Accept the work activity notice to start work')).toBeTruthy()
  })
})
