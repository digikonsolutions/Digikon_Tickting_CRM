import { useAuth } from '../../../auth/useAuth'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { EmptyState, KpiCard, Skeleton } from '../../../components/ui'
import { formatMinutes } from '../../time/timeEvents'
import { MyTasks, QuickAdd } from '../components/MyTasks'
import { TeamHeader } from '../components/TeamHeader'
import { useTeamDashboard } from '../useTeamDashboard'
import '../team.css'

/** The tasks assigned to me, grouped by when they are due, with a quick way to add one and time it. */
export function TeamMyWorkPage() {
  const { user } = useAuth()
  const { data, error, isLoading, reload } = useTeamDashboard()
  // An administrator who is not an employee has no tasks of their own, so an empty list is not shown.
  const hasMyTasks = Object.values(data?.my_tasks ?? {}).some((group) => group.length > 0)

  return (
    <section className="team-page">
      <TeamHeader title="My work" subtitle="Everything assigned to you, by when it is due." seesTeam={data?.sees_team} />
      <ApiErrorMessage error={error} />
      {isLoading && !data && <Skeleton />}
      {data && (
        <>
          {data.me && (
            <div className="team-cards">
              <KpiCard title="Logged today" value={formatMinutes(data.me.today_minutes)} subtext={`${formatMinutes(data.me.today_team_minutes)} on team tasks`} icon="clock" />
              <KpiCard title="Logged this week" value={formatMinutes(data.me.week_minutes)} subtext={`${formatMinutes(data.me.week_team_minutes)} on team tasks`} icon="calendar" />
            </div>
          )}
          <QuickAdd lists={data.quick_lists} userId={user.id} onAdded={reload} />
          {data.me || hasMyTasks
            ? <MyTasks groups={data.my_tasks} onChanged={reload} />
            : <EmptyState title="No tasks of your own">This account is not a member of a department, so nothing is assigned to it. Open a department to see its tasks.</EmptyState>}
        </>
      )}
    </section>
  )
}
