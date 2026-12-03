import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AuthContext } from '../../../auth/AuthContext'
import { PortalContext } from '../PortalContext'
import { LoginPage } from './LoginPage'

describe('LoginPage second step', () => {
  beforeEach(() => vi.stubGlobal('matchMedia', () => ({ matches: false })))
  afterEach(() => vi.unstubAllGlobals())

  it('asks for the code only when the server says the account needs it, then sends it', async () => {
    const needed = Object.assign(new Error('Enter the code from your authenticator app.'), { payload: { two_factor_required: true } })
    const signIn = vi.fn().mockRejectedValueOnce(needed).mockResolvedValue({ role: 'admin' })
    const user = userEvent.setup()
    render(
      <MemoryRouter>
        <AuthContext.Provider value={{ signIn }}>
          <PortalContext.Provider value={null}><LoginPage /></PortalContext.Provider>
        </AuthContext.Provider>
      </MemoryRouter>,
    )
    expect(screen.queryByLabelText(/authenticator app/)).toBeNull()
    await user.type(screen.getByLabelText(/Work email/), 'qa-admin@example.test')
    await user.type(screen.getByLabelText(/^Password/), 'made-up-for-test')
    await user.click(screen.getByRole('button', { name: 'Sign in' }))
    await user.type(await screen.findByLabelText(/authenticator app/), '123456')
    await user.click(screen.getByRole('button', { name: 'Sign in' }))

    expect(signIn).toHaveBeenLastCalledWith(expect.objectContaining({ code: '123456' }))
  })
})
