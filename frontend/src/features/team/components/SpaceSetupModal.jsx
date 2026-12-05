import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Input, Modal, Select } from '../../../components/ui'
import { FIELD_TYPES, PRIORITIES, ruleText, STATUSES, statusLabel, TRIGGERS } from '../teamTasks'

const ACTIONS = [['assign', 'Assign a person'], ['priority', 'Set the priority'], ['tag', 'Add a tag'], ['checklist', 'Add a checklist item'], ['tell_leads', 'Tell the department leads']]

/** What a department lead sets up for one space: steps, fields, rules, and the saved templates. */
export function SpaceSetupModal({ space, setup, onClose, onChanged }) {
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const [step, setStep] = useState({ name: '', base: 'in_progress' })
  const [field, setField] = useState({ name: '', type: 'text', options: '' })
  const [rule, setRule] = useState({ trigger: 'created', action: 'assign', action_value: '' })

  async function run(action, after) {
    setBusy(true)
    setFailure(null)
    try {
      await action()
      after?.()
      onChanged()
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }

  const rows = (items, text, remove) => (
    <ul className="team-subtasks">
      {items.map((item) => (
        <li key={item.id}>
          <span>{text(item)}</span>
          <Button type="button" variant="ghost" size="sm" disabled={busy} aria-label={`Remove ${text(item)}`} onClick={() => run(() => remove(item.id))}>Remove</Button>
        </li>
      ))}
    </ul>
  )
  const people = space.members.filter((person) => person.is_active)
  const needsValue = rule.action !== 'tell_leads'

  return (
    <Modal open onClose={onClose} title="Set up this department">
      <div className="team-setup">
        <ApiErrorMessage error={failure} />

        <section>
          <h3>Your own statuses</h3>
          <p className="team-meta">A named step inside one of the five statuses, for example “Client approval” inside In review.</p>
          {rows(setup.statuses, (item) => `${item.name} (in ${statusLabel(item.base)})`, authService.deleteTeamStatus)}
          <form className="team-inline" onSubmit={(event) => { event.preventDefault(); run(() => authService.addTeamStatus(space.id, { ...step, name: step.name.trim() }), () => setStep({ ...step, name: '' })) }}>
            <Input aria-label="Name of the status" placeholder="Name" maxLength={30} value={step.name} onChange={(event) => setStep({ ...step, name: event.target.value })} />
            <Select aria-label="Inside which status" value={step.base} onChange={(event) => setStep({ ...step, base: event.target.value })}>
              {STATUSES.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </Select>
            <Button type="submit" variant="secondary" disabled={busy || !step.name.trim()}>Add status</Button>
          </form>
        </section>

        <section>
          <h3>Extra fields</h3>
          {rows(setup.fields, (item) => `${item.name} (${FIELD_TYPES.find(([key]) => key === item.type)?.[1]}${item.options.length ? `: ${item.options.join(', ')}` : ''})`, authService.deleteTeamField)}
          <form className="team-inline" onSubmit={(event) => { event.preventDefault(); run(() => authService.addTeamField(space.id, { name: field.name.trim(), type: field.type, options: field.type === 'choice' ? field.options.split(',').map((word) => word.trim()).filter(Boolean) : [] }), () => setField({ name: '', type: 'text', options: '' })) }}>
            <Input aria-label="Name of the field" placeholder="Name" maxLength={40} value={field.name} onChange={(event) => setField({ ...field, name: event.target.value })} />
            <Select aria-label="Type of field" value={field.type} onChange={(event) => setField({ ...field, type: event.target.value })}>
              {FIELD_TYPES.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </Select>
            {field.type === 'choice' && <Input aria-label="Choices, separated by commas" placeholder="Choices, separated by commas" value={field.options} onChange={(event) => setField({ ...field, options: event.target.value })} />}
            <Button type="submit" variant="secondary" disabled={busy || !field.name.trim()}>Add field</Button>
          </form>
          <p className="team-meta">Removing a field also removes what was typed into it.</p>
        </section>

        <section>
          <h3>Rules</h3>
          {rows(setup.automations, (item) => ruleText(item, space.members), authService.deleteTeamAutomation)}
          <form className="team-inline" onSubmit={(event) => { event.preventDefault(); run(() => authService.addTeamAutomation(space.id, { ...rule, action_value: needsValue ? rule.action_value.trim() : null }), () => setRule({ ...rule, action_value: '' })) }}>
            <Select aria-label="When" value={rule.trigger} onChange={(event) => setRule({ ...rule, trigger: event.target.value })}>
              {TRIGGERS.map(([key, label]) => <option key={key} value={key}>When {label}</option>)}
            </Select>
            <Select aria-label="Then" value={rule.action} onChange={(event) => setRule({ ...rule, action: event.target.value, action_value: '' })}>
              {ACTIONS.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </Select>
            {rule.action === 'assign' && (
              <Select aria-label="Person" value={rule.action_value} onChange={(event) => setRule({ ...rule, action_value: event.target.value })}>
                <option value="">Choose a person</option>
                {people.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
              </Select>
            )}
            {rule.action === 'priority' && (
              <Select aria-label="Priority" value={rule.action_value} onChange={(event) => setRule({ ...rule, action_value: event.target.value })}>
                <option value="">Choose a priority</option>
                {PRIORITIES.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
              </Select>
            )}
            {(rule.action === 'tag' || rule.action === 'checklist') && <Input aria-label={rule.action === 'tag' ? 'Tag' : 'Checklist item'} maxLength={rule.action === 'tag' ? 30 : 160} value={rule.action_value} onChange={(event) => setRule({ ...rule, action_value: event.target.value })} />}
            <Button type="submit" variant="secondary" disabled={busy || (needsValue && !rule.action_value.trim())}>Add rule</Button>
          </form>
        </section>

        <section>
          <h3>Templates</h3>
          {setup.templates.length === 0 ? <p className="team-meta">Open a task and choose “Save as template”.</p> : rows(setup.templates, (item) => item.name, authService.deleteTeamTemplate)}
        </section>
      </div>
    </Modal>
  )
}
