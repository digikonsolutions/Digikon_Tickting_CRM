import { useEffect, useRef, useState } from 'react'
import { authService } from '../../../auth/authService'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Avatar, Button, Input, Modal, Select, Textarea } from '../../../components/ui'
import { PRIORITIES, ROLE_SUGGESTIONS, words } from '../teamTasks'
import { AssignmentWarnings } from './AssignmentWarnings'
import { TeamAiFill } from './TeamAiFill'
import '../teamAssign.css'

const QUICK_PEOPLE = 8
const QUICK_HOURS = ['1', '2', '4', '8']

// Dates as the date boxes write them, in the person's own time zone.
const iso = (date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
function quickDates() {
  const inDays = (days) => { const date = new Date(); date.setDate(date.getDate() + days); return iso(date) }
  const today = new Date().getDay()
  return [['Today', inDays(0)], ['Tomorrow', inDays(1)], ['Friday', inDays((5 - today + 7) % 7 || 7)], ['Next week', inDays(7)]]
}

/**
 * A task with the details that matter at the start, in one place: what it is, who does it and checks it, and when it is
 * due. Used in a dialog on a department page and on its own on the Assign task page. A member can only give the task to
 * themselves. `loads` adds a note after a person's name, such as how many hours they have free.
 */
export function NewTaskForm({ lists, defaultListId, defaultAssignee, people, userId, canAssignOthers, assignableIds, spaceId, kinds = [], loads = {}, submitLabel = 'Create task', onCancel, onCreated }) {
  const [form, setForm] = useState({
    title: '', listId: String(defaultListId ?? lists[0]?.id ?? ''), assignee: defaultAssignee ? String(defaultAssignee) : canAssignOthers ? '' : String(userId), priority: 'normal',
    start_date: '', due_date: '', team_kind_id: '', estimate_hours: '', description: '', role: '', reviewer_id: '', acceptance_criteria: '', required_skills: '', checklist: '',
  })
  const [files, setFiles] = useState([])
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const titleBox = useRef(null)
  // A dialog puts focus on its own first control; typing the title is what comes next.
  useEffect(() => {
    const timer = setTimeout(() => titleBox.current?.focus(), 50)
    return () => clearTimeout(timer)
  }, [])
  const set = (key) => (event) => setForm({ ...form, [key]: event.target.value })
  const put = (key, value) => setForm((current) => ({ ...current, [key]: value }))
  // Without the department lead's rights: yourself, and the people of a team you lead.
  const choosable = canAssignOthers ? people : people.filter((person) => (assignableIds ?? [userId]).includes(person.id))
  const datesInOrder = !form.start_date || !form.due_date || form.start_date <= form.due_date
  const named = (person) => [person.id === userId ? `${person.name} (me)` : person.name, loads[person.id]].filter(Boolean).join(' · ')
  // Leads first. With only yourself to choose there is nothing to pick.
  const quickPeople = choosable.length > 1 ? [...choosable].sort((a, b) => Number(Boolean(b.is_lead)) - Number(Boolean(a.is_lead))).slice(0, QUICK_PEOPLE) : []

  // What AI understood goes into the fields; anything it did not say stays as it was.
  const fillFrom = ({ task, list_id: listId, checklist = [] }) => setForm((current) => {
    const person = task.assignee_ids?.find((id) => choosable.some((member) => member.id === id))
    return {
      ...current,
      title: task.title,
      listId: lists.some((list) => list.id === listId) ? String(listId) : current.listId,
      assignee: person ? String(person) : current.assignee,
      priority: task.priority ?? current.priority,
      start_date: task.start_date ?? current.start_date,
      due_date: task.due_date ?? current.due_date,
      estimate_hours: task.estimate_hours !== undefined ? String(task.estimate_hours) : current.estimate_hours,
      description: task.description ?? current.description,
      checklist: checklist.length > 0 ? checklist.join('\n') : current.checklist,
    }
  })

  async function save(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    let task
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
      task = (await authService.createTeamTask(Number(form.listId), body)).task
    } catch (reason) {
      setFailure(reason)
      setBusy(false)
      return
    }
    // The task exists from here on, so a step or file that fails is reported rather than letting it be made twice.
    let warning = null
    try {
      for (const line of form.checklist.split('\n').map((item) => item.trim()).filter(Boolean)) {
        await authService.addTeamChecklistItem(task.id, line.slice(0, 160))
      }
      if (files.length > 0) await authService.uploadTeamFiles(task.id, files)
    } catch (reason) {
      warning = `The task was created, but not all steps or files were added: ${reason?.message ?? 'please add them in the task.'}`
    }
    setBusy(false)
    onCreated(task, form.title.trim(), ...(warning ? [warning] : []))
  }

  return (
    <form className="ui-form tnew" onSubmit={save} noValidate>
      <TeamAiFill spaceId={spaceId} listName={lists.find((list) => String(list.id) === form.listId)?.name ?? ''} onFill={fillFrom} />

      <section className="tnew-part">
        <h3><i aria-hidden="true">1</i> What needs doing?</h3>
        <Input label="Title" required maxLength={160} ref={titleBox} placeholder="For example Design the home page banner" value={form.title} onChange={set('title')} />
        <Textarea label="Description" rows={3} maxLength={10000} placeholder="Anything the person doing it needs to know" value={form.description} onChange={set('description')} />
        <Textarea label="Steps to do" rows={3} maxLength={3000} placeholder={'One step per line\nDraft two options\nExport in all sizes'} helperText="Each line becomes a checklist item they can tick." value={form.checklist} onChange={set('checklist')} />
        <label className="tnew-files">
          <span>Attach files</span>
          <input type="file" multiple onChange={(event) => setFiles([...event.target.files])} />
        </label>
      </section>

      <section className="tnew-part">
        <h3><i aria-hidden="true">2</i> Who does it?</h3>
        {quickPeople.length > 0 && (
          <div className="tnew-people" role="group" aria-label="Quick pick a person">
            {quickPeople.map((person) => {
              const picked = form.assignee === String(person.id)
              return (
                <button key={person.id} type="button" className={`tnew-person${picked ? ' is-picked' : ''}`} aria-pressed={picked} onClick={() => put('assignee', picked && canAssignOthers ? '' : String(person.id))}>
                  <Avatar name={person.name} src={person.photo_url} size="sm" />
                  <span>
                    <b>{person.id === userId ? `${person.name} (me)` : person.name}</b>
                    <small>{[person.is_lead ? 'Team lead' : 'Member', loads[person.id]].filter(Boolean).join(' · ')}</small>
                  </span>
                </button>
              )
            })}
          </div>
        )}
        <div className="team-form-grid">
          <Select label="Assign to" value={form.assignee} onChange={set('assignee')}>
            {canAssignOthers && <option value="">Nobody yet</option>}
            {choosable.map((person) => <option key={person.id} value={person.id}>{named(person)}</option>)}
          </Select>
          {canAssignOthers && (
            <Select label="Reviewer" value={form.reviewer_id === form.assignee ? '' : form.reviewer_id} onChange={set('reviewer_id')} helperText="Checks the work before it is done.">
              <option value="">No named reviewer</option>
              {people.filter((person) => String(person.id) !== form.assignee).map((person) => <option key={person.id} value={person.id}>{person.id === userId ? `${person.name} (me)` : person.name}</option>)}
            </Select>
          )}
          {form.assignee && (
            <>
              <datalist id="tnew-roles">{ROLE_SUGGESTIONS.map((role) => <option key={role} value={role} />)}</datalist>
              <Input label="Their role on this task" list="tnew-roles" maxLength={60} placeholder="For example UI designer" value={form.role} onChange={set('role')} />
            </>
          )}
        </div>
      </section>

      <section className="tnew-part">
        <h3><i aria-hidden="true">3</i> When, and how urgent?</h3>
        <div className="team-form-grid">
          <Select label="Priority" value={form.priority} onChange={set('priority')}>
            {PRIORITIES.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
          </Select>
          <div>
            <Input label="Due date" type="date" min={form.start_date || undefined} value={form.due_date} onChange={set('due_date')} error={datesInOrder ? undefined : 'The due date is before the start date.'} />
            <div className="tnew-chips">
              {quickDates().map(([label, date]) => <button key={label} type="button" className={form.due_date === date ? 'is-picked' : ''} aria-pressed={form.due_date === date} onClick={() => put('due_date', date)}>{label}</button>)}
            </div>
          </div>
          <div>
            <Input label="Estimate (hours)" type="number" min="0" step="0.25" value={form.estimate_hours} onChange={set('estimate_hours')} />
            <div className="tnew-chips">
              {QUICK_HOURS.map((value) => <button key={value} type="button" className={form.estimate_hours === value ? 'is-picked' : ''} aria-pressed={form.estimate_hours === value} aria-label={`${value} hours`} onClick={() => put('estimate_hours', value)}>{value} h</button>)}
            </div>
          </div>
        </div>
        <AssignmentWarnings spaceId={spaceId} assigneeIds={form.assignee ? [Number(form.assignee)] : []} skills={form.required_skills} estimate={form.estimate_hours} />
      </section>

      <Textarea label="Acceptance criteria" rows={2} maxLength={5000} placeholder="What must be true for this to be done, one per line. The reviewer ticks these off." value={form.acceptance_criteria} onChange={set('acceptance_criteria')} />

      <details className="tnew-more">
        <summary>More options: list, start date, skills</summary>
        <div className="team-form-grid">
          {lists.length > 1 && (
            <Select label="List" value={form.listId} onChange={set('listId')}>
              {lists.map((list) => <option key={list.id} value={list.id}>{list.name}</option>)}
            </Select>
          )}
          <Input label="Start date" type="date" value={form.start_date} onChange={set('start_date')} />
          {kinds.length > 0 && (
            <Select label="Kind of work" value={form.team_kind_id} onChange={set('team_kind_id')}>
              <option value="">None</option>
              {kinds.map((kind) => <option key={kind.id} value={kind.id}>{kind.name}</option>)}
            </Select>
          )}
          <Input label="Skills needed" maxLength={300} placeholder="For example Figma, Webflow" value={form.required_skills} onChange={set('required_skills')} />
        </div>
      </details>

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
