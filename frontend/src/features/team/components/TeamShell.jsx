import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link, NavLink, Outlet, useLocation } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { ROLES } from '../../../auth/roles'
import { useAsync } from '../../../hooks/useAsync'
import { Avatar } from '../../../components/ui'
import { BrandMark } from '../../../branding/BrandMark'
import { TeamSearch, useSearchShortcut } from './TeamSearch'
import { NotificationBell } from '../../notifications'
import { TimerPill } from '../../time'
import { useHeartbeat } from '../../activity'
import '../teamShell.css'

/** Departments shown before the rest wait behind "Show all": a 50-department tree stays short. */
const SHOWN = 25
const read = (key, fallback) => {
  try {
    return JSON.parse(window.localStorage.getItem(key)) ?? fallback
  } catch {
    return fallback
  }
}
const write = (key, value) => {
  try {
    window.localStorage.setItem(key, JSON.stringify(value))
  } catch {
    // Remembering is a convenience only.
  }
}

/** Anything that changes the departments (create, rename, archive) calls this so the tree redraws. */
export function announceDepartmentsChanged() {
  window.dispatchEvent(new Event('team:departments-changed'))
}

function DepartmentLink({ department, pinned, onPin }) {
  return (
    <li className="tshell-dept">
      <NavLink to={`/team/spaces/${department.id}`} className={({ isActive }) => `tshell-link${isActive ? ' is-active' : ''}`}>
        <span className="tshell-tile" aria-hidden="true">{department.name.slice(0, 1).toUpperCase()}</span>
        <span className="tshell-name">{department.name}</span>
        {department.open_tasks > 0 && <span className="tshell-count">{department.open_tasks}</span>}
      </NavLink>
      <button type="button" className={`tshell-pin${pinned ? ' is-pinned' : ''}`} aria-pressed={pinned} aria-label={`${pinned ? 'Unpin' : 'Pin'} ${department.name}`} onClick={() => onPin(department.id)}>★</button>
    </li>
  )
}

/** The sidebar's departments: pinned first, then the person's own, then the rest, with a filter for a long list. */
function DepartmentTree({ departments }) {
  const [filter, setFilter] = useState('')
  const [open, setOpen] = useState(() => read('team:tree-open', true))
  const [showAll, setShowAll] = useState(false)
  const [pins, setPins] = useState(() => read('team:pins', []))
  const togglePin = (id) => setPins((current) => {
    const next = current.includes(id) ? current.filter((value) => value !== id) : [...current, id]
    write('team:pins', next)
    return next
  })
  const toggleOpen = () => setOpen((value) => { write('team:tree-open', !value); return !value })
  const query = filter.trim().toLowerCase()
  const matches = useMemo(() => departments.filter((department) => !department.archived && department.name.toLowerCase().includes(query)), [departments, query])
  const pinned = matches.filter((department) => pins.includes(department.id))
  const rest = matches.filter((department) => !pins.includes(department.id))
  const mine = rest.filter((department) => department.mine)
  const others = rest.filter((department) => !department.mine)
  const limit = showAll || query ? Infinity : SHOWN
  let budget = limit
  const take = (list) => { const part = list.slice(0, Math.max(0, budget)); budget -= part.length; return part }
  const sections = [
    ['Pinned', take(pinned), pinned.length],
    ['My departments', take(mine), mine.length],
    [mine.length > 0 || pinned.length > 0 ? 'Other departments' : 'Departments', take(others), others.length],
  ]
  const hidden = matches.length - sections.reduce((sum, [, shown]) => sum + shown.length, 0)

  return (
    <div className="tshell-tree">
      <button type="button" className="tshell-group" aria-expanded={open} onClick={toggleOpen}>
        <span aria-hidden="true">{open ? '▾' : '▸'}</span> Departments <span className="tshell-total">{departments.filter((d) => !d.archived).length}</span>
      </button>
      {open && (
        <>
          {departments.length > 8 && (
            <input className="tshell-filter" type="search" placeholder="Find a department" aria-label="Find a department" value={filter} onChange={(event) => setFilter(event.target.value)} />
          )}
          {sections.map(([label, shown, total]) => total > 0 && (
            <div key={label}>
              <p className="tshell-sub">{label}</p>
              <ul className="tshell-list">
                {shown.map((department) => <DepartmentLink key={department.id} department={department} pinned={pins.includes(department.id)} onPin={togglePin} />)}
              </ul>
            </div>
          ))}
          {matches.length === 0 && <p className="tshell-empty">{query ? 'No department matches.' : 'No departments yet.'}</p>}
          {hidden > 0 && <button type="button" className="tshell-more" onClick={() => setShowAll(true)}>Show all ({hidden} more)</button>}
        </>
      )}
    </div>
  )
}

/**
 * The Team Management area: its own frame, apart from the agency app. The sidebar holds the area's sections and the
 * expandable tree of departments, so a new department shows up as soon as it exists.
 */
export function TeamShell() {
  const { user } = useAuth()
  const location = useLocation()
  const [isNavOpen, setNavOpen] = useState(false)
  const [isSearching, setSearching] = useState(false)
  useSearchShortcut(useCallback(() => setSearching((value) => !value), []))
  // The silent presence signal of employees keeps running here, as everywhere else they work.
  useHeartbeat(user.role === ROLES.EMPLOYEE)
  const { data, reload } = useAsync(useCallback(() => authService.getTeamSidebar(), []))
  useEffect(() => {
    window.addEventListener('team:departments-changed', reload)
    return () => window.removeEventListener('team:departments-changed', reload)
  }, [reload])
  useEffect(() => setNavOpen(false), [location.pathname])
  const departments = data?.departments ?? []
  const canSeePeople = Boolean(data?.can_manage || data?.leads || user.role === ROLES.ADMIN)
  const sections = [
    { to: '/team', label: 'Home', end: true },
    { to: '/team/my-work', label: 'My tasks' },
    ...(canSeePeople ? [{ to: '/team/people', label: 'Employees' }] : []),
    { to: '/team/hours', label: 'Hours' },
  ]

  return (
    <div className={`tshell${isNavOpen ? ' is-nav-open' : ''}`}>
      <aside className="tshell-side" aria-label="Team Management">
        <div className="tshell-brand">
          <Link className="brand" to="/team"><BrandMark /></Link>
          <span className="tshell-area">Team Management</span>
        </div>
        <nav className="tshell-nav" aria-label="Team sections">
          {sections.map((section) => (
            <NavLink key={section.to} to={section.to} end={section.end} className={({ isActive }) => `tshell-link${isActive ? ' is-active' : ''}`}>
              <span className="tshell-name">{section.label}</span>
            </NavLink>
          ))}
        </nav>
        <DepartmentTree departments={departments} />
        <div className="tshell-foot">
          {data?.can_manage && <Link className="tshell-link" to="/team/spaces"><span className="tshell-name">＋ Manage departments</span></Link>}
          {!data?.can_manage && <Link className="tshell-link" to="/team/spaces"><span className="tshell-name">All departments</span></Link>}
        </div>
      </aside>
      <div className="tshell-body">
        <header className="tshell-top">
          <button type="button" className="tshell-burger" aria-label="Open the Team menu" aria-expanded={isNavOpen} onClick={() => setNavOpen((value) => !value)}>☰</button>
          <Link className="tshell-back" to={user.role === ROLES.ADMIN ? '/admin/dashboard' : '/my-work'}>← Back to workspace</Link>
          <button type="button" className="tshell-search" onClick={() => setSearching(true)} aria-label="Search the team">
            <span aria-hidden="true">⌕</span> Search <kbd>Ctrl K</kbd>
          </button>
          <span className="tshell-spacer" />          <TimerPill />
          <NotificationBell />
          <span className="tshell-user"><Avatar name={user.name} size="sm" /><span>{user.name}</span></span>
        </header>
        <main className="tshell-main"><Outlet /></main>
        <TeamSearch open={isSearching} onClose={() => setSearching(false)} />
      </div>
      {isNavOpen && <button type="button" className="tshell-scrim" aria-label="Close the Team menu" onClick={() => setNavOpen(false)} />}
    </div>
  )
}
