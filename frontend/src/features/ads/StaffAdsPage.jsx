import { useCallback, useState } from 'react'
import { authService } from '../../auth/authService'
import { useAsync } from '../../hooks/useAsync'
import { ApiErrorMessage } from '../auth/components/ApiErrorMessage'
import { Badge, Button, Card, EmptyState, Input, Modal, PageHeader, Select, Skeleton, Textarea, useToast } from '../../components/ui'
import { ACCESS, FIGURES } from './ads'
import { AccountForm, Report } from './parts'
import './ads.css'

/** The team's ad accounts: access, the monthly figures, and the work due every month. */
export function StaffAdsPage() {
  const { showToast } = useToast()
  const { data, error, isLoading, reload } = useAsync(useCallback(() => authService.getStaffAds(), []))
  const [failure, setFailure] = useState(null)
  const [editing, setEditing] = useState(null)
  const [lists, setLists] = useState({})

  async function run(action, message) {
    setFailure(null)
    try {
      await action()
      showToast(message)
      reload()
    } catch (reason) {
      setFailure(reason)
    }
  }

  return (
    <section className="page ads-page">
      <PageHeader title="Ad accounts" subtitle="Every agency’s Meta and Google ad accounts. Access is by invitation only." />
      <ApiErrorMessage error={error ?? failure} />
      {isLoading && !data && <Skeleton variant="card" />}
      {data && data.accounts.length === 0 && <EmptyState title="No ad accounts yet">Add one below, or ask the agency to add theirs.</EmptyState>}
      {data?.accounts.map((account) => (
        <Card key={account.id} title={`${account.agency}: ${account.name} · ${account.platform_label}`}>
          <div className="ads-line">
            {account.account_ref && <Badge>ID {account.account_ref}</Badge>}
            <Select aria-label={`Access of ${account.name}`} value={account.access_status} onChange={(event) => run(() => authService.updateStaffAdAccount(account.id, { access_status: event.target.value }), 'Access updated.')}>
              {ACCESS.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
            </Select>
            <Button type="button" size="sm" onClick={() => setEditing({ account, report: null })}>Add a month’s results</Button>
          </div>
          {!account.tasks_made && data.lists.length > 0 && (
            <div className="ads-line">
              <Select aria-label={`List for the monthly tasks of ${account.name}`} value={lists[account.id] ?? ''} onChange={(event) => setLists({ ...lists, [account.id]: event.target.value })}>
                <option value="">Monthly tasks: choose a list</option>
                {data.lists.map((list) => <option key={list.id} value={list.id}>{list.name}</option>)}
              </Select>
              <Button type="button" size="sm" variant="secondary" disabled={!lists[account.id]} onClick={() => run(() => authService.makeAdMonthlyTasks(account.id, Number(lists[account.id])), 'Monthly tasks made.')}>Make monthly tasks</Button>
            </div>
          )}
          {account.tasks_made && <p>Monthly tasks are set up in Team tasks.</p>}
          {account.reports.map((report) => (
            <Report key={report.id} report={report} account={account}>
              <Badge>{report.published ? 'Published' : 'Draft'}</Badge>
              <Button type="button" size="sm" variant="ghost" onClick={() => setEditing({ account, report })}>Edit</Button>
              {!report.published && <Button type="button" size="sm" variant="secondary" onClick={() => run(() => authService.publishAdReport(report.id), 'Published. The agency was told.')}>Publish</Button>}
            </Report>
          ))}
        </Card>
      ))}
      {data && (
        <Card title="Add an ad account">
          <AccountForm agencies={data.agencies} onSubmit={async (body) => { await authService.createStaffAdAccount(body); showToast('Account added.'); await reload() }} />
        </Card>
      )}
      {editing && <ReportModal {...editing} onClose={() => setEditing(null)} onSaved={() => { setEditing(null); showToast('Saved.'); reload() }} />}
    </section>
  )
}

function ReportModal({ account, report, onClose, onSaved }) {
  const [thisMonth] = useState(() => new Date().toLocaleDateString('en-CA').slice(0, 7))
  const [values, setValues] = useState(() => ({ month: report?.month ?? thisMonth, ...Object.fromEntries([...FIGURES.map(([key]) => key), 'summary', 'next_steps'].map((key) => [key, report?.[key] ?? ''])) }))
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const set = (key) => (event) => setValues({ ...values, [key]: event.target.value })

  async function save(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    const { month, ...fields } = values
    try {
      await authService.saveAdReport(account.id, month, {
        ...Object.fromEntries(FIGURES.map(([key]) => [key, fields[key] === '' ? null : Number(fields[key])])),
        summary: fields.summary || null, next_steps: fields.next_steps || null,
      })
      onSaved()
    } catch (reason) {
      setFailure(reason)
      setBusy(false)
    }
  }

  return (
    <Modal open onClose={onClose} title={`${account.name}: monthly results`}>
      <form className="ui-form" onSubmit={save} noValidate>
        <Input label="Month" type="month" max={thisMonth} disabled={Boolean(report)} value={values.month} onChange={set('month')} />
        {FIGURES.map(([key, label]) => <Input key={key} label={key === 'spend' ? `${label} (${account.currency})` : label} type="number" min="0" step={key === 'spend' ? '0.01' : '1'} required={key === 'spend'} value={values[key]} onChange={set(key)} />)}
        <Textarea label="Summary" rows={3} maxLength={5000} value={values.summary} onChange={set('summary')} helperText="The agency reads this once the month is published." />
        <Textarea label="Next steps" rows={2} maxLength={5000} value={values.next_steps} onChange={set('next_steps')} />
        <ApiErrorMessage error={failure} />
        <div><Button type="submit" loading={busy} disabled={!values.month || values.spend === ''}>Save results</Button></div>
      </form>
    </Modal>
  )
}
