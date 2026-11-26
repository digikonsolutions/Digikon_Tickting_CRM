import { useState } from 'react'
import { authService } from '../../../../auth/authService'
import { Button, Modal } from '../../../../components/ui'
import { formatDateTime } from '../../../../lib/format'
import './workHistory.css'

const clock = (iso) => new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })

// Small pictures of the browser tab in front, with a larger view that steps through them. Opening one is recorded.
export function SnapshotWall({ snapshots, label = 'Work snapshots' }) {
  const [index, setIndex] = useState(null)
  const open = index === null ? null : snapshots[index]

  return (
    <>
      <ul className="wh-wall" aria-label={label}>
        {snapshots.map((item, position) => (
          <li key={item.id}>
            <button type="button" onClick={() => setIndex(position)} aria-label={`Open snapshot of ${item.employee.name} on ${item.domain}, ${formatDateTime(item.captured_at)}`}>
              <img src={authService.agencySnapshotUrl(item.id)} alt="" loading="lazy" crossOrigin="use-credentials" />
              <span><strong>{clock(item.captured_at)} · {item.employee.name}</strong><small>{item.ticket ? `${item.ticket.key} · ` : ''}{item.domain}</small></span>
            </button>
          </li>
        ))}
      </ul>
      {open && (
        <Modal open onClose={() => setIndex(null)} title={`${open.employee.name} · ${open.domain}`} className="wh-modal" footer={null}>
          <img className="wh-full" src={authService.agencySnapshotUrl(open.id)} alt={`Snapshot of ${open.domain}${open.title ? `: ${open.title}` : ''}`} crossOrigin="use-credentials" />
          <p className="wh-caption">{formatDateTime(open.captured_at)}{open.ticket ? ` · ${open.ticket.key} ${open.ticket.title}` : ''}{open.title ? ` · ${open.title}` : ''}</p>
          <div className="wh-steps">
            <Button type="button" variant="secondary" size="sm" disabled={index === 0} onClick={() => setIndex(index - 1)}>Newer</Button>
            <span>{index + 1} of {snapshots.length}</span>
            <Button type="button" variant="secondary" size="sm" disabled={index === snapshots.length - 1} onClick={() => setIndex(index + 1)}>Older</Button>
          </div>
        </Modal>
      )}
    </>
  )
}
