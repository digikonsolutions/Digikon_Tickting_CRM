import { useCallback } from 'react'
import { authService } from '../../../../../auth/authService'
import { useAsync } from '../../../../../hooks/useAsync'
import { Panel } from '../../../../../components/ui'

const PARTS = { title: 'title', description: 'description', priority: 'priority', hours: 'hours', checklist: 'checklist' }

// How the ticket helpers have done for this agency, in counts only. Owners see it; it stays hidden until there is something
// to say, and says nothing if it cannot be loaded.
export function HelperResultsCard() {
  // A report that cannot be loaded is simply left out: nothing on the dashboard depends on it.
  const load = useCallback(async () => {
    try {
      return (await authService.getHelperReport?.()) ?? null
    } catch {
      return null
    }
  }, [])
  const { data } = useAsync(load)

  if (!data?.has_data) return null
  const { projects, drafts, uses, saved } = data
  const savedText = saved?.minutes > 0 ? (saved.minutes >= 60 ? `${Math.floor(saved.minutes / 60)} h ${saved.minutes % 60} min` : `${saved.minutes} min`) : null
  const edited = Object.entries(drafts.changed).filter(([, count]) => count > 0).sort((a, b) => b[1] - a[1])

  return (
    <Panel title="How the helpers did" subtitle="Counts from your own tickets. Nothing here names a person.">
      {savedText && (
        <div className="helper-saved">
          <strong>About {savedText} saved</strong>
          <details className="helper-saved-why">
            <summary>How this is estimated</summary>
            <ul>
              {saved.parts.map((part) => <li key={part.label}>{part.count} {part.label} × {part.each} min</li>)}
            </ul>
            <p>An estimate from fixed averages, not a measurement.</p>
          </details>
        </div>
      )}
      <ul className="helper-results" aria-label="Helper results">
        {projects.decided > 0 && (
          <li>The first suggested project was taken {projects.accepted} of {projects.decided} times ({projects.rate}%).</li>
        )}
        {drafts.used > 0 && (
          <li>
            {drafts.used} drafted {drafts.used === 1 ? 'ticket' : 'tickets'} used, {drafts.unchanged} without changes.
            {edited.length > 0 && ` Most edited: ${edited.slice(0, 2).map(([part]) => PARTS[part] ?? part).join(', ')}.`}
          </li>
        )}
        {uses.map((use) => (
          <li key={use.label}>{use.label}: {use.ok} worked{use.failed > 0 ? `, ${use.failed} could not be answered` : ''}.</li>
        ))}
      </ul>
    </Panel>
  )
}
