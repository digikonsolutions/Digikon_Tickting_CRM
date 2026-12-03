import { describe, expect, it } from 'vitest'
import { pageQuestions } from './pageQuestions'

const q = (key) => ({ key, label: key })
const categories = [{ name: 'All', questions: ['owner_today', 'owner_overdue_projects', 'owner_at_risk', 'owner_waiting_on_client', 'owner_client_messages', 'admin_on_call', 'admin_month_end'].map(q) }]

describe('questions that suit a page', () => {
  it('offers at most three of the questions this person has, in order', () => {
    expect(pageQuestions('/agency/projects/7', categories).map((x) => x.key)).toEqual(['owner_overdue_projects', 'owner_at_risk', 'owner_waiting_on_client'])
    expect(pageQuestions('/agency/messages', categories).map((x) => x.key)).toEqual(['owner_client_messages', 'owner_today'])
  })

  it('leaves out questions the person does not have, so a client never sees an owner question', () => {
    const clientOnly = [{ name: 'All', questions: [q('client_today'), q('client_needs_my_input')] }]

    expect(pageQuestions('/agency/dashboard', clientOnly).map((x) => x.key)).toEqual(['client_today', 'client_needs_my_input'])
    expect(pageQuestions('/agency/messages', clientOnly)).toEqual([])
  })

  it('gives admins their own page questions and nothing on pages without any', () => {
    expect(pageQuestions('/admin/attendance/employees/4', categories).map((x) => x.key)).toEqual(['admin_month_end'])
    expect(pageQuestions('/profile', categories)).toEqual([])
  })
})
