import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { useState } from 'react'
import { describe, expect, it } from 'vitest'
import { ServiceLineFields } from './ServiceLineFields'
import { isGhlWork } from './serviceCatalog'

const catalog = {
  lines: [{ key: 'ghl', label: 'GoHighLevel' }, { key: 'meta_ads', label: 'Meta ads' }],
  types: [
    { key: 'workflow', label: 'Workflow / automation', fields: [] },
    { key: 'meta_ads', label: 'Meta ads campaign', line: 'meta_ads', fields: [{ key: 'goal', label: 'Goal', type: 'select', required: true, ticket: true, options: { leads: 'Leads' } }] },
  ],
}

function Form({ defaultService, start = null }) {
  const [value, setValue] = useState({ serviceType: start, details: {} })
  return <ServiceLineFields catalog={catalog} scope="project" serviceType={value.serviceType} details={value.details} defaultService={defaultService} onChange={setValue} />
}

const serviceNames = () => Array.from(screen.getByLabelText(/^Service/).options).map((option) => option.textContent)

describe('ServiceLineFields', () => {
  it('starts on GoHighLevel and lists only its services', () => {
    render(<Form />)
    expect(screen.getByLabelText('Kind of work')).toHaveValue('ghl')
    expect(serviceNames()).toEqual(['Choose a service', 'Workflow / automation'])
  })

  it('shows the chosen kind of work and clears a service of another kind', async () => {
    const user = userEvent.setup()
    render(<Form start="workflow" />)
    await user.selectOptions(screen.getByLabelText('Kind of work'), 'meta_ads')
    expect(screen.getByLabelText(/^Service/)).toHaveValue('')
    expect(serviceNames()).toEqual(['Choose a service', 'Meta ads campaign'])
    await user.selectOptions(screen.getByLabelText(/^Service/), 'meta_ads')
    expect(screen.getByLabelText(/Goal/)).toBeInTheDocument()
  })

  it('starts on the line of the given service, and follows a service already chosen', () => {
    const { unmount } = render(<Form defaultService="meta_ads" />)
    expect(screen.getByLabelText('Kind of work')).toHaveValue('meta_ads')
    unmount()
    render(<Form start="meta_ads" />)
    expect(screen.getByLabelText('Kind of work')).toHaveValue('meta_ads')
  })

  it('counts work as GoHighLevel when it names no service or any GHL one', () => {
    expect(isGhlWork(catalog, [])).toBe(true)
    expect(isGhlWork(catalog, ['meta_ads', 'workflow'])).toBe(true)
    expect(isGhlWork(catalog, ['meta_ads'])).toBe(false)
  })
})
