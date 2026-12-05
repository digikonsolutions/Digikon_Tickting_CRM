import { useEffect, useId, useRef, useState } from 'react'

const SHOWN = 8

/**
 * Picks people the way a big team needs: the chosen ones as chips, and a search box that offers a few matches at a time.
 * Give it `options` (a list it filters itself) or `search` (an async lookup, for lists too long to load whole).
 */
export function PersonPicker({ label, chosen, options, search, onAdd, onRemove, canRemove = () => true, nameOf = (person) => person.name, placeholder = 'Find a person', emptyText = 'Nobody matches.', disabled = false, hideChips = false, children }) {
  const listId = useId()
  const closing = useRef(null)
  const [query, setQuery] = useState('')
  const [open, setOpen] = useState(false)
  const [found, setFound] = useState([])
  const [busy, setBusy] = useState(false)
  const taken = new Set(chosen.map((person) => person.id))

  useEffect(() => {
    if (!search || !open) return undefined
    let current = true
    setBusy(true)
    // Typing waits a moment so a search of a thousand people does not ask the server for every letter.
    const timer = setTimeout(async () => {
      try {
        const people = await search(query.trim())
        if (current) setFound(people)
      } catch {
        if (current) setFound([])
      } finally {
        if (current) setBusy(false)
      }
    }, 250)
    return () => { current = false; clearTimeout(timer) }
  }, [query, open, search])

  const pool = search ? found : (options ?? []).filter((person) => nameOf(person).toLowerCase().includes(query.trim().toLowerCase()))
  const matches = pool.filter((person) => !taken.has(person.id) && person.is_active !== false)
  // While a new search runs, the previous answer is not shown: it belongs to what was typed before.
  const shown = search && busy ? [] : matches.slice(0, SHOWN)
  const add = (person) => { onAdd(person); setQuery(''); setOpen(false) }

  return (
    <fieldset className="tpicker" disabled={disabled}>
      <legend>{label}</legend>
      {!hideChips && chosen.length > 0 && (
        <ul className="tpicker-chips">
          {chosen.map((person) => (
            <li key={person.id} className="tpicker-chip">
              <span>{nameOf(person)}{person.is_active === false && <span className="team-meta"> (deactivated)</span>}</span>
              {canRemove(person) && <button type="button" aria-label={`Remove ${person.name}`} onClick={() => onRemove(person)}>×</button>}
            </li>
          ))}
        </ul>
      )}
      {children}
      <div className="tpicker-box">
        <input
          type="search" className="ui-input" placeholder={placeholder} aria-label={`${label}: find a person`} autoComplete="off"
          role="combobox" aria-expanded={open} aria-controls={listId} value={query}
          onChange={(event) => { clearTimeout(closing.current); setQuery(event.target.value); setOpen(true) }}
          onFocus={() => { clearTimeout(closing.current); setOpen(true) }}
          onBlur={() => { closing.current = setTimeout(() => setOpen(false), 120) }}
          onKeyDown={(event) => {
            if (event.key === 'Escape') setOpen(false)
            if (event.key === 'Enter' && open && shown[0]) { event.preventDefault(); add(shown[0]) }
          }}
        />
        {open && (
          <ul id={listId} className="tpicker-list" role="listbox" aria-label={`${label}: matches`}>
            {shown.map((person) => (
              <li key={person.id} role="option" aria-selected="false">
                <button type="button" onMouseDown={(event) => event.preventDefault()} onClick={() => add(person)}>{nameOf(person)}</button>
              </li>
            ))}
            {shown.length === 0 && <li className="tpicker-empty">{busy ? 'Searching…' : emptyText}</li>}
            {shown.length > 0 && matches.length > SHOWN && <li className="tpicker-empty">{matches.length - SHOWN} more: keep typing to narrow it down.</li>}
          </ul>
        )}
      </div>
    </fieldset>
  )
}
