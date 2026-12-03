import { Link } from 'react-router-dom'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, Card, EmptyState, Skeleton, Table } from '../../../components/ui'
import { TeamHeader } from '../components/TeamHeader'
import { useTeamDashboard } from '../useTeamDashboard'
import '../team.css'

/** How much each person has on, for the people a team lead or the admin looks after. */
export function TeamPeoplePage() {
  const { data, error, isLoading } = useTeamDashboard()

  return (
    <section className="team-page">
      <TeamHeader title="People" subtitle="Open work and estimated hours per person. Open a name for their tasks and time." seesTeam={data?.sees_team} />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && !data.sees_team && <EmptyState title="Only for team leads">Team leads and the administrator see how work is spread across people.</EmptyState>}
      {data?.sees_team && (
        <Card>
          <p className="team-meta team-note">Open tasks per person, counted as in the overview: subtasks are not counted on their own. An estimate shared by several people is split between them.</p>
          <Table
            emptyTitle="No members yet"
            emptyText="Add members to a department to see their workload."
            rows={data.workload.map((row) => ({ ...row, id: row.user.id }))}
            columns={[
              { key: 'user', label: 'Employee', render: (who) => <span className="team-person-cell"><Avatar name={who.name} size="sm" /><Link to={`/team/people/${who.id}`}>{who.name}</Link></span> },
              { key: 'open_tasks', label: 'Open tasks' },
              { key: 'estimated_hours', label: 'Estimated hours', render: (value, row) => `${value} h${row.unestimated ? ` (${row.unestimated} without an estimate)` : ''}` },
            ]}
          />
        </Card>
      )}
    </section>
  )
}
