import { useEffect, useRef, useState } from 'react'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Input, Modal, Select, Textarea } from '../../../components/ui'
import { PRIORITIES, ROLE_SUGGESTIONS, words } from '../teamTasks'
import { AssignmentWarnings } from './AssignmentWarnings'

/**
 * A task with the details that matter at the start, in one place: where it goes, who does it, how urgent it is and
 * when it is due. Used in a dialog on a department page and on its own on the Assign task page. A member can only give
 * the task to themselves. `loads` adds a note after a person's name, such as how many hours they have free.
 */
export function NewTaskForm({ lists, defaultListId, defaultAssignee, people, userId, canAssignOthers, assignableIds, spaceId, kinds = [], loads = {}, submitLabel = 'Create task', onCancel, onCreated }) {
  const [form, setForm] = useState({
    title: '', listId: String(defaultListId ?? lists[0]?.id ?? ''), assignee: defaultAssignee ? String(defaultAssignee) : canAssignOthers ? '' : String(userId), priority: 'normal',
    start_date: '', due_date: '', team_kind_id: '', estimate_hours: '', description: '', role: '', reviewer_id: '', acceptance_criteria: '', required_skills: '',
  })
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const titleBox = useRef(null)
  // A dialog puts focus on its own first control; typing the title is what comes next.
  useEffect(() => {
    const timer = setTimeout(() => titleBox.current?.focus(), 50)
    return () => clearTimeout(timer)
  }, [])
  const set = (key) => (event) => setForm({ ...form, [key]: event.target.value })
  // Without the department lead's rights: yourself, and the people of a team you lead.
  const choosable = canAssignOthers ? people : people.filter((person) => (assignableIds ?? [userId]).includes(person.id))
  const datesInOrder = !form.start_date || !form.due_date || form.start_date <= form.due_date
  const named = (person) => [person.id === userId ? `${person.name} (me)` : person.name, loads[person.id]].filter(Boolean).join(' · ')

  async function save(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    try {
      const body = { title: form.title.trim(), priority: form.priority }
      if (form.assignee) body.assignee_ids = [Number(form.assignee)]
      if (form.assignee && form.role.trim()) body.assignee_roles = { [form.assignee]: form.role.trim() }
      for (const key of ['start_date', 'due_date', 'team_kind_id', 'estimate_hours']) {
        if (form[key] !== '') body[key] = key === 'team_kind_id' ? Number(form[key]) : form[key]
      }
      if (form.description.trim()) body.description = form.description.trim()
      if (form.acceptance_criteria.trim()) body.acceptance_criteria = form.acceptance_criteria.trim()
      if (words(form.required_skills).length > 0) body.required_skills = words(form.required_skills)
      if (form.reviewer_id && form.reviewer_id !== form.assignee) body.reviewer_id = Number(form.reviewer_id)
      const { task } = await authService.createTeamTask(Number(form.listId), body)
      setBusy(false)
      onCreated(task, form.title.trim())
    } catch (reason) {
      setFailure(reason)
      setBusy(false)
    }
  }

  return (
    <form className="ui-form" onSubmit={save} noValidate>
      <Input label="Title" required maxLength={160} ref={titleBox} placeholder="What needs doing?" value={form.title} onChange={set('title')} />
      <div className="team-form-grid">
        {lists.length > 1 && (
          <Select label="List" value={form.listId} onChange={set('listId')}>
            {lists.map((list) => <option key={list.id} value={list.id}>{list.name}</option>)}
          </Select>
        )}
        <Select label="Assign to" value={form.assignee} onChange={set('assignee')}>
          {canAssignOthers && <option value="">Nobody yet</option>}
          {choosable.map((person) => <option key={person.id} value={person.id}>{named(person)}</option>)}
        </Select>
        {form.assignee && (
          <>
            <datalist id="tnew-roles">{ROLE_SUGGESTIONS.map((role) => <option key={role} value={role} />)}</datalist>
            <Input label="Their role on this task" list="tnew-roles" maxLength={60} placeholder="For example Frontend developer" value={form.role} onChange={set('role')} />
          </>
        )}
        {canAssignOthers && (
          <Select label="Reviewer" value={form.reviewer_id === form.assignee ? '' : form.reviewer_id} onChange={set('reviewer_id')}>
            <option value="">No named reviewer</option>
            {people.filter((person) => String(person.id) !== form.assignee).map((person) => <option key={person.id} value={person.id}>{person.id === userId ? `${person.name} (me)` : person.name}</option>)}
          </Select>
        )}
        <Select label="Priority" value={form.priority} onChange={set('priority')}>
          {PRIORITIES.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </Select>
        {kinds.length > 0 && (
          <Select label="Kind of work" value={form.team_kind_id} onChange={set('team_kind_id')}>
            <option value="">None</option>
            {kinds.map((kind) => <option key={kind.id} value={kind.id}>{kind.name}</option>)}
          </Select>
        )}
        <Input label="Start date" type="date" value={form.start_date} onChange={set('start_date')} />
        <Input label="Due date" type="date" min={form.start_date || undefined} value={form.due_date} onChange={set('due_date')} error={datesInOrder ? undefined : 'The due date is before the start date.'} />
        <Input label="Estimate (hours)" type="number" min="0" step="0.25" value={form.estimate_hours} onChange={set('estimate_hours')} />
      </div>
      <Input label="Skills needed" maxLength={300} placeholder="For example Figma, Webflow" value={form.required_skills} onChange={set('required_skills')} />
      <AssignmentWarnings spaceId={spaceId} assigneeIds={form.assignee ? [Number(form.assignee)] : []} skills={form.required_skills} estimate={form.estimate_hours} />
      <Textarea label="Description" rows={4} maxLength={10000} placeholder="Anything the person doing it needs to know" value={form.description} onChange={set('description')} />
      <Textarea label="Acceptance criteria" rows={2} maxLength={5000} placeholder="What has to be true for this to count as done" value={form.acceptance_criteria} onChange={set('acceptance_criteria')} />
      <ApiErrorMessage error={failure} />
      <div className="team-actions">
        <Button type="submit" loading={busy} disabled={!form.title.trim() || !form.listId || !datesInOrder}>{submitLabel}</Button>
        {onCancel && <Button type="button" variant="ghost" disabled={busy} onClick={onCancel}>Cancel</Button>}
      </div>
    </form>
  )
}

/** The new-task form in a dialog, from a department page. */
export function NewTaskModal({ onClose, ...props }) {
  return (
    <Modal open onClose={onClose} title="New task">
      <NewTaskForm {...props} onCancel={onClose} />
    </Modal>
  )
}
