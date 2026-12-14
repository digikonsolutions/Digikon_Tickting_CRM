import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button, Select, Textarea } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { announceTimerChanged } from '../../time/timeEvents'
import '../teamAi.css'

const MAX_PROMPT = 2000

const EXAMPLES = [
  ['Add a task', 'Create a task “Landing page copy” for Sara, due Friday, high priority, 4 hours.'],
  ['Plan a project', 'Create a list “Website launch” with tasks for design, copy, build and testing, due over the next two weeks.'],
  ['Clear reviews', 'Approve “Home banner”. Send “Pricing page” back because the prices are old.'],
]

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

// What the assistant is told when it is asked to repair: the first request, what already worked and what did not.
function repairPrompt(asked, steps, results) {
  const line = (step) => [step.summary, ...step.details].join('; ')
  const worked = steps.filter((step) => results[step.key]?.ok).map((step) => `- ${line(step)}`)
  const failed = steps.filter((step) => results[step.key]?.ok === false).map((step) => `- ${line(step)}. ${results[step.key].text}`)
  return [
    'Some steps failed. Prepare corrected steps for these only.', 'Failed:', ...failed,
    ...(worked.length > 0 ? ['Already done, do not repeat:', ...worked] : []),
    `The first request was: ${asked}`,
  ].join('\n').slice(0, MAX_PROMPT)
}

/**
 * The AI builder of the Team area: say what you need, read the steps it built, run them, and let it fix whatever
 * failed. Nothing changes until Run. Without a spaceId the person chooses among the departments they lead. Not drawn
 * unless the server offers it.
 */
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
  const failures = stage === 'finished' ? steps.filter((step) => results[step.key]?.ok === false).length : 0
  const phase = steps.length === 0 ? 1 : stage === 'review' ? 2 : 3

  function reset() {
    setAnswer(null)
    setError(null)
    setOff([])
    setResults({})
    setStage('review')
  }

  async function ask(text, asked = text) {
    if (loading || text === '') return
    reset()
    setLoading(true)
    try {
      const result = await authService.askTeamAssistant(target, text)
      setAnswer({ ...result, space: target, asked })
      if (result.usage) setUsed(result.usage)
    } catch (reason) {
      setError(reason)
    } finally {
      setLoading(false)
    }
  }

  async function run() {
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

  const open = (text) => {
    if (text) setPrompt(text)
    setOpen(true)
  }

  if (!isOpen) {
    return (
      <section className="tai tai-closed" aria-label="AI assistant">
        <button type="button" className="tai-ask" aria-label="Ask AI" onClick={() => open()}>
          <span className="tai-spark" aria-hidden="true">✦</span>
          <span><b>Ask AI</b><small>Say what you need. AI builds the steps, you press run.</small></span>
        </button>
        <div className="tai-chips">
          {EXAMPLES.map(([label, text]) => <button key={label} type="button" className="tai-chip" onClick={() => open(text)}>{label}</button>)}
        </div>
      </section>
    )
  }

  return (
    <section className="tai tai-open" aria-label="AI assistant">
      <header className="tai-head">
        <span className="tai-spark" aria-hidden="true">✦</span>
        <h2>AI builder</h2>
        <ol className="tai-phases" aria-label="Progress">
          {['Describe', 'Review', 'Run'].map((label, index) => <li key={label} className={phase === index + 1 ? 'is-now' : phase > index + 1 ? 'is-past' : ''} aria-current={phase === index + 1 ? 'step' : undefined}>{label}</li>)}
        </ol>
        <Button type="button" variant="ghost" disabled={stage === 'working'} onClick={() => { reset(); setOpen(false) }}>Close</Button>
      </header>
      {!spaceId && (
        <Select label="Department" value={String(target)} disabled={stage === 'working'} onChange={(event) => { setChosen(event.target.value); reset() }}>
          {spaces.map((space) => <option key={space.id} value={space.id}>{space.name}</option>)}
        </Select>
      )}
      <Textarea
        label="What do you need?" rows={3} maxLength={MAX_PROMPT} value={prompt} onChange={(event) => setPrompt(event.target.value)}
        placeholder={EXAMPLES[0][1]}
        helperText="Tasks, lists, people, dates, priority, hours, status, reviews, comments and checklists. Never include passwords."
        error={error?.errors?.prompt?.[0]}
      />
      <div className="tai-actions">
        <button type="button" className="tai-go" onClick={() => ask(prompt.trim())} disabled={prompt.trim() === '' || stage === 'working' || loading}>
          <span aria-hidden="true">✦</span> {loading ? 'Building…' : 'Build the steps'}
        </button>
        {usage && <span className="tai-usage" role="status">{usage.paused ? 'AI help is paused for now.' : `${usage.left} of ${usage.limit} AI uses left today`}</span>}
      </div>
      <p className="tai-note">
        {status.test_mode
          ? 'Test mode: replies are samples made by simple rules, not by AI. Write one instruction per line.'
          : 'Building sends your request, this department’s member names, list names and task titles with their status and dates to Anthropic, an AI company.'}
      </p>
      {!error?.errors?.prompt && <ApiErrorMessage error={error} />}
      <div aria-live="polite">
        {answer?.message && <Alert variant="info">{answer.message}</Alert>}
        {steps.length > 0 && (
          <>
            <strong className="tai-title">{stage === 'review' ? 'Check these steps. Nothing has changed yet.' : stage === 'working' ? 'Running…' : failures > 0 ? `${failures} ${failures === 1 ? 'step' : 'steps'} failed.` : 'All done.'}</strong>
            <ol className="tai-flow" aria-label="Steps">
              {steps.map((step, index) => {
                const result = results[step.key]
                return (
                  <li key={step.key} className={`tai-step${result ? (result.ok ? ' is-done' : ' is-failed') : isOff(step) ? ' is-off' : ''}`}>
                    <span className="tai-node" aria-hidden="true">{result ? (result.ok ? '✓' : '!') : index + 1}</span>
                    <div className="tai-card">
                      <label>
                        <input
                          type="checkbox" checked={!isOff(step)} disabled={stage !== 'review' || (step.needs !== null && off.includes(step.needs))}
                          onChange={() => setOff(off.includes(step.key) ? off.filter((key) => key !== step.key) : [...off, step.key])}
                        />
                        <strong>{step.summary}</strong>
                      </label>
                      {step.details.length > 0 && <ul className="tai-details">{step.details.map((text, line) => <li key={line}>{text}</li>)}</ul>}
                      {result && <p className="tai-result" role="status">{result.ok ? 'Done.' : result.text}</p>}
                    </div>
                  </li>
                )
              })}
            </ol>
            {stage !== 'finished' && (
              <div className="tai-actions">
                <button type="button" className="tai-go" onClick={run} disabled={selected.length === 0 || stage === 'working'}>
                  {stage === 'working' ? 'Running…' : `Run ${selected.length} ${selected.length === 1 ? 'step' : 'steps'}`}
                </button>
                <Button type="button" variant="secondary" disabled={stage === 'working'} onClick={reset}>Dismiss</Button>
              </div>
            )}
            {failures > 0 && (
              <div className="tai-fix">
                <p>AI can read why it failed and build corrected steps for you to check.</p>
                <button type="button" className="tai-go" onClick={() => ask(repairPrompt(answer.asked, steps, results), answer.asked)}><span aria-hidden="true">✦</span> Fix with AI</button>
              </div>
            )}
          </>
        )}
        {answer?.skipped?.length > 0 && (
          <>
            <strong className="tai-title">Left out</strong>
            <ul className="tai-warnings" aria-label="Left out">{answer.skipped.map((text, index) => <li key={index}>{text}</li>)}</ul>
          </>
        )}
        {answer?.questions?.length > 0 && (
          <>
            <strong className="tai-title">AI needs to know</strong>
            <ul className="tai-warnings" aria-label="Questions">{answer.questions.map((text, index) => <li key={index}>{text}</li>)}</ul>
          </>
        )}
      </div>
    </section>
  )
}
