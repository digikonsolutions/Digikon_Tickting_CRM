import { useState } from 'react'
import { Link } from 'react-router-dom'
import { Button, Spinner } from '../../components/ui'

function Options({ step, disabled, onAnswer }) {
  const [picked, setPicked] = useState([])
  if (!step.options?.length) return null
  if (step.type !== 'multi') {
    return (
      <div className="as-chips">
        {step.options.map((o) => <button key={o.value} type="button" className="as-chip" disabled={disabled} onClick={() => onAnswer(o.value)}>{o.label}</button>)}
      </div>
    )
  }
  const toggle = (value) => setPicked((now) => (now.includes(value) ? now.filter((v) => v !== value) : [...now, value]))
  return (
    <>
      <div className="as-chips" role="group" aria-label={step.label}>
        {step.options.map((o) => <button key={o.value} type="button" className="as-chip" disabled={disabled} aria-pressed={picked.includes(o.value)} onClick={() => toggle(o.value)}>{o.label}</button>)}
      </div>
      <div><Button type="button" size="sm" disabled={disabled || picked.length === 0} onClick={() => onAnswer(picked)}>Done</Button></div>
    </>
  )
}

/**
 * The slip being written: every answer so far (press one to change it), then the next question, and at the end the
 * check before anything is sent.
 */
export function FlowCard({ engine, note, onNavigate }) {
  const { flow, definition, current, steps, rows } = engine
  const busy = flow.status === 'sending' || flow.status === 'checking'

  if (flow.status === 'loading') return <p className="as-muted as-loading"><Spinner size="sm" label="" /> Getting ready…</p>

  if (flow.status === 'failed' || flow.status === 'blocked') {
    return (
      <section className="as-slip" aria-label={definition.title}>
        <div className="as-slip-body">
          <p className={flow.status === 'failed' ? 'as-error' : 'as-text'} role={flow.status === 'failed' ? 'alert' : undefined}>{flow.problem ?? flow.blocked.text}</p>
          <div className="as-slip-actions">
            {flow.status === 'failed' && <Button type="button" size="sm" onClick={() => engine.start(flow.key)}>Try again</Button>}
            {flow.blocked?.flow && <Button type="button" size="sm" onClick={() => engine.start(flow.blocked.flow)}>Start a project</Button>}
            {flow.blocked?.href && <Link className="inline-link" to={flow.blocked.href} onClick={onNavigate}>{flow.blocked.link}</Link>}
            <Button type="button" size="sm" variant="ghost" onClick={engine.cancel}>Close</Button>
          </div>
        </div>
      </section>
    )
  }

  const warning = definition.note?.(flow.values)
  const position = current ? steps.findIndex((s) => s.id === current.id) + 1 : steps.length

  return (
    <section className="as-slip" aria-label={definition.title}>
      <header className="as-slip-head">
        <h3>{definition.title}</h3>
        <span>{current ? `Question ${position} of ${steps.length}` : 'Check, then send'}</span>
      </header>
      {rows.length > 0 && (
        <ul className="as-slip-rows">
          {rows.map((row) => (
            <li key={row.id}>
              <button type="button" className={`${current?.id === row.id ? 'is-editing' : ''}${flow.failed?.wrong.includes(row.id) ? ' is-wrong' : ''}`} disabled={busy} onClick={() => engine.edit(row.id)} aria-label={`Change ${row.label}: ${row.shown}`}>
                <span>{row.label}</span>
                <strong>{row.shown}</strong>
              </button>
            </li>
          ))}
        </ul>
      )}
      <div className="as-slip-body">
        {current ? (
          <>
            <p className="as-slip-question">{current.question}</p>
            <Options key={current.id} step={current} disabled={busy} onAnswer={engine.answer} />
            {flow.status === 'checking' && <p className="as-muted as-loading"><Spinner size="sm" label="" /> Checking…</p>}
            {flow.problem && <p className="as-error" role="alert">{flow.problem}</p>}
            <div className="as-slip-actions">
              {current.optional && <Button type="button" size="sm" variant="secondary" disabled={busy} onClick={engine.skip}>Skip</Button>}
              <Button type="button" size="sm" variant="ghost" onClick={engine.cancel}>Cancel</Button>
            </div>
          </>
        ) : (
          <>
            {warning && <p className="as-slip-note is-warning">{warning}</p>}
            {note && <p className="as-slip-note">{note}</p>}
            {flow.failed && (
              <div className="as-error" role="alert">
                {flow.failed.messages.map((message) => <p key={message}>{message}</p>)}
                <p>Press an answer above to change it, or <Link className="inline-link" to={definition.form} onClick={onNavigate}>use the full form</Link>.</p>
              </div>
            )}
            <div className="as-slip-actions">
              <Button type="button" disabled={busy} onClick={engine.submit}>{busy ? 'Sending…' : definition.action}</Button>
              <Button type="button" variant="ghost" disabled={busy} onClick={engine.cancel}>Cancel</Button>
            </div>
          </>
        )}
      </div>
    </section>
  )
}
