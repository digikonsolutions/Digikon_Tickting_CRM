import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button, Card, Select, Textarea } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { announceTimerChanged } from '../../time/timeEvents'
import '../../agency/components/ticketSuggestions.css'

const reasonOf = (error) => Object.values(error?.errors ?? {})[0]?.[0] ?? error?.message ?? 'It could not be done.'

// One confirmed step, through the same requests the screens make, so their permissions and rules apply.
async function carryOut(spaceId, step, lists) {
  let done = 0
  try {
    for (const call of step.calls) {
      if (call.call === 'create_list') {
        const { list } = await authService.createTeamList(spaceId, { name: call.name })
        lists[call.ref] = list.id
      } else if (call.call === 'create_task') {
        const listId = call.list_id ?? lists[call.list_ref]
        if (!listId) throw new Error('Its new list was not created.')
        const { task } = await authService.createTeamTask(listId, call.task)
        done += 1
        for (const title of call.checklist) await authService.addTeamChecklistItem(task.id, title)
      } else if (call.call === 'update_task') {
        await authService.updateTeamTask(call.task_id, call.changes)
        if (call.changes.status === 'done') announceTimerChanged()
      } else if (call.call === 'comment') {
        await authService.addTeamComment(call.task_id, call.body)
      } else if (call.call === 'checklist') {
        await authService.addTeamChecklistItem(call.task_id, call.title)
      }
      done += 1
    }
    return { ok: true }
  } catch (error) {
    return { ok: false, text: `${done > 0 ? 'Only partly done: ' : 'Not done: '}${reasonOf(error)}` }
  }
}

// "Tell the assistant what to do": it lists the steps it understood, and nothing happens until Confirm. Without a
// spaceId the person chooses among the departments they lead. Not drawn unless the server offers it for this one.
export function TeamAssistant({ spaceId, onChanged }) {
  const status = useAsync(useCallback(async () => (await authService.getTeamAssistantStatus?.()) ?? { available: false }, [])).data
  const [isOpen, setOpen] = useState(false)
  const [chosen, setChosen] = useState('')
  const [prompt, setPrompt] = useState('')
  const [answer, setAnswer] = useState(null)
  const [error, setError] = useState(null)
  const [loading, setLoading] = useState(false)
  const [off, setOff] = useState([])
  const [results, setResults] = useState({})
  const [stage, setStage] = useState('review')
  // The counts that came back with the latest reply; until then, the ones read when the page opened.
  const [used, setUsed] = useState(null)

  const spaces = status?.spaces ?? []
  const target = spaceId ?? (Number(chosen) || spaces[0]?.id)
  if (!status?.available || !spaces.some((space) => space.id === target)) return null
  const usage = used ?? status.usage ?? null

  const steps = answer?.steps ?? []
  const isOff = (step) => off.includes(step.key) || (step.needs !== null && off.includes(step.needs))
  const selected = steps.filter((step) => !isOff(step))

  function reset() {
    setAnswer(null)
    setError(null)
    setOff([])
    setResults({})
    setStage('review')
  }

  async function ask() {
    if (loading || prompt.trim() === '') return
    reset()
    setLoading(true)
    try {
      const result = await authService.askTeamAssistant(target, prompt.trim())
      setAnswer({ ...result, space: target })
      if (result.usage) setUsed(result.usage)
    } catch (reason) {
      setError(reason)
    } finally {
      setLoading(false)
    }
  }

  async function confirm() {
    if (stage !== 'review' || selected.length === 0) return
    setStage('working')
    const lists = {}
    for (const step of selected) {
      const result = await carryOut(answer.space, step, lists)
      setResults((current) => ({ ...current, [step.key]: result }))
    }
    setStage('finished')
    setPrompt('')
    onChanged?.()
  }

  if (!isOpen) {
    return <div className="team-actions"><Button type="button" variant="secondary" onClick={() => setOpen(true)}>Ask the assistant</Button></div>
  }

  return (
    <Card title="Tell the assistant what to do">
      <div className="tk-suggest">
        {!spaceId && (
          <Select label="Department" value={String(target)} disabled={stage === 'working'} onChange={(event) => { setChosen(event.target.value); reset() }}>
            {spaces.map((space) => <option key={space.id} value={space.id}>{space.name}</option>)}
          </Select>
        )}
        <Textarea
          label="Instruction" rows={3} maxLength={2000} value={prompt} onChange={(event) => setPrompt(event.target.value)}
          placeholder="Create a task “Landing page copy” in This week for Sara, due Friday, high priority, 4 hours. Approve “Home banner”."
          helperText="Tasks, lists, people, dates, priority, estimates, status, reviews, comments and checklists. Never include passwords."
          error={error?.errors?.prompt?.[0]}
        />
        <div className="tk-suggest-ask">
          <Button type="button" onClick={ask} disabled={prompt.trim() === '' || stage === 'working'} loading={loading} loadingText="Reading…">Show the steps</Button>
          <Button type="button" variant="ghost" disabled={stage === 'working'} onClick={() => { reset(); setOpen(false) }}>Close</Button>
        </div>
        <p className="ui-field-help">
          {status.test_mode
            ? 'Test mode: replies are samples made by simple rules, not by AI. Write one instruction per line.'
            : 'Pressing the button sends your instruction, this department’s member names, list names and task titles with their status and dates to Anthropic, an AI company.'}
        </p>
        {usage && <p className="tk-usage" role="status">{usage.paused ? 'AI help is paused for now.' : `AI help today: ${usage.used} used, ${usage.left} left (limit ${usage.limit} a day).`}</p>}
        {!error?.errors?.prompt && <ApiErrorMessage error={error} />}
        <div aria-live="polite">
          {answer?.message && <Alert variant="info">{answer.message}</Alert>}
          {steps.length > 0 && (
            <>
              <strong>{stage === 'review' ? 'Check these steps. Nothing has changed yet.' : stage === 'working' ? 'Working…' : 'Finished.'}</strong>
              <ul className="tk-suggest-list" aria-label="Steps">
                {steps.map((step) => (
                  <li key={step.key} className="tk-suggest-item">
                    <label className="tk-suggest-head">
                      <input
                        type="checkbox" checked={!isOff(step)} disabled={stage !== 'review' || (step.needs !== null && off.includes(step.needs))}
                        onChange={() => setOff(off.includes(step.key) ? off.filter((key) => key !== step.key) : [...off, step.key])}
                      />
                      <strong>{step.summary}</strong>
                    </label>
                    {step.details.length > 0 && <ul className="tk-suggest-reasons">{step.details.map((text, index) => <li key={index}>{text}</li>)}</ul>}
                    {results[step.key] && <p className="tk-draft-text" role="status">{results[step.key].ok ? 'Done.' : results[step.key].text}</p>}
                  </li>
                ))}
              </ul>
              {stage !== 'finished' && (
                <div className="tk-suggest-ask">
                  <Button type="button" onClick={confirm} disabled={selected.length === 0} loading={stage === 'working'} loadingText="Working…">
                    Confirm and do {selected.length} {selected.length === 1 ? 'step' : 'steps'}
                  </Button>
                  <Button type="button" variant="secondary" disabled={stage === 'working'} onClick={reset}>Dismiss</Button>
                </div>
              )}
            </>
          )}
          {answer?.skipped?.length > 0 && (
            <>
              <strong>Left out</strong>
              <ul className="tk-suggest-warnings" aria-label="Left out">{answer.skipped.map((text, index) => <li key={index}>{text}</li>)}</ul>
            </>
          )}
          {answer?.questions?.length > 0 && <ul className="tk-suggest-reasons" aria-label="Questions">{answer.questions.map((text, index) => <li key={index}>{text}</li>)}</ul>}
        </div>
      </div>
    </Card>
  )
}
