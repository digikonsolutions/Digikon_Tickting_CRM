import { useCallback, useState } from 'react'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Badge, Button, Card, EmptyState, Input, Modal, Select, Skeleton, Textarea, useToast } from '../../../../components/ui'
import { dateLabel } from '../../attendanceFormat'

const STATE = { pending: ['Waiting for approval', 'warning'], approved: ['Approved', 'success'], revoked: ['Switched off', 'slate'] }
const day = (iso) => dateLabel(String(iso).slice(0, 10), { month: 'short', day: 'numeric' })
const firstError = (reason) => Object.values(reason.errors ?? {}).flat()[0] ?? reason.message
const NOBODY = { user_id: '', kind: 'phone', reason: '', ends_on: '' }

/** Says plainly when nothing asks for a phone yet, however many are approved. */
function CheckOffNotice({ enabled, groups, onOpenGroups }) {
  // A group nobody is in changes nothing, so it is not worth a warning.
  const off = groups.filter((group) => group.member_count > 0 && (group.phone_mode ?? 'off') === 'off')
  if (enabled && off.length === 0) return null
  return (
    <Alert variant="warning" title={enabled ? 'The phone check is Off' : 'All access rules are switched off'}>
      {enabled
        ? <>Check-in does not ask for a phone in {off.map((group) => group.name).join(', ')}. Under Groups, set “Phone check rule” to Flag and save.</>
        : 'Check-in does not ask for a phone. Turn the rules on at the top of this page.'}
      {enabled && <div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={onOpenGroups}>Open Groups</Button></div>}
    </Alert>
  )
}

/** Admin → Attendance → Access → Phones: approve new phones, switch them off, and excuse people without one. */
export function PhonesTab({ onChanged, enabled = true, groups = [], onOpenGroups }) {
  const { showToast } = useToast()
  const load = useCallback(() => authService.listAccessPhones(), [])
  const { data, error, reload } = useAsync(load)
  const [revoking, setRevoking] = useState(null)
  const [reason, setReason] = useState('')
  const [form, setForm] = useState(NOBODY)
  const [showOff, setShowOff] = useState(false)

  async function act(task, message) {
    try {
      await task()
      showToast(message)
      await reload()
      onChanged()
      return true
    } catch (failure) {
      showToast(firstError(failure))
      return false
    }
  }

  if (error && !data) return <Alert variant="error" title="Could not load the phones">{error.message}</Alert>
  if (!data) return <Skeleton variant="card" />
  const phones = data.phones.filter((phone) => showOff || phone.state !== 'revoked')

  return (
    <>
      <CheckOffNotice enabled={enabled} groups={groups} onOpenGroups={onOpenGroups} />
      <Card title="Phones"description="Approve a phone only after checking, in person or on a call, that it is that employee's. Approving a new one switches the old one off.">
        <label className="att-check"><input type="checkbox" checked={showOff} onChange={(event) => setShowOff(event.target.checked)} /> Show switched-off phones</label>
        {phones.length === 0 ? <EmptyState title="No phones yet">Employees add one on their attendance page.</EmptyState> : (
          <ul className="att-devices">
            {phones.map((phone) => (
              <li key={phone.id}>
                <span className="att-devices-main">
                  <strong>{phone.employee.name}: {phone.kind === 'computer' ? 'Work computer, ' : ''}{phone.label} <Badge variant={STATE[phone.state][1]}>{STATE[phone.state][0]}</Badge></strong>
                  <small className="att-muted">Added {day(phone.added_at)}{phone.last_used_at ? ` · last used ${day(phone.last_used_at)}` : ''}{phone.synced ? ' · synced to their phone account' : ''}{phone.revoke_reason ? ` · ${phone.revoke_reason}` : ''}</small>
                </span>
                <span className="att-review-actions">
                  {phone.state === 'pending' && <Button type="button" size="sm" aria-label={`Approve the phone of ${phone.employee.name}`} onClick={() => act(() => authService.approvePhone(phone.id), 'Phone approved.')}>Approve</Button>}
                  {phone.state !== 'revoked' && <Button type="button" size="sm" variant="secondary" aria-label={`Switch off the phone of ${phone.employee.name}`} onClick={() => { setRevoking(phone); setReason('') }}>Switch off</Button>}
                </span>
              </li>
            ))}
          </ul>
        )}
      </Card>

      <Card title="Excused from the phone check" description="For someone without a suitable phone. Their punches are accepted and shown for review.">
        {data.exemptions.length > 0 && (
          <ul className="att-devices">
            {data.exemptions.map((item) => (
              <li key={item.id}>
                <span className="att-devices-main"><strong>{item.employee.name}{item.kind === 'computer' ? ' (work computer)' : ''}</strong><small className="att-muted">{item.reason}{item.ends_on ? ` · until ${day(item.ends_on)}` : ' · no end date'}</small></span>
                <Button type="button" size="sm" variant="secondary" onClick={() => act(() => authService.endPhoneExemption(item.id), 'Exemption ended.')}>End</Button>
              </li>
            ))}
          </ul>
        )}
        <form className="ui-form att-form" onSubmit={async (event) => { event.preventDefault(); if (await act(() => authService.grantPhoneExemption({ user_id: Number(form.user_id), kind: form.kind, reason: form.reason.trim(), ends_on: form.ends_on || null }), 'Excused.')) setForm(NOBODY) }}>
          <Select id="ex-who" label="Employee" value={form.user_id} onChange={(event) => setForm({ ...form, user_id: event.target.value })}>
            <option value="">Choose…</option>
            {data.employees.map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
          </Select>
          <Select id="ex-kind" label="Excused from" value={form.kind} onChange={(event) => setForm({ ...form, kind: event.target.value })}>
            <option value="phone">The phone check</option>
            <option value="computer">The work computer rule</option>
          </Select>
          <Input id="ex-why" label="Why?" maxLength={300} value={form.reason} onChange={(event) => setForm({ ...form, reason: event.target.value })} />
          <Input id="ex-until" label="Until (optional)" type="date" value={form.ends_on} onChange={(event) => setForm({ ...form, ends_on: event.target.value })} />
          <div className="att-form-actions"><Button type="submit" disabled={!form.user_id || form.reason.trim().length < 3}>Excuse from the check</Button></div>
        </form>
      </Card>

      {data.without.length > 0 && (
        <Card title={`No approved phone yet (${data.without.length})`} description="Sort these out before choosing “Block” in a group.">
          <p>{data.without.map((person) => person.name).join(', ')}</p>
        </Card>
      )}

      {data.without_computer?.length > 0 && (
        <Card title={`No approved work computer yet (${data.without_computer.length})`} description="Sort these out before choosing “Block” for the work computer rule.">
          <p>{data.without_computer.map((person) => person.name).join(', ')}</p>
        </Card>
      )}

      {revoking && (
        <Modal open onClose={() => setRevoking(null)} title={`Switch off the phone of ${revoking.employee.name}`} footer={null}>
          <form className="ui-form att-form" onSubmit={async (event) => { event.preventDefault(); if (await act(() => authService.revokePhone(revoking.id, reason.trim()), 'Phone switched off.')) setRevoking(null) }}>
            <Textarea id="revoke-reason" label="Why? The employee sees this." required rows={3} maxLength={300} value={reason} onChange={(event) => setReason(event.target.value)} autoFocus />
            <div className="att-form-actions">
              <Button type="button" variant="secondary" onClick={() => setRevoking(null)}>Cancel</Button>
              <Button type="submit" disabled={reason.trim().length < 3}>Switch off</Button>
            </div>
          </form>
        </Modal>
      )}
    </>
  )
}
