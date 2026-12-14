import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link, NavLink, Outlet, useLocation, useSearchParams } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { ROLES } from '../../../auth/roles'
import { useAsync } from '../../../hooks/useAsync'
import { Avatar, Icon } from '../../../components/ui'
import { BrandMark } from '../../../branding/BrandMark'
import { TeamAssistant } from './TeamAssistant'
import { TeamMoreMenu } from './TeamMoreMenu'
import { TeamSearch, useSearchShortcut } from './TeamSearch'
import { TeamUserMenu, useTeamLook } from './TeamUserMenu'
import { NotificationBell } from '../../notifications'
import { TimerPill } from '../../time'
import { useHeartbeat } from '../../activity'
import '../teamShell.css'

/** Departments shown before the rest wait behind "Show all": a 50-department tree stays short. */
const SHOWN = 25
/** How many recently opened departments are remembered. */
const RECENT = 5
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

/** Each department keeps one colour wherever it appears, so it is recognised by sight. */
const TINTS = [['#e3f2e9', '#1f7a4d'], ['#e3ecfb', '#2457b8'], ['#efe6fb', '#6a3fc2'], ['#fdeadb', '#b85a17'], ['#fbe4ef', '#b02a68'], ['#e1f3f3', '#17787a'], ['#fbf1d6', '#8f6a0c'], ['#e8ebf0', '#3f4b5f']]
export const tint = (id) => { const [soft, strong] = TINTS[id % TINTS.length]; return { background: soft, color: strong } }

/** The lists of one department, fetched only when the department is opened in the tree. */
function DepartmentLists({ departmentId, version }) {
  const [lists, setLists] = useState(null)
  const [params] = useSearchParams()
  const { pathname } = useLocation()
  const here = pathname === `/team/spaces/${departmentId}` ? params.get('list') : null
  useEffect(() => {
    let current = true
    authService.getTeamSpaceLists(departmentId).then((result) => { if (current) setLists(result.lists) }).catch(() => { if (current) setLists([]) })
    return () => { current = false }
  }, [departmentId, version])
  if (lists === null) return <p className="tshell-sublist-note">Loading…</p>
  if (lists.length === 0) return <p className="tshell-sublist-note">No lists yet.</p>

  return (
    <ul className="tshell-sublist">
      {lists.map((list) => (
        <li key={list.id}>
          <Link to={`/team/spaces/${departmentId}?list=${list.id}`} className={`tshell-sublink${String(list.id) === here ? ' is-active' : ''}`}>
            <i style={{ background: list.color ?? '#9aa7ab' }} aria-hidden="true" />
            <span>{list.name}</span>
            {list.open_tasks > 0 && <small>{list.open_tasks}</small>}
          </Link>
        </li>
      ))}
    </ul>
  )
}

function DepartmentLink({ department, pinned, onPin, compact = false }) {
  const { pathname } = useLocation()
  const active = pathname === `/team/spaces/${department.id}`
  const [expanded, setExpanded] = useState(active && !compact)
  // Going to a department opens it in the tree (once, in its own section, not again under Recent).
  useEffect(() => { if (active && !compact) setExpanded(true) }, [active, compact])
  return (
    <li className="tshell-dept">
      <div className="tshell-deptrow">
        {compact ? <span className="tshell-chevron" aria-hidden="true" /> : <button type="button" className="tshell-chevron" aria-expanded={expanded} aria-label={`${expanded ? 'Hide' : 'Show'} the lists of ${department.name}`} onClick={() => setExpanded((value) => !value)}><svg viewBox="0 0 10 10" width="10" height="10" aria-hidden="true" className={expanded ? 'is-open' : ''}><path d="M3 1.5 7 5 3 8.5" fill="none" stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" /></svg></button>}
        <NavLink to={`/team/spaces/${department.id}`} end className={({ isActive }) => `tshell-link${isActive ? ' is-active' : ''}`}>
          <span className="tshell-tile" aria-hidden="true" style={tint(department.id)}>{department.name.slice(0, 1).toUpperCase()}</span>
          <span className="tshell-name">{department.name}</span>
          {department.open_tasks > 0 && <span className="tshell-count">{department.open_tasks}</span>}
        </NavLink>
        <button type="button" className={`tshell-pin${pinned ? ' is-pinned' : ''}`} aria-pressed={pinned} aria-label={`${pinned ? 'Unpin' : 'Pin'} ${department.name}`} onClick={() => onPin(department.id)}>★</button>
      </div>
      {expanded && <DepartmentLists departmentId={department.id} version={department.open_tasks} />}
    </li>
  )
}

/** The sidebar's departments: pinned first, then the person's own, then the rest, with a filter for a long list. */
function DepartmentTree({ departments, isAdmin = false }) {
  const { pathname } = useLocation()
  const [recent, setRecent] = useState(() => read('team:recent', []))
  // Opening a department puts it first in "Recent"; the last few are kept.
  const visitedId = Number(pathname.match(/^\/team\/spaces\/(\d+)/)?.[1]) || null
  useEffect(() => {
    if (!visitedId) return
    setRecent((current) => {
      if (current[0] === visitedId) return current
      const next = [visitedId, ...current.filter((id) => id !== visitedId)].slice(0, RECENT)
      write('team:recent', next)
      return next
    })
  }, [visitedId])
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
  // The administrator owns the account and runs every department, so no split into mine/other.
  const mine = isAdmin ? [] : rest.filter((department) => department.mine)
  const others = isAdmin ? rest : rest.filter((department) => !department.mine)
  const limit = showAll || query ? Infinity : SHOWN
  let budget = limit
  const take = (list) => { const part = list.slice(0, Math.max(0, budget)); budget -= part.length; return part }
  // Recent shows where you have just been; those departments also stay in their own section below.
  const recents = query ? [] : recent.map((id) => matches.find((department) => department.id === id)).filter(Boolean).slice(0, 3)
  const sections = [
    ['Recent', recents, recents.length, true],
    ['Starred', take(pinned), pinned.length],
    ['My departments', take(mine), mine.length],
    [isAdmin ? 'All departments' : mine.length > 0 || pinned.length > 0 ? 'Other departments' : 'Departments', take(others), others.length],
  ]
  const hidden = matches.length - sections.reduce((sum, [, shown, , duplicate]) => sum + (duplicate ? 0 : shown.length), 0)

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
          {sections.map(([label, shown, total, duplicate]) => total > 0 && (
            <div key={label}>
              <p className="tshell-sub">{label}</p>
              <ul className="tshell-list">
                {shown.map((department) => <DepartmentLink key={department.id} department={department} pinned={pins.includes(department.id)} onPin={togglePin} compact={duplicate} />)}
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
  const { user, signOut } = useAuth()
  const look = useTeamLook()
  const location = useLocation()
  const [isNavOpen, setNavOpen] = useState(false)
  const [isSearching, setSearching] = useState(false)
  // Bumped after AI changed something, so the page underneath loads again.
  const [round, setRound] = useState(0)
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
  const departmentInView = Number(location.pathname.match(/^\/team\/spaces\/(\d+)/)?.[1]) || undefined
  const canSeePeople = Boolean(data?.can_manage || data?.leads || user.role === ROLES.ADMIN)
  const sections = [
    { to: '/team', label: 'Home', icon: 'dashboard', end: true },
    { to: '/team/inbox', label: 'Inbox', icon: 'inbox', badge: data?.inbox_unread },
    { to: '/team/my-work', label: 'My tasks', icon: 'check' },
    { to: '/team/tasks', label: 'All tasks', icon: 'queue' },
    { to: '/team/assign', label: 'Assign task', icon: 'plus' },
    ...(canSeePeople ? [{ to: '/team/workload', label: 'Workload', icon: 'clock' }, { to: '/team/people', label: 'Employees', icon: 'users' }] : []),
  ]

  return (
    <div className={`tshell${isNavOpen ? ' is-nav-open' : ''}`} style={look.style}>
      <aside className="tshell-side" aria-label="Team Management">
        <div className="tshell-brand">
          <Link className="brand" to="/team"><BrandMark /></Link>
          <span className="tshell-area">Team Management</span>
        </div>
        <nav className="tshell-nav" aria-label="Team sections">
          {sections.map((section) => (
            <NavLink key={section.to} to={section.to} end={section.end} className={({ isActive }) => `tshell-link${isActive ? ' is-active' : ''}`}>
              <Icon name={section.icon} size={18} className="tshell-icon" />
              <span className="tshell-name">{section.label}</span>
              {section.badge > 0 && <span className="tshell-badge" aria-label={`${section.badge} unread`}>{section.badge > 99 ? '99+' : section.badge}</span>}
            </NavLink>
          ))}
          <TeamMoreMenu canManage={Boolean(data?.can_manage)} onSearch={() => setSearching(true)} />
        </nav>
        <DepartmentTree departments={departments} isAdmin={user.role === ROLES.ADMIN} />
        <div className="tshell-foot">
          <Link className="tshell-link" to="/team/spaces"><Icon name={data?.can_manage ? 'settings' : 'building'} size={18} className="tshell-icon" /><span className="tshell-name">{data?.can_manage ? 'Manage departments' : 'All departments'}</span></Link>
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
          <TeamUserMenu user={user} look={look} onSignOut={() => signOut?.()} />
        </header>
        <main className="tshell-main">
          {/* The AI builder is on every Team page; the Assign page has its own "Fill with AI" in the form. */}
          {location.pathname !== '/team/assign' && (
            <TeamAssistant key={departmentInView ?? 'any'} spaceId={departmentInView} onChanged={() => { setRound((value) => value + 1); announceDepartmentsChanged() }} />
          )}
          <div key={round}><Outlet /></div>
        </main>
        <TeamSearch open={isSearching} onClose={() => setSearching(false)} />
      </div>
      {isNavOpen && <button type="button" className="tshell-scrim" aria-label="Close the Team menu" onClick={() => setNavOpen(false)} />}
    </div>
  )
}
