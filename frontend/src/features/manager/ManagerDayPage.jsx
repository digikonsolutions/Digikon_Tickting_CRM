import { authService } from '../../auth/authService'
import { PageHeader } from '../../components/ui'
import { useAuth } from '../../auth/useAuth'
import { ManagerBoard, TeamSalaries } from './ManagerBoard'

const load = (view, date) => (view === 'week' ? authService.getManagerWeek(date) : authService.getManagerDay(date))

/** A manager's own screen: their own work first, then the people of their agencies. */
export function ManagerDayPage() {
  const { user } = useAuth()
  return (
    <section className="mgr-page">
      <PageHeader title="Managed team" subtitle="Your own work and the day of everyone in your agencies: what is given, worked and still free." />
      <ManagerBoard load={load} ownTitle="My own work" projectLinks={user.role === 'admin'} canManage />
      <TeamSalaries />
    </section>
  )
}
