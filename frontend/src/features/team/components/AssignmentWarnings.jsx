import { useEffect, useState } from 'react'
import { authService } from '../../../auth/authService'
import { Alert } from '../../../components/ui'
import { words } from '../teamTasks'

/**
 * What to think about before giving these people the task: a needed skill they do not list, an over-planned week, days
 * off. Advice only, so a failed check says nothing and never stops the work.
 */
export function AssignmentWarnings({ spaceId, assigneeIds, skills, estimate, taskId }) {
  const [people, setPeople] = useState([])
  const key = assigneeIds.length === 0 ? '' : JSON.stringify({ assignee_ids: assigneeIds, required_skills: words(skills ?? ''), estimate_hours: estimate === '' ? null : Number(estimate), task_id: taskId ?? null })

  useEffect(() => {
    setPeople([])
    if (key === '' || !spaceId) return undefined
    let current = true
    // A moment's wait, so typing an estimate or a skill is one question and not many.
    const timer = setTimeout(async () => {
      try {
        const result = await authService.checkTeamAssignment?.(spaceId, JSON.parse(key))
        if (current) setPeople(result?.people ?? [])
      } catch {
        if (current) setPeople([])
      }
    }, 400)
    return () => { current = false; clearTimeout(timer) }
  }, [spaceId, key])

  if (people.length === 0) return null
  return (
    <Alert variant="warning" title="Check before assigning">
      <ul className="tcheck">
        {people.map((person) => <li key={person.user_id}><b>{person.name}:</b> {person.warnings.join(' ')}</li>)}
      </ul>
    </Alert>
  )
}
