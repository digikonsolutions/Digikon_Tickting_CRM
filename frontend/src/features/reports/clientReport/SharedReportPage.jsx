import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { authService, getErrorMessage } from '../../../auth/authService'
import { Button, Icon, Loader } from '../../../components/ui'
import { ClientReportDocument } from './ClientReportDocument'
import { ProjectReportDocument } from './ProjectReportDocument'
import './clientReport.css'

/** A client report opened from a shared link: no sign-in, no app around it, only the agency's own brand. */
export function SharedReportPage() {
  const { token } = useParams()
  const [state, setState] = useState({ report: null, error: null })

  useEffect(() => {
    authService.getSharedClientReport(token)
      .then(({ report }) => {
        setState({ report, error: null })
        document.title = `${report.kind === 'project' ? report.project.title : `${report.label} report`} · ${report.agency.name}`
      })
      .catch((error) => setState({ report: null, error: error?.status === 404 ? 'This report link is no longer available. Ask your agency for a new one.' : getErrorMessage(error) }))
  }, [token])

  return (
    <main className="crp-shared">
      {!state.report && !state.error && <Loader label="Opening the report…" />}
      {state.error && <p className="crp-shared-error" role="alert">{state.error}</p>}
      {state.report && (
        <>
          <div className="crp-shared-bar">
            <Button type="button" size="sm" variant="secondary" onClick={() => window.print()}><Icon name="download" size={14} /> Print / PDF</Button>
          </div>
          {state.report.kind === 'project' ? <ProjectReportDocument report={state.report} /> : <ClientReportDocument report={state.report} />}
        </>
      )}
    </main>
  )
}
