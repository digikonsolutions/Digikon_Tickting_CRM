import { useState } from 'react'
import { Link } from 'react-router-dom'
import {
  Avatar, Badge, Button, CapacityBar, Card, DueText, EmptyState, FilterChips, Icon, RelativeTime, Skeleton, StatusBadge, Table, Tabs,
} from '../../../../../components/ui'
import { formatDate, formatDateRange, formatHours } from '../../../../../lib/format'
import { agencyColumns } from '../../../../admin/agencies/agencyColumns'
import { DEPARTMENTS, labelOf } from '../../../../admin/employee/employeeForm'
import './adminDashboard.css'

/* Load colour: under 50% neutral, 50-84% teal, 85-99% amber, 100% and over red. */
function loadTone(percent) {
  if (percent >= 100) return 'hot'
  if (percent >= 85) return 'warm'
  if (percent >= 50) return 'ok'
  return 'neutral'
}

/** Polyline for the booked-hours sparkline. Returns null when every value is zero (nothing to show). */
function sparklinePath(values, width = 120, height = 24) {
  if (values.length < 2 || values.every((value) => !value)) return null
  const max = Math.max(...values, 1)
  const step = width / (values.length - 1)
  return values.map((value, index) => `${index === 0 ? 'M' : 'L'}${(index * step).toFixed(1)} ${(height - (value / max) * (height - 4) - 2).toFixed(1)}`).join(' ')
}

/** A titled block of linked numbers. A number is coloured only when it needs action, so problems stand out. */
function StatGroup({ title, stats }) {
  return (
    <Card className="adm-stat-group" aria-label={title}>
      <h2>{title}</h2>
      <ul>
        {stats.map((stat) => (
          <li key={stat.label}>
            <Link className={stat.tone ? `adm-stat is-${stat.tone}` : 'adm-stat'} to={stat.to}>
              <span className="adm-stat-label">{stat.label}</span>
              <strong>{stat.value}</strong>
              <small>{stat.hint}</small>
            </Link>
          </li>
        ))}
      </ul>
    </Card>
  )
}

/** The eight headline numbers: the support queue first (a waiting agency is the most time-sensitive), then the workspace. */
export function StatPanels({ data }) {
  const { support, employees, agencies, work_summary: work } = data
  const activeProjects = work.projects.scheduled + work.projects.in_progress
  const utilTone = loadTone(employees.avg_utilization_percent)

  const supportStats = support && [
    { label: 'Open tickets', value: support.open, hint: `${support.resolved_today} resolved today`, to: '/staff/tickets' },
    { label: 'Unassigned', value: support.unassigned, hint: support.unassigned > 0 ? 'Need an owner' : 'All have an owner', tone: support.unassigned > 0 ? 'warning' : null, to: '/staff/tickets?view=unassigned' },
    { label: 'Critical', value: support.critical, hint: support.critical > 0 ? 'P1 still open' : 'No P1 open', tone: support.critical > 0 ? 'danger' : null, to: '/staff/tickets?view=critical' },
    { label: 'SLA overdue', value: support.breached_sla, hint: support.breached_sla > 0 ? 'Past deadline' : 'All on time', tone: support.breached_sla > 0 ? 'danger' : null, to: '/staff/tickets?sort=sla' },
  ]
  const workspaceStats = [
    { label: 'Projects', value: work.projects.total, hint: `${activeProjects} active · ${work.tickets.total} tickets`, to: '/admin/projects' },
    { label: 'Utilization', value: `${employees.avg_utilization_percent}%`, hint: 'Of weekly capacity', tone: utilTone === 'hot' ? 'danger' : utilTone === 'warm' ? 'warning' : null, to: '/admin/assignments' },
    { label: 'Employees', value: employees.total, hint: `${employees.available} available · ${employees.held} held`, to: '/admin/employees' },
    { label: 'Agencies', value: agencies.total, hint: `${agencies.active} active · ${agencies.suspended} suspended`, tone: agencies.suspended > 0 ? 'warning' : null, to: '/admin/agencies' },
  ]

  return (
    <div className={supportStats ? 'adm-stats' : 'adm-stats is-single'}>
      {supportStats && <StatGroup title="Support" stats={supportStats} />}
      <StatGroup title="Workspace" stats={workspaceStats} />
    </div>
  )
}

/** One card of the overview grid: heading, one line of context, an optional link, then the content. */
function Panel({ title, subtitle, link, children }) {
  return (
    <Card>
      <div className="adm-card-body">
        <div className="adm-card-head">
          <div>
            <h2>{title}</h2>
            {subtitle && <p>{subtitle}</p>}
          </div>
          {link && <Link className="adm-link" to={link.to}>{link.label}</Link>}
        </div>
        {children}
      </div>
    </Card>
  )
}

const SEVERITY_RANK = { danger: 0, warning: 1, info: 2 }
const SEVERITY_ICON = { danger: 'alert', warning: 'alert', info: 'info' }
const SEVERITY_TEXT = { danger: 'Urgent', warning: 'Warning', info: 'For your information' }

/** Urgent requests that wait for a quote or for the agency's answer, in the same shape as the other attention items. */
function urgentItems({ pending, quoted }) {
  const requests = (count) => `${count} urgent request${count === 1 ? '' : 's'}`
  return [
    pending > 0 && { type: 'urgent_pending', severity: 'warning', label: `${requests(pending)} waiting for a quote`, link: '/admin/rush-requests' },
    quoted > 0 && { type: 'urgent_quoted', severity: 'info', label: `${requests(quoted)} quoted, waiting for the agency`, link: '/admin/rush-requests' },
  ].filter(Boolean)
}

export function AttentionCard({ items, urgent }) {
  const all = [...urgentItems(urgent), ...items].sort((a, b) => SEVERITY_RANK[a.severity] - SEVERITY_RANK[b.severity])

  return (
    <Panel title="Needs attention" subtitle={all.length ? `${all.length} thing${all.length === 1 ? '' : 's'} to look at, most urgent first` : 'All clear'}>
      {all.length === 0 ? (
        <p className="adm-empty">Nothing needs attention. Employees, agencies and projects are all on track.</p>
      ) : (
        <ul className="adm-list" aria-label="Items that need attention">
          {all.map((item) => (
            <li key={item.type}>
              <Link className={`adm-line is-${item.severity}`} to={item.link}>
                <span className="adm-line-icon"><Icon name={SEVERITY_ICON[item.severity] ?? 'info'} size={16} /></span>
                <span className="adm-line-main"><span><span className="sr-only">{SEVERITY_TEXT[item.severity]}: </span>{item.label}</span></span>
                <span className="adm-line-arrow" aria-hidden="true"><Icon name="arrow" size={16} /></span>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </Panel>
  )
}

/** Plans and renewals. Without contracts it says so plainly; with them it lists what ends soonest. */
export function ContractsCard({ contracts }) {
  const { available, expiring, with_contract: covered, without_contract: uncovered } = contracts

  return (
    <Panel title="Contracts expiring" subtitle={available ? `${covered} with a contract · ${uncovered} without` : 'Plan usage and renewals'}>
      {expiring.length > 0 ? (
        <ul className="adm-list" aria-label="Contracts ending soon">
          {expiring.map((item) => (
            <li key={item.agency_id}>
              <Link className="adm-line" to={`/admin/agencies/${item.agency_id}?tab=contract`}>
                <span className="adm-line-icon"><Icon name="file" size={16} /></span>
                <span className="adm-line-main"><strong>{item.name}</strong></span>
                <span className="adm-line-meta"><small>{item.ends_on ? `Ends ${formatDate(item.ends_on)}` : 'No end date'}</small></span>
              </Link>
            </li>
          ))}
        </ul>
      ) : (
        <p className="adm-empty">
          {available
            ? 'No contracts ending soon. Nothing renews in the next 30 days.'
            : `No contracts yet. ${uncovered} agenc${uncovered === 1 ? 'y has' : 'ies have'} no contract; plans, seats and renewal dates will show here once contracts are set up.`}
        </p>
      )}
    </Panel>
  )
}

// Both cards of the second row show this many lines, so they end level with each other.
const FEED_LIMIT = 6

export function RecentProjectsCard({ projects }) {
  const rows = projects.slice(0, FEED_LIMIT)
  return (
    <Panel title="Recent projects" subtitle="Latest work across all agencies" link={{ to: '/admin/projects', label: 'All projects' }}>
      {rows.length === 0 ? (
        <p className="adm-empty">No projects yet. Projects appear here once an agency creates one.</p>
      ) : (
        <ul className="adm-list" aria-label="Recent projects">
          {rows.map((project) => (
            <li key={project.id}>
              <Link className="adm-line" to={`/admin/projects/${project.id}`}>
                <span className="adm-line-main">
                  <strong>{project.title}</strong>
                  <small>{[project.agency_name, project.employee?.name].filter(Boolean).join(' · ') || 'Agency project'}</small>
                </span>
                <span className="adm-line-meta">
                  <StatusBadge status={project.status} />
                  <small><DueText dueDate={project.due_date} status={project.status} /></small>
                </span>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </Panel>
  )
}

/** The latest changes across all support tickets, newest first; each line opens its ticket. */
export function SupportActivityCard({ support }) {
  const items = (support.recent_activity ?? []).slice(0, FEED_LIMIT)

  return (
    <Panel title="Support activity" subtitle="The latest changes across all support tickets" link={{ to: '/staff/tickets', label: 'Open queue' }}>
      {items.length === 0 ? (
        <p className="adm-empty">No support activity yet. New tickets, status changes and overdue deadlines show up here.</p>
      ) : (
        <ul className="adm-list" aria-label="Recent support activity">
          {items.map((item) => (
            <li key={item.id}>
              <Link className="adm-line" to={`/staff/tickets/${item.ticket_ref}`}>
                <span className="adm-line-main">
                  <strong>{item.ticket_ref} · {item.ticket_title}</strong>
                  <small>{[item.text, item.agency_name, item.actor_name && `by ${item.actor_name}`].filter(Boolean).join(' · ')}</small>
                </span>
                <span className="adm-line-meta"><small><RelativeTime date={item.created_at} /></small></span>
              </Link>
            </li>
          ))}
        </ul>
      )}
    </Panel>
  )
}

const EMPLOYEE_FILTERS = (employees) => [
  { value: 'all', label: `All ${employees.active}` },
  { value: 'available', label: `Available ${employees.available}` },
  { value: 'held', label: `Held ${employees.held}` },
  { value: 'overloaded', label: `Overloaded ${employees.overloaded}` },
]
// With only a handful of employees a filter is clutter: the whole list already fits.
const FILTER_MIN_EMPLOYEES = 5

function BookedAhead({ days }) {
  const hours = days.map((day) => Number(day.hours) || 0)
  const path = sparklinePath(hours)
  if (!path) return null
  const total = hours.reduce((sum, value) => sum + value, 0)
  return (
    <div className="adm-booked">
      <span>{formatHours(total)} booked in the next 7 days</span>
      <svg viewBox="0 0 120 24" role="img" aria-label={`Hours booked over the next seven days: ${hours.map((value) => value.toFixed(1)).join(', ')}`} preserveAspectRatio="none">
        <path d={path} />
      </svg>
    </div>
  )
}

function EmployeeCapacity({ data, filter, onFilter, busy }) {
  const { employees, employee_capacity: rows } = data
  const matching = { all: employees.active, available: employees.available, held: employees.held, overloaded: employees.overloaded }[filter]

  return (
    <>
      <div className="adm-tab-intro">
        <p>{data.week_start ? `Week of ${formatDateRange(data.week_start, data.week_end)}` : 'This week'} · {data.weekly_budget_hours} h budget each</p>
        <BookedAhead days={data.scheduled_hours ?? []} />
        <span className="adm-tab-links">
          <Link className="adm-link" to="/admin/assignments">Assignments</Link>
          <Link className="adm-link" to="/admin/employees">View all employees</Link>
        </span>
      </div>
      {employees.active >= FILTER_MIN_EMPLOYEES && (
        <FilterChips label="Filter employees" options={EMPLOYEE_FILTERS(employees)} value={filter} onChange={onFilter} disabled={busy} />
      )}
      {rows.length === 0 ? (
        <EmptyState
          title={employees.active === 0 ? 'No employees yet' : 'No employees match this filter'}
          action={employees.active === 0 ? <Link className="ui-button ui-button-primary ui-button-sm" to="/admin/employees/new">Create employee</Link> : <Button type="button" variant="secondary" size="sm" onClick={() => onFilter('all')}>Show all</Button>}
        >
          {employees.active === 0 ? 'Add your first employee to start planning capacity.' : 'Overloaded means over 90% of the weekly budget.'}
        </EmptyState>
      ) : (
        <ul className="adm-list" aria-label="Employees by utilization">
          {rows.map((row) => (
            <li key={row.id}>
              <Link className="adm-line adm-emp-row" to={`/admin/employees/${row.id}`}>
                <span className="adm-person">
                  <Avatar name={row.name} src={row.photo_url} size="md" />
                  <span className="adm-line-main">
                    <strong>{row.name}</strong>
                    <small>{row.department ? labelOf(DEPARTMENTS, row.department) : 'No department'}</small>
                  </span>
                </span>
                <span className="adm-status">
                  {row.holder ? (
                    <>
                      <span className="adm-held-label">Held by</span>
                      <Badge variant="info" title={`Held by ${row.holder.name} · ${row.holder.agency_name}`}>{row.holder.agency_name}</Badge>
                    </>
                  ) : <Badge variant="success">Available</Badge>}
                </span>
                <span className="adm-load">
                  <CapacityBar used={row.used_hours} budget={row.budget_hours} showRemaining={false} tone={loadTone(row.utilization_percent)} ariaLabel={`${row.name}: ${row.utilization_percent}% of weekly capacity`} />
                  <strong>{row.utilization_percent}%</strong>
                </span>
              </Link>
            </li>
          ))}
        </ul>
      )}
      {matching > rows.length && (
        <div className="adm-more"><Link className="adm-link" to="/admin/employees">Showing {rows.length} of {matching}. View all employees</Link></div>
      )}
    </>
  )
}

function Agencies({ data, onToggle }) {
  const { agencies, agency_rows: rows } = data
  return (
    <>
      <div className="adm-tab-intro">
        <p>{agencies.active} active · {agencies.suspended} suspended{agencies.total > rows.length ? ` · top ${rows.length} by hours this week` : ''}</p>
        <span className="adm-tab-links"><Link className="adm-link" to="/admin/agencies">View all agencies</Link></span>
      </div>
      <Table columns={agencyColumns({ onToggle })} rows={rows} emptyTitle="No agencies yet" emptyText="Invite an agency owner to create the first agency." />
    </>
  )
}

/** The two long lists share one card, one at a time, so the page does not stack two tables. */
export function DirectoryCard({ data, filter, onFilter, busy, onToggle }) {
  const [tab, setTab] = useState('capacity')
  const tabs = [
    { id: 'capacity', label: 'Employee capacity', count: data.employees.active },
    { id: 'agencies', label: 'Agencies', count: data.agencies.total },
  ]

  return (
    <Card>
      <div className="adm-card-body">
        <Tabs tabs={tabs} activeTab={tab} onChange={setTab} label="Employees and agencies" />
        <div className="adm-tab-panel" role="tabpanel" aria-label={tabs.find((item) => item.id === tab).label}>
          {tab === 'capacity'
            ? <EmployeeCapacity data={data} filter={filter} onFilter={onFilter} busy={busy} />
            : <Agencies data={data} onToggle={onToggle} />}
        </div>
      </div>
    </Card>
  )
}

/** Same grid as the loaded page, so nothing jumps when the data arrives. */
export function DashboardSkeleton() {
  return (
    <div aria-busy="true" aria-label="Loading dashboard" role="status" className="adm-skeleton">
      <div className="adm-stats"><Skeleton variant="card" className="adm-skeleton-stats" /><Skeleton variant="card" className="adm-skeleton-stats" /></div>
      <div className="adm-grid">{Array.from({ length: 4 }, (_, index) => <Skeleton key={index} variant="card" className="adm-skeleton-card" />)}</div>
      <div className="adm-skeleton-rows">{Array.from({ length: 4 }, (_, index) => <Skeleton key={index} variant="row" />)}</div>
    </div>
  )
}
