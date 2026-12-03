import { useState } from 'react'
import { ApiErrorMessage } from '../auth/components/ApiErrorMessage'
import { Button, Input, Select } from '../../components/ui'
import { accountBody, count, money, monthName, PLATFORMS } from './ads'

/** A new ad account. There is no password field anywhere: access is given by invitation. */
export function AccountForm({ agencies, onSubmit }) {
  const blank = { agency_id: '', platform: 'meta', name: '', account_ref: '', monthly_budget: '', currency: 'USD' }
  const [values, setValues] = useState(blank)
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const set = (key) => (event) => setValues({ ...values, [key]: event.target.value })
  const err = (key) => failure?.errors?.[key]?.[0]

  async function submit(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    try {
      await onSubmit({ ...accountBody(values), ...(agencies ? { agency_id: Number(values.agency_id) } : {}) })
      setValues(blank)
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }

  return (
    <form className="ui-form" onSubmit={submit} noValidate>
      {agencies && (
        <Select label="Agency" value={values.agency_id} onChange={set('agency_id')} error={err('agency_id')}>
          <option value="">Choose an agency</option>
          {agencies.map((agency) => <option key={agency.id} value={agency.id}>{agency.name}</option>)}
        </Select>
      )}
      <Select label="Platform" value={values.platform} onChange={set('platform')}>
        {PLATFORMS.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
      </Select>
      <Input label="Name of the account" required maxLength={120} value={values.name} onChange={set('name')} error={err('name')} />
      <Input label="Account ID" maxLength={60} value={values.account_ref} onChange={set('account_ref')} error={err('account_ref')} helperText="The number shown in the ad account. Never a password." />
      <Input label="Monthly ad budget" type="number" min="0" step="0.01" value={values.monthly_budget} onChange={set('monthly_budget')} error={err('monthly_budget')} />
      <Input label="Currency" maxLength={3} value={values.currency} onChange={set('currency')} error={err('currency')} />
      <ApiErrorMessage error={failure && !failure.errors ? failure : null} />
      <div><Button type="submit" loading={busy} disabled={!values.name.trim() || (agencies && !values.agency_id)}>Add account</Button></div>
    </form>
  )
}

/** One month's results in words and figures. */
export function Report({ report, account, children }) {
  const over = account.monthly_budget !== null && report.spend > account.monthly_budget
  const figures = [
    ['Ad spend', `${money(report.spend, account.currency)}${account.monthly_budget !== null ? ` of ${money(account.monthly_budget, account.currency)}${over ? ' (over budget)' : ''}` : ''}`],
    ['Leads', count(report.leads)], ['Cost per lead', money(report.cost_per_lead, account.currency)],
    ['Clicks', count(report.clicks)], ['Cost per click', money(report.cost_per_click, account.currency)],
    ['Impressions', count(report.impressions)], ['Click rate', report.click_rate === null ? '—' : `${report.click_rate}%`],
    ['Conversions', count(report.conversions)],
  ]
  return (
    <article className="ads-report">
      <h4>{monthName(report.month)} {children}</h4>
      <dl>{figures.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}</dl>
      {report.summary && <p><strong>Summary:</strong> {report.summary}</p>}
      {report.next_steps && <p><strong>Next steps:</strong> {report.next_steps}</p>}
    </article>
  )
}
