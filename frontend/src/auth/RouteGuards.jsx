import { useEffect, useState } from 'react'
import { Link, Navigate, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom'
import { useAuth } from './useAuth'
import { BrandMark } from '../branding/BrandMark'
import { useBranding } from '../branding/useBranding'
import { isAgencyRole, postLoginPath, ROLE_HOME, ROLE_LABELS, ROLES } from './roles'
import { getStoredPortal, portalPath } from './portal'
import { ApiErrorMessage } from '../features/auth/components/ApiErrorMessage'
import { Badge, Button, Icon, Loader } from '../components/ui'
import { NotificationBell } from '../features/notifications'
import { TimerPill } from '../features/time'
import { MonitoringConsent, useHeartbeat } from '../features/activity'
import { ExtensionNotice } from '../features/activity/components/ExtensionNotice'
import { SignOutGuard } from '../features/attendance/components/SignOutGuard'
import { AssistantWidget } from '../features/assistant'
import { useUrgentCounts } from '../features/admin/pages/useUrgentCounts'
import { useOpenRushCount } from '../features/queue/useOpenRushCount'
import { CommandPalette } from '../features/shell/CommandPalette'
import { CreateMenu } from '../features/shell/CreateMenu'
import '../features/shell/shell.css'

export function ProtectedRoute() {
  const { user, isLoading, authError, refreshSession } = useAuth()
  const location = useLocation()
  if (isLoading) return <Loader label="Checking your session…" />
  if (authError) return <div className="ui-loader-page" role="alert"><p>{authError}</p><Button type="button" variant="secondary" onClick={refreshSession}>Retry</Button></div>
  // Agency users who were signed in go back to their own portal, not the platform login.
  if (!user) return <Navigate to={portalPath(getStoredPortal())} replace state={{ from: `${location.pathname}${location.search}` }} />
  // Employees see nothing else until they accept the monitoring notice.
  if (user.role === ROLES.EMPLOYEE && user.monitoring_consent_required) return <MonitoringConsent />
  return <Outlet />
}

export function PublicOnlyRoute() {
  const { user, isLoading, authError, refreshSession } = useAuth()
  const location = useLocation()
  if (isLoading) return <Loader label="Checking your session…" />
  if (authError) return <div className="ui-loader-page" role="alert"><p>{authError}</p><Button type="button" variant="secondary" onClick={refreshSession}>Retry</Button></div>
  return user ? <Navigate to={postLoginPath(user, location.state?.from)} replace /> : <Outlet />
}

export function HomeRedirect() {
  const { user, isLoading, authError, refreshSession } = useAuth()
  if (isLoading) return <Loader label="Checking your session…" />
  if (authError) return <div className="ui-loader-page" role="alert"><p>{authError}</p><Button type="button" variant="secondary" onClick={refreshSession}>Retry</Button></div>
  return <Navigate to={user ? ROLE_HOME[user.role] : portalPath(getStoredPortal())} replace />
}

export function RoleRoute({ allowedRoles }) {
  const { user } = useAuth()
  // Agency users who open a page that is not theirs land on their dashboard; everyone else sees the unauthorized page.
  return allowedRoles.includes(user?.role) ? <Outlet /> : <Navigate to={isAgencyRole(user?.role) ? '/agency/dashboard' : '/unauthorized'} replace />
}

// One navigation for the agency workspace. Each item lists the roles that may see it, so the owner and the client
// share the same sections, order, icons and labels and only the visible items differ. Hidden items are also blocked
// at the route level (see AppRoutes) and by the API. `also` keeps the item highlighted on pages that belong to it.
const AGENCY_NAV = Object.freeze([
// Standard names a client from any country recognises (Projects, Tickets, Messages, Reports, Settings), grouped the
// way ClickUp and Jira group them: the work, the people, the numbers, then settings.
  { to: '/agency/dashboard', label: 'Dashboard', icon: 'dashboard', section: 'Work', roles: [ROLES.AGENCY_OWNER, ROLES.AGENCY_CLIENT] },
  { to: '/agency/projects', label: 'Projects', icon: 'briefcase', section: 'Work', roles: [ROLES.AGENCY_OWNER, ROLES.AGENCY_CLIENT] },
  { to: '/agency/tickets', label: 'Tickets', icon: 'ticket', section: 'Work', roles: [ROLES.AGENCY_OWNER, ROLES.AGENCY_CLIENT], also: ['/tickets/'] },
  // One address, two screens: the owner's inbox of client conversations (with the away assistant), and a client's
  // conversation with their agency. Both are "Messages".
  { to: '/agency/messages', label: 'Messages', icon: 'inbox', section: 'Work', roles: [ROLES.AGENCY_OWNER, ROLES.AGENCY_CLIENT] },
  { to: '/agency/support', label: 'Support', icon: 'chat', section: 'Work', roles: [ROLES.AGENCY_OWNER, ROLES.AGENCY_CLIENT] },
  { to: '/agency/clients', label: 'Clients', icon: 'user', section: 'People', roles: [ROLES.AGENCY_OWNER] },
  { to: '/agency/employees', label: 'Employees', icon: 'users', section: 'People', roles: [ROLES.AGENCY_OWNER, ROLES.AGENCY_CLIENT], badgeKey: 'rush' },
  { to: '/agency/reports', label: 'Reports', icon: 'chart', section: 'Insights', roles: [ROLES.AGENCY_OWNER, ROLES.AGENCY_CLIENT] },
  { to: '/agency/client-reports', label: 'Client reports', icon: 'file', section: 'Insights', roles: [ROLES.AGENCY_OWNER] },
  { to: '/agency/client-reports', label: 'Monthly report', icon: 'file', section: 'Insights', roles: [ROLES.AGENCY_CLIENT] },
  { to: '/agency/time', label: 'Time summary', icon: 'clock', section: 'Insights', roles: [ROLES.AGENCY_OWNER] },
  { to: '/agency/work-history', label: 'Work history', icon: 'image', section: 'Insights', roles: [ROLES.AGENCY_OWNER] },
  { to: '/agency/branding', label: 'Settings', icon: 'settings', section: 'Settings', roles: [ROLES.AGENCY_OWNER] },
])
const agencyNav = (role) => AGENCY_NAV.filter((item) => item.roles.includes(role)).map(({ roles: _roles, ...item }) => item)
const SIDEBAR_ITEMS = Object.freeze({
  [ROLES.ADMIN]: [
    { to: '/admin/dashboard', label: 'Dashboard', icon: 'dashboard', section: 'Overview' },
    { to: '/admin/projects', label: 'All projects', icon: 'briefcase', section: 'Projects' },
    { to: '/admin/tickets', label: 'All tickets', icon: 'ticket', section: 'Projects' },
    { to: '/client-messages', label: 'Client messages', icon: 'chat', section: 'Projects' },
    { to: '/team', label: 'Team tasks', icon: 'check', section: 'Team' },
    { to: '/admin/employees', label: 'Employees', icon: 'user', section: 'People' },
    { to: '/admin/managers', label: 'Managers', icon: 'users', section: 'People' },
    { to: '/admin/agencies', label: 'Agencies', icon: 'building', section: 'People' },
    { to: '/admin/agency-health', label: 'Agency health', icon: 'chart', section: 'People' },
    { to: '/admin/performance', label: 'Performance', icon: 'chart', section: 'People' },
    { to: '/admin/agency-owners', label: 'Agency owners', icon: 'shield', section: 'People' },
    { to: '/admin/agency-clients', label: 'Agency clients', icon: 'users', section: 'People' },
    { to: '/admin/assignments', label: 'Assignments', icon: 'calendar', section: 'People' },
    { to: '/admin/attendance', label: 'Attendance', icon: 'check', section: 'People' },
    { to: '/staff/tickets', label: 'Support queue', icon: 'inbox', section: 'Support' },
    { to: '/admin/assistant-log', label: 'Assistant log', icon: 'chat', section: 'Support' },
    { to: '/admin/rush-requests', label: 'Urgent requests', icon: 'alert', section: 'Support', badgeKey: 'urgent' },
    { to: '/admin/on-call', label: 'On call', icon: 'clock', section: 'Support' },
    { to: '/ads', label: 'Ad accounts', icon: 'chart', section: 'Support' },
    { to: '/staff/reports', label: 'Support reports', icon: 'chart', section: 'Support' },
    { to: '/staff/workload', label: 'Support workload', icon: 'users', section: 'Support' },
    { to: '/staff/settings', label: 'Support settings', icon: 'settings', section: 'Support' },
    { to: '/admin/private-reports', label: 'Private reports', icon: 'shield', section: 'People' },
    { to: '/admin/requests', label: 'Employee requests', icon: 'inbox', section: 'People' },
    { to: '/admin/announcements', label: 'Announcements', icon: 'bell', section: 'People' },
    { to: '/admin/presence', label: 'Presence and notices', icon: 'alert', section: 'People' },
    // Less-used pages: tucked behind the "More" toggle instead of crowding the main list.
    { to: '/admin/reports', label: 'Business reports', icon: 'chart', section: 'More' },
    { to: '/admin/time', label: 'Time report', icon: 'clock', section: 'More' },
    { to: '/admin/plans', label: 'Plans', icon: 'file', section: 'More' },
    { to: '/admin/history', label: 'Browser history', icon: 'search', section: 'More' },
  ],
  [ROLES.TEAM_LEAD]: [{ to: '/profile', label: 'My profile', icon: 'user' }],
  [ROLES.QA]: [{ to: '/profile', label: 'My profile', icon: 'user' }],
  [ROLES.EMPLOYEE]: [
    // Day first (where am I, am I checked in), then the work, then what to ask for, pay, the team and about me.
    { to: '/my-work', label: 'Home', icon: 'dashboard', section: 'My day', end: true },
    { to: '/my-work/attendance', label: 'Attendance', icon: 'check', section: 'My day' },
    { to: '/my-work/help', label: 'Requests', icon: 'inbox', section: 'My day' },
    { to: '/manager', label: 'Managed team', icon: 'users', section: 'My work', needs: 'manages_agencies' },
    { to: '/client-messages', label: 'Client messages', icon: 'chat', section: 'My work', needs: 'manages_agencies' },
    { to: '/team', label: 'Team tasks', icon: 'check', section: 'My work' },
    { to: '/ads', label: 'Ad accounts', icon: 'chart', section: 'My work', needs: 'handles_ads' },
    { to: '/my-work/tickets', label: 'Tickets', icon: 'ticket', section: 'My work' },
    { to: '/my-work/projects', label: 'Projects', icon: 'briefcase', section: 'My work' },
    { to: '/staff/tickets', label: 'My support tickets', icon: 'inbox', section: 'My work' },
    { to: '/my-work/week', label: 'Week', icon: 'calendar', section: 'My work' },
    { to: '/my-work/time', label: 'Time', icon: 'clock', section: 'My work' },
    { to: '/my-work/requests', label: 'Waiting on others', icon: 'chat', section: 'My work' },
    { to: '/my-work/documents', label: 'Pay and documents', icon: 'file', section: 'Company' },
    { to: '/my-work/announcements', label: 'Announcements', icon: 'bell', section: 'Company' },
    { to: '/my-work/team', label: 'Team', icon: 'users', section: 'Company' },
    { to: '/my-work/notices', label: 'Questions and notices', icon: 'alert', section: 'Me' },
    { to: '/my-feedback', label: 'My feedback', icon: 'chat', section: 'Me' },
    { to: '/my-work/data', label: 'My data', icon: 'search', section: 'Me' },
    { to: '/my-work/private-reports', label: 'Private reports', icon: 'shield', section: 'Me' },
  ],
  [ROLES.AGENCY_OWNER]: agencyNav(ROLES.AGENCY_OWNER),
  [ROLES.AGENCY_MEMBER]: [
    { to: '/agency/dashboard', label: 'Dashboard', icon: 'dashboard' },
    { to: '/agency/directory', label: 'Agency directory', icon: 'users' },
  ],
  [ROLES.AGENCY_CLIENT]: agencyNav(ROLES.AGENCY_CLIENT),
})

// Detail pages show "Parent / Page" in the header; the parent is a link back to the list.
const BREADCRUMB_PARENTS = [
  [/^\/team\/spaces\/\d+$/, { label: 'Departments', to: '/team/spaces' }],
  [/^\/team\/(spaces|my-work|hours|people|tasks|assign|workload)$/, { label: 'Team tasks', to: '/team' }],
  [/^\/team\/people\/\d+$/, { label: 'People', to: '/team/people' }],
  [/^\/agency\/projects\/\d+$/, { label: 'Projects', to: '/agency/projects' }],
  [/^\/agency\/support\/[A-Za-z]+-\d+$/, { label: 'Support', to: '/agency/support' }],
  [/^\/staff\/tickets\/[A-Za-z]+-\d+$/, { label: 'Support queue', to: '/staff/tickets' }],
  [/^\/agency\/clients\/\d+$/, { label: 'Clients', to: '/agency/clients' }],
  [/^\/agency\/employees\/\d+\/activity$/, { label: 'Employees', to: '/agency/employees' }],
  [/^\/agency\/employees\/\d+$/, { label: 'Employees', to: '/agency/employees' }],
  [/^\/admin\/projects\/\d+$/, { label: 'All projects', to: '/admin/projects' }],
  [/^\/admin\/attendance\/employees\/\d+$/, { label: 'Attendance', to: '/admin/attendance' }],
  [/^\/admin\/timeline-reviews\/\d+$/, { label: 'Timeline reviews', to: '/admin/timeline-reviews' }],
  [/^\/admin\/private-reports\/\d+$/, { label: 'Private reports', to: '/admin/private-reports' }],
  [/^\/my-work\/private-reports\/\d+$/, { label: 'Private reports', to: '/my-work/private-reports' }],
  [/^\/my-work\/help\/\d+$/, { label: 'Requests', to: '/my-work/help' }],
  [/^\/admin\/requests\/\d+$/, { label: 'Employee requests', to: '/admin/requests' }],
  [/^\/admin\/agencies\/\d+$/, { label: 'Agencies', to: '/admin/agencies' }],
  [/^\/admin\/managers\/\d+$/, { label: 'Managers', to: '/admin/managers' }],
  [/^\/admin\/employees\/\d+(\/activity)?$/, { label: 'Employees', to: '/admin/employees' }],
  [/^\/admin\/(employees|agency-owners)\/new$/, null],
]
function breadcrumbParent(pathname) {
  for (const [pattern, parent] of BREADCRUMB_PARENTS) if (pattern.test(pathname)) return parent
  return null
}

export function AppLayout() {
  const { user, signOut } = useAuth()
  const { displayName } = useBranding()
  const location = useLocation()
  const navigate = useNavigate()
  const [signOutError, setSignOutError] = useState(null)
  const [isSigningOut, setIsSigningOut] = useState(false)
  // Employees are asked first, in case they are still checked in or a timer is running.
  const [isLeaving, setIsLeaving] = useState(false)
  const [isNavOpen, setIsNavOpen] = useState(false)
  // Silent for employees only: no panel, no indicator. Everything it records is visible to admins alone.
  useHeartbeat(user.role === ROLES.EMPLOYEE)
  // Admins see how many urgent requests are waiting for a quote next to the menu entry.
  const urgentCounts = useUrgentCounts(user.role === ROLES.ADMIN)
  // Agency owners and clients see how many of their urgent requests are still open next to Employees.
  const openRush = useOpenRushCount(user.role === ROLES.AGENCY_OWNER || user.role === ROLES.AGENCY_CLIENT)
  const badges = { urgent: urgentCounts.pending, rush: openRush }
  const [isSidebarCollapsed, setIsSidebarCollapsed] = useState(() => {
    try {
      return window.localStorage.getItem('ui:sidebar-collapsed') === 'true'
    } catch {
      return false
    }
  })
  // The "More" nav group (less-used admin pages) remembers whether it was left open.
  const [isMoreOpen, setIsMoreOpen] = useState(() => {
    try {
      return window.localStorage.getItem('ui:nav-more-open') === 'true'
    } catch {
      return false
    }
  })
  const visibleItems = [
    // Some entries are only for people the server marks, such as the Ads department.
    ...(SIDEBAR_ITEMS[user.role] ?? []).filter((item) => !item.needs || user[item.needs]),
  ]
  const sidebarGroups = visibleItems.reduce((groups, item) => {
    const section = item.section ?? 'Work'
    const group = groups.find((candidate) => candidate.label === section)
    if (group) group.items.push(item)
    else groups.push({ label: section, items: [item] })
    return groups
  }, [])
  const pageTitle = visibleItems.find((item) => location.pathname === item.to)?.label
    ?? (location.pathname.startsWith('/tickets/')
      ? 'Ticket'
      : /^\/admin\/employees\/\d+$/.test(location.pathname)
      ? 'Employee'
      : /^\/admin\/agencies\/\d+$/.test(location.pathname)
      ? 'Agency'
      : /^\/admin\/managers\/\d+$/.test(location.pathname)
      ? 'Manager'
      : /^\/admin\/timeline-reviews\/\d+$/.test(location.pathname)
      ? 'Scheduling'
      : /\/private-reports\/\d+$/.test(location.pathname)
      ? 'Report'
      : /\/(my-work\/help|admin\/requests)\/\d+$/.test(location.pathname)
      ? 'Request'
      : /^\/agency\/clients\/\d+$/.test(location.pathname)
      ? 'Client'
      : /^\/agency\/employees\/\d+\/activity$/.test(location.pathname)
      ? 'Employee activity'
      : /^\/agency\/employees\/\d+$/.test(location.pathname)
      ? 'Employee'
      : location.pathname === '/agency/projects/new'
      ? 'New project'
      : /^\/(agency\/support|staff\/tickets)\/[A-Za-z]+-\d+$/.test(location.pathname)
      ? 'Ticket'
      : /^\/team\/spaces\/\d+$/.test(location.pathname)
      ? 'Department'
      : /^\/team\/people\/\d+$/.test(location.pathname)
      ? 'Person'
      : location.pathname.startsWith('/admin/projects/') || location.pathname.startsWith('/agency/projects/') || location.pathname.startsWith('/my-work/projects/')
      ? 'Project details'
      : ({
      '/profile': 'My profile',
      '/team': 'Team tasks',
      '/team/spaces': 'Departments',
      '/team/my-work': 'My work',
  '/team/tasks': 'All tasks',
  '/team/assign': 'Assign a task',
  '/team/workload': 'Workload',
      '/team/hours': 'Hours',
      '/team/people': 'People',
      '/notifications': 'Notifications',
      '/settings/notifications': 'Notification settings',
      '/admin/users': 'Employees',
      '/admin/employees': 'Employees',
      '/admin/employees/new': 'Create Employee',
      '/admin/agency-owners': 'Agency owners',
      '/admin/agency-owners/new': 'Create Agency Owner',
      '/admin/agency-clients': 'Agency clients',
      '/admin/dashboard': 'Dashboard',
      '/admin/projects': 'All projects',
      '/admin/tickets': 'All tickets',
      '/admin/reports': 'Business reports',
      '/admin/assignments': 'Assignments',
      '/admin/managers': 'Managers',
      '/manager': 'Managed team',
      '/client-messages': 'Client messages',
      '/admin/timeline-reviews': 'Timeline reviews',
      '/admin/rush-requests': 'Urgent requests',
      '/admin/on-call': 'On call',
      '/admin/agency-health': 'Agency health',
      '/admin/assistant-log': 'Assistant log',
      '/admin/performance': 'Performance',
      '/admin/time': 'Time report',
      '/my-work/attendance': 'Attendance',
      '/my-work/attendance/calendar': 'Attendance calendar',
      '/my-work/attendance/history': 'Attendance history',
      '/my-work/attendance/requests': 'Attendance requests',
      '/admin/attendance': 'Attendance',
      '/admin/attendance/records': 'Attendance records',
      '/admin/attendance/requests': 'Attendance requests',
      '/admin/attendance/reports': 'Attendance reports',
      '/admin/attendance/access': 'Attendance access',
      '/admin/attendance/settings': 'Attendance settings',
      '/agency/time': 'Time summary',
      '/agency/ads': 'Ad results',
      '/ads': 'Ad accounts',
      '/agency/work-history': 'Work history',
      '/agency/dashboard': 'Dashboard',
      '/agency/projects': 'Projects',
      '/agency/reports': 'Reports',
      '/agency/client-reports': 'Client reports',
      '/agency/employees': 'Employees',
      '/agency/clients': 'Clients',
      '/agency/tickets': 'Tickets',
      '/agency/messages': 'Messages',
      '/agency/support': 'Support',
      '/agency/support/new': 'New ticket',
      '/agency/support/help': 'Get support',
      '/staff/tickets': 'Support queue',
      '/staff/reports': 'Support reports',
      '/staff/settings': 'Support settings',
      '/staff/workload': 'Support workload',
      '/agency/support/recurring': 'Recurring tickets',
      '/agency/branding': 'Settings',
      '/agency/directory': 'Agency directory',
    }[location.pathname] ?? 'Workspace'))

  const breadcrumb = breadcrumbParent(location.pathname)

  // "Agencies · Digikon" in the tab and in history; falls back to the plain name when the page has no title.
  useEffect(() => {
    const brand = displayName || 'Digikon Solutions'
    document.title = pageTitle && pageTitle !== 'Workspace' ? `${pageTitle} · ${brand}` : brand
    return () => { document.title = 'Digikon Solutions' }
  }, [pageTitle, displayName])

  async function handleSignOut() {
    setSignOutError(null)
    setIsSigningOut(true)
    let error = null
    try {
      await signOut()
    } catch (reason) {
      error = reason
      setSignOutError(reason)
    } finally {
      setIsSigningOut(false)
      // Agency users, and employees tied to an agency (their payload carries that agency), go back to the agency's own sign-in.
      const portalSlug = isAgencyRole(user.role) ? (user.agency?.slug ?? getStoredPortal()) : (user.agency?.slug ?? null)
      navigate(portalSlug ? portalPath(portalSlug) : '/login', {
        replace: true,
        state: error ? { message: error.message } : undefined,
      })
    }
  }

  const requestSignOut = () => (user.role === ROLES.EMPLOYEE ? setIsLeaving(true) : handleSignOut())

  // The mobile drawer behaves like a dialog: focus moves in and stays in, Escape closes it, the page behind does
  // not scroll, and focus returns to the Menu button when it closes.
  useEffect(() => {
    if (!isNavOpen) return undefined
    const sidebar = document.getElementById('primary-navigation')
    const toggle = document.querySelector('.mobile-nav-toggle')
    const previousOverflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    sidebar?.querySelector('a[href], button:not([disabled])')?.focus()

    function onKeyDown(event) {
      if (event.key === 'Escape') {
        setIsNavOpen(false)
        return
      }
      if (event.key !== 'Tab' || !sidebar) return
      const focusable = [...sidebar.querySelectorAll('a[href], button:not([disabled])')]
      if (focusable.length === 0) return
      const first = focusable[0]
      const last = focusable[focusable.length - 1]
      if (!sidebar.contains(document.activeElement)) {
        event.preventDefault()
        first.focus()
      } else if (event.shiftKey && document.activeElement === first) {
        event.preventDefault()
        last.focus()
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault()
        first.focus()
      }
    }
    document.addEventListener('keydown', onKeyDown)
    return () => {
      document.removeEventListener('keydown', onKeyDown)
      document.body.style.overflow = previousOverflow
      toggle?.focus()
    }
  }, [isNavOpen])

  function toggleSidebar() {
    const next = !isSidebarCollapsed
    setIsSidebarCollapsed(next)
    try {
      window.localStorage.setItem('ui:sidebar-collapsed', String(next))
    } catch {
      return
    }
  }

  const userInitial = user.name?.trim().charAt(0).toUpperCase() || 'U'

  return (
    <div className={`app-shell${isNavOpen ? ' app-nav-open' : ''}${isSidebarCollapsed ? ' sidebar-collapsed' : ''}`}>
      {isNavOpen && <button className="sidebar-backdrop" type="button" aria-label="Close navigation" onClick={() => setIsNavOpen(false)} />}
      <aside className="sidebar" id="primary-navigation">
        <div className="sidebar-brand-row">
          <NavLink className="brand" to={ROLE_HOME[user.role]} aria-label={`${displayName || 'Digikon Solutions'} home`}>
            <BrandMark collapsed={isSidebarCollapsed} />
          </NavLink>
          <button
            className="sidebar-collapse-button"
            type="button"
            aria-label={isSidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
            aria-pressed={isSidebarCollapsed}
            onClick={toggleSidebar}
          >
            <Icon name={isSidebarCollapsed ? 'expand' : 'collapse'} size={18} />
          </button>
        </div>
        <nav aria-label="Main navigation">
          {sidebarGroups.map((group) => {
            const links = group.items.map((item) => (
              <NavLink
                key={item.to}
                to={item.to}
                end={item.end}
                className={({ isActive }) => (isActive || item.also?.some((prefix) => location.pathname.startsWith(prefix)) ? 'active' : undefined)}
                aria-label={badges[item.badgeKey] ? `${item.label}, ${badges[item.badgeKey]} waiting` : item.label}
                title={item.label}
                onClick={() => setIsNavOpen(false)}
              >
                <Icon name={item.icon} size={18} /><span>{item.label}</span>
                {badges[item.badgeKey] > 0 && <Badge variant="warning" className="sidebar-badge">{badges[item.badgeKey]}</Badge>}
              </NavLink>
            ))
            // A handful of rarely-used admin pages live behind this toggle instead of crowding the list above.
            if (group.label === 'More') {
              return (
                <details
                  className="sidebar-nav-group sidebar-nav-more"
                  key={group.label}
                  open={isMoreOpen}
                  onToggle={(event) => {
                    const open = event.currentTarget.open
                    setIsMoreOpen(open)
                    try {
                      window.localStorage.setItem('ui:nav-more-open', String(open))
                    } catch {
                      // Nothing to persist to; the toggle still works for this visit.
                    }
                  }}
                >
                  <summary className="sidebar-group-label sidebar-more-toggle">
                    <span>More</span>
                    <Icon name="arrow" size={14} className="sidebar-more-caret" />
                  </summary>
                  {links}
                </details>
              )
            }
            return (
              <div className="sidebar-nav-group" key={group.label}>
                <p className="sidebar-group-label">{group.label}</p>
                {links}
              </div>
            )
          })}
        </nav>
        <div className="sidebar-user">
          <Link className="sidebar-user-profile" to="/profile" title="My profile" onClick={() => setIsNavOpen(false)}>
            {user.photo_url
              ? <img className="sidebar-user-avatar" src={user.photo_url} alt="" />
              : <span className="sidebar-user-avatar" aria-hidden="true">{userInitial}</span>}
            <span className="sidebar-user-details">
              <strong>{user.name}</strong>
              <Badge variant={user.role === ROLES.ADMIN ? 'primary' : 'slate'}>{ROLE_LABELS[user.role]}</Badge>
            </span>
            <span className="sr-only">My profile</span>
          </Link>
          <button
            className="sidebar-logout-button"
            type="button"
            aria-label={isSigningOut ? 'Signing out' : 'Logout'}
            title="Logout"
            onClick={requestSignOut}
            disabled={isSigningOut}
          >
            <Icon name="logout" size={18} />
          </button>
        </div>
      </aside>
      <div className="app-main">
        <header className="dashboard-header">
          <div className="dashboard-title-area">
            <Button
              type="button"
              variant="ghost"
              size="sm"
              className="mobile-nav-toggle"
              aria-expanded={isNavOpen}
              aria-controls="primary-navigation"
              onClick={() => setIsNavOpen((open) => !open)}
            >
              {isNavOpen ? 'Close menu' : 'Menu'}
            </Button>
            {/* Not a heading: every page renders its own <h1>, and two per page break the outline. */}
            {breadcrumb
              ? (
                <nav className="dashboard-breadcrumb" aria-label="Breadcrumb">
                  <Link to={breadcrumb.to}>{breadcrumb.label}</Link>
                  <span aria-hidden="true">/</span>
                  <span className="dashboard-page-title" aria-current="page">{pageTitle}</span>
                </nav>
              )
              : <p className="dashboard-page-title">{pageTitle}</p>}
          </div>
          <div className="dashboard-header-tools">
            <CommandPalette role={user.role} pages={visibleItems} />
            <CreateMenu role={user.role} />
            {user.role === ROLES.EMPLOYEE && <TimerPill />}
            <NotificationBell />
            <details className="header-user-menu">
              <summary aria-label="Open user menu" title="User menu">
                {user.photo_url
                  ? <img className="header-menu-avatar" src={user.photo_url} alt="" />
                  : <span className="header-menu-avatar" aria-hidden="true">{userInitial}</span>}
              </summary>
              <div className="header-user-menu-popover">
                <div className="hum-head">
                  {user.photo_url
                    ? <img className="header-menu-avatar hum-avatar" src={user.photo_url} alt="" />
                    : <span className="header-menu-avatar hum-avatar" aria-hidden="true">{userInitial}</span>}
                  <div className="hum-who">
                    <strong>{user.name}</strong>
                    {user.email && <span className="hum-email">{user.email}</span>}
                    <span className="hum-role">{ROLE_LABELS[user.role]}</span>
                  </div>
                </div>
                <nav className="hum-links" aria-label="Account" onClick={(event) => event.currentTarget.closest('details')?.removeAttribute('open')}>
                  <Link className="hum-link" to="/profile"><Icon name="user" size={17} />My profile</Link>
                  <Link className="hum-link" to="/notifications"><Icon name="bell" size={17} />Notifications</Link>
                  <Link className="hum-link" to="/settings/notifications"><Icon name="settings" size={17} />Notification settings</Link>
                </nav>
                <button type="button" onClick={requestSignOut} disabled={isSigningOut}>
                  <Icon name="logout" size={17} />
                  {isSigningOut ? 'Signing out…' : 'Logout'}
                </button>
              </div>
            </details>
          </div>
        </header>
        <main className="dashboard-content">
          <ApiErrorMessage error={signOutError} />
          {user.role === ROLES.EMPLOYEE && <ExtensionNotice />}
          <Outlet />
        </main>
      </div>
      <AssistantWidget />
      {isLeaving && <SignOutGuard onClose={() => setIsLeaving(false)} onSignOut={() => { setIsLeaving(false); handleSignOut() }} />}
    </div>
  )
}
