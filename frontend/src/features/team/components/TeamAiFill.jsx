import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import '../teamAi.css'

/**
 * "Fill with AI" above the new-task form: one sentence fills the fields, which the person then checks and saves.
 * It creates nothing itself. Not drawn unless the server offers AI for this department.
 */
export function TeamAiFill({ spaceId, listName, onFill }) {
  const status = useAsync(useCallback(async () => (await authService.getTeamAssistantStatus?.()) ?? { available: false }, [])).data
  const [text, setText] = useState('')
  const [busy, setBusy] = useState(false)
  const [note, setNote] = useState(null)

  if (!status?.available || !status.spaces?.some((space) => space.id === spaceId)) return null

  async function fill() {
    if (busy || text.trim() === '') return
    setBusy(true)
    setNote(null)
    try {
      const result = await authService.askTeamAssistant(spaceId, `Create one new task in the list "${listName}": ${text.trim()}`)
      const call = result.steps?.flatMap((step) => step.calls).find((item) => item.call === 'create_task')
      if (!call) {
        setNote(result.message ?? result.questions?.[0] ?? result.skipped?.[0] ?? 'AI could not make a task from that. Please say it another way.')
      } else {
        onFill(call)
        setNote(['Filled in below. Check it, then save.', ...(result.questions ?? [])].join(' '))
      }
    } catch (reason) {
      setNote(reason?.errors?.prompt?.[0] ?? reason?.message ?? 'AI could not be reached.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="tai tai-fill">
      <label htmlFor="tai-fill-text"><span className="tai-spark" aria-hidden="true">✦</span> <b>Fill with AI</b></label>
      <div className="tai-fill-row">
        <input
          id="tai-fill-text" className="ui-input" maxLength={1500} value={text} placeholder="Landing page copy for Sara, due Friday, high priority, 4 hours"
          onChange={(event) => setText(event.target.value)}
          onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); fill() } }}
        />
        <button type="button" className="tai-go" onClick={fill} disabled={busy || text.trim() === ''}>{busy ? 'Filling…' : 'Fill the form'}</button>
      </div>
      <p className="tai-note" role="status">{note ?? (status.test_mode ? 'Test mode: filled by simple rules, not by AI.' : 'Sends your sentence, this department’s member names, list names and task titles to Anthropic, an AI company.')}</p>
    </div>
  )
}
