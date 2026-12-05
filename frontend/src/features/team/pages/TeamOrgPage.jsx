import { useCallback, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { ROLES } from '../../../auth/roles'
import { useAsync } from '../../../hooks/useAsync'
import { Avatar, EmptyState, Input, Skeleton } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import '../team.css'

const SHOWN = 6

function Person({ person, link }) {
  const inner = (
    <>
      <Avatar name={person.name} size="sm" />
      <span><b>{person.name}</b><small>{person.is_lead ? 'Department lead' : person.headline || 'Member'}</small></span>
    </>
  )
  return link ? <Link className={`torg-person${person.is_lead ? ' is-lead' : ''}`} to={`/team/people/${person.id}`}>{inner}</Link> : <span className={`torg-person${person.is_lead ? ' is-lead' : ''}`}>{inner}</span>
}

function Branch({ department, link }) {
  const [all, setAll] = useState(false)
  const leads = department.people.filter((person) => person.is_lead)
  const rest = department.people.filter((person) => !person.is_lead)
  const shown = all ? rest : rest.slice(0, SHOWN)

  return (
    <article className="torg-branch" aria-label={department.name}>
      <header>
        <Link to={`/team/spaces/${department.id}`}>{department.name}</Link>
        <span>{department.people.length} {department.people.length === 1 ? 'person' : 'people'}</span>
      </header>
      {leads.length === 0 && <p className="torg-nolead">No department lead yet</p>}
      {leads.map((person) => <Person key={person.id} person={person} link={link} />)}
      {rest.length > 0 && (
        <div className="torg-members">
          {shown.map((person) => <Person key={person.id} person={person} link={link} />)}
          {rest.length > SHOWN && <button type="button" onClick={() => setAll(!all)}>{all ? 'Show fewer' : `Show all ${rest.length}`}</button>}
        </div>
      )}
      {department.people.length === 0 && <p className="team-meta">No members yet.</p>}
    </article>
  )
}

/** The organisation as a tree: the administrators on top, then each department with its lead and the people under them. */
export function TeamOrgPage() {
  const { user } = useAuth()
  const { data, error, isLoading } = useAsync(useCallback(() => authService.getTeamOrg(), []))
  const [filter, setFilter] = useState('')
  const query = filter.trim().toLowerCase()
  const branches = useMemo(() => (data?.departments ?? []).filter((department) => !query || department.name.toLowerCase().includes(query) || department.people.some((person) => person.name.toLowerCase().includes(query))), [data, query])
  const total = (data?.departments ?? []).reduce((sum, department) => sum + department.people.length, 0)

  return (
    <section className="team-page torg">
      <header className="temp-head">
        <h1>Org chart</h1>
        <p className="team-meta">Who leads each department and who works in it.</p>
      </header>
      {isLoading && <Skeleton />}
      <ApiErrorMessage error={error} />
      {data && (
        <>
          <Input type="search" aria-label="Find a department or person" placeholder="Find a department or person" className="temp-search" value={filter} onChange={(event) => setFilter(event.target.value)} />
          <div className="torg-root">
            <div className="torg-top">
              <b>Digikon Solutions</b>
              <small>{data.departments.length} departments · {total} placements</small>
              {data.administrators.length > 0 && <span className="torg-admins">Administrators: {data.administrators.map((admin) => admin.name).join(', ')}</span>}
            </div>
            {branches.length === 0 ? <EmptyState title="Nothing matches">{query ? 'Try another name.' : 'There are no departments yet.'}</EmptyState> : (
              <div className="torg-branches">
                {branches.map((department) => <Branch key={department.id} department={department} link={user.role === ROLES.ADMIN} />)}
              </div>
            )}
          </div>
        </>
      )}
    </section>
  )
}
