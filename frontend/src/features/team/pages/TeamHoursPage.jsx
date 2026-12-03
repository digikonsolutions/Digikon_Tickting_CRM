import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Card, KpiCard, Skeleton, Table } from '../../../components/ui'
import { formatMinutes } from '../../time/timeEvents'
import { PeriodPicker } from '../components/PeriodPicker'
import { TeamHeader } from '../components/TeamHeader'
import { useTeamDashboard } from '../useTeamDashboard'
import '../team.css'

/** Hours logged on team tasks in a day, week or month: by person and by list. */
export function TeamHoursPage() {
  const { data, error, isLoading, range, setRange } = useTeamDashboard()
  const person = (who) => (data?.sees_team ? <Link to={`/team/people/${who.id}`}>{who.name}</Link> : who.name)

  return (
    <section className="team-page">
      <TeamHeader
        title="Hours"
        subtitle={data && !data.sees_team ? 'Your time on team tasks, logged with the timer or added by hand.' : 'Time on team tasks, logged with the timer or added by hand.'}
        seesTeam={data?.sees_team}
        action={data?.can_export && <a className="ui-button ui-button-secondary ui-button-md" href={authService.teamHoursCsvUrl(range)}>Download CSV</a>}
      />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && (
        <>
          <Card>
            <PeriodPicker period={range.period} date={range.date} shown={data.hours} onChange={setRange} />
            <div className="team-cards">
              <KpiCard title="Logged in this period" value={formatMinutes(data.hours.total_minutes)} icon="clock" />
              {data.sees_team && <KpiCard title="People who logged time" value={data.hours.people.length} icon="users" />}
              <KpiCard title="Lists worked on" value={data.hours.lists.filter((row) => row.minutes > 0).length} icon="check" />
            </div>
          </Card>

          {data.sees_team && (
            <Card title="By person">
              <Table
                emptyTitle="No hours in this period"
                emptyText="Choose another day, week or month."
                rows={data.hours.people.map((row) => ({ ...row, id: row.user.id }))}
                columns={[
                  { key: 'user', label: 'Employee', render: person },
                  { key: 'minutes', label: 'Logged', render: formatMinutes },
                ]}
              />
            </Card>
          )}

          <Card title="By list">
            <Table
              emptyTitle="No hours in this period"
              emptyText="Time logged on tasks appears here."
              rows={data.hours.lists.map((row) => ({ ...row, id: row.list_id }))}
              columns={[
                { key: 'list', label: 'List', render: (list, row) => `${row.space}: ${list}` },
                { key: 'minutes', label: 'In this period', render: formatMinutes },
                { key: 'total_minutes', label: 'All time', render: formatMinutes },
                { key: 'estimate_hours', label: 'Estimated', render: (value) => (value ? `${value} h` : '—') },
              ]}
            />
          </Card>
        </>
      )}
    </section>
  )
}
