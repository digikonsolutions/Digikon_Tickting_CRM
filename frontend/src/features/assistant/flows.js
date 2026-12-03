import { authService } from '../../auth/authService'

// What the assistant can help create, as questions asked one at a time. Nothing here has rights of its own: each flow
// reads the same lists and sends the same request as the normal form, so the server checks it in the same way.
//
// A step is { id, label, question, type: 'choice' | 'multi' | 'text' | 'long' | 'number', options?, optional?, max?,
// whole?, scan? }. Answers are kept under the step id; a service or type's own questions are "detail:<key>".

const PRIORITIES = [{ value: 'low', label: 'Low' }, { value: 'normal', label: 'Normal' }, { value: 'high', label: 'High' }, { value: 'urgent', label: 'Urgent' }]
const options = (map) => Object.entries(map ?? {}).map(([value, label]) => ({ value, label }))
const details = (values) => Object.fromEntries(Object.entries(values).filter(([id, value]) => id.startsWith('detail:') && value !== '').map(([id, value]) => [id.slice(7), value]))

const ticket = {
  title: 'New ticket',
  action: 'Create ticket',
  form: '/agency/tickets',
  load: async () => ({ projects: (await authService.listAgencyProjects({ status: 'open', perPage: 100 })).projects ?? [] }),
  blocked: ({ projects }) => (projects.length ? null : { text: 'A ticket belongs to a project, and you have no open project yet.', flow: 'project' }),
  steps: ({ projects }) => [
    { id: 'project', label: 'Project', question: 'Which project is it for?', type: 'choice', options: projects.map((p) => ({ value: String(p.id), label: p.title })), auto: true },
    { id: 'title', label: 'Title', question: 'What is needed, in a few words?', type: 'text', max: 160, scan: true },
    { id: 'description', label: 'Details', question: 'Describe it. What should happen when it is done?', type: 'long', max: 5000, scan: true },
    { id: 'hours', label: 'Hours', question: 'How many hours do you think it needs?', type: 'number', options: [1, 2, 4, 8].map((n) => ({ value: n, label: `${n} h` })) },
    { id: 'priority', label: 'Priority', question: 'How important is it?', type: 'choice', options: PRIORITIES },
  ],
  errors: { title: 'title', description: 'description', estimated_hours: 'hours', priority: 'priority' },
  submit: async (v) => {
    const { ticket: saved } = await authService.createProjectTicket(v.project, { title: v.title, description: v.description, estimated_hours: Number(v.hours), priority: v.priority })
    return saved.key
      ? { text: `Ticket ${saved.key} is created.`, href: `/tickets/${saved.key}`, link: 'Open the ticket' }
      : { text: 'The ticket is created.', href: `/agency/projects/${v.project}`, link: 'Open the project' }
  },
}

const project = {
  title: 'New project',
  action: 'Send project request',
  form: '/agency/projects/new',
  load: async () => {
    const [catalog, mine] = await Promise.all([authService.getServiceCatalog(), authService.listMyAssignments()])
    return { types: catalog.types ?? [], assignments: mine.assignments ?? [] }
  },
  blocked: ({ assignments }) => (assignments.length ? null : { text: 'A project needs an employee, and your account has none yet.', href: '/agency/employees', link: 'Employees' }),
  steps: ({ types, assignments }, v) => {
    const service = types.find((t) => t.key === v.service)
    return [
      { id: 'description', label: 'Goal', question: 'What do you want to achieve?', type: 'long', max: 5000, scan: true },
      { id: 'service', label: 'Service', question: 'Which service is it?', type: 'choice', options: [...types.map((t) => ({ value: t.key, label: t.label })), { value: 'none', label: 'Not sure yet' }] },
      // Only what the chosen service needs before work can start; the rest can be added on the project.
      ...(service?.fields ?? []).filter((f) => f.required).map((f) => ({
        id: `detail:${f.key}`, label: f.label, question: `${f.label}?`,
        type: f.type === 'select' ? 'choice' : f.type === 'checkbox' ? 'multi' : 'text',
        options: f.options ? options(f.options) : undefined, max: f.max ?? 300, scan: !f.options,
      })),
      { id: 'title', label: 'Name', question: 'Give the project a short name.', type: 'text', max: 160, scan: true },
      { id: 'assignment', label: 'Employee', question: 'Which employee would you like?', type: 'choice', options: assignments.map((a) => ({ value: String(a.id), label: a.employee?.name ?? `Employee ${a.id}` })), auto: true },
      { id: 'priority', label: 'Priority', question: 'How important is it?', type: 'choice', options: PRIORITIES },
    ]
  },
  errors: { title: 'title', description: 'description', assignment_id: 'assignment', brief_priority: 'priority', services: 'service', projects: null },
  submit: async (v) => {
    const { project: saved } = await authService.createAgencyProject({
      title: v.title, description: v.description, assignment_id: Number(v.assignment), brief_priority: v.priority,
      ghl_brief: { scope: { goal: v.description } },
      ...(v.service !== 'none' ? { services: [{ key: v.service, details: details(v) }] } : {}),
    })
    return { text: 'Your project request is sent. Our team plans it next.', href: `/agency/projects/${saved.id}`, link: 'Open the project' }
  },
}

const support = {
  title: 'Support ticket',
  action: 'Send to support',
  form: '/agency/support/new',
  load: async () => authService.getSupportForm(),
  blocked: () => null,
  steps: ({ types = [] }, v) => {
    const type = types.find((t) => t.key === v.type)
    return [
      { id: 'type', label: 'Kind', question: 'What do you need?', type: 'choice', options: types.map((t) => ({ value: t.key, label: t.label })) },
      { id: 'title', label: 'Subject', question: 'Say it in one line.', type: 'text', max: 160, scan: true },
      { id: 'description', label: 'Details', question: 'What is happening? Add a link if there is one. Never type a password.', type: 'long', max: 10000, scan: true },
      { id: 'expected', label: 'Expected', question: 'What should happen when it is solved?', type: 'long', max: 5000, scan: true },
      ...(type?.fields ?? []).filter((f) => f.required).map((f) => ({ id: `detail:${f.key}`, label: f.label, question: `${f.label}`, type: f.input === 'textarea' ? 'long' : 'text', max: 5000, scan: true })),
      ...(v.type && v.type !== 'critical_incident'
        ? [{ id: 'broken', label: 'Broken for customers', question: 'Is something broken for your customers right now?', type: 'choice', options: [{ value: 'no', label: 'No' }, { value: 'yes', label: 'Yes' }] }]
        : []),
    ]
  },
  note: (v) => (v.type === 'critical_incident' ? 'A critical incident goes straight to a manager. Send it only when something important is down now.' : null),
  errors: { type: 'type', title: 'title', description: 'description', expected_result: 'expected' },
  submit: async (v) => {
    const result = await authService.createSupportTicket({
      type: v.type, title: v.title, description: v.description, expected_result: v.expected, details: details(v),
      impact: { live_broken: v.broken === 'yes' }, ...(v.type === 'critical_incident' ? { confirm_urgent: true } : {}),
    })
    return { text: `Support has it as ${result.ticket.ref}. ${result.warnings?.secret ?? ''}`.trim(), href: `/agency/support/${result.ticket.ref}`, link: 'Open the ticket' }
  },
}

const request = {
  title: 'Request',
  action: 'Send request',
  form: '/agency/employees',
  load: async () => ({ employee: (await authService.getServiceCatalog()).employee_request ?? {} }),
  blocked: () => null,
  steps: ({ employee }, v) => [
    { id: 'type', label: 'Asking for', question: 'What do you need?', type: 'choice', options: [{ value: 'more_hours', label: 'More hours' }, { value: 'employee', label: 'Another employee' }, { value: 'renewal', label: 'Contract renewal' }, { value: 'upgrade', label: 'Plan upgrade' }] },
    ...(v.type === 'employee'
      ? [
          { id: 'role', label: 'Role', question: 'Which role?', type: 'choice', options: options(employee.roles) },
          { id: 'hours_per_week', label: 'Hours a week', question: 'How many hours a week?', type: 'number', whole: true, max: employee.max_hours_per_week, options: [10, 20, 36].map((n) => ({ value: n, label: `${n} h` })) },
          { id: 'duration_weeks', label: 'Weeks', question: 'For how many weeks?', type: 'number', whole: true, max: employee.max_duration_weeks, options: [4, 8, 12].map((n) => ({ value: n, label: String(n) })) },
        ]
      : []),
    { id: 'message', label: 'Note', question: 'Anything the team should know?', type: 'long', max: 1000, optional: true, scan: true },
  ],
  errors: { type: 'type', message: 'message', 'details.role': 'role', 'details.hours_per_week': 'hours_per_week', 'details.duration_weeks': 'duration_weeks' },
  submit: async (v) => {
    await authService.sendAgencyRequest({
      type: v.type, message: v.message || undefined,
      details: v.type === 'employee' ? { role: v.role, hours_per_week: Number(v.hours_per_week), duration_weeks: Number(v.duration_weeks) } : null,
    })
    return { text: 'Your request is sent. The team will answer you. Nothing is charged by asking.' }
  },
}

export const FLOWS = { ticket, project, support, request }
