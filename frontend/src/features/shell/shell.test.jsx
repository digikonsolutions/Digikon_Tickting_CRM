import { act, fireEvent, render, screen } from '@testing-library/react'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const api = vi.hoisted(() => ({
  listAgencyProjects: vi.fn(),
  listAgencyTickets: vi.fn(),
}))
vi.mock('../../auth/authService', () => ({ authService: api }))

const { CommandPalette } = await import('./CommandPalette')
const { CreateMenu } = await import('./CreateMenu')

const PAGES = [
  { to: '/agency/dashboard', label: 'Dashboard', icon: 'dashboard' },
  { to: '/agency/projects', label: 'Projects', icon: 'briefcase' },
  { to: '/agency/tickets', label: 'Tickets', icon: 'ticket' },
]

function Where() {
  const location = useLocation()
  return <p data-testid="where">{location.pathname}{location.search}</p>
}

function renderShell(role = 'agency_owner') {
  return render(
    <MemoryRouter initialEntries={['/agency/dashboard']}>
      <CommandPalette role={role} pages={PAGES} />
      <CreateMenu role={role} />
      <Routes><Route path="*" element={<Where />} /></Routes>
    </MemoryRouter>,
  )
}

describe('command palette', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.listAgencyProjects.mockResolvedValue({ projects: [{ id: 4, title: 'Website rebuild', client_name: 'Cara Co' }] })
    api.listAgencyTickets.mockResolvedValue({ tickets: [{ id: 9, key: 'NW-12', title: 'Fix the website header', project: { title: 'Website rebuild' } }] })
  })
  afterEach(() => vi.useRealTimers())

  it('opens with Ctrl+K, filters pages, and goes to the one picked with Enter', () => {
    renderShell()
    fireEvent.keyDown(document, { key: 'k', ctrlKey: true })
    const input = screen.getByRole('combobox', { name: 'Search' })
    expect(input).toHaveFocus()
    fireEvent.change(input, { target: { value: 'tick' } })
    expect(screen.getByRole('option', { name: /Tickets/ })).toHaveAttribute('aria-selected', 'true')
    expect(screen.queryByRole('option', { name: /Dashboard/ })).toBeNull()
    fireEvent.keyDown(input, { key: 'Enter' })
    expect(screen.getByTestId('where')).toHaveTextContent('/agency/tickets')
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('searches projects and tickets once typing pauses, and opens a ticket by its key', async () => {
    vi.useFakeTimers()
    renderShell()
    fireEvent.click(screen.getByRole('button', { name: /Search or jump to/ }))
    fireEvent.change(screen.getByRole('combobox', { name: 'Search' }), { target: { value: 'website' } })
    expect(api.listAgencyProjects).not.toHaveBeenCalled()
    await act(async () => { await vi.advanceTimersByTimeAsync(300) })
    expect(api.listAgencyProjects).toHaveBeenCalledWith({ search: 'website', perPage: 5 })
    expect(api.listAgencyTickets.mock.calls[0][0].get('search')).toBe('website')
    fireEvent.click(screen.getByRole('option', { name: /Fix the website header/ }))
    expect(screen.getByTestId('where')).toHaveTextContent('/tickets/NW-12')
  })

  it('closes with Escape and offers to create things', () => {
    renderShell()
    fireEvent.keyDown(document, { key: 'k', metaKey: true })
    expect(screen.getByRole('option', { name: /Create project/ })).toBeInTheDocument()
    fireEvent.keyDown(screen.getByRole('combobox', { name: 'Search' }), { key: 'Escape' })
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('does not search the server for people outside an agency', () => {
    renderShell('admin')
    fireEvent.keyDown(document, { key: 'k', ctrlKey: true })
    expect(screen.getByRole('combobox', { name: 'Search' })).toHaveAttribute('placeholder', 'Type a page name')
  })
})

describe('create menu', () => {
  it('lists what this role can create', () => {
    renderShell('agency_client')
    fireEvent.click(screen.getByRole('button', { name: 'Create' }))
    expect(screen.getByRole('menuitem', { name: 'Ticket' })).toHaveAttribute('href', '/agency/tickets?new=1')
    expect(screen.queryByRole('menuitem', { name: 'Project' })).toBeNull()
  })

  it('shows nothing for a role that creates nothing here', () => {
    renderShell('employee')
    expect(screen.queryByRole('button', { name: 'Create' })).toBeNull()
  })
})
