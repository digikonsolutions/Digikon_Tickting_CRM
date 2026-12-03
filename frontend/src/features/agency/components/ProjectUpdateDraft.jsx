import { useCallback, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Alert, Button, Card, CopyButton } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'

// "Write the update for my client": a short progress update from the project's real tickets and hours, for the owner to read,
// change and send. It sends nothing. Not drawn at all unless the server offers it to this agency.
export function ProjectUpdateDraft({ projectId }) {
  const loadStatus = useCallback(async () => (await authService.getProjectUpdateStatus?.()) ?? { available: false }, [])
  const status = useAsync(loadStatus).data
  const [answer, setAnswer] = useState(null)
  const [error, setError] = useState(null)
  const [loading, setLoading] = useState(false)
  const [used, setUsed] = useState(null)
  const usage = used ?? status?.usage ?? null

  if (!status?.available) return null

  async function ask() {
    if (loading) return
    setLoading(true)
    setError(null)
    setAnswer(null)
    try {
      const result = await authService.writeProjectUpdate(projectId)
      setAnswer(result)
      if (result.usage) setUsed(result.usage)
    } catch (reason) {
      setError(reason)
    } finally {
      setLoading(false)
    }
  }

  return (
    <Card title="Update for your client" description="Written from this project's tickets and hours. Only their titles, statuses and the planned finish are sent to Anthropic, an AI company.">
      <Button type="button" variant="secondary" loading={loading} loadingText="Writing…" onClick={ask}>Write the update</Button>
      {usage && <p className="tk-usage" role="status">{usage.paused ? 'AI help is paused for now.' : `AI help today: ${usage.used} used, ${usage.left} left.`}</p>}
      <ApiErrorMessage error={error} />
      <div aria-live="polite">
        {answer?.message && <Alert variant="info">{answer.message}</Alert>}
        {answer?.text && (
          <div className="project-update-result">
            {answer.reused && <p className="ui-field-help">Saved answer from before: nothing was used.</p>}
            <p className="project-update-text">{answer.text}</p>
            <CopyButton value={answer.text} label="Copy update" />
            <p className="ui-field-help">Read it and change it before you send it. It is not sent for you.</p>
          </div>
        )}
      </div>
    </Card>
  )
}
