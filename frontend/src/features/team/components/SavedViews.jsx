import { useState } from 'react'
import { Button } from '../../../components/ui'

const key = (spaceId) => `team:views:${spaceId}`
const read = (spaceId) => {
  try { return JSON.parse(localStorage.getItem(key(spaceId))) ?? [] } catch { return [] }
}

/**
 * Named filter combinations of one department, kept in this browser. Choosing one sets the filters (and the view) at once.
 */
export function SavedViews({ spaceId, filters, view, canSave, onApply }) {
  const [views, setViews] = useState(() => read(spaceId))
  const [naming, setNaming] = useState(false)
  const [name, setName] = useState('')
  const store = (next) => { setViews(next); localStorage.setItem(key(spaceId), JSON.stringify(next)) }

  const save = (event) => {
    event.preventDefault()
    const label = name.trim()
    if (!label) return
    store([...views.filter((item) => item.name !== label), { name: label, filters, view }].slice(-12))
    setName('')
    setNaming(false)
  }

  if (views.length === 0 && !canSave) return null
  return (
    <div className="tviews" role="group" aria-label="Saved views">
      {views.map((item) => (
        <span key={item.name} className="tviews-chip">
          <button type="button" onClick={() => onApply(item.filters, item.view)}>{item.name}</button>
          <button type="button" aria-label={`Delete view ${item.name}`} onClick={() => store(views.filter((other) => other.name !== item.name))}>×</button>
        </span>
      ))}
      {naming ? (
        <form className="tviews-form" onSubmit={save}>
          <input className="ui-input" autoFocus maxLength={30} placeholder="Name this view" aria-label="View name" value={name} onChange={(event) => setName(event.target.value)} />
          <Button type="submit" size="sm" disabled={!name.trim()}>Save</Button>
          <Button type="button" size="sm" variant="ghost" onClick={() => setNaming(false)}>Cancel</Button>
        </form>
      ) : canSave && <Button type="button" size="sm" variant="ghost" onClick={() => setNaming(true)}>Save this view</Button>}
    </div>
  )
}
