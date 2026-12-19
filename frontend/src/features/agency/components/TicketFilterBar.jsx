import { PRIORITIES } from '../../briefs/briefData'
import { CREATED_CHOICES, DateRange, FilterBarShell, OptionList, SearchableOptions, dateRangeText, isoDaysAgo } from './ProjectFilterBar'
import { DEADLINE_CHOICES, HEALTH_CHOICES, STATUS_CHOICES, TICKET_PARAMS as P } from '../ticketFilters'

const PRIORITY_CHOICES = PRIORITIES.map((id) => ({ id, label: id[0].toUpperCase() + id.slice(1) }))

/**
 * The Tickets filters as pills ("Status: Stuck ▾ ×") plus "+ Add filter", the same bar as Projects.
 * onChange takes address-bar keys (see TICKET_PARAMS). `options` is { projects, clients, employees } from the list response.
 */
export function TicketFilterBar({ filters, options, isOwner, onChange, onClear, open, onOpen }) {
  const projects = options.projects.map((item) => ({ id: String(item.id), label: item.title }))
  const clients = options.clients.map((item) => ({ id: String(item.id), label: item.name, person: true }))
  const people = options.employees.map((item) => ({ id: String(item.id), label: item.name, person: true, note: item.open ? `${item.open} open` : null }))
  const name = (list, id) => list.find((item) => item.id === String(id))?.label

  const fields = [
    { id: 'status', label: 'Status', icon: 'queue' },
    isOwner && { id: 'health', label: 'Schedule', icon: 'alert' },
    { id: 'priority', label: 'Priority', icon: 'bell' },
    { id: 'project', label: 'Project', icon: 'briefcase' },
    isOwner && { id: 'client', label: 'Client', icon: 'building' },
    isOwner && { id: 'assignee', label: 'Assigned to', icon: 'user' },
    { id: 'due', label: 'Due date', icon: 'calendar' },
    { id: 'created', label: 'Created', icon: 'clock' },
  ].filter(Boolean)

  const createdChoice = CREATED_CHOICES.find((choice) => filters.createdFrom === isoDaysAgo(choice.days) && !filters.createdTo)
  const applied = [
    filters.waiting === 'you' && { field: 'waiting', label: 'Status', value: 'Waiting on you', remove: { [P.waiting]: '' } },
    filters.status && { field: 'status', label: 'Status', value: STATUS_CHOICES.find((c) => c.id === filters.status)?.label ?? filters.status, remove: { [P.status]: '' } },
    isOwner && filters.health && { field: 'health', label: 'Schedule', value: HEALTH_CHOICES.find((c) => c.id === filters.health)?.label ?? filters.health, remove: { [P.health]: '' } },
    filters.priority && { field: 'priority', label: 'Priority', value: PRIORITY_CHOICES.find((c) => c.id === filters.priority)?.label ?? filters.priority, remove: { [P.priority]: '' } },
    filters.project && { field: 'project', label: 'Project', value: name(projects, filters.project) ?? 'one project', remove: { [P.project]: '' } },
    isOwner && filters.client && { field: 'client', label: 'Client', value: name(clients, filters.client) ?? 'one client', remove: { [P.client]: '' } },
    isOwner && filters.employee && { field: 'assignee', label: 'Assigned to', value: name(people, filters.employee) ?? 'one person', remove: { [P.employee]: '' } },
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
      case 'waiting':
        return <OptionList options={STATUS_CHOICES} selected={filters.status} onPick={(choice) => apply({ [P.status]: choice.id, [P.waiting]: '' })} />
      case 'health':
        return <OptionList options={HEALTH_CHOICES} selected={filters.health} onPick={(choice) => apply({ [P.health]: choice.id })} />
      case 'priority':
        return <OptionList options={PRIORITY_CHOICES} selected={filters.priority} onPick={(choice) => apply({ [P.priority]: choice.id })} />
      case 'project':
        return projects.length ? <SearchableOptions options={projects} selected={filters.project} placeholder="Search projects…" onPick={(choice) => apply({ [P.project]: choice.id })} /> : <p className="tfb-empty">No projects yet.</p>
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
