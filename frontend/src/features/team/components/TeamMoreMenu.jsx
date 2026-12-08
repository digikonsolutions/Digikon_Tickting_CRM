import { useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { Icon } from '../../../components/ui'

const MENU_WIDTH = 300
const GAP = 8

/**
 * The sidebar scrolls and would clip the menu, so it is placed on the screen itself: beside the button when there is
 * room, otherwise under it, and always inside the window (a phone, or the sidebar opened as a drawer).
 */
function place(anchor) {
  const box = anchor?.getBoundingClientRect()
  if (!box) return undefined
  const width = Math.min(MENU_WIDTH, window.innerWidth - GAP * 2)
  const beside = box.right + GAP + width <= window.innerWidth - GAP
  const left = beside ? box.right + GAP : Math.max(GAP, Math.min(box.left, window.innerWidth - width - GAP))
  const top = beside ? box.top : box.bottom + GAP
  return { position: 'fixed', width, left, top: Math.max(GAP, Math.min(top, window.innerHeight - 340)), maxHeight: window.innerHeight - GAP * 2 }
}

/** Every area of Team Management as a tile, so none is more than two clicks away. */
export function TeamMoreMenu({ canManage, onSearch }) {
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
    { label: 'Org chart', icon: 'briefcase', to: '/team/org', note: 'Who leads whom' },
    { label: 'Analytics', icon: 'chart', to: '/team/analytics', note: 'Work across teams' },
    { label: 'Hours', icon: 'clock', to: '/team/hours', note: 'Time logged' },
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
