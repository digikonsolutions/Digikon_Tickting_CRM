import { useCallback, useState } from 'react'
import { authService, getErrorMessage } from '../../../auth/authService'
import { useToast } from '../../../components/ui'
import { useAsync } from '../../../hooks/useAsync'

const MODES = [
  { value: 'ask', title: 'Ask me first', tag: 'Recommended', text: 'A late project shows an "Ask for an update" button. Nothing is sent until you press it.' },
  { value: 'auto', title: 'Do it automatically', text: 'Each morning, every late project gets one short note to its employee. You can undo a note for 15 minutes.' },
  { value: 'off', title: 'Never suggest', text: 'Late projects are not given an "Ask for an update" suggestion.' },
]

const TICKET_MODES = [
  { value: 'ask', title: 'Ask me first', tag: 'Recommended', text: 'A late or stuck ticket shows an "Ask for an update" button. Nothing is sent until you press it.' },
  { value: 'auto', title: 'Do it automatically', text: 'Each morning, every late or stuck ticket gets one short note to its employee, never a ticket waiting on you. You can undo a note for 15 minutes.' },
  { value: 'off', title: 'Never suggest', text: 'Late and stuck tickets are not given an "Ask for an update" suggestion.' },
]

const REPORTS = [
  { value: 'off', title: 'No report', text: 'Nothing is sent on a schedule.' },
  { value: 'weekly', title: 'Every Monday', text: 'Counts of projects on track, at risk and late, and which ones need attention.' },
  { value: 'monthly', title: 'First of the month', text: 'The same summary, once a month.' },
]

/** How much of "Next action" runs by itself, for projects and for tickets. Only the owner sees it. */
export function ProjectAutomation() {
  const { showToast } = useToast()
  const load = useCallback(() => authService.getProjectAutomation(), [])
  const { data, reload } = useAsync(load)
  const [saving, setSaving] = useState(false)
  if (!data) return null

  async function save(changes) {
    setSaving(true)
    try {
      await authService.updateProjectAutomation(changes)
      reload()
    } catch (reason) {
      showToast(getErrorMessage(reason), 'error')
    } finally {
      setSaving(false)
    }
  }

  const current = MODES.find((mode) => mode.value === data.ask_update) ?? MODES[0]
  const currentTickets = TICKET_MODES.find((mode) => mode.value === data.ticket_ask) ?? TICKET_MODES[0]

  return (
    <details className="apa">
      <summary>
        <span className="apa-title">Automation</span>
        <span className={`apa-chip is-${current.value}`}>Projects: {current.title}</span>
        <span className={`apa-chip is-${currentTickets.value}`}>Tickets: {currentTickets.title}</span>
        {data.report_schedule !== 'off' && <span className="apa-chip is-report">Report: {data.report_schedule === 'weekly' ? 'weekly' : 'monthly'}</span>}
      </summary>
      <div className="apa-body">
        <fieldset className="apa-modes" disabled={saving}>
          <legend>When a project is late</legend>
          {MODES.map((mode) => (
            <label key={mode.value} className={`apa-mode${data.ask_update === mode.value ? ' is-selected' : ''}`}>
              <input type="radio" name="project-automation" value={mode.value} checked={data.ask_update === mode.value} onChange={() => save({ ask_update: mode.value })} />
              <span className="apa-dot" aria-hidden="true" />
              <span className="apa-mode-text">
                <strong>{mode.title}{mode.tag && <em>{mode.tag}</em>}</strong>
                <small>{mode.text}{mode.value === 'auto' ? ` At most ${data.max_per_run} notes a day.` : ''}</small>
              </span>
            </label>
          ))}
        </fieldset>
        <fieldset className="apa-modes" disabled={saving}>
          <legend>When a ticket is late or stuck</legend>
          {TICKET_MODES.map((mode) => (
            <label key={mode.value} className={`apa-mode${data.ticket_ask === mode.value ? ' is-selected' : ''}`}>
              <input type="radio" name="ticket-automation" value={mode.value} checked={data.ticket_ask === mode.value} onChange={() => save({ ticket_ask: mode.value })} />
              <span className="apa-dot" aria-hidden="true" />
              <span className="apa-mode-text">
                <strong>{mode.title}{mode.tag && <em>{mode.tag}</em>}</strong>
                <small>{mode.text}{mode.value === 'auto' ? ` At most ${data.max_per_run} notes a day, and 3 to any one person.` : ''}</small>
              </span>
            </label>
          ))}
        </fieldset>
        <fieldset className="apa-modes" disabled={saving}>
          <legend>Project report to you</legend>
          {REPORTS.map((mode) => (
            <label key={mode.value} className={`apa-mode${data.report_schedule === mode.value ? ' is-selected' : ''}`}>
              <input type="radio" name="project-report" value={mode.value} checked={data.report_schedule === mode.value} onChange={() => save({ report_schedule: mode.value })} />
              <span className="apa-dot" aria-hidden="true" />
              <span className="apa-mode-text"><strong>{mode.title}</strong><small>{mode.text}</small></span>
            </label>
          ))}
        </fieldset>
        {data.report_schedule !== 'off' && (
          <label className="apa-switch">
            <input type="checkbox" role="switch" checked={data.report_to_clients} disabled={saving} onChange={(event) => save({ report_to_clients: event.target.checked })} />
            <span className="apa-track" aria-hidden="true" />
            <span className="apa-mode-text">
              <strong>Also send each client their own status</strong>
              <small>Each client gets a short note on their own projects only: on schedule, may finish after the planned date, or past it. No hours, no team names.</small>
            </span>
          </label>
        )}
        {data.ai_available && (
          <label className="apa-switch">
            <input type="checkbox" role="switch" checked={data.ai_notes} disabled={saving} onChange={(event) => save({ ai_notes: event.target.checked })} />
            <span className="apa-track" aria-hidden="true" />
            <span className="apa-mode-text">
              <strong>Let AI word the notes I send</strong>
              <small>Only when you press the button, never in the automatic run. Only the project title and how far behind it is are sent, no names. If AI cannot run, a plain sentence is sent.</small>
            </span>
          </label>
        )}
        {data.ai_available && (
          <label className="apa-switch">
            <input type="checkbox" role="switch" checked={data.ticket_ai_notes} disabled={saving} onChange={(event) => save({ ticket_ai_notes: event.target.checked })} />
            <span className="apa-track" aria-hidden="true" />
            <span className="apa-mode-text">
              <strong>Let AI word the notes I send about tickets</strong>
              <small>Only when you press the button, never in the automatic run. Only the ticket title and how far behind it is are sent, no names or details. If AI cannot run, a plain sentence is sent.</small>
            </span>
          </label>
        )}      </div>
    </details>
  )
}
