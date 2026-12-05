import { Link } from 'react-router-dom'
import { Badge, Card } from '../../../components/ui'

/** Where a person works, in one place: their agency, and the internal departments they are in. Each is managed on its own side. */
export function WorkPanel({ work, employeeId }) {
  if (!work) return null
  const agency = work.assignments.length > 0
    ? work.assignments.map((assignment) => `${assignment.agency ?? 'An agency'}${assignment.since ? ` since ${assignment.since}` : ''}`).join(', ')
    : work.tied_agency ? `${work.tied_agency} (tied to this agency)` : 'Not assigned to an agency'

  return (
    <Card title="Where they work">
      <dl className="emp-work">
        <div>
          <dt>Agency</dt>
          <dd>{agency}</dd>
        </div>
        <div>
          <dt>Internal team</dt>
          <dd>
            {work.team_spaces.length === 0 ? 'Not in any department' : (
              <>
                <ul>
                  {work.team_spaces.map((space) => (
                    <li key={space.id}>
                      <Link to={`/team/spaces/${space.id}`}>{space.name}</Link>
                      {space.is_lead && <> <Badge variant="info">Department lead</Badge></>}
                      {space.archived && <> <Badge variant="slate">Archived</Badge></>}
                      {' '}<span className="emp-placeholder">{space.open_tasks} open {space.open_tasks === 1 ? 'task' : 'tasks'}</span>
                    </li>
                  ))}
                </ul>
                <Link to={`/team/people/${employeeId}`}>Their team tasks and hours</Link>
              </>
            )}
          </dd>
        </div>
      </dl>
    </Card>
  )
}
