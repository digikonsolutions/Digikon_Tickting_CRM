import { useState } from 'react'
import { DropdownMenu } from './DropdownMenu'
import { Icon } from './Icon'
import { useToast } from './useToast'

/**
 * The "Download" button every list and report screen puts top right, with the same choices everywhere:
 * a branded PDF report, an Excel-ready CSV of the rows on screen (with its filters), and, where there is one, a share
 * link. Pass only the formats the screen has; each handler may be async and its errors become a toast.
 */
export function DownloadMenu({ onPdf, onCsv, onShare, pdfHint = 'Branded, ready to print or save as PDF', csvHint = 'Every row that matches your filters', shareHint = 'A link your client can open without signing in', disabled = false, label = 'Download' }) {
  const { showToast } = useToast()
  const [busy, setBusy] = useState(false)

  async function run(action, done) {
    setBusy(true)
    try {
      await action()
      if (done) showToast(done, 'success')
    } catch (error) {
      showToast(error?.message || 'The download did not work. Try again.', 'error')
    } finally {
      setBusy(false)
    }
  }

  const items = [
    onPdf && { label: 'PDF report', hint: pdfHint, onClick: () => run(onPdf) },
    onCsv && { label: 'Excel (CSV)', hint: csvHint, onClick: () => run(onCsv, 'Your file is downloading.') },
    onShare && { label: 'Share link', hint: shareHint, onClick: () => run(onShare), separator: Boolean(onPdf || onCsv) },
  ].filter(Boolean)

  return (
    <div className="ui-download-menu">
      <DropdownMenu
        label={`${label} options`}
        triggerLabel={busy ? 'Preparing…' : label}
        triggerIcon={<Icon name="download" size={15} />}
        triggerVariant="secondary"
        disabled={disabled || busy || items.length === 0}
        items={items}
      />
    </div>
  )
}
