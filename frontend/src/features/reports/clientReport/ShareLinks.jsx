import { Badge, Button, Icon, Panel, RelativeTime, useToast } from '../../../components/ui'
import { formatDate } from '../../../lib/format'

/** Share links of a report: create one (frozen as the report is now), copy it, see who opened it, stop it. */
export function ShareLinks({ shares, onShare, onRevoke, busy, title = 'Share with your client', subtitle, empty = 'No links yet for this month.' }) {
  const { showToast } = useToast()
  async function copy(url) {
    try {
      await navigator.clipboard.writeText(url)
      showToast('Link copied.', 'success')
    } catch {
      showToast('Copy did not work. Select the link and copy it.', 'error')
    }
  }
  return (
    <Panel
      className="crp-shares"
      title={title}
      subtitle={subtitle ?? 'A link anyone with it can open without signing in, for 90 days. It shows the report as it is when you create the link.'}
      action={<Button type="button" size="sm" onClick={onShare} disabled={busy}><Icon name="external" size={14} /> {busy ? 'Creating…' : 'Create link'}</Button>}
    >
      {shares.length === 0 ? <p className="crp-muted">{empty}</p> : (
        <ul className="crp-share-list">
          {shares.map((share) => (
            <li key={share.id}>
              <div className="crp-share-url">
                <input type="text" readOnly value={share.url} aria-label="Report link" onFocus={(event) => event.target.select()} />
                {share.live && <Button type="button" size="sm" variant="secondary" onClick={() => copy(share.url)}>Copy</Button>}
                {share.live && <Button type="button" size="sm" variant="ghost" onClick={() => onRevoke(share)}>Stop sharing</Button>}
              </div>
              <small>
                {share.live ? <Badge variant="success">Live</Badge> : <Badge variant="slate">{share.revoked_at ? 'Stopped' : 'Expired'}</Badge>}{' '}
                Created <RelativeTime date={share.created_at} /> · {share.views === 0 ? 'Not opened yet' : <>Opened {share.views} {share.views === 1 ? 'time' : 'times'}, last <RelativeTime date={share.last_viewed_at} /></>}
                {share.live && <> · Works until {formatDate(share.expires_at.slice(0, 10))}</>}
              </small>
            </li>
          ))}
        </ul>
      )}
    </Panel>
  )
}
