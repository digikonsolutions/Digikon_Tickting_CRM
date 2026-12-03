import { useCallback } from 'react'
import { NavLink, Outlet } from 'react-router-dom'
import { authService } from '../../../../auth/authService'
import { useAsync } from '../../../../hooks/useAsync'
import { PageHeader } from '../../../../components/ui'
import '../../attendance.css'

/** The administrator's attendance area. The Requests tab shows how many are waiting. */
export function AdminAttendanceLayout() {
  const load = useCallback(async () => {
    const [corrections, leave, access, extra] = await Promise.all([
      authService.listAdminAttendanceCorrections('pending'),
      authService.listAdminLeave('pending'),
      authService.getAdminAccess().catch(() => null), // the badge is a courtesy: never break the page for it
      authService.listAdminExtraHours('pending').catch(() => null),
    ])
    return { corrections: corrections.corrections.length, leave: leave.requests.length, extra: extra?.extra?.length ?? 0, access: (access?.pending_reviews ?? 0) + (access?.pending_devices ?? 0) }
  }, [])
  const { data, reload } = useAsync(load)
  const pending = (data?.corrections ?? 0) + (data?.leave ?? 0) + (data?.extra ?? 0)

  const tabs = [
    { to: '/admin/attendance', label: 'Today', end: true },
    { to: '/admin/attendance/records', label: 'Records' },
    { to: '/admin/attendance/requests', label: 'Requests', badge: pending },
    { to: '/admin/attendance/reports', label: 'Reports' },
    { to: '/admin/attendance/insights', label: 'Insights' },
    { to: '/admin/attendance/months', label: 'Month close' },
    { to: '/admin/attendance/access', label: 'Access', badge: data?.access ?? 0 },
    { to: '/admin/attendance/settings', label: 'Settings' },
  ]

  return (
    <section className="page att-admin">
      <PageHeader eyebrow="Administration" title="Attendance" subtitle="Who is working, who is not, and what needs your decision." />
      <nav className="att-tabs" aria-label="Attendance sections">
        {tabs.map((tab) => (
          <NavLink key={tab.to} to={tab.to} end={tab.end} className={({ isActive }) => `att-tab${isActive ? ' is-active' : ''}`}>
            {tab.label}
            {tab.badge > 0 && <span className="att-badge" aria-label={`${tab.badge} waiting`}>{tab.badge}</span>}
          </NavLink>
        ))}
      </nav>
      <Outlet context={{ pending: data ?? { corrections: 0, leave: 0 }, refreshPending: reload }} />
    </section>
  )
}
