import { useCallback, useState } from 'react'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { Alert, Badge, Button, Card, EmptyState, Input, Modal, Select, Skeleton, Textarea, useToast } from '../../../../components/ui'
import { dateLabel, timeLabel } from '../../attendanceFormat'
import { PhonesTab } from './PhonesTab'

const MODES = [
  { value: 'off', label: 'Off: not checked' },
  { value: 'flag', label: 'Flag: allow, and show it to admins' },
  { value: 'reason', label: 'Ask for a reason: allow, and show it to admins' },
  { value: 'block', label: 'Block: refuse the punch' },
]
const ACTIONS = [
  { value: 'check_in', label: 'Check in' },
  { value: 'check_out', label: 'Check out' },
  { value: 'break_start', label: 'Break start' },
  { value: 'break_end', label: 'Break end' },
]
const STATUS_TEXT = { inside: 'On approved network', outside: 'Outside the network', unknown: 'Address unknown', exempt: 'Not checked' }
const DEVICE_TEXT = { known: 'Known device', new: 'New device', unregistered: 'Unapproved device', revoked: 'Revoked device', exempt: 'Not checked' }

const firstError = (error) => (error ? (Object.values(error.errors ?? {}).flat()[0] ?? error.message) : null)
const when = (iso) => `${dateLabel(String(iso).slice(0, 10), { month: 'short', day: 'numeric' })} ${timeLabel(iso)}`

// The last network of a rule is only removed after a clear yes: without it the rule stops nobody.
async function removeNetwork(id) {
  try {
    return await authService.deleteAccessNetwork(id)
  } catch (reason) {
    if (!reason.errors?.confirm || !window.confirm(reason.errors.confirm[0])) throw reason
    return authService.deleteAccessNetwork(id, true)
  }
}

function GroupCard({ group, access, onChanged }) {
  const { showToast } = useToast()
  const [form, setForm] = useState({ name: group.name, network_mode: group.network_mode, device_mode: group.device_mode, phone_mode: group.phone_mode ?? 'off', computer_mode: group.computer_mode ?? 'off', computer_limit: group.computer_limit ?? 1, device_limit: group.device_limit, require_day_note: group.require_day_note, checked_actions: group.checked_actions })
  const [error, setError] = useState(null)
  const [saving, setSaving] = useState(false)
  const [net, setNet] = useState({ label: '', cidr: '' })
  const [netError, setNetError] = useState(null)
  const [preview, setPreview] = useState(null)
  const [testIp, setTestIp] = useState('')
  const [testResult, setTestResult] = useState(null)
  const [members, setMembers] = useState(false)

  const dirty = form.name !== group.name || form.network_mode !== group.network_mode || form.device_mode !== group.device_mode || form.phone_mode !== (group.phone_mode ?? 'off') || form.computer_mode !== (group.computer_mode ?? 'off') || Number(form.computer_limit) !== (group.computer_limit ?? 1) || Number(form.device_limit) !== group.device_limit
    || form.require_day_note !== group.require_day_note || form.checked_actions.join() !== group.checked_actions.join()
  const toggleAction = (value) => setForm((current) => {
    const has = current.checked_actions.includes(value)
    const next = has ? current.checked_actions.filter((item) => item !== value) : [...current.checked_actions, value]
    return { ...current, checked_actions: ACTIONS.map((a) => a.value).filter((item) => next.includes(item)) }
  })

  async function save(confirm = false) {
    setSaving(true)
    setError(null)
    try {
      await authService.updateAccessGroup(group.id, { ...form, device_limit: Number(form.device_limit) || 1, ...(confirm ? { confirm_lockout: true } : {}) })
      showToast(`${form.name} saved.`)
      await onChanged()
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }
  async function run(task, message) {
    try {
      await task()
      if (message) showToast(message)
      await onChanged()
    } catch (reason) {
      showToast(firstError(reason))
    }
  }
  async function addNetwork(event) {
    event.preventDefault()
    setNetError(null)
    try {
      await authService.addAccessNetwork(group.id, net)
      setNet({ label: '', cidr: '' })
      showToast('Network added.')
      await onChanged()
    } catch (reason) {
      setNetError(reason)
    }
  }
  async function checkImpact() {
    try { setPreview(await authService.getAccessPreview(group.id)) } catch (reason) { showToast(firstError(reason)) }
  }
  async function checkIp(event) {
    event.preventDefault()
    try { setTestResult((await authService.testAccessIp(group.id, testIp.trim())).status) } catch (reason) { setTestResult(firstError(reason)) }
  }

  // Both warnings can be accepted knowingly: locking yourself out, or people without an approved phone.
  const lockout = ['Your current connection', 'Without an approved phone', 'Without an approved work computer'].some((start) => firstError(error)?.startsWith(start))

  return (
    <Card title={<>{group.name} {group.is_default && <Badge variant="slate">Default</Badge>}</>} description={`${group.member_count} ${group.member_count === 1 ? 'person' : 'people'}${group.is_default ? ' · everyone not placed in another group' : ''}`}>
      <div className="att-access-group">
        <div className="att-form-row">
          <Input id={`g-name-${group.id}`} label="Group name" value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} />
          <Input id={`g-limit-${group.id}`} label="Devices per person" type="number" min="1" max="5" value={form.device_limit} onChange={(event) => setForm({ ...form, device_limit: event.target.value })} helperText="Browsers one person may register." />
        </div>
        <div className="att-form-row">
          <Select id={`g-net-${group.id}`} label="Network rule" value={form.network_mode} onChange={(event) => setForm({ ...form, network_mode: event.target.value })} helperText="What happens when someone punches from outside the networks below.">
            {MODES.map((mode) => <option key={mode.value} value={mode.value}>{mode.label}</option>)}
          </Select>
          <Select id={`g-dev-${group.id}`} label="Device rule" value={form.device_mode} onChange={(event) => setForm({ ...form, device_mode: event.target.value })} helperText="What happens on a browser that is not registered for the person.">
            {MODES.map((mode) => <option key={mode.value} value={mode.value}>{mode.label}</option>)}
          </Select>
        </div>
        <Select id={`g-phone-${group.id}`} label="Phone check rule" value={form.phone_mode} onChange={(event) => setForm({ ...form, phone_mode: event.target.value })} helperText="What happens when the employee's approved phone does not confirm the punch.">
          {MODES.map((mode) => <option key={mode.value} value={mode.value}>{mode.label}</option>)}
        </Select>
        <div className="att-form-row">
          <Select id={`g-computer-${group.id}`} label="Work computer rule" value={form.computer_mode} onChange={(event) => setForm({ ...form, computer_mode: event.target.value })} helperText="Check-in and starting work only from the employee's approved laptop or PC. Use Flag for a day first, then Block.">
            {MODES.map((mode) => <option key={mode.value} value={mode.value}>{mode.label}</option>)}
          </Select>
          <Input id={`g-computers-${group.id}`} label="Computers per person" type="number" min="1" max="3" value={form.computer_limit} onChange={(event) => setForm({ ...form, computer_limit: event.target.value })} helperText="Approved work computers one person may have." />
        </div>
        <fieldset className="att-fieldset">
          <legend className="ui-field-label">Rules apply to</legend>
          <div className="att-weekday-picks">
            {ACTIONS.map((action) => <label key={action.value}><input type="checkbox" checked={form.checked_actions.includes(action.value)} onChange={() => toggleAction(action.value)} />{action.label}</label>)}
          </div>
        </fieldset>
        <label className="att-check"><input type="checkbox" checked={form.require_day_note} onChange={(event) => setForm({ ...form, require_day_note: event.target.checked })} /> Ask for a short end-of-day note at check-out</label>
        {error && <Alert variant="error">{firstError(error)}{lockout && <div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={() => save(true)}>Block anyway</Button></div>}</Alert>}
        <div className="att-form-actions">
          <Button type="button" onClick={() => save(false)} loading={saving} loadingText="Saving…" disabled={!dirty}>Save group</Button>
          <Button type="button" variant="secondary" onClick={() => setMembers(true)}>Choose members</Button>
          <Button type="button" variant="secondary" onClick={checkImpact}>Check recent impact</Button>
          {!group.is_default && <Button type="button" variant="secondary" onClick={() => { if (window.confirm(`Delete ${group.name}? Its members move to the default group.`)) run(() => authService.deleteAccessGroup(group.id), 'Group deleted.') }}>Delete</Button>}
        </div>
        {preview && (
          <p className="att-callout" role="status">
            In the last {preview.days} days this group made {preview.punches} punches: {preview.outside_network} from outside the networks, {preview.unknown_network} from an unknown address, {preview.unregistered_devices} from an unapproved device. {(preview.phone_verified > 0 || preview.phone_unverified > 0) && `Phone check: ${preview.phone_verified} verified, ${preview.phone_unverified} not verified. `}{preview.punches === 0 && 'Nothing to learn from yet: turn the rule on in “flag” first.'}
          </p>
        )}
      </div>

      <h3 className="att-subhead">Allowed networks</h3>
      {group.networks.length === 0 ? <p className="att-muted">No network added. Until you add one, the network rule never stops anyone.</p> : (
        <ul className="att-devices">
          {group.networks.map((network) => (
            <li key={network.id}>
              <span className="att-devices-main"><strong>{network.label}</strong><small className="att-muted">{network.cidr}</small></span>
              <Button type="button" size="sm" variant="secondary" onClick={() => run(() => removeNetwork(network.id), 'Network removed.')}>Remove</Button>
            </li>
          ))}
        </ul>
      )}
      <form className="att-form-row att-net-form" onSubmit={addNetwork}>
        <Input id={`n-label-${group.id}`} label="Name" required placeholder="Lahore office" value={net.label} onChange={(event) => setNet({ ...net, label: event.target.value })} />
        <Input id={`n-cidr-${group.id}`} label="IP address or range" required placeholder="203.0.113.0/24" value={net.cidr} onChange={(event) => setNet({ ...net, cidr: event.target.value })} error={netError && firstError(netError)} />
        <div className="att-net-buttons">
          <Button type="submit">Add network</Button>
          {access.my_ip && <Button type="button" variant="secondary" onClick={() => setNet({ label: net.label || 'My connection', cidr: access.my_ip })}>Use my IP ({access.my_ip})</Button>}
        </div>
      </form>
      <form className="att-form-row att-net-form" onSubmit={checkIp}>
        <Input id={`t-ip-${group.id}`} label="Test an address" placeholder="Is this IP allowed?" value={testIp} onChange={(event) => setTestIp(event.target.value)} helperText={testResult ? `Result: ${STATUS_TEXT[testResult] ?? testResult}` : 'Nothing is saved.'} />
        <div className="att-net-buttons"><Button type="submit" variant="secondary" disabled={!testIp.trim()}>Test</Button></div>
      </form>

      {members && <MembersModal group={group} employees={access.employees} groups={access.groups} onClose={() => setMembers(false)} onSaved={async () => { setMembers(false); showToast('Members saved.'); await onChanged() }} />}
    </Card>
  )
}

function MembersModal({ group, employees, groups, onClose, onSaved }) {
  const [selected, setSelected] = useState(() => new Set(employees.filter((employee) => employee.group_id === group.id).map((employee) => employee.id)))
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState(null)
  const groupName = (id) => groups.find((item) => item.id === id)?.name
  const toggle = (id) => setSelected((current) => { const next = new Set(current); if (next.has(id)) next.delete(id); else next.add(id); return next })

  async function save() {
    setSaving(true)
    setError(null)
    try {
      await authService.setAccessMembers(group.id, [...selected])
      await onSaved()
    } catch (reason) {
      setError(reason)
      setSaving(false)
    }
  }

  return (
    <Modal open onClose={() => !saving && onClose()} title={`Members of ${group.name}`} footer={null}>
      <div className="ui-form att-form">
        <p className="att-muted">Tick everyone who belongs in this group. Someone ticked here leaves their current group.</p>
        <ul className="att-member-list">
          {employees.map((employee) => (
            <li key={employee.id}>
              <label className="att-check"><input type="checkbox" checked={selected.has(employee.id)} onChange={() => toggle(employee.id)} /> {employee.name}</label>
              {employee.group_id !== group.id && !selected.has(employee.id) && <small className="att-muted">{groupName(employee.group_id)}</small>}
              {employee.group_id !== group.id && selected.has(employee.id) && <small className="is-warn">moves from {groupName(employee.group_id)}</small>}
            </li>
          ))}
        </ul>
        {error && <Alert variant="error">{firstError(error)}</Alert>}
        <div className="att-form-actions">
          <Button type="button" variant="secondary" onClick={onClose} disabled={saving}>Cancel</Button>
          <Button type="button" onClick={save} loading={saving} loadingText="Saving…">Save members</Button>
        </div>
      </div>
    </Modal>
  )
}

function ReviewTab({ onChanged }) {
  const { showToast } = useToast()
  const [status, setStatus] = useState('pending')
  const [rejecting, setRejecting] = useState(null)
  const [note, setNote] = useState('')
  const load = useCallback(() => authService.listAccessReview(status), [status])
  const { data, error, reload } = useAsync(load)

  async function decide(event, decision, text) {
    try {
      await authService.decideAccessReview(event.id, decision, text)
      showToast(decision === 'approve' ? 'Approved.' : 'Rejected.')
      setRejecting(null)
      setNote('')
      await reload()
      onChanged()
    } catch (reason) {
      showToast(firstError(reason))
    }
  }

  if (error) return <Alert variant="error" title="Could not load the review queue">{error.message}</Alert>
  if (!data) return <Skeleton variant="card" />
  return (
    <Card title="Punches to review" description="Punches the rules let through but marked: outside the network, a new browser, not verified by phone, or with a reason.">
      <div className="att-filter-row">
        {['pending', 'approved', 'rejected', 'blocked', 'all'].map((value) => <Button key={value} type="button" size="sm" variant={status === value ? 'primary' : 'secondary'} onClick={() => setStatus(value)}>{value[0].toUpperCase() + value.slice(1)}</Button>)}
      </div>
      {data.events.length === 0 ? <EmptyState title="Nothing here">No punches {status === 'all' ? 'recorded' : status} right now.</EmptyState> : (
        <ul className="att-review">
          {data.events.map((event) => (
            <li key={event.id}>
              <div className="att-review-main">
                <strong>{event.employee.name}{event.outcome === 'blocked' && ' (refused)'}</strong>
                <span>{ACTIONS.find((a) => a.value === event.action)?.label ?? event.action} · {when(event.at)}</span>
                <span className="att-muted">{STATUS_TEXT[event.network_status]}{event.ip ? ` (${event.ip})` : ''} · {DEVICE_TEXT[event.device_status]}{event.device ? `: ${event.device}` : ''}</span>
                {event.verification && (
                  <span className={event.verification === 'unverified' ? 'is-warn' : 'att-muted'}>
                    {event.verification === 'verified' ? `Phone verified${event.phone ? `: ${event.phone}` : ''}${event.attachment === 'cross-platform' ? ' (confirmed from another device)' : ''}` : event.verification === 'exempt' ? 'Excused from the phone check' : 'Not verified by phone'}
                  </span>
                )}
                {event.reason && <span>Reason: “{event.reason}”</span>}
                {event.day_note && <span>Day note: “{event.day_note}”</span>}
                {event.review_status !== 'pending' && event.review_status !== 'none' && <span className="att-muted">{event.review_status}{event.review_note ? `: ${event.review_note}` : ''}</span>}
              </div>
              {event.review_status === 'pending' && (
                <div className="att-review-actions">
                  <Button type="button" size="sm" onClick={() => decide(event, 'approve')}>Approve</Button>
                  <Button type="button" size="sm" variant="secondary" onClick={() => setRejecting(event)}>Reject</Button>
                </div>
              )}
            </li>
          ))}
        </ul>
      )}
      {rejecting && (
        <Modal open onClose={() => setRejecting(null)} title="Reject this punch" footer={null}>
          <form className="ui-form att-form" onSubmit={(event) => { event.preventDefault(); decide(rejecting, 'reject', note.trim()) }}>
            <Textarea id="reject-note" label="Why?" required rows={3} maxLength={500} value={note} onChange={(event) => setNote(event.target.value)} helperText="The punch stays recorded; this note is kept with it." autoFocus />
            <div className="att-form-actions">
              <Button type="button" variant="secondary" onClick={() => setRejecting(null)}>Cancel</Button>
              <Button type="submit" disabled={!note.trim()}>Reject</Button>
            </div>
          </form>
        </Modal>
      )}
    </Card>
  )
}

function DevicesTab({ onChanged }) {
  const { showToast } = useToast()
  const [pending, setPending] = useState(true)
  const load = useCallback(() => authService.listAccessDevices({ pending }), [pending])
  const { data, error, reload } = useAsync(load)

  async function act(task, message) {
    try { await task(); showToast(message); await reload(); onChanged() } catch (reason) { showToast(firstError(reason)) }
  }

  if (error) return <Alert variant="error" title="Could not load devices">{error.message}</Alert>
  if (!data) return <Skeleton variant="card" />
  return (
    <Card title="Devices" description="Browsers employees punch from. Approve one that is waiting, or revoke one that should stop working.">
      <div className="att-filter-row">
        <Button type="button" size="sm" variant={pending ? 'primary' : 'secondary'} onClick={() => setPending(true)}>Waiting for approval</Button>
        <Button type="button" size="sm" variant={pending ? 'secondary' : 'primary'} onClick={() => setPending(false)}>All devices</Button>
      </div>
      {data.devices.length === 0 ? <EmptyState title="No devices">{pending ? 'Nothing is waiting for approval.' : 'No device has been registered yet.'}</EmptyState> : (
        <ul className="att-devices">
          {data.devices.map((device) => (
            <li key={device.id}>
              <span className="att-devices-main">
                <strong>{device.employee.name}: {device.label}</strong>
                <small className="att-muted">{device.state === 'pending' ? 'Waiting for approval' : device.state === 'revoked' ? 'Revoked' : 'Approved'} · last used {when(device.last_seen_at)}</small>
              </span>
              <span className="att-review-actions">
                {device.state !== 'approved' && <Button type="button" size="sm" onClick={() => act(() => authService.approveAccessDevice(device.id), 'Device approved.')}>Approve</Button>}
                {device.state !== 'revoked' && <Button type="button" size="sm" variant="secondary" onClick={() => act(() => authService.revokeAccessDevice(device.id), 'Device revoked.')}>Revoke</Button>}
              </span>
            </li>
          ))}
        </ul>
      )}
    </Card>
  )
}

function ActivityTab() {
  const load = useCallback(() => authService.listAccessAudits(), [])
  const { data, error } = useAsync(load)
  if (error) return <Alert variant="error" title="Could not load the log">{error.message}</Alert>
  if (!data) return <Skeleton variant="card" />
  return (
    <Card title="Change log" description="Who changed the access rules, and when.">
      {data.audits.length === 0 ? <EmptyState title="No changes yet">Changes to groups, networks and devices appear here.</EmptyState> : (
        <ul className="att-devices">
          {data.audits.map((row) => <li key={row.id}><span className="att-devices-main"><strong>{row.summary}</strong><small className="att-muted">{row.actor ?? 'System'} · {when(row.created_at)}</small></span></li>)}
        </ul>
      )}
    </Card>
  )
}

/** Admin → Attendance → Access: who may punch from where, and from which browser. Starts in "flag" so nothing is refused by surprise. */
export function AdminAttendanceAccessPage() {
  const { showToast } = useToast()
  // A notification can open a tab directly (?tab=phones).
  const [tab, setTab] = useState(() => new URLSearchParams(window.location.search).get('tab') || 'groups')
  const [name, setName] = useState('')
  const [createError, setCreateError] = useState(null)
  const load = useCallback(() => authService.getAdminAccess(), [])
  const { data, error, reload } = useAsync(load)

  async function createGroup(event) {
    event.preventDefault()
    setCreateError(null)
    try {
      await authService.createAccessGroup(name.trim())
      setName('')
      showToast('Group created in “flag”: nothing is refused until you change it.')
      await reload()
    } catch (reason) {
      setCreateError(reason)
    }
  }
  async function toggle() {
    try {
      await authService.setAdminAccessEnabled(!data.enabled)
      showToast(data.enabled ? 'All access rules are off.' : 'Access rules are on.')
      await reload()
    } catch (reason) {
      showToast(firstError(reason))
    }
  }

  if (error && !data) return <Alert variant="error" title="Could not load access rules">{error.message}<div className="ui-retry"><Button type="button" size="sm" variant="secondary" onClick={reload}>Try again</Button></div></Alert>
  if (!data) return <Skeleton variant="card" className="att-skeleton-tall" />

  const tabs = [
    { id: 'groups', label: 'Groups' },
    { id: 'review', label: 'Review', badge: data.pending_reviews },
    { id: 'devices', label: 'Devices', badge: data.pending_devices },
    { id: 'phones', label: 'Phones', badge: data.pending_phones },
    { id: 'log', label: 'Change log' },
  ]

  return (
    <div className="att-stack">
      <Card title="Who can punch from where" description="Checked by network, browser or the employee's phone. Only the connection address, a browser token and the phone's signature are used: no location, camera, screen capture or biometrics.">
        <div className="att-access-top">
          <p className="att-muted">{data.enabled ? 'Rules are on.' : 'All rules are switched off: every punch is accepted.'} {data.my_ip && <>Your connection is <strong>{data.my_ip}</strong>.</>}</p>
          <Button type="button" variant="secondary" onClick={toggle}>{data.enabled ? 'Turn all rules off' : 'Turn rules on'}</Button>
        </div>
      </Card>

      <nav className="att-tabs" aria-label="Access sections">
        {tabs.map((item) => (
          <button key={item.id} type="button" className={`att-tab${tab === item.id ? ' is-active' : ''}`} onClick={() => setTab(item.id)}>
            {item.label}{item.badge > 0 && <span className="att-badge" aria-label={`${item.badge} waiting`}>{item.badge}</span>}
          </button>
        ))}
      </nav>

      {tab === 'groups' && (
        <>
          {data.groups.map((group) => <GroupCard key={`${group.id}-${group.networks.length}-${group.network_mode}-${group.device_mode}-${group.phone_mode}-${group.computer_mode}-${group.computer_limit}`} group={group} access={data} onChanged={reload} />)}
          <Card title="New group" description="For example Office, Remote or Field team. New groups start in “flag”.">
            <form className="att-form-row att-net-form" onSubmit={createGroup}>
              <Input id="new-group" label="Group name" required value={name} onChange={(event) => setName(event.target.value)} error={createError && firstError(createError)} />
              <div className="att-net-buttons"><Button type="submit" disabled={!name.trim()}>Create group</Button></div>
            </form>
          </Card>
        </>
      )}
      {tab === 'review' && <ReviewTab onChanged={reload} />}
      {tab === 'devices' && <DevicesTab onChanged={reload} />}
      {tab === 'phones' && <PhonesTab onChanged={reload} enabled={data.enabled} groups={data.groups} onOpenGroups={() => setTab('groups')} />}
      {tab === 'log' && <ActivityTab />}
    </div>
  )
}
