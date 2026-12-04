import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Icon } from '../../../components/ui'

/** The sidebar scrolls and would clip the menu, so it is placed beside the button on the screen itself. */
function place(anchor) {
  const box = anchor?.getBoundingClientRect()
  if (!box) return undefined
  return { position: 'fixed', left: box.right + 8, top: Math.max(8, Math.min(box.top, window.innerHeight - 340)) }
}

/** Every area of Team Management as a tile, so none is more than two clicks away. */
export function TeamMoreMenu({ canSeePeople, canManage, onSearch }) {
  const [open, setOpen] = useState(false)
  const box = useRef(null)
  useEffect(() => {
    if (!open) return undefined
    const close = (event) => { if (event.type === 'keydown' ? event.key === 'Escape' : !box.current?.contains(event.target)) setOpen(false) }
    document.addEventListener('mousedown', close)
    document.addEventListener('keydown', close)
    return () => { document.removeEventListener('mousedown', close); document.removeEventListener('keydown', close) }
  }, [open])

  const tiles = [
    { label: 'Departments', icon: 'building', to: '/team/spaces', note: canManage ? 'Create and manage' : 'All of them' },
    ...(canSeePeople ? [{ label: 'Employees', icon: 'users', to: '/team/people', note: 'Directory and load' }] : []),
    { label: 'Org chart', icon: 'briefcase', to: '/team/org', note: 'Who leads whom' },
    { label: 'Analytics', icon: 'chart', to: '/team/analytics', note: 'Work across teams' },
    { label: 'Hours', icon: 'clock', to: '/team/hours', note: 'Time logged' },
    { label: 'My tasks', icon: 'check', to: '/team/my-work', note: 'Assigned to me' },
    { label: 'Search', icon: 'search', onClick: onSearch, note: 'Ctrl K' },
  ]

  return (
    <div className="tmore" ref={box}>
      <button type="button" className="tshell-link tmore-button" aria-haspopup="true" aria-expanded={open} onClick={() => setOpen((value) => !value)}>
        <Icon name="queue" size={18} className="tshell-icon" />
        <span className="tshell-name">More</span>
      </button>
      {open && (
        <div className="tmore-menu" role="dialog" aria-label="More of Team Management" style={place(box.current)}>
          <div className="tmore-grid">
            {tiles.map((tile) => {
              const body = (<><span className="tmore-icon"><Icon name={tile.icon} size={22} /></span><b>{tile.label}</b><small>{tile.note}</small></>)
              return tile.to
                ? <Link key={tile.label} to={tile.to} className="tmore-tile" onClick={() => setOpen(false)}>{body}</Link>
                : <button key={tile.label} type="button" className="tmore-tile" onClick={() => { setOpen(false); tile.onClick?.() }}>{body}</button>
            })}
          </div>
        </div>
      )}
    </div>
  )
}
