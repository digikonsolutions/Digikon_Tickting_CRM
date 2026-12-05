import { useCallback } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Skeleton } from '../../../components/ui'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { TeamSummary } from '../components/TeamSummary'
import { TeamScorecard } from '../components/TeamScorecard'
import '../team.css'

/** Analytics: the summary across every department the person can open. */
export function TeamAnalyticsPage() {
  const { data, error, isLoading } = useAsync(useCallback(() => authService.getTeamAnalytics(), []))
  return (
    <section className="team-page">
      <header className="temp-head">
        <h1>Analytics</h1>
        <p className="team-meta">How work moves across the departments you can open.</p>
      </header>
      {isLoading && <Skeleton />}
      <ApiErrorMessage error={error} />
      {data && <TeamSummary summary={data} departments={data.departments} />}
      <TeamScorecard />
    </section>
  )
}
