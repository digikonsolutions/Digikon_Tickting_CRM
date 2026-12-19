import { useCallback, useState } from 'react'
import { Link, useParams, useSearchParams } from 'react-router-dom'
import { authService, getErrorMessage } from '../../../auth/authService'
import { Alert, Badge, Button, Card, EmptyState, Input, PageHeader, Select, Spinner, Textarea } from '../../../components/ui'
import { useAsync } from '../../../hooks/useAsync'
import { formatMoney } from '../../../lib/format'

const CONFIDENCE = { high: 'High', medium: 'Medium', low: 'Low', none: 'Not enough data' }
const BONUS = { eligible: ['Eligible', 'green'], review: ['Needs a look', 'warning'], not_eligible: ['Not eligible', 'slate'] }
const lastMonth = () => { const d = new Date(); d.setDate(1); d.setMonth(d.getMonth() - 1); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}` }
const lines = (text) => text.split('\n').map((line) => line.trim()).filter(Boolean)
const money = (minor, currency) => formatMoney(minor / 100, currency, { cents: true })

function Switched({ error }) {
  return error?.status === 404
    ? <EmptyState title="Performance reviews are switched off">Set PERFORMANCE_REVIEWS_ENABLED=true when you are ready. Check the rules with your legal or HR adviser first.</EmptyState>
    : <Alert variant="error">Could not load this page.</Alert>
}

/** The month's scorecards: who has a score, how sure it is, and how the scores are spread. Numbers come from rules, not from AI. */
export function AdminPerformancePage() {
  const [params, setParams] = useSearchParams()
  const period = params.get('period') || lastMonth()
  const load = useCallback(() => authService.listPerformance(period), [period])
  const { data, error } = useAsync(load)

  return (
    <section className="page">
      <PageHeader eyebrow="People" title="Performance" subtitle="A monthly scorecard from attendance, delivery dates, reviews, time logged and agency ratings. It is a starting point for a conversation, not a decision." />
      <Input id="perf-month" label="Month" type="month" value={period} onChange={(event) => event.target.value && setParams({ period: event.target.value })} />
      {error && <Switched error={error} />}
      {!data && !error && <Spinner label="Loading scorecards" />}
      {data && (
        <>
          <p className="ui-field-help" aria-live="polite">
            {data.summary.scored} scored, {data.summary.not_scored} without enough data.
            {data.summary.average !== null ? ` Average ${data.summary.average}, from ${data.summary.lowest} to ${data.summary.highest}.` : ''}
            {` Confidence: ${data.summary.by_confidence.high} high, ${data.summary.by_confidence.medium} medium, ${data.summary.by_confidence.low} low.`}
          </p>
          <ul className="page-stack" aria-label="Employees">
            {data.employees.map((employee) => (
              <li key={employee.id}>
                <Card title={<Link to={`/admin/performance/${employee.id}?period=${period}`}>{employee.name}</Link>}>
                  <p>
                    <strong>{employee.score === null ? 'No score' : `${employee.score} / 100`}</strong>{' '}
                    <Badge variant="slate">{CONFIDENCE[employee.confidence]}</Badge>{' '}
                    {employee.bonus && <Badge variant={BONUS[employee.bonus.label][1]}>Bonus advice: {BONUS[employee.bonus.label][0]}</Badge>}{' '}
                    {employee.review && <Badge variant={employee.review === 'published' ? 'green' : 'info'}>Review {employee.review}</Badge>}
                  </p>
                  {employee.note && <p className="ui-field-help">{employee.note}</p>}
                </Card>
              </li>
            ))}
          </ul>
        </>
      )}
    </section>
  )
}

/** One employee's month: the parts with their counts, the AI draft, the human review, and the bonus advice. */
export function AdminPerformanceDetailPage() {
  const { id } = useParams()
  const [params] = useSearchParams()
  const period = params.get('period') || lastMonth()
  const load = useCallback(() => authService.getPerformance(id, period), [id, period])
  const { data, error, reload } = useAsync(load)
  const [busy, setBusy] = useState(null)
  const [failed, setFailed] = useState(null)
  const [notice, setNotice] = useState(null)
  const [edits, setEdits] = useState(null)
  const [rating, setRating] = useState('4')

  async function act(name, run) {
    if (busy) return
    setBusy(name)
    setFailed(null)
    setNotice(null)
    try {
      const result = await run()
      setNotice(result?.message ?? null)
      await reload()
    } catch (reason) {
      setFailed(getErrorMessage(reason))
    } finally {
      setBusy(null)
    }
  }

  if (error) return <Switched error={error} />
  if (!data) return <Spinner label="Loading the scorecard" />
  const { card, bonus, review, trend } = data
  const draft = review?.ai_draft
  const published = review?.status === 'published'
  const form = edits ?? {
    strengths: (review?.edited?.strengths ?? draft?.strengths ?? []).join('\n'),
    concerns: (review?.edited?.concerns ?? draft?.concerns ?? []).join('\n'),
    suggestions: (review?.edited?.suggestions ?? draft?.suggestions ?? []).join('\n'),
    goals: review?.edited?.goals ?? '',
  }
  const set = (field) => (event) => setEdits({ ...form, [field]: event.target.value })
  const [bonusLabel, bonusVariant] = BONUS[bonus.label]

  return (
    <section className="page">
      <PageHeader eyebrow={<Link to={`/admin/performance?period=${period}`}>Performance</Link>} title={data.employee.name} subtitle={`${period} · ${card.score === null ? 'No score' : `${card.score} / 100`} · ${CONFIDENCE[card.confidence]}`} />
      {card.note && <Alert variant="info">{card.note}</Alert>}
      {failed && <Alert variant="error">{failed}</Alert>}
      {notice && <Alert variant="info">{notice}</Alert>}

      <Card title="The numbers" description="Each part is counted by rules from data already kept. Approved leave is never counted against anyone.">
        <ul aria-label="Scorecard parts">
          {card.parts.map((part) => (
            <li key={part.key}><strong>{part.label}:</strong> {part.score === null ? 'not scored (too little data)' : `${part.score} / 100`} <span className="ui-field-help">{part.detail}</span></li>
          ))}
        </ul>
        <p className="ui-field-help">Last months: {trend.map((t) => `${t.period} ${t.score ?? 'none'}`).join(', ')}</p>
      </Card>

      <Card title="Draft review" description={data.ai_available ? 'A draft about the numbers only, for you to read and change. No names or feedback text are sent to the AI.' : 'The AI draft is not switched on. You can write the review yourself below.'}>
        {data.ai_available && !published && (
          <Button type="button" variant="secondary" loading={busy === 'draft'} loadingText="Writing…" disabled={card.score === null} onClick={() => act('draft', () => authService.draftPerformanceReview(id, period))}>{draft ? 'Write the draft again' : 'Write a draft'}</Button>
        )}
        <Textarea id="perf-strengths" label="Strengths (one per line)" rows={3} value={form.strengths} onChange={set('strengths')} disabled={published} />
        <Textarea id="perf-concerns" label="Concerns (one per line)" rows={3} value={form.concerns} onChange={set('concerns')} disabled={published} />
        <Textarea id="perf-suggestions" label="Suggestions (one per line)" rows={3} value={form.suggestions} onChange={set('suggestions')} disabled={published} />
        <Textarea id="perf-goals" label="Goals for next month" rows={2} value={form.goals} onChange={set('goals')} disabled={published} />
        {draft?.questions?.length > 0 && <p className="ui-field-help">Questions for the conversation: {draft.questions.join(' ')}</p>}
        {!published && (
          <>
            <Button type="button" loading={busy === 'save'} loadingText="Saving…" onClick={() => act('save', () => authService.savePerformanceReview(id, period, { strengths: lines(form.strengths), concerns: lines(form.concerns), suggestions: lines(form.suggestions), goals: form.goals.trim() || null }).then(() => setEdits(null)))}>Save my review</Button>
            {review?.status === 'reviewed' && (
              <>
                <Select id="perf-rating" label="Overall rating (1 to 5)" value={rating} onChange={(event) => setRating(event.target.value)}>{[1, 2, 3, 4, 5].map((n) => <option key={n} value={n}>{n}</option>)}</Select>
                <Button type="button" variant="secondary" loading={busy === 'publish'} loadingText="Publishing…" onClick={() => act('publish', () => authService.publishPerformanceReview(id, period, Number(rating)))}>Publish to the employee</Button>
                <p className="ui-field-help">Publishing shares this as your feedback for {period}. The employee can read it and reply.</p>
              </>
            )}
          </>
        )}
        {published && <Alert variant="info">Published to the employee.</Alert>}
      </Card>

      <Card title="Bonus advice" description={`Advice from the written policy (${bonus.policy_version}), not from AI. You decide; nothing is paid from here.`}>
        <p><Badge variant={bonusVariant}>{bonusLabel}</Badge>{bonus.suggested_amount_minor !== null && <> Suggested: {money(bonus.suggested_amount_minor, bonus.currency)}</>}{bonus.tier && bonus.suggested_amount_minor === null && <> Tier: {bonus.tier} (no amount set in the policy)</>}</p>
        <ul aria-label="Reasons">{bonus.reasons.map((reason) => <li key={reason}>{reason}</li>)}</ul>
        {bonus.decision === 'pending' ? (
          <div className="ui-form-actions">
            <Button type="button" loading={busy === 'approve'} onClick={() => act('approve', () => authService.decideBonus(id, period, 'approved'))}>Approve</Button>
            <Button type="button" variant="secondary" loading={busy === 'decline'} onClick={() => act('decline', () => authService.decideBonus(id, period, 'declined'))}>Decline</Button>
          </div>
        ) : <p role="status">You {bonus.decision} this{bonus.note ? `: ${bonus.note}` : ''}.</p>}
      </Card>
    </section>
  )
}
