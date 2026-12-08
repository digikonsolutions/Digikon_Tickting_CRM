import { NavLink } from 'react-router-dom'
import { useAuth } from '../../../auth/useAuth'
import { PageHeader } from '../../../components/ui'
import '../team.css'

// People is for leads and the admin. Pages that have no dashboard of their own remember what an earlier page learned.
let remembered = false

const SECTIONS = [
  { to: '/team', label: 'Overview', end: true },
  { to: '/team/my-work', label: 'My work' },
  { to: '/team/tasks', label: 'All tasks' },
  { to: '/team/spaces', label: 'Departments' },
  { to: '/team/workload', label: 'Workload', leads: true },
  { to: '/team/hours', label: 'Hours' },
  { to: '/team/people', label: 'People', leads: true },
]

/** The title of a Team page with the sections of the area under it, so every page says where it is. */
export function TeamHeader({ title, subtitle, action, seesTeam }) {
  const { user } = useAuth()
  if (typeof seesTeam === 'boolean') remembered = seesTeam
  else if (user?.role === 'admin') remembered = true
  return (
    <>
      <PageHeader eyebrow="Team" title={title} subtitle={subtitle} action={action} />
      <nav className="team-nav" aria-label="Team sections">
        {SECTIONS.filter((section) => !section.leads || remembered).map((section) => (
          <NavLink key={section.to} to={section.to} end={section.end} className={({ isActive }) => `team-nav-link${isActive ? ' is-active' : ''}`}>{section.label}</NavLink>
        ))}
      </nav>
    </>
  )
}
