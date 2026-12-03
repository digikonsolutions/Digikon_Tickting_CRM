import { useCallback, useState } from 'react'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { ApiErrorMessage } from '../auth/components/ApiErrorMessage'
import { Alert, Badge, Button, Card, EmptyState, PageHeader, Skeleton, useToast } from '../../components/ui'
import { AccountForm, Report } from './parts'
import './ads.css'

/** The agency owner's ad accounts: how to give access, and each month's results. */
export function AgencyAdsPage() {
  const { showToast } = useToast()
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getAgencyAds(), []))
  const [failure, setFailure] = useState(null)

  async function move(account, status, message) {
    setFailure(null)
    try {
      await authService.setAgencyAdAccess(account.id, status)
      showToast(message)
      reload()
    } catch (reason) {
      setFailure(reason)
    }
  }

  return (
    <section className="page ads-page">
      <PageHeader title="Ad results" subtitle="Your ad accounts and what they brought in each month. Ad spend is separate from your plan hours." />
      <ApiErrorMessage error={error ?? failure} />
      <Alert variant="info" title="Access is by invitation only">
        {data?.invite_email ? `In your ad account, invite ${data.invite_email} with permission to manage ads, then press “I sent the invitation”.` : 'Add your account below. We will tell you which address to invite.'} Never send a password.
      </Alert>
      {isLoading && !data && <Skeleton variant="card" />}
      {data && data.accounts.length === 0 && <EmptyState title="No ad accounts yet">Add your first account below.</EmptyState>}
      {data?.accounts.map((account) => (
        <Card key={account.id} title={`${account.name} · ${account.platform_label}`}>
          <p className="ads-line">
            <Badge>{account.access_label}</Badge>
            {account.account_ref && <span>ID {account.account_ref}</span>}
            {account.access_status === 'waiting' && <Button type="button" size="sm" onClick={() => move(account, 'invited', 'Thank you. We will accept it.')}>I sent the invitation</Button>}
            {account.access_status !== 'ended' && <Button type="button" size="sm" variant="ghost" onClick={() => move(account, 'ended', 'Marked as ended.')}>End access</Button>}
            {account.access_status === 'ended' && <Button type="button" size="sm" variant="secondary" onClick={() => move(account, 'invited', 'Thank you. We will accept it.')}>I invited you again</Button>}
          </p>
          {account.reports.length === 0 ? <p>No results yet. They appear here once a month is reported.</p> : account.reports.map((report) => <Report key={report.id} report={report} account={account} />)}
        </Card>
      ))}
      <Card title="Add an ad account">
        <AccountForm onSubmit={async (body) => { await authService.createAgencyAdAccount(body); showToast('Account added.'); await reload() }} />
      </Card>
    </section>
  )
}
