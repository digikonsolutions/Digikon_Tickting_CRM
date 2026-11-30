import { useEffect } from 'react'
import { NavLink, Outlet } from 'react-router-dom'
import { PageHeader } from '../../../components/ui'
import '../attendance.css'

const TABS = [
  { to: '/my-work/attendance', label: 'Today', end: true },
  { to: '/my-work/attendance/calendar', label: 'Calendar' },
  { to: '/my-work/attendance/history', label: 'History' },
  { to: '/my-work/attendance/requests', label: 'Requests' },
]

/** The employee's attendance area: a header and four views. Each view is its own address, so it can be bookmarked. */
export function AttendanceLayout() {
  // "Add to home screen" for employees. Attendance is the company's own app, so this applies even when they see an
  // agency's branding (the sign-in page leaves it out for agency users).
  useEffect(() => {
    for (const [rel, href] of [['manifest', '/manifest.webmanifest'], ['apple-touch-icon', '/apple-touch-icon.png']]) {
      if (!document.querySelector(`link[rel="${rel}"]`)) document.head.appendChild(Object.assign(document.createElement('link'), { rel, href }))
    }
  }, [])
  return (
    <section className="page att-page">
      <PageHeader eyebrow="My day" title="Attendance" subtitle="Check in, take breaks, check out, and see how your days add up." />
      <nav className="att-tabs" aria-label="Attendance sections">
        {TABS.map((tab) => <NavLink key={tab.to} to={tab.to} end={tab.end} className={({ isActive }) => `att-tab${isActive ? ' is-active' : ''}`}>{tab.label}</NavLink>)}
      </nav>
      <Outlet />
    </section>
  )
}
