import { useEffect, useRef, useState } from 'react'
import { Avatar } from '../../../components/ui'

export const MODES = [['light', 'Light'], ['dark', 'Dark'], ['system', 'Match device']]
/** Accent colours for the Team area: the Digikon green first. Each sets the area's brand colour and its soft tint. */
export const ACCENTS = [
  ['digikon', 'Digikon green', { '--brand': '#1d3338', '--brand-soft': '#eef8ef', '--color-accent-600': '#2f8f5b', '--color-accent-400': '#6cc08f', '--color-accent-50': '#eef8ef' }],
  ['ocean', 'Ocean blue', { '--brand': '#1e3a8a', '--brand-soft': '#eaf0fe', '--color-accent-600': '#2563eb', '--color-accent-400': '#7aa5f5', '--color-accent-50': '#eaf0fe' }],
  ['violet', 'Violet', { '--brand': '#3b2a70', '--brand-soft': '#f1ecfd', '--color-accent-600': '#7c4dde', '--color-accent-400': '#b095f0', '--color-accent-50': '#f1ecfd' }],
  ['sunset', 'Sunset', { '--brand': '#6b2d12', '--brand-soft': '#fdf0e7', '--color-accent-600': '#d9622b', '--color-accent-400': '#f0a276', '--color-accent-50': '#fdf0e7' }],
  ['graphite', 'Graphite', { '--brand': '#1f2937', '--brand-soft': '#f1f3f5', '--color-accent-600': '#4b5563', '--color-accent-400': '#9ca3af', '--color-accent-50': '#f1f3f5' }],
]

const read = (key, fallback) => {
  try {
    return window.localStorage.getItem(key) || fallback
  } catch {
    return fallback
  }
}

/**
 * The Team area's look, remembered per browser: light, dark or the device's setting, and an accent colour. The dark
 * theme is the app's own; it is set on the page while the Team area is open and put back when leaving it.
 */
export function useTeamLook() {
  const [mode, setMode] = useState(() => read('team:mode', 'light'))
  const [accent, setAccent] = useState(() => read('team:accent', 'digikon'))
  useEffect(() => {
    const root = document.documentElement
    const before = root.dataset.theme
    const query = window.matchMedia?.('(prefers-color-scheme: dark)')
    const apply = () => {
      const dark = mode === 'dark' || (mode === 'system' && query?.matches)
      if (dark) root.dataset.theme = 'dark'
      else delete root.dataset.theme
    }
    apply()
    query?.addEventListener?.('change', apply)
    return () => {
      query?.removeEventListener?.('change', apply)
      if (before) root.dataset.theme = before
      else delete root.dataset.theme
    }
  }, [mode])
  const choose = (key, setter) => (value) => {
    setter(value)
    try { window.localStorage.setItem(key, value) } catch { /* Remembering is a convenience only. */ }
  }
  const style = mode === 'dark' ? undefined : ACCENTS.find(([key]) => key === accent)?.[2]

  return { mode, accent, style, setMode: choose('team:mode', setMode), setAccent: choose('team:accent', setAccent) }
}

/** The person's menu: who is signed in, the theme and accent, and a way out. */
export function TeamUserMenu({ user, look, onSignOut }) {
  const [open, setOpen] = useState(false)
  const box = useRef(null)
  useEffect(() => {
    if (!open) return undefined
    const close = (event) => { if (event.type === 'keydown' ? event.key === 'Escape' : !box.current?.contains(event.target)) setOpen(false) }
    document.addEventListener('mousedown', close)
    document.addEventListener('keydown', close)
    return () => { document.removeEventListener('mousedown', close); document.removeEventListener('keydown', close) }
  }, [open])

  return (
    <div className="tuser" ref={box}>
      <button type="button" className="tshell-user" aria-haspopup="true" aria-expanded={open} onClick={() => setOpen((value) => !value)}>
        <Avatar name={user.name} size="sm" /><span>{user.name}</span>
      </button>
      {open && (
        <div className="tuser-menu" role="dialog" aria-label="Your menu">
          <div className="tuser-who"><Avatar name={user.name} size="md" /><div><b>{user.name}</b><small>{user.email}</small></div></div>
          <p className="tuser-label" id="tuser-theme">Theme</p>
          <div className="tuser-modes" role="group" aria-labelledby="tuser-theme">
            {MODES.map(([key, label]) => <button key={key} type="button" aria-pressed={look.mode === key} className={look.mode === key ? 'is-on' : ''} onClick={() => look.setMode(key)}>{label}</button>)}
          </div>
          <p className="tuser-label" id="tuser-accent">Accent colour</p>
          <div className="tuser-accents" role="group" aria-labelledby="tuser-accent">
            {ACCENTS.map(([key, label, vars]) => (
              <button key={key} type="button" aria-pressed={look.accent === key} aria-label={label} title={label} className={look.accent === key ? 'is-on' : ''} style={{ background: vars['--color-accent-600'] }} onClick={() => look.setAccent(key)} />
            ))}
          </div>
          {look.mode === 'dark' && <p className="tuser-note">Accent colours show in the light theme.</p>}
          <button type="button" className="tuser-out" onClick={onSignOut}>Sign out</button>
        </div>
      )}
    </div>
  )
}
