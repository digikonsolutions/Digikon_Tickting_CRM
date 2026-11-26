import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, FormActions, Modal, Select } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'

// "Give to another employee": the ticket moves to that employee's open project (a project is what an employee is booked
// on), where it is planned with the project's hours. The server refuses when those hours cannot take it.
export function AssignTicketModal({ ticket, currentProjectId, onClose, onAssigned }) {
  const load = useCallback(async () => {
    const response = await authService.listAgencyProjects({ perPage: 100 })
    return (response.projects ?? []).filter((project) => project.id !== currentProjectId && ['scheduled', 'in_progress'].includes(project.status) && project.assignment_status === 'active')
  }, [currentProjectId])
  const { data: projects, error: loadError, isLoading } = useAsync(load)
  const [error, setError] = useState(null)
  const [saving, setSaving] = useState(false)

  async function submit(event) {
    event.preventDefault()
    const target = Number(new FormData(event.currentTarget).get('work_item_id'))
    if (!target) return
    setSaving(true)
    setError(null)
    try {
      await authService.assignTicket(ticket.id, target)
      const project = projects.find((item) => item.id === target)
      onAssigned(project?.employee?.name ?? 'the employee')
    } catch (reason) {
      setError(reason)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Modal open onClose={() => !saving && onClose()} title={`Give ${ticket.key ?? 'ticket'} to another employee`} footer={null}>
      <form className="ui-form" onSubmit={submit}>
        <p className="ui-muted">The ticket moves to that employee&rsquo;s project and is planned there. Our team reviews its new dates.</p>
        {loadError && <ApiErrorMessage error={loadError} />}
        {!isLoading && !loadError && projects?.length === 0 && (
          <Alert variant="info">No other employee has an open project yet. Create a project for the employee you want, then give the ticket to it.</Alert>
        )}
        <Select name="work_item_id" label="Employee and project" required disabled={isLoading || !projects?.length} defaultValue="" error={error?.errors?.work_item_id?.[0] ?? error?.errors?.estimated_hours?.[0]}>
          <option value="" disabled>{isLoading ? 'Loading…' : 'Choose an employee'}</option>
          {(projects ?? []).map((project) => <option key={project.id} value={project.id}>{project.employee?.name ?? 'Employee'} · {project.title}</option>)}
        </Select>
        <ApiErrorMessage error={error?.errors ? null : error} />
        <FormActions submitLabel="Give ticket" loadingLabel="Moving…" loading={saving} onCancel={onClose} />
      </form>
    </Modal>
  )
}
