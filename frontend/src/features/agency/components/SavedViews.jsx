import { useEffect, useRef, useState } from 'react'
import { Icon } from '../../../components/ui'

// Saved views live in this browser, per person: a name and the filters as they were. `prefix` keeps each page's views apart.
export function useSavedViews(prefix, userId) {
  const key = `${prefix}:${userId ?? 'me'}`
  const [views, setViews] = useState(() => {
    try { return JSON.parse(localStorage.getItem(key) ?? '[]') } catch { return [] }
  })
  const store = (next) => {
    setViews(next)
    try { localStorage.setItem(key, JSON.stringify(next)) } catch { /* private mode */ }
  }
  return [views, store]
}

export function SaveViewButton({ onSave, disabled, placeholder = 'For example: Acme, at risk' }) {
  const [open, setOpen] = useState(false)
  const [name, setName] = useState('')
  const ref = useRef(null)
  useEffect(() => {
    if (!open) return undefined
    const onDown = (event) => { if (ref.current && !ref.current.contains(event.target)) setOpen(false) }
    const onKey = (event) => { if (event.key === 'Escape') setOpen(false) }
    document.addEventListener('mousedown', onDown)
    document.addEventListener('keydown', onKey)
    return () => { document.removeEventListener('mousedown', onDown); document.removeEventListener('keydown', onKey) }
  }, [open])
  function submit(event) {
    event.preventDefault()
    if (!name.trim()) return
    onSave(name.trim())
    setName('')
    setOpen(false)
  }
  return (
    <div className="tfb-pill-wrap apr-save" ref={ref}>
      <button type="button" className="tfb-add" disabled={disabled} aria-expanded={open} onClick={() => setOpen(!open)} title={disabled ? 'Pick some filters first' : 'Keep these filters as a view'}>
        <Icon name="plus" size={14} /> Save view
      </button>
      {open && (
        <form className="tfb-pop apr-save-pop" onSubmit={submit} aria-label="Save this view">
          <p className="tfb-pop-title">Name this view</p>
          <input className="ui-input" autoFocus maxLength={40} placeholder={placeholder} value={name} onChange={(event) => setName(event.target.value)} aria-label="View name" />
          <button type="submit" className="tfb-apply" disabled={!name.trim()}>Save view</button>
        </form>
      )}
    </div>
  )
}
