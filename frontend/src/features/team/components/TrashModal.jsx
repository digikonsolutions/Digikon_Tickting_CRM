import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, EmptyState, Modal, RelativeTime, Skeleton, useToast } from '../../../components/ui'

/** What was deleted from this space and can still come back; it is emptied for good after a while. */
export function TrashModal({ space, onClose, onRestored }) {
  const { showToast } = useToast()
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getTeamTrash(space.id), [space.id]))
  const [busyId, setBusyId] = useState(null)
  const [failure, setFailure] = useState(null)

  async function restore(task) {
    setBusyId(task.id)
    setFailure(null)
    try {
      await authService.restoreTeamTask(task.id)
      showToast(`“${task.title}” restored.`)
      reload()
      onRestored()
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusyId(null)
    }
  }

  const tasks = data?.tasks ?? []

  return (
    <Modal open onClose={onClose} title="Deleted tasks">
      <p className="team-meta">Deleted tasks stay here for {data?.keep_days ?? 30} days, then they are removed for good.</p>
      <ApiErrorMessage error={error ?? failure} />
      {isLoading && !data ? <Skeleton /> : tasks.length === 0 ? <EmptyState title="Nothing deleted">Tasks that are deleted appear here.</EmptyState> : (
        <ul className="team-rows">
          {tasks.map((task) => (
            <li key={task.id}>
              <div>
                <strong>{task.title}</strong>
                <span className="team-meta">
                  {[task.parent ? `Subtask of ${task.parent}` : task.list, task.subtasks > 0 && `${task.subtasks} ${task.subtasks === 1 ? 'subtask' : 'subtasks'}`, task.deleted_by && `deleted by ${task.deleted_by}`].filter(Boolean).join(' · ')}
                  {' '}<RelativeTime date={task.deleted_at} />
                </span>
                {task.list_archived && <span className="team-meta">Its list is archived. Restore the list first.</span>}
              </div>
              <div className="team-actions">
                <Button type="button" size="sm" variant="secondary" loading={busyId === task.id} disabled={task.list_archived || busyId !== null} aria-label={`Restore ${task.title}`} onClick={() => restore(task)}>Restore</Button>
              </div>
            </li>
          ))}
        </ul>
      )}
    </Modal>
  )
}
