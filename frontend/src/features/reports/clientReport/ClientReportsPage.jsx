import { useCallback, useEffect, useState } from 'react'
import { useSearchParams } from 'react-router-dom'
import { authService, getErrorMessage } from '../../../auth/authService'
import { useAuth } from '../../../auth/useAuth'
import { ROLES } from '../../../auth/roles'
import { Alert, Button, DownloadMenu, EmptyState, Icon, Loader, PageHeader, Select, useToast } from '../../../components/ui'
import { ClientReportDocument } from './ClientReportDocument'
import { ShareLinks } from './ShareLinks'
import './clientReport.css'

/**
 * Monthly client reports. The owner picks a client and a month, can add an AI summary written to the client, print it
 * as a PDF and share it as a link; a client sees their own month and can print it.
 */
export function ClientReportsPage() {
  const { user } = useAuth()
  const { showToast } = useToast()
  const isOwner = user?.role === ROLES.AGENCY_OWNER
  const [params, setParams] = useSearchParams()
  const [options, setOptions] = useState(null)
  const [state, setState] = useState({ data: null, error: null, loading: false })
  const [busy, setBusy] = useState('')

  useEffect(() => {
    authService.getClientReportOptions().then(setOptions).catch((error) => setState((s) => ({ ...s, error: getErrorMessage(error) })))
  }, [])

  const clientId = params.get('client') ?? (options?.clients[0]?.id ? String(options.clients[0].id) : '')
  const month = params.get('month') ?? options?.months[0]?.value ?? ''

  const load = useCallback(() => {
    if (!clientId || !month) return undefined
    let stale = false
    setState((s) => ({ ...s, loading: true, error: null }))
    authService.getClientReport(clientId, month)
      .then((data) => { if (!stale) setState({ data, error: null, loading: false }) })
      .catch((error) => { if (!stale) setState({ data: null, error: getErrorMessage(error), loading: false }) })
    return () => { stale = true }
  }, [clientId, month])
  useEffect(load, [load])

  function choose(key, value) {
    const next = new URLSearchParams(params)
    next.set(key, value)
    if (!next.get('client') && clientId) next.set('client', clientId)
    if (!next.get('month') && month) next.set('month', month)
    setParams(next, { replace: true })
  }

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
    const data = await authService.summarizeClientReport(clientId, month)
    setState({ data, error: null, loading: false })
    if (data.ai?.message) showToast(data.ai.message, 'error')
  })
  const share = () => act('share', async () => {
    const { share: created } = await authService.shareClientReport(clientId, month)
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
          eyebrow="Reports"
          title={isOwner ? 'Client reports' : 'Monthly report'}
          subtitle={isOwner ? 'A monthly report for each client, under your brand. Print it as a PDF or share it as a link.' : 'What we did for you each month, and what comes next.'}
        />
        <div className="crp-actions">
          {canSummarize && (
            <Button type="button" variant="secondary" size="sm" onClick={summarize} disabled={busy === 'summary'}>
              <Icon name="sparkle" size={14} /> {busy === 'summary' ? 'Writing…' : 'Summarize with AI'}
            </Button>
          )}
          <DownloadMenu disabled={!report} onPdf={() => window.print()} onShare={isOwner ? share : undefined} pdfHint="This month's report, under your brand" />
        </div>
      </div>

      {options && (
        <div className="crp-pickers">
          {isOwner && (
            <Select label="Client" value={clientId} onChange={(event) => choose('client', event.target.value)} disabled={options.clients.length === 0}>
              {options.clients.map((client) => <option key={client.id} value={client.id}>{client.name}{client.active ? '' : ' (inactive)'}</option>)}
            </Select>
          )}
          <Select label="Month" value={month} onChange={(event) => choose('month', event.target.value)}>
            {options.months.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
          </Select>
        </div>
      )}

      {state.error && <Alert variant="error">{state.error}</Alert>}
      {options && isOwner && options.clients.length === 0 && <EmptyState title="No clients yet">Add a client to prepare their monthly report.</EmptyState>}
      {(!options || state.loading) && !state.error && <Loader label="Preparing the report…" />}
      {report && !state.loading && (
        <>
          {isOwner && report.summary && <p className="crp-note"><Icon name="sparkle" size={12} /> The summary was written by AI from the numbers in this report.</p>}
          <ClientReportDocument report={report} />
          {isOwner && <ShareLinks shares={state.data.shares} onShare={share} onRevoke={revoke} busy={busy === 'share'} />}
        </>
      )}
    </div>
  )
}
