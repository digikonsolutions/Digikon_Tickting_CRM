import { ROLES } from '../../auth/roles'

// What "Create" offers, per role, in one place: the header menu and the command palette both read it.
const ITEMS = {
  [ROLES.AGENCY_OWNER]: [
    { label: 'Project', to: '/agency/projects?new=1', hint: 'Schedule work with an employee' },
    { label: 'Ticket', to: '/agency/tickets?new=1', hint: 'A task inside a project' },
    { label: 'Support request', to: '/agency/support/new', hint: 'Ask support for help' },
  ],
  [ROLES.AGENCY_CLIENT]: [
    { label: 'Ticket', to: '/agency/tickets?new=1', hint: 'A task inside a project' },
    { label: 'Support request', to: '/agency/support/new', hint: 'Ask support for help' },
  ],
  [ROLES.ADMIN]: [
    { label: 'Employee', to: '/admin/employees/new', hint: 'Add a team member' },
    { label: 'Agency', to: '/admin/agency-owners/new', hint: 'Onboard a new agency' },
  ],
}

export function createItemsFor(role) {
  return ITEMS[role] ?? []
}
