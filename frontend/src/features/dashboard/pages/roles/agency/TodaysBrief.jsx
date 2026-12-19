import { useCallback, useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService, getErrorMessage } from '../../../../../auth/authService'
import { Badge, Button, Icon, Panel, RelativeTime, Skeleton } from '../../../../../components/ui'
import { jumpTo } from './jumpTo'

const SEVERITY = { danger: ['Urgent', 'danger'], warning: ['Watch', 'warning'], info: ['Info', 'info'], good: ['Good', 'success'] }

function Point({ text, severity, link }) {
  const [label, variant] = SEVERITY[severity] ?? SEVERITY.info
  return (
    <li className={`od-brief-point is-${severity}`}>
      <Badge variant={variant}>{label}</Badge>
      <span>{text}</span>
      {link && <Link className="ui-link" to={link} onClick={() => jumpTo(link)} aria-label={`Open: ${text}`}>Open</Link>}
    </li>
  )
}

/**
 * "Today's brief", first on the owner's dashboard: what matters today in a headline and a few points. Plain rules
 * pick the facts; when the AI helper is on it rewords them once a day (the server checks every number it writes).
 * Without the AI the same facts show as the rules wrote them, so the card is never empty.
 */
export function TodaysBrief() {
  const [state, setState] = useState({ data: null, error: null, writing: false })
  const asked = useRef(false)

  const write = useCallback(async (refresh) => {
    setState((current) => ({ ...current, writing: true }))
    try {
      const { brief } = await authService.writeAgencyBrief({ refresh })
      if (!brief?.facts) throw new Error('The brief could not be written this time.')
      setState({ data: brief, error: null, writing: false })
    } catch (error) {
      setState((current) => ({ ...current, writing: false, data: current.data && { ...current.data, ai: { ...current.data.ai, message: getErrorMessage(error) } } }))
    }
  }, [])

  const load = useCallback(async () => {
    try {
      const { brief } = await authService.getAgencyBrief()
      if (!brief?.facts) throw new Error('The brief is not available.')
      setState({ data: brief, error: null, writing: false })
      // The first visit of the day asks the AI once; later visits read the saved brief.
      if (brief.ai?.available && !brief.ai.brief && !asked.current) {
        asked.current = true
        write(false)
      }
    } catch (error) {
      setState({ data: null, error: getErrorMessage(error), writing: false })
    }
  }, [write])

  useEffect(() => { load() }, [load])

  const { data, error, writing } = state
  if (error) {
    return (
      <Panel title="Today’s brief">
        <p className="od-muted">The brief could not be loaded. <Button type="button" size="sm" variant="secondary" onClick={load}>Try again</Button></p>
      </Panel>
    )
  }
  if (!data) {
    return <Panel title="Today’s brief"><div aria-busy="true" aria-label="Loading today’s brief"><Skeleton variant="row" /><Skeleton variant="row" /><Skeleton variant="row" /></div></Panel>
  }

  const ai = data.ai ?? {}
  const brief = ai.brief
  const factByKey = Object.fromEntries(data.facts.map((fact) => [fact.key, fact]))
  const points = brief
    ? brief.points.map((point) => ({ key: point.fact, text: point.text, severity: point.severity, link: point.link }))
    : data.facts.map((fact) => ({ key: fact.key, text: fact.text, severity: fact.severity, link: fact.link }))
  const shown = points.slice(0, 4)
  // Facts the AI left out (or more than four) stay one click away, so nothing is hidden.
  const rest = data.facts.filter((fact) => !shown.some((point) => point.key === fact.key))
  const left = ai.allowance?.left

  return (
    <Panel
      className="od-brief"
      title="Today’s brief"
      subtitle={brief ? 'Written by AI from your live numbers' : 'From your live numbers'}
      action={ai.available ? (
        <Button type="button" size="sm" variant="secondary" onClick={() => write(true)} disabled={writing || left === 0} title={left === 0 ? 'No AI uses left today' : undefined}>
          <Icon name="refresh" size={14} /> {writing ? 'Writing…' : 'Refresh'}
        </Button>
      ) : null}
    >
      <p className="od-brief-headline" aria-live="polite">{brief?.headline ?? data.headline}</p>
      {writing && !brief && <p className="od-muted" role="status">Writing today’s brief…</p>}
      <ul className="od-brief-points" aria-label="Today’s points">
        {shown.map((point) => <Point key={point.key} {...point} link={point.link ?? factByKey[point.key]?.link} />)}
      </ul>
      {rest.length > 0 && (
        <details className="od-brief-more">
          <summary>{rest.length} more {rest.length === 1 ? 'fact' : 'facts'}</summary>
          <ul className="od-brief-points">{rest.map((fact) => <Point key={fact.key} {...fact} />)}</ul>
        </details>
      )}
      <p className="od-brief-foot">
        {brief ? (
          <>
            <Icon name="sparkle" size={12} /> Written <RelativeTime date={brief.written_at} />
            {brief.stale && ' · Some numbers have changed since. Refresh to update.'}
            {' · '}Every number comes from your dashboard.
          </>
        ) : ai.available ? 'The AI wording appears here once it is written.' : 'Turn on the AI helpers in Settings to have this written for you each morning.'}
        {ai.message && <span className="od-brief-error" role="alert"> {ai.message}</span>}
      </p>
    </Panel>
  )
}
