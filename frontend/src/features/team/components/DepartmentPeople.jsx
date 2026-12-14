import { useCallback } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, Badge, EmptyState, Skeleton } from '../../../components/ui'
import { awayText } from '../teamTasks'

const ROLE = { admin: ['Admin', 'violet'], lead: ['Department lead', 'info'], member: ['Member', 'slate'] }
const DISCIPLINE = { ghl: 'GHL', web: 'Web', ads: 'Ads', software: 'Software', design: 'Design', qa: 'QA', other: 'Other' }
const ATTENDANCE = {
  present: ['At work', 'success'], late: ['Late', 'warning'], half_day: ['Half day', 'warning'], incomplete: ['Not checked out', 'warning'],
}

function Load({ person }) {
  if (person.load == null) return <span className="team-meta">{person.days_off > 0 ? 'Away' : '-'}</span>
  const tone = person.load > 100 ? 'danger' : person.load >= 60 ? 'success' : 'slate'
  return (
    <span className="temp-load" title={`${person.estimated_hours} h planned of ${person.capacity_hours} h in this department${person.days_off > 0 ? `, ${awayText(person.days_off)}` : ''}`}>
      <span className="temp-load-bar"><i className={`is-${tone}`} style={{ width: `${Math.min(100, person.load)}%` }} /></span>
      <Badge variant={tone}>{person.load}%</Badge>
      {person.days_off > 0 && <small className="team-meta">{awayText(person.days_off)}</small>}
    </span>
  )
}

/** Who belongs to the department, in what part, and how their work here is going. */
export function DepartmentPeople({ spaceId }) {
  const { data, error, isLoading } = useAsync(useCallback(() => authService.getTeamRoster(spaceId), [spaceId]))
  if (!data) {
    return (
      <>
        <ApiErrorMessage error={error} />
        {isLoading && <Skeleton />}
      </>
    )
  }
  const people = data.people
  const leads = people.filter((person) => person.role === 'lead').length
  const open = people.reduce((sum, person) => sum + person.open_tasks, 0)

  if (people.length === 0) return <EmptyState title="No members yet">Add members under Manage, and they appear here with their roles.</EmptyState>

  return (
    <section className="tdp" aria-label="People in this department">
      <p className="team-meta">{people.length} {people.length === 1 ? 'person' : 'people'}, {leads} {leads === 1 ? 'department lead' : 'department leads'}, {open} open {open === 1 ? 'task' : 'tasks'} between them.</p>
      <div className="temp-table-wrap">
        <table className="temp-table">
          <thead>
            <tr>
              <th>Person</th><th>Role</th><th>Discipline</th>
              <th className="temp-num">Open</th><th className="temp-num">Overdue</th><th className="temp-num">Done, 30 days</th>
              {data.can_see_load && <th>Load</th>}
              {data.can_see_attendance && <th>Today</th>}
            </tr>
          </thead>
          <tbody>
            {people.map((person) => {
              const role = ROLE[person.role]
              const who = (
                <span className="temp-person">
                  <Avatar name={person.name} src={person.photo_url} size="sm" />
                  <span><strong>{person.name}</strong><small>{person.headline || person.email}</small></span>
                </span>
              )
              return (
                <tr key={person.id}>
                  <td>{data.can_see_load ? <Link className="temp-person-link" to={`/team/people/${person.id}`}>{who}</Link> : who}</td>
                  <td>
                    <Badge variant={role[1]}>{role[0]}</Badge>
                    {person.other_departments > 0 && <span className="team-meta tdp-more" title="Also in other departments"> +{person.other_departments} more {person.other_departments === 1 ? 'department' : 'departments'}</span>}
                  </td>
                  <td>{DISCIPLINE[person.discipline] ?? <span className="team-meta">-</span>}</td>
                  <td className="temp-num">{person.open_tasks}</td>
                  <td className="temp-num">{person.overdue > 0 ? <Badge variant="danger">{person.overdue}</Badge> : 0}</td>
                  <td className="temp-num">{person.done_30}</td>
                  {data.can_see_load && <td><Load person={person} /></td>}
                  {data.can_see_attendance && (
                    <td>{ATTENDANCE[person.attendance_today] ? <Badge variant={ATTENDANCE[person.attendance_today][1]}>{ATTENDANCE[person.attendance_today][0]}</Badge> : <span className="team-meta">{person.role === 'admin' ? '-' : 'Not in yet'}</span>}</td>
                  )}
                </tr>
              )
            })}
          </tbody>
        </table>
      </div>
    </section>
  )
}
