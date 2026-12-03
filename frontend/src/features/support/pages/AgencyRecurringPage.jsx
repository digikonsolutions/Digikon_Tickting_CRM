import { useCallback, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { ApiErrorMessage } from '../../auth/components/ApiErrorMessage'
import { Button, Card, EmptyState, FormActions, Input, Modal, PageHeader, Select, Skeleton, Textarea, useToast } from '../../../components/ui'
import { formatDate } from '../../../lib/format'
import { Answer } from '../../services/ServiceFields'
import '../../services/services.css'
import '../support.css'

// Tickets the agency wants created for it on a schedule, such as a weekly health check. The same questions as a normal
// ticket decide what a schedule must contain; this form covers the types that need only a few answers.
export function AgencyRecurringPage() {
  const { showToast } = useToast()
  const load = useCallback(() => authService.listRecurringTickets(), [])
  const { data, error, isLoading, reload } = useAsync(load)
  const form = useAsync(useCallback(() => authService.getSupportForm(), []))
  // The person's own calendar date: the UTC date is still yesterday for part of the morning east of Greenwich.
  const [today] = useState(() => new Date().toLocaleDateString('en-CA'))
  const [values, setValues] = useState(() => ({ type: 'technical_support', service: '', service_type: '', service_answers: {}, title: '', description: '', expected_result: '', frequency: 'weekly', start_on: new Date().toLocaleDateString('en-CA'), details: {} }))
  const [stopping, setStopping] = useState(null)
  const [stopError, setStopError] = useState(null)
  const [busy, setBusy] = useState(false)
  const [failure, setFailure] = useState(null)
  const type = (form.data?.types ?? []).find((item) => item.key === values.type)
  const err = (key) => failure?.errors?.[key]?.[0]
  // The same questions of their own that a Web or ads ticket asks.
  const services = form.data?.services ?? []
  const kinds = form.data?.service_questions?.[values.service] ?? []
  const kind = kinds.length === 1 ? kinds[0] : kinds.find((item) => item.key === values.service_type)

  async function submit(event) {
    event.preventDefault()
    setBusy(true)
    setFailure(null)
    try {
      const { service, service_type: _type, service_answers: answers, ...rest } = values
      await authService.createRecurringTicket({ ...rest, ...(service ? { service } : {}), ...(kind ? { service_type: kind.key, service_answers: Object.fromEntries(Object.entries(answers).filter(([, value]) => value && value.length > 0)) } : {}) })
      showToast('Scheduled.')
      setValues({ ...values, title: '', description: '', expected_result: '', details: {}, service_answers: {} })
      await reload()
    } catch (reason) {
      setFailure(reason)
    } finally {
      setBusy(false)
    }
  }

  async function stop() {
    setStopError(null)
    try {
      await authService.deleteRecurringTicket(stopping.id)
      showToast('Stopped.')
      setStopping(null)
      await reload()
    } catch (reason) {
      setStopError(reason)
    }
  }
  const missing = !values.title.trim() || !values.description.trim() || !values.expected_result.trim()
    || (type?.fields ?? []).some((field) => field.required && !String(values.details[field.key] ?? '').trim())

  return (
    <section className="page">
      <PageHeader eyebrow={<Link to="/agency/support">Support</Link>} title="Recurring tickets" subtitle="We create these for you on the schedule you choose." />
      <ApiErrorMessage error={error} />
      {isLoading && !data ? <Skeleton variant="card" /> : (data?.schedules ?? []).length === 0
        ? <EmptyState title="Nothing scheduled">Add a weekly or monthly ticket below.</EmptyState>
        : (
          <ul className="sup-list" aria-label="Scheduled tickets">
            {data.schedules.map((item) => (
              <li className="sup-row" key={item.id}><span className="sup-ref">{item.frequency}</span>
                <div><strong>{item.title}</strong><div className="sup-row-meta"><span>Next on {formatDate(item.next_run_on)}</span>{item.service && <span>{services.find((service) => service.key === item.service)?.label ?? item.service}</span>}</div></div>
                <Button type="button" variant="ghost" size="sm" aria-label={`Stop ${item.title}`} onClick={() => { setStopError(null); setStopping(item) }}>Stop</Button>
              </li>
            ))}
          </ul>
        )}
      <Card title="Add a recurring ticket">
        <form className="ui-form" onSubmit={submit} noValidate>
          <Select label="Type" value={values.type} onChange={(event) => setValues({ ...values, type: event.target.value, details: {} })}>{(form.data?.types ?? []).map((item) => <option key={item.key} value={item.key}>{item.label}</option>)}</Select>
          {services.length > 0 && (
            <Select label="Service" value={values.service} onChange={(event) => setValues({ ...values, service: event.target.value, service_type: '', service_answers: {} })} error={err('service')}>
              <option value="">Not sure</option>{services.map((item) => <option key={item.key} value={item.key}>{item.label}</option>)}
            </Select>
          )}
          {kinds.length > 1 && (
            <Select label="What do you need exactly?" value={values.service_type} onChange={(event) => setValues({ ...values, service_type: event.target.value, service_answers: {} })} error={err('service_type')}>
              <option value="">Not sure</option>{kinds.map((item) => <option key={item.key} value={item.key}>{item.label}</option>)}
            </Select>
          )}
          {kind?.fields.map((field) => <Answer key={`${kind.key}-${field.key}`} idPrefix="recurring-service" field={{ ...field, required: false }} value={values.service_answers[field.key]} onChange={(value) => setValues({ ...values, service_answers: { ...values.service_answers, [field.key]: value } })} error={err(`service_answers.${field.key}`)} />)}
          <Input label="Subject" required maxLength={160} value={values.title} onChange={(event) => setValues({ ...values, title: event.target.value })} error={err('title')} />
          <Textarea label="Description" required rows={3} value={values.description} onChange={(event) => setValues({ ...values, description: event.target.value })} error={err('description')} />
          <Textarea label="Expected result" required rows={2} value={values.expected_result} onChange={(event) => setValues({ ...values, expected_result: event.target.value })} error={err('expected_result')} />
          {(type?.fields ?? []).filter((field) => field.required).map((field) => <Input key={field.key} label={field.label} required value={values.details[field.key] ?? ''} onChange={(event) => setValues({ ...values, details: { ...values.details, [field.key]: event.target.value } })} error={err(`details.${field.key}`)} />)}
          <Select label="Repeats" value={values.frequency} onChange={(event) => setValues({ ...values, frequency: event.target.value })}><option value="weekly">Every week</option><option value="monthly">Every month</option></Select>
          <Input label="First ticket on" type="date" min={today} value={values.start_on} onChange={(event) => setValues({ ...values, start_on: event.target.value })} error={err('start_on')} />
          <ApiErrorMessage error={failure && !failure.errors ? failure : null} />
          <FormActions submitLabel="Schedule" loadingLabel="Saving…" loading={busy} disabled={missing} disabledReason="Fill in every field marked with a star." />
        </form>
      </Card>
      <Modal open={Boolean(stopping)} onClose={() => setStopping(null)} title="Stop this recurring ticket?" footer={null}>
        <p>No more tickets will be created from &ldquo;{stopping?.title}&rdquo;. Tickets already created stay as they are.</p>
        <ApiErrorMessage error={stopError} />
        <div className="sup-detail-head"><Button type="button" variant="danger" onClick={stop}>Stop it</Button><Button type="button" variant="ghost" onClick={() => setStopping(null)}>Keep it</Button></div>
      </Modal>
    </section>
  )
}
