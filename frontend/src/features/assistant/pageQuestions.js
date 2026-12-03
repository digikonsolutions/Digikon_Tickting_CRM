// Questions worth asking on each page: the first match wins, and only keys the person actually has are shown. Nothing here
// is sent anywhere until a chip is pressed, and each key is one of the preset questions answered by rules.
const PAGES = [
  [/^\/agency\/dashboard/, ['owner_today', 'owner_agency_overview', 'owner_contract', 'client_today', 'client_needs_my_input']],
  [/^\/agency\/(projects|tickets)/, ['owner_overdue_projects', 'owner_at_risk', 'owner_waiting_on_client', 'client_my_projects', 'client_upcoming_deadlines', 'client_overdue_tickets']],
  [/^\/agency\/messages/, ['owner_client_messages', 'owner_today']],
  [/^\/agency\/employees/, ['owner_employee_capacity', 'owner_client_workload', 'client_my_specialists']],
  [/^\/agency\/support/, ['owner_blocked_tickets', 'owner_today', 'client_needs_my_input']],
  [/^\/admin\/dashboard/, ['admin_platform_overview', 'admin_on_call', 'admin_unassigned_tickets']],
  [/^\/(staff\/tickets|admin\/tickets)/, ['admin_urgent_unanswered', 'admin_sla_risk', 'admin_unassigned_tickets']],
  [/^\/admin\/(agencies|agency-health)/, ['admin_agencies_attention', 'admin_top_agencies']],
  [/^\/admin\/(attendance|performance)/, ['admin_month_end', 'admin_over_capacity']],
  [/^\/admin\/(projects|assignments)/, ['admin_overdue_projects', 'admin_over_capacity', 'admin_unassigned_employees']],
]

/** The preset questions that suit this page, from the ones available to this person, at most three. */
export function pageQuestions(pathname, categories) {
  const match = PAGES.find(([pattern]) => pattern.test(pathname))
  if (!match) return []
  const available = new Map(categories.flatMap((category) => category.questions).map((question) => [question.key, question]))

  return match[1].map((key) => available.get(key)).filter(Boolean).slice(0, 3)
}
