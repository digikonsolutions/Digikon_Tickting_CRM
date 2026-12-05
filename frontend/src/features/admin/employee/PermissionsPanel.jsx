import { useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Alert, Button } from '../../../components/ui'

// What each permission lets an employee do. The keys are App\Services\Support\StaffCapability::ALL.
const PERMISSIONS = [
  { key: 'builder', label: 'Builder', help: 'Does the work on support tickets.' },
  { key: 'qa', label: 'QA', help: 'Reviews finished work and records the result.' },
  { key: 'triage', label: 'Triage', help: 'Sorts new tickets and passes them on.', dispatch: true },
  { key: 'delivery_manager', label: 'Delivery manager', help: 'Approves scope and sends quotes.', dispatch: true },
  { key: 'finance', label: 'Finance', help: 'Sends and manages quotes.' },
  { key: 'agency_manager', label: 'Agency manager', help: 'Sees the day and the monthly salary of the people in the agencies they are account manager of. Not a support permission.' },
]

/**
 * The two jobs of looking after others, side by side: agency manager (client agencies) and department lead (internal
 * departments). Neither is changed here; each links to where the admin sets it.
 */
function Responsibilities({ work, isManager }) {
  const agencies = work.managed_agencies ?? []
  const led = (work.team_spaces ?? []).filter((space) => space.is_lead && !space.archived)
  return (
    <section className="emp-roles" aria-label="What they look after">
      <h3>What they look after</h3>
      <div>
        <h4>Client agencies they manage</h4>
        {agencies.length === 0 ? <p className="ui-field-help">None.{isManager && ' They have the Agency manager permission but no agency yet, so their Managed team screen is empty.'}</p> : (
          <ul>{agencies.map((agency) => <li key={agency.id}><Link to={`/admin/agencies/${agency.id}`}>{agency.name}</Link></li>)}</ul>
        )}
        {agencies.length > 0 && !isManager && <Alert variant="warning">They are account manager here but the Agency manager permission is off, so they cannot open the Managed team screen.</Alert>}
        <p className="ui-field-help">Change it on the agency: <Link to="/admin/agencies">Agencies</Link>, Edit agency, Account manager.</p>
      </div>
      <div>
        <h4>Internal departments they lead</h4>
        {led.length === 0 ? <p className="ui-field-help">None.</p> : (
          <ul>{led.map((space) => <li key={space.id}><Link to={`/team/spaces/${space.id}`}>{space.name}</Link></li>)}</ul>
        )}
        <p className="ui-field-help">Change it in the department: <Link to="/team/spaces">Departments</Link>, open one, Members, tick Department lead.</p>
      </div>
    </section>
  )
}

/** Which support permissions this employee holds. Saved on its own, apart from the rest of the profile. */
export function PermissionsPanel({ employee, onSaved }) {
  const [held, setHeld] = useState(employee.staff_capabilities ?? [])
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState(null)
  const saved = employee.staff_capabilities ?? []
  const changed = PERMISSIONS.some(({ key }) => held.includes(key) !== saved.includes(key))
  const toggle = (key) => setHeld((current) => (current.includes(key) ? current.filter((item) => item !== key) : [...current, key]))

  async function save() {
    setSaving(true)
    setError(null)
    try {
      const { person } = await authService.setStaffCapabilities(employee.id, held)
      setHeld(person.capabilities)
      onSaved(person.capabilities)
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className="emp-permissions">
      <fieldset>
        <legend>Permissions</legend>
        <p className="ui-field-help">Choose what this employee may do with support tickets and agencies. Their own project work does not need any of these.</p>
        <ul>
          {PERMISSIONS.map((item) => (
            <li key={item.key}>
              <label>
                <input type="checkbox" checked={held.includes(item.key)} onChange={() => toggle(item.key)} aria-describedby={`perm-${item.key}`} />
                <strong>{item.label}</strong>
              </label>
              <p className="ui-field-help" id={`perm-${item.key}`}>{item.help}{item.dispatch && !employee.employee_dispatch ? ' Not in effect yet: only administrators sort and assign tickets.' : ''}</p>
            </li>
          ))}
        </ul>
      </fieldset>
      {!employee.employee_dispatch && held.some((key) => PERMISSIONS.find((item) => item.key === key)?.dispatch) && (
        <Alert variant="info">Triage and Delivery manager start working only when employee dispatch is switched on for the whole system.</Alert>
      )}
      <ApiErrorMessage error={error} />
      <div><Button type="button" onClick={save} loading={saving} disabled={!changed || saving}>Save permissions</Button></div>
      {employee.work && <Responsibilities work={employee.work} isManager={saved.includes('agency_manager')} />}
    </div>
  )
}
