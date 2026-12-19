import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router-dom'
import { authService, getErrorMessage } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { ROLES } from '../../../auth/roles'
import { Alert, Button, DownloadMenu, Icon, Loader, PageHeader, useToast } from '../../../components/ui'
import { ProjectReportDocument } from './ProjectReportDocument'
import { ShareLinks } from './ShareLinks'
import './clientReport.css'

/** One project's report: open and print for owners and clients; owners can add an AI summary and share it as a link. */
export function ProjectReportPage() {
  const { id } = useParams()
  const { user } = useAuth()
  const { showToast } = useToast()
  const isOwner = user?.role === ROLES.AGENCY_OWNER
  const [state, setState] = useState({ data: null, error: null })
  const [busy, setBusy] = useState('')

  useEffect(() => {
    let stale = false
    authService.getProjectReport(id)
      .then((data) => { if (!stale) setState({ data, error: null }) })
      .catch((error) => { if (!stale) setState({ data: null, error: getErrorMessage(error) }) })
    return () => { stale = true }
  }, [id])

  async function act(kind, run) {
    setBusy(kind)
    try {
      await run()
    } catch (error) {
      showToast(getErrorMessage(error), 'error')
    } finally {
      setBusy('')
    }
  }

  const summarize = () => act('summary', async () => {
    const data = await authService.summarizeProjectReport(id)
    setState({ data, error: null })
    if (data.ai?.message) showToast(data.ai.message, 'error')
  })
  const share = () => act('share', async () => {
    const { share: created } = await authService.shareProjectReport(id)
    setState((s) => ({ ...s, data: { ...s.data, shares: [created, ...s.data.shares] } }))
    try {
      await navigator.clipboard.writeText(created.url)
      showToast('Link created and copied.', 'success')
    } catch {
      showToast('Link created.', 'success')
    }
  })
  const revoke = (row) => act('revoke', async () => {
    const { share: updated } = await authService.revokeClientReportShare(row.id)
    setState((s) => ({ ...s, data: { ...s.data, shares: s.data.shares.map((item) => (item.id === updated.id ? updated : item)) } }))
    showToast('The link no longer works.', 'success')
  })

  const report = state.data?.report
  const canSummarize = isOwner && state.data?.ai?.available && report && !report.summary && report.facts.length > 0

  return (
    <div className="crp-page">
      <div className="crp-head">
        <PageHeader
          eyebrow={<Link to={`/agency/projects/${id}`} className="crp-back"><Icon name="arrow" size={12} /> Back to project</Link>}
          title="Project report"
          subtitle={isOwner ? 'A status report for this project, under your brand. Print it as a PDF or share it with your client.' : 'Where this project stands, what was done and what comes next.'}
        />
        <div className="crp-actions">
          {canSummarize && (
            <Button type="button" variant="secondary" size="sm" onClick={summarize} disabled={busy === 'summary'}>
              <Icon name="sparkle" size={14} /> {busy === 'summary' ? 'Writing…' : 'Summarize with AI'}
            </Button>
          )}
          <DownloadMenu disabled={!report} onPdf={() => window.print()} onShare={isOwner ? share : undefined} pdfHint="This project's report, under your brand" />
        </div>
      </div>

      {state.error && <Alert variant="error">{state.error}</Alert>}
      {!report && !state.error && <Loader label="Preparing the report…" />}
      {report && (
        <>
          {isOwner && report.summary && <p className="crp-note"><Icon name="sparkle" size={12} /> The summary was written by AI from the numbers in this report.</p>}
          <ProjectReportDocument report={report} />
          {isOwner && <ShareLinks shares={state.data.shares} onShare={share} onRevoke={revoke} busy={busy === 'share'} empty="No links yet for this project." />}
        </>
      )}
    </div>
  )
}
