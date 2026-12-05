import { render, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { useAuth } from './useAuth'

const api = { isMockMode: false, getCurrentUser: vi.fn() }
vi.mock('./authService', () => ({ authService: api, isKnownRole: () => true }))

const { AuthProvider } = await import('./AuthProvider')

function Flags() {
  const { user } = useAuth()
  return user ? <p>ads {String(user.handles_ads)}, manages {String(user.manages_agencies)}</p> : null
}

describe('session', () => {
  it('keeps the flags that decide which menu entries a person gets', async () => {
    api.getCurrentUser.mockResolvedValue({ user: { id: 1, role: 'employee', handles_ads: true, manages_agencies: true } })
    render(<AuthProvider><Flags /></AuthProvider>)

    expect(await screen.findByText('ads true, manages true')).toBeInTheDocument()
  })
})
