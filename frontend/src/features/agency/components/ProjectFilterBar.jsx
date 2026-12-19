import { useCallback, useEffect, useRef, useState } from 'react'
import { Avatar, Icon } from '../../../components/ui'
import { formatShortDate } from '../../../lib/format'
import { DEADLINE_CHOICES, FILTER_PARAMS, HEALTH_CHOICES, STATUS_CHOICES } from '../projectFilters'

export const CREATED_CHOICES = [
  { id: 'week', label: 'In the last 7 days', days: 7 },
  { id: 'month', label: 'In the last 30 days', days: 30 },
  { id: 'quarter', label: 'In the last 90 days', days: 90 },
]
export const isoDaysAgo = (n) => {
  const date = new Date()
  date.setDate(date.getDate() - n)
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}
const P = FILTER_PARAMS

// A small popover under its trigger; Escape or a click outside closes it.
function Popover({ onClose, children, label }) {
  const ref = useRef(null)
  useEffect(() => {
    const onKey = (event) => { if (event.key === 'Escape') onClose() }
    const onDown = (event) => { if (ref.current && !ref.current.contains(event.target)) onClose() }
    document.addEventListener('keydown', onKey)
    document.addEventListener('mousedown', onDown)
    return () => {
      document.removeEventListener('keydown', onKey)
      document.removeEventListener('mousedown', onDown)
    }
  }, [onClose])
  return <div ref={ref} className="tfb-pop" role="dialog" aria-label={label}>{children}</div>
}

export function OptionList({ options, selected, onPick }) {
  return (
    <ul className="tfb-options">
      {options.map((option) => (
        <li key={option.id}>
          <button type="button" className={`tfb-option${String(selected) === String(option.id) ? ' is-selected' : ''}`} onClick={() => onPick(option)}>
            {option.dot && <span className={`apr-dot is-${option.dot}`} aria-hidden="true" />}
            {option.person && <Avatar name={option.label} size="sm" />}
            <span>{option.label}</span>
            {option.note && <small>{option.note}</small>}
            {String(selected) === String(option.id) && <Icon name="check" size={14} />}
          </button>
        </li>
      ))}
    </ul>
  )
}

// People and clients can be many: a search box above the list.
export function SearchableOptions({ options, selected, onPick, placeholder }) {
  const [query, setQuery] = useState('')
  const shown = options.filter((option) => option.label.toLowerCase().includes(query.trim().toLowerCase()))
  return (
    <>
      <label className="tfb-search">
        <Icon name="search" size={14} />
        <input autoFocus placeholder={placeholder} value={query} onChange={(event) => setQuery(event.target.value)} aria-label={placeholder} />
      </label>
      {shown.length === 0 ? <p className="tfb-empty">Nothing found.</p> : <OptionList options={shown} selected={selected} onPick={onPick} />}
    </>
  )
}

export function DateRange({ from, to, onApply, title }) {
  const [start, setStart] = useState(from)
  const [end, setEnd] = useState(to)
  return (
    <div className="tfb-dates">
      <span className="tfb-dates-title">{title}</span>
      <label>From <input className="ui-input" type="date" value={start} max={end || undefined} onChange={(event) => setStart(event.target.value)} /></label>
      <label>To <input className="ui-input" type="date" value={end} min={start || undefined} onChange={(event) => setEnd(event.target.value)} /></label>
      <button type="button" className="tfb-apply" disabled={!start && !end} onClick={() => onApply(start, end)}>Apply dates</button>
    </div>
  )
}

export const dateRangeText = (from, to) => [from && formatShortDate(from), to && formatShortDate(to)].filter(Boolean).join(' – ')

/**
 * The shared shell of the Projects and Tickets filters: pills ("Schedule: At risk ▾ ×") plus "+ Add filter", like the
 * admin Tickets page. `fields` lists what can be added ({id, label, icon}); `applied` the pills ({field, label, value,
 * remove}); `values(fieldId, apply)` draws the choices of one field and calls apply(patch) to set it.
 * `open`/`onOpen` are controlled so a quick chip ("+ 3 more") can open the people list.
 */
export function FilterBarShell({ fields, applied, values, onChange, onClear, open, onOpen }) {
  const [fieldQuery, setFieldQuery] = useState('')
  const close = useCallback(() => { onOpen(null); setFieldQuery('') }, [onOpen])
  const used = new Set(applied.map((item) => item.field))
  const available = fields.filter((field) => !used.has(field.id) && field.label.toLowerCase().includes(fieldQuery.trim().toLowerCase()))
  const title = (fieldId) => fields.find((field) => field.id === fieldId)?.label

  function apply(patch) {
    onChange(patch)
    close()
  }

  return (
    <div className="tfb" aria-label="Filters">
      {applied.map((item) => (
        <div key={item.field} className="tfb-pill-wrap">
          <span className="tfb-pill">
            <button type="button" className="tfb-pill-main" aria-expanded={open?.anchor === item.field} onClick={() => onOpen(open?.anchor === item.field ? null : { anchor: item.field, field: item.field })}>
              <span className="tfb-pill-label">{item.label}:</span> <span>{item.value}</span>
              <svg className="tfb-caret" viewBox="0 0 24 24" width="12" height="12" aria-hidden="true"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" /></svg>
            </button>
            <button type="button" className="tfb-pill-x" onClick={() => onChange(item.remove)} aria-label={`Remove ${item.label} filter`}>
              <Icon name="close" size={12} />
            </button>
          </span>
          {open?.anchor === item.field && (
            <Popover onClose={close} label={`Change ${item.label}`}>
              <p className="tfb-pop-title">{title(item.field) ?? item.label}</p>
              {values(item.field, apply)}
            </Popover>
          )}
        </div>
      ))}

      <div className="tfb-pill-wrap">
        <button type="button" className="tfb-add" aria-expanded={open?.anchor === 'add'} onClick={() => onOpen(open?.anchor === 'add' ? null : { anchor: 'add', field: null })}>
          <Icon name="plus" size={14} /> Add filter
        </button>
        {open?.anchor === 'add' && (
          <Popover onClose={close} label="Add a filter">
            {!open.field ? (
              <>
                <label className="tfb-search">
                  <Icon name="search" size={14} />
                  <input autoFocus placeholder="Filter by…" value={fieldQuery} onChange={(event) => setFieldQuery(event.target.value)} aria-label="Find a filter" />
                </label>
                {available.length === 0
                  ? <p className="tfb-empty">{used.size === fields.length ? 'Every filter is already in use.' : 'No filter by that name.'}</p>
                  : (
                    <ul className="tfb-options">
                      {available.map((field) => (
                        <li key={field.id}>
                          <button type="button" className="tfb-option" onClick={() => onOpen({ anchor: 'add', field: field.id })}>
                            <Icon name={field.icon} size={14} />
                            <span>{field.label}</span>
                            <Icon name="arrow" size={12} />
                          </button>
                        </li>
                      ))}
                    </ul>
                  )}
              </>
            ) : (
              <>
                <button type="button" className="tfb-back" onClick={() => onOpen({ anchor: 'add', field: null })}>← {title(open.field)}</button>
                {values(open.field, apply)}
              </>
            )}
          </Popover>
        )}
      </div>

      {applied.length > 1 && <button type="button" className="tfb-clear" onClick={onClear}>Clear all</button>}
    </div>
  )
}

/** The Projects filters as pills. onChange takes address-bar keys (see FILTER_PARAMS). */
export function ProjectFilterBar({ filters, options, isOwner, onChange, onClear, open, onOpen }) {
  const clients = options.clients.map((item) => ({ id: String(item.id), label: item.name, person: true }))
  const people = options.employees.map((item) => ({ id: String(item.id), label: item.name, person: true, note: item.open ? `${item.open} active` : null }))
  const name = (list, id) => list.find((item) => item.id === String(id))?.label

  const fields = [
    { id: 'status', label: 'Status', icon: 'queue' },
    { id: 'health', label: 'Schedule', icon: 'alert' },
    isOwner && { id: 'client', label: 'Client', icon: 'building' },
    { id: 'assignee', label: 'Assigned to', icon: 'user' },
    { id: 'due', label: 'Due date', icon: 'calendar' },
    { id: 'created', label: 'Created', icon: 'clock' },
  ].filter(Boolean)

  const createdChoice = CREATED_CHOICES.find((choice) => filters.createdFrom === isoDaysAgo(choice.days) && !filters.createdTo)
  const applied = [
    filters.status && { field: 'status', label: 'Status', value: STATUS_CHOICES.find((c) => c.id === filters.status)?.label ?? filters.status, remove: { [P.status]: '' } },
    filters.health && { field: 'health', label: 'Schedule', value: HEALTH_CHOICES.find((c) => c.id === filters.health)?.label ?? filters.health, remove: { [P.health]: '' } },
    isOwner && filters.client && { field: 'client', label: 'Client', value: name(clients, filters.client) ?? 'one client', remove: { [P.client]: '' } },
    filters.employee && { field: 'assignee', label: 'Assigned to', value: name(people, filters.employee) ?? 'one person', remove: { [P.employee]: '' } },
    (filters.deadline || filters.from || filters.to) && {
      field: 'due', label: 'Due', value: filters.deadline ? DEADLINE_CHOICES.find((c) => c.id === filters.deadline)?.label : dateRangeText(filters.from, filters.to), remove: { [P.deadline]: '', [P.from]: '', [P.to]: '' },
    },
    (filters.createdFrom || filters.createdTo) && {
      field: 'created', label: 'Created', value: createdChoice?.label.replace('In the ', '') ?? dateRangeText(filters.createdFrom, filters.createdTo), remove: { [P.createdFrom]: '', [P.createdTo]: '' },
    },
  ].filter(Boolean)

  function values(fieldId, apply) {
    switch (fieldId) {
      case 'status':
        return <OptionList options={STATUS_CHOICES} selected={filters.status} onPick={(choice) => apply({ [P.status]: choice.id })} />
      case 'health':
        return <OptionList options={HEALTH_CHOICES} selected={filters.health} onPick={(choice) => apply({ [P.health]: choice.id })} />
      case 'client':
        return clients.length ? <SearchableOptions options={clients} selected={filters.client} placeholder="Search clients…" onPick={(choice) => apply({ [P.client]: choice.id })} /> : <p className="tfb-empty">No clients yet.</p>
      case 'assignee':
        return people.length ? <SearchableOptions options={people} selected={filters.employee} placeholder="Search people…" onPick={(choice) => apply({ [P.employee]: choice.id })} /> : <p className="tfb-empty">No one is on a project yet.</p>
      case 'due':
        return (
          <>
            <OptionList options={DEADLINE_CHOICES} selected={filters.deadline} onPick={(choice) => apply({ [P.deadline]: choice.id, [P.from]: '', [P.to]: '' })} />
            <DateRange title="Or pick dates" from={filters.from} to={filters.to} onApply={(from, to) => apply({ [P.deadline]: '', [P.from]: from, [P.to]: to })} />
          </>
        )
      case 'created':
        return (
          <>
            <OptionList options={CREATED_CHOICES} selected={createdChoice?.id} onPick={(choice) => apply({ [P.createdFrom]: isoDaysAgo(choice.days), [P.createdTo]: '' })} />
            <DateRange title="Or pick dates" from={filters.createdFrom} to={filters.createdTo} onApply={(from, to) => apply({ [P.createdFrom]: from, [P.createdTo]: to })} />
          </>
        )
      default:
        return null
    }
  }

  return <FilterBarShell fields={fields} applied={applied} values={values} onChange={onChange} onClear={onClear} open={open} onOpen={onOpen} />
}
