import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { describe, expect, it } from 'vitest'
import { WorkPanel } from './WorkPanel'

const show = (work) => render(<MemoryRouter><WorkPanel work={work} employeeId={7} /></MemoryRouter>)

describe('WorkPanel', () => {
  it('shows the agency and the team spaces side by side, with a link to each', () => {
    show({
      tied_agency: null,
      assignments: [{ agency: 'Northwind', since: '2026-11-01' }],
      team_spaces: [
        { id: 3, name: 'Web', archived: false, is_lead: true, open_tasks: 2 },
        { id: 4, name: 'Ads', archived: true, is_lead: false, open_tasks: 1 },
      ],
    })

    expect(screen.getByText('Northwind since 2026-11-01')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Web' })).toHaveAttribute('href', '/team/spaces/3')
    expect(screen.getByText('Department lead')).toBeInTheDocument()
    expect(screen.getByText('Archived')).toBeInTheDocument()
    expect(screen.getByText('2 open tasks')).toBeInTheDocument()
    expect(screen.getByText('1 open task')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Their team tasks and hours' })).toHaveAttribute('href', '/team/people/7')
  })

  it('says plainly when there is nothing on either side', () => {
    show({ tied_agency: null, assignments: [], team_spaces: [] })

    expect(screen.getByText('Not assigned to an agency')).toBeInTheDocument()
    expect(screen.getByText('Not in any department')).toBeInTheDocument()
    expect(screen.queryByRole('link')).not.toBeInTheDocument()
  })

  it('names the agency an employee is tied to', () => {
    show({ tied_agency: 'Acme', assignments: [], team_spaces: [] })
    expect(screen.getByText('Acme (tied to this agency)')).toBeInTheDocument()
  })

  it('renders nothing for an older response without it', () => {
    const { container } = show(undefined)
    expect(container).toBeEmptyDOMElement()
  })
})
