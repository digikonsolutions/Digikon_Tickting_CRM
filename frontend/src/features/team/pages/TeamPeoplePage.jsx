import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, Badge, Button, EmptyState, Skeleton } from '../../../components/ui'
import { awayText } from '../teamTasks'
import '../team.css'
import { appLocale } from '../../../lib/locale'

const ROLE = { admin: ['Admin', 'violet'], lead: ['Lead', 'info'], member: ['Member', 'slate'] }
const DISCIPLINE = { ghl: 'GHL', web: 'Web', ads: 'Ads', software: 'Software', design: 'Design', qa: 'QA', other: 'Other' }

function Load({ person }) {
  if (person.load === null) return <span className="team-meta">{person.days_off > 0 ? 'Away' : '-'}</span>
  const variant = person.load > 100 ? 'danger' : person.load >= 60 ? 'success' : 'slate'
  return (
    <span className="temp-load" title={`${person.estimated_hours} h planned of ${person.capacity_hours} h${person.days_off > 0 ? `, ${awayText(person.days_off)}` : ' a week'}`}>
      <span className="temp-load-bar"><i className={`is-${variant}`} style={{ width: `${Math.min(100, person.load)}%` }} /></span>
      <Badge variant={variant}>{person.load}%</Badge>
      {person.days_off > 0 && <small className="team-meta">{awayText(person.days_off)}</small>}
    </span>
  )
}

function Departments({ person }) {
  if (person.departments.length === 0) return <span className="team-meta">None yet</span>
  const more = person.department_count - person.departments.length
  return (
    <span className="temp-depts">
      {person.departments.map((department) => (
        <Link key={department.id} className="temp-dept" to={`/team/spaces/${department.id}`}>{department.name}{department.lead ? ' ★' : ''}</Link>
      ))}
      {more > 0 && <span className="temp-dept temp-dept-more">+{more}</span>}
    </span>
  )
}

/** Every employee of the Team area, one page at a time: search, filter by department, role and discipline. */
export function TeamPeoplePage() {
  const [search, setSearch] = useState('')
  const [query, setQuery] = useState('')
  const [filters, setFilters] = useState({ department: '', role: '', discipline: '', sort: 'name' })
  const [page, setPage] = useState(1)
  // Typing waits a moment so a search of a thousand people does not ask the server for every letter.
  useEffect(() => {
    const timer = setTimeout(() => { setQuery(search.trim()); setPage(1) }, 300)
    return () => clearTimeout(timer)
  }, [search])
  const { data, error, isLoading } = useAsync(useCallback(
    () => authService.getTeamEmployees({ q: query, ...filters, page }),
    [query, filters, page],
  ))
  const [options, setOptions] = useState({ departments: [], disciplines: [] })
  useEffect(() => { if (data?.filters) setOptions(data.filters) }, [data])
  const change = (key) => (event) => { setFilters((current) => ({ ...current, [key]: event.target.value })); setPage(1) }
  const meta = data?.meta
  const first = meta && meta.total > 0 ? (meta.page - 1) * meta.per_page + 1 : 0
  const last = meta ? Math.min(meta.total, meta.page * meta.per_page) : 0
  const forbidden = error?.status === 403

  return (
    <section className="team-page">
      <header className="temp-head">
        <div>
          <h1>Employees {meta && <small>{meta.total.toLocaleString(appLocale())}</small>}</h1>
          <p className="team-meta">Who is on the team, where they work and how full their week is.</p>
        </div>
      </header>
      {forbidden && <EmptyState title="Only for department leads">Department leads and the administrator see the employees.</EmptyState>}
      {!forbidden && (
        <>
          <ApiErrorMessage error={error} />
          <div className="temp-filters" role="search">
            <input type="search" className="ui-input temp-search" placeholder="Search name, email or code" aria-label="Search employees" value={search} onChange={(event) => setSearch(event.target.value)} />
            <select className="ui-select" aria-label="Department" value={filters.department} onChange={change('department')}>
              <option value="">All departments</option>
              {options.departments.map((department) => <option key={department.id} value={department.id}>{department.name}</option>)}
            </select>
            <select className="ui-select" aria-label="Role" value={filters.role} onChange={change('role')}>
              <option value="">All roles</option>
              <option value="lead">Lead</option>
              <option value="member">Member</option>
            </select>
            <select className="ui-select" aria-label="Discipline" value={filters.discipline} onChange={change('discipline')}>
              <option value="">All disciplines</option>
              {options.disciplines.map((value) => <option key={value} value={value}>{DISCIPLINE[value] ?? value}</option>)}
            </select>
            <select className="ui-select" aria-label="Sort by" value={filters.sort} onChange={change('sort')}>
              <option value="name">Sort: name</option>
              <option value="open">Sort: most open tasks</option>
            </select>
          </div>
          {isLoading && !data && <Skeleton />}
          {data && data.employees.length === 0 && <EmptyState title="No employees found">Try a different search or clear a filter.</EmptyState>}
          {data && data.employees.length > 0 && (
            <div className="temp-table-wrap">
              <table className="temp-table">
                <thead>
                  <tr><th>Employee</th><th>Role</th><th>Departments</th><th>Discipline</th><th className="temp-num">Open tasks</th><th>Load this week</th><th>Reports to</th></tr>
                </thead>
                <tbody>
                  {data.employees.map((person) => (
                    <tr key={person.id}>
                      <td>
                        <Link className="temp-person" to={`/team/people/${person.id}`}>
                          <Avatar name={person.name} size="sm" />
                          <span><strong>{person.name}</strong><small>{person.headline || person.email}</small></span>
                        </Link>
                      </td>
                      <td><Badge variant={ROLE[person.role][1]}>{ROLE[person.role][0]}</Badge></td>
                      <td><Departments person={person} /></td>
                      <td>{person.discipline ? DISCIPLINE[person.discipline] ?? person.discipline : <span className="team-meta">-</span>}</td>
                      <td className="temp-num">{person.open_tasks}</td>
                      <td><Load person={person} /></td>
                      <td>{person.reports_to ?? <span className="team-meta">-</span>}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          {meta && meta.total > 0 && (
            <div className="temp-pager">
              <span className="team-meta">Showing {first.toLocaleString(appLocale())}-{last.toLocaleString(appLocale())} of {meta.total.toLocaleString(appLocale())}</span>
              <span className="team-actions">
                <Button type="button" variant="secondary" size="sm" disabled={meta.page <= 1} onClick={() => setPage(meta.page - 1)}>Previous</Button>
                <span className="team-meta">Page {meta.page} of {meta.last_page}</span>
                <Button type="button" variant="secondary" size="sm" disabled={meta.page >= meta.last_page} onClick={() => setPage(meta.page + 1)}>Next</Button>
              </span>
            </div>
          )}
        </>
      )}
    </section>
  )
}
