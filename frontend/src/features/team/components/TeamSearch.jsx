import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { Modal } from '../../../components/ui'
import { statusLabel, taskLink } from '../teamTasks'

/** The search box of the Team area, opened with Ctrl K: departments, people and tasks that match. */
export function TeamSearch({ open, onClose }) {
  const [query, setQuery] = useState('')
  const [found, setFound] = useState(null)
  const [failed, setFailed] = useState(false)
  const text = query.trim()

  useEffect(() => {
    if (!open || text.length < 2) return undefined
    let current = true
    // Typing waits a moment so every letter does not ask the server.
    const timer = setTimeout(async () => {
      try {
        const result = await authService.searchTeam(text)
        if (current) { setFound(result); setFailed(false) }
      } catch {
        if (current) setFailed(true)
      }
    }, 250)
    return () => { current = false; clearTimeout(timer) }
  }, [open, text])

  if (!open) return null
  const shown = text.length >= 2 ? found : null
  const total = shown ? shown.departments.length + shown.people.length + shown.tasks.length : 0
  const first = shown && (shown.departments[0] ? `/team/spaces/${shown.departments[0].id}` : shown.people[0] ? `/team/people/${shown.people[0].id}` : shown.tasks[0] ? taskLink(shown.tasks[0].space_id, shown.tasks[0].id) : null)

  return (
    <Modal open onClose={onClose} title="Search the team">
      <div className="tsearch">
        <input
          autoFocus type="search" className="ui-input" placeholder="Find a department, person or task" aria-label="Search the team" autoComplete="off"
          value={query} onChange={(event) => setQuery(event.target.value)}
          onKeyDown={(event) => { if (event.key === 'Enter' && first) { window.location.assign(first) } }}
        />
        {text.length < 2 && <p className="team-meta">Type at least two letters.</p>}
        {failed && <p className="team-meta" role="alert">The search could not be completed.</p>}
        {shown && total === 0 && !failed && <p className="team-meta">Nothing matches “{text}”.</p>}
        {shown && total > 0 && (
          <div className="tsearch-results">
            {shown.departments.length > 0 && (
              <section><h3>Departments</h3><ul>{shown.departments.map((item) => <li key={item.id}><Link to={`/team/spaces/${item.id}`} onClick={onClose}>{item.name}</Link></li>)}</ul></section>
            )}
            {shown.people.length > 0 && (
              <section><h3>People</h3><ul>{shown.people.map((item) => <li key={item.id}><Link to={`/team/people/${item.id}`} onClick={onClose}>{item.name}<small>{item.email}</small></Link></li>)}</ul></section>
            )}
            {shown.tasks.length > 0 && (
              <section><h3>Tasks</h3><ul>{shown.tasks.map((item) => <li key={item.id}><Link to={taskLink(item.space_id, item.id)} onClick={onClose}>{item.title}<small>{item.space} · {statusLabel(item.status)}</small></Link></li>)}</ul></section>
            )}
          </div>
        )}
      </div>
    </Modal>
  )
}

/** Ctrl K (or Cmd K) opens the search from anywhere in the Team area. */
export function useSearchShortcut(toggle) {
  useEffect(() => {
    const onKey = (event) => {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault()
        toggle()
      }
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [toggle])
}
