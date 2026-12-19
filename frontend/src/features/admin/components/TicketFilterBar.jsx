import { useCallback, useEffect, useRef, useState } from 'react'
import { authService } from '../../../auth/authService'
import { Avatar, Icon } from '../../../components/ui'
import { formatShortDate } from '../../../lib/format'

// "Status" is one field in the menu, but it drives several API filters (status, overdue, due soon, waiting on).
const STATUS_CHOICES = [
  { id: 'todo', label: 'To do', patch: { status: 'todo' } },
  { id: 'in_progress', label: 'In progress', patch: { status: 'in_progress' } },
  { id: 'in_review', label: 'In client review', patch: { status: 'in_review' } },
  { id: 'client', label: 'Waiting on client', patch: { waitingOn: 'client' } },
  { id: 'changes', label: 'Changes requested', patch: { status: 'changes_requested' } },
  { id: 'blocked', label: 'Blocked', patch: { status: 'blocked' } },
  { id: 'overdue', label: 'Overdue', patch: { overdue: true } },
  { id: 'due_soon', label: 'Due in the next 7 days', patch: { dueSoon: true } },
  { id: 'done', label: 'Done', patch: { status: 'done' } },
  { id: 'cancelled', label: 'Cancelled', patch: { status: 'cancelled' } },
]
const STATUS_RESET = { status: '', waitingOn: '', overdue: false, dueSoon: false }
const PRIORITY_CHOICES = [['urgent', 'Urgent'], ['high', 'High'], ['normal', 'Normal'], ['low', 'Low']]
const CREATED_CHOICES = [['today', 'Today'], ['week', 'This week'], ['month', 'This month']]

const FIELDS = [
  { id: 'status', label: 'Status', icon: 'queue' },
  { id: 'priority', label: 'Priority', icon: 'alert' },
  { id: 'assignee', label: 'Assigned to', icon: 'user' },
  { id: 'agency', label: 'Agency', icon: 'building' },
  { id: 'created', label: 'Created on', icon: 'calendar' },
]

function currentStatusChoice(filters) {
  return STATUS_CHOICES.find((choice) => Object.entries(choice.patch).every(([key, value]) => filters[key] === value)
    && Object.entries(STATUS_RESET).every(([key, empty]) => key in choice.patch || filters[key] === empty)) ?? null
}

// A small popover anchored under its trigger. Escape or a click outside closes it.
function Popover({ onClose, children, label }) {
  const ref = useRef(null)
  useEffect(() => {
    function onKey(event) { if (event.key === 'Escape') onClose() }
    function onDown(event) { if (ref.current && !ref.current.contains(event.target)) onClose() }
    document.addEventListener('keydown', onKey)
    document.addEventListener('mousedown', onDown)
    return () => {
      document.removeEventListener('keydown', onKey)
      document.removeEventListener('mousedown', onDown)
    }
  }, [onClose])
  return <div ref={ref} className="tfb-pop" role="dialog" aria-label={label}>{children}</div>
}

function OptionList({ options, selected, onPick }) {
  return (
    <ul className="tfb-options">
      {options.map((option) => (
        <li key={option.id}>
          <button type="button" className={`tfb-option${selected === option.id ? ' is-selected' : ''}`} onClick={() => onPick(option)}>
            {option.dot && <span className={`atk-chip-dot is-${option.dot}`} aria-hidden="true" />}
            <span>{option.label}</span>
            {selected === option.id && <Icon name="check" size={14} />}
          </button>
        </li>
      ))}
    </ul>
  )
}

// People with open tickets, searched on the server so it works for any team size.
function PeopleOptions({ scope, selectedId, onPick }) {
  const [query, setQuery] = useState('')
  const [state, setState] = useState({ people: [], loading: true })
  const load = useCallback(async (name, signal) => {
    try {
      const result = await authService.listAdminTicketAssignees(scope, { name })
      if (!signal.aborted) setState({ people: result.people.filter((row) => row.user), loading: false })
    } catch {
      if (!signal.aborted) setState({ people: [], loading: false })
    }
  }, [scope])
  useEffect(() => {
    const controller = new AbortController()
    const timer = window.setTimeout(() => load(query.trim(), controller.signal), 250)
    return () => { controller.abort(); window.clearTimeout(timer) }
  }, [query, load])

  return (
    <>
      <label className="tfb-search">
        <Icon name="search" size={14} />
        <input autoFocus placeholder="Search people…" value={query} onChange={(event) => setQuery(event.target.value)} aria-label="Search people" />
      </label>
      {state.loading
        ? <p className="tfb-empty">Loading…</p>
        : state.people.length === 0
          ? <p className="tfb-empty">No one found.</p>
          : (
            <ul className="tfb-options">
              {state.people.map((row) => (
                <li key={row.user.id}>
                  <button type="button" className={`tfb-option${String(selectedId) === String(row.user.id) ? ' is-selected' : ''}`} onClick={() => onPick(row.user)}>
                    <Avatar name={row.user.name} size="sm" />
                    <span>{row.user.name}</span>
                    <small>{row.open} open</small>
                  </button>
                </li>
              ))}
            </ul>
          )}
    </>
  )
}

function CreatedOptions({ filters, onApply }) {
  const [from, setFrom] = useState(filters.createdFrom)
  const [to, setTo] = useState(filters.createdTo)
  return (
    <>
      <OptionList
        options={CREATED_CHOICES.map(([id, label]) => ({ id, label }))}
        selected={filters.period}
        onPick={(option) => onApply({ period: option.id, createdFrom: '', createdTo: '' })}
      />
      <div className="tfb-dates">
        <span className="tfb-dates-title">Or pick dates</span>
        <label>From <input className="ui-input" type="date" value={from} max={to || undefined} onChange={(event) => setFrom(event.target.value)} /></label>
        <label>To <input className="ui-input" type="date" value={to} min={from || undefined} onChange={(event) => setTo(event.target.value)} /></label>
        <button type="button" className="tfb-apply" disabled={!from && !to} onClick={() => onApply({ period: '', createdFrom: from, createdTo: to })}>Apply dates</button>
      </div>
    </>
  )
}

/**
 * Applied filters as pills ("Status: Overdue ▾ ×") plus "+ Add filter", which opens a searchable list of fields
 * and then that field's values. Clicking a pill reopens its values; × removes just that filter.
 */
export function TicketFilterBar({ filters, agencies, names, onChange, onPickPerson, onRemoveManager, scope }) {
  // open = null | { anchor: 'add' | fieldId, field: fieldId | null }
  const [open, setOpen] = useState(null)
  const [fieldQuery, setFieldQuery] = useState('')
  const close = useCallback(() => { setOpen(null); setFieldQuery('') }, [])

  const statusChoice = currentStatusChoice(filters)
  const agencyName = agencies.find(([id]) => String(id) === String(filters.agencyId))?.[1]
  const createdLabel = filters.period
    ? CREATED_CHOICES.find(([id]) => id === filters.period)?.[1]
    : (filters.createdFrom || filters.createdTo)
      ? [filters.createdFrom && formatShortDate(filters.createdFrom), filters.createdTo && formatShortDate(filters.createdTo)].filter(Boolean).join(' – ')
      : null

  const applied = [
    statusChoice && { field: 'status', label: 'Status', value: statusChoice.label, remove: () => onChange(STATUS_RESET) },
    filters.priority && { field: 'priority', label: 'Priority', value: PRIORITY_CHOICES.find(([id]) => id === filters.priority)?.[1], remove: () => onChange({ priority: '' }) },
    filters.employeeId && { field: 'assignee', label: 'Assigned to', value: names.employee || 'one person', remove: () => onPickPerson(null) },
    filters.agencyId && { field: 'agency', label: 'Agency', value: agencyName ?? 'one agency', remove: () => onChange({ agencyId: '' }) },
    createdLabel && { field: 'created', label: 'Created', value: createdLabel, remove: () => onChange({ period: '', createdFrom: '', createdTo: '' }) },
    filters.managerId && { field: null, label: 'Manager', value: names.manager || 'selected', remove: onRemoveManager },
  ].filter(Boolean)

  const usedFields = new Set(applied.map((item) => item.field))
  const available = FIELDS.filter((field) => !usedFields.has(field.id) && field.label.toLowerCase().includes(fieldQuery.trim().toLowerCase()))

  function apply(patch) {
    onChange(patch)
    close()
  }

  function renderValues(fieldId) {
    switch (fieldId) {
      case 'status':
        return <OptionList options={STATUS_CHOICES} selected={statusChoice?.id} onPick={(choice) => apply({ ...STATUS_RESET, ...choice.patch })} />
      case 'priority':
        return <OptionList options={PRIORITY_CHOICES.map(([id, label]) => ({ id, label, dot: id }))} selected={filters.priority} onPick={(option) => apply({ priority: option.id })} />
      case 'assignee':
        return <PeopleOptions scope={scope} selectedId={filters.employeeId} onPick={(user) => { onPickPerson(user); close() }} />
      case 'agency':
        return agencies.length
          ? <OptionList options={agencies.map(([id, name]) => ({ id: String(id), label: name }))} selected={String(filters.agencyId)} onPick={(option) => apply({ agencyId: option.id })} />
          : <p className="tfb-empty">No agencies yet.</p>
      case 'created':
        return <CreatedOptions filters={filters} onApply={apply} />
      default:
        return null
    }
  }

  function fieldTitle(fieldId) {
    return FIELDS.find((field) => field.id === fieldId)?.label
  }

  return (
    <div className="tfb" aria-label="Filters">
      {applied.map((item) => (
        <div key={item.label} className="tfb-pill-wrap">
          <span className="tfb-pill">
            <button
              type="button"
              className="tfb-pill-main"
              disabled={!item.field}
              aria-expanded={open?.anchor === item.field}
              onClick={() => item.field && setOpen(open?.anchor === item.field ? null : { anchor: item.field, field: item.field })}
            >
              <span className="tfb-pill-label">{item.label}:</span> {item.value}
              {item.field && <svg className="tfb-caret" viewBox="0 0 24 24" width="12" height="12" aria-hidden="true"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" /></svg>}
            </button>
            <button type="button" className="tfb-pill-x" onClick={item.remove} aria-label={`Remove ${item.label} filter`}>
              <Icon name="close" size={12} />
            </button>
          </span>
          {open?.anchor === item.field && item.field && (
            <Popover onClose={close} label={`Change ${item.label}`}>
              <p className="tfb-pop-title">{fieldTitle(item.field)}</p>
              {renderValues(item.field)}
            </Popover>
          )}
        </div>
      ))}

      <div className="tfb-pill-wrap">
        <button type="button" className="tfb-add" aria-expanded={open?.anchor === 'add'} onClick={() => setOpen(open?.anchor === 'add' ? null : { anchor: 'add', field: null })}>
          <Icon name="plus" size={14} /> Add filter
        </button>
        {open?.anchor === 'add' && (
          <Popover onClose={close} label="Add a filter">
            {!open.field
              ? (
                <>
                  <label className="tfb-search">
                    <Icon name="search" size={14} />
                    <input autoFocus placeholder="Filter by…" value={fieldQuery} onChange={(event) => setFieldQuery(event.target.value)} aria-label="Find a filter" />
                  </label>
                  {available.length === 0
                    ? <p className="tfb-empty">{usedFields.size === FIELDS.length ? 'Every filter is already in use.' : 'No filter by that name.'}</p>
                    : (
                      <ul className="tfb-options">
                        {available.map((field) => (
                          <li key={field.id}>
                            <button type="button" className="tfb-option" onClick={() => setOpen({ anchor: 'add', field: field.id })}>
                              <Icon name={field.icon} size={14} />
                              <span>{field.label}</span>
                              <Icon name="arrow" size={12} />
                            </button>
                          </li>
                        ))}
                      </ul>
                    )}
                </>
              )
              : (
                <>
                  <button type="button" className="tfb-back" onClick={() => setOpen({ anchor: 'add', field: null })}>← {fieldTitle(open.field)}</button>
                  {renderValues(open.field)}
                </>
              )}
          </Popover>
        )}
      </div>

      {applied.length > 1 && <button type="button" className="tfb-clear" onClick={() => onChange(null)}>Clear all</button>}
    </div>
  )
}
