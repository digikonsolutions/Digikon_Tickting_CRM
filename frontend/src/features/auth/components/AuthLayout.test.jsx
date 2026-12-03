import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it } from 'vitest'
import { PortalContext } from '../PortalContext'
import { AuthLayout } from './AuthLayout'

const brand = { slug: 'northwind', display_name: 'Northwind', tagline: 'Websites that work', logo_url: null, favicon_url: null, primary_color: '#0F766E', support_email: 'help@northwind.test' }

function renderLayout(portal, props = {}) {
  return render(
    <MemoryRouter>
      <PortalContext.Provider value={portal}>
        <AuthLayout title="Sign in" description="Use your account." footer={<a href="/x">Back</a>} {...props}>
          <button type="button">Sign in</button>
        </AuthLayout>
      </PortalContext.Provider>
    </MemoryRouter>,
  )
}

describe('AuthLayout', () => {
  it('is one centred card with no side panel or product preview', () => {
    const { container } = renderLayout(null)

    expect(container.querySelectorAll('.auth-card')).toHaveLength(1)
    expect(container.querySelector('aside, .auth-showcase, .auth-preview-card')).toBeNull()
    expect(screen.getByRole('button', { name: 'Sign in' })).toBeInTheDocument()
  })

  it('on the default pages shows the Digikon Solutions logo and name, never an agency', () => {
    const { container } = renderLayout(null)

    expect(screen.getAllByAltText('Digikon Solutions').length).toBe(1)
    expect(container.textContent).toContain(`© ${new Date().getFullYear()} Digikon Solutions`)
    expect(container.textContent).not.toMatch(/clienthub|northwind/i)
    expect(container.querySelector('.auth-card')).toHaveAttribute('aria-label', 'Digikon Solutions account access')
    expect(container.querySelector('a.auth-brand')).toHaveAttribute('href', '/login')
  })

  it('in agency mode shows the agency and never the platform', () => {
    const { container } = renderLayout({ slug: 'northwind', brand })

    expect(container.textContent).toMatch(/Northwind/)
    expect(container.textContent).toMatch(/Websites that work/)
    expect(container.textContent).toContain(`© ${new Date().getFullYear()} Northwind`)
    expect(container.textContent).not.toMatch(/digikon|clienthub/i)
    expect(container.querySelector('.auth-card')).toHaveAttribute('aria-label', 'Northwind account access')
    expect(screen.queryByAltText('Digikon Solutions')).toBeNull()
  })

  it('links the agency mark to its own portal login, not the platform login', () => {
    const { container } = renderLayout({ slug: 'northwind', brand })

    expect(container.querySelector('a.auth-brand')).toHaveAttribute('href', '/a/northwind/login')
  })

  it('uses the logo image, with the agency name as its text alternative, when there is one', () => {
    renderLayout({ slug: 'northwind', brand: { ...brand, logo_url: 'https://cdn.example.test/logo.png' } })

    expect(screen.getByAltText('Northwind')).toBeInTheDocument()
  })

  it('offers the support email only when the agency set one', () => {
    const { container, rerender } = renderLayout({ slug: 'northwind', brand })
    expect(container.querySelector('a[href="mailto:help@northwind.test"]')).not.toBeNull()

    rerender(
      <MemoryRouter>
        <PortalContext.Provider value={{ slug: 'northwind', brand: { ...brand, support_email: null } }}>
          <AuthLayout title="Sign in"><span /></AuthLayout>
        </PortalContext.Provider>
      </MemoryRouter>,
    )
    expect(container.querySelector('a[href^="mailto:"]')).toBeNull()
  })
})
