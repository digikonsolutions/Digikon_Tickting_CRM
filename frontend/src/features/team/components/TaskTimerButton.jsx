import { useState } from 'react'
import { authService } from '../../../auth/authService'
import { Button, Icon, useToast } from '../../../components/ui'
import { announceTimerChanged } from '../../time/timeEvents'

/** One click to start or stop the timer on a task. Shown only where the server says this person may. */
export function TaskTimerButton({ task, size = 'sm' }) {
  const { showToast } = useToast()
  const [busy, setBusy] = useState(false)
  if (!task.running && !task.permissions.start_timer) return null

  async function toggle() {
    setBusy(true)
    try {
      if (task.running) {
        await authService.stopTimer()
        showToast('Timer stopped and time logged.')
      } else {
        const result = await authService.startTeamTimer(task.id)
        showToast(result.stopped ? 'Timer moved to this task.' : 'Timer started.')
      }
      announceTimerChanged()
    } catch (error) {
      showToast(error.errors?.attendance?.[0] ?? error.errors?.task?.[0] ?? error.message, 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Button type="button" size={size} variant={task.running ? 'danger' : 'secondary'} loading={busy} onClick={toggle} aria-label={`${task.running ? 'Stop' : 'Start'} timer on ${task.title}`}>
      <Icon name={task.running ? 'stop' : 'play'} size={14} />
      {task.running ? 'Stop' : 'Start'}
    </Button>
  )
}
