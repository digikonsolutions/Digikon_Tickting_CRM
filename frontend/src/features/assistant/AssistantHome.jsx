import { useId, useState } from 'react'
import { Link, useLocation } from 'react-router-dom'
import { Icon, Spinner } from '../../components/ui'
import { pageQuestions } from './pageQuestions'

const ICONS = { ticket: 'ticket', project: 'briefcase', support: 'alert', request: 'users' }

function QuestionButton({ question, onAsk, disabled }) {
  const [value, setValue] = useState('')
  const [open, setOpen] = useState(false)
  const selectId = useId()
  const param = question.params?.[0]

  if (!param) {
    return (
      <button type="button" className="as-chip" disabled={disabled} onClick={() => onAsk(question, {})} title={question.description}>
        {question.label}
      </button>
    )
  }

  return (
    <div className={`as-chip-group${open ? ' is-open' : ''}`}>
      <button type="button" className="as-chip" disabled={disabled} aria-expanded={open} onClick={() => setOpen((o) => !o)} title={question.description}>
        {question.label}
      </button>
      {open && (
        <form
          className="as-param-form"
          onSubmit={(event) => {
            event.preventDefault()
            onAsk(question, value ? { [param.name]: value } : {}, param.options?.find((o) => String(o.value) === value)?.label)
            setOpen(false)
          }}
        >
          <label htmlFor={selectId} className="as-param-label">{param.label}</label>
          <select id={selectId} className="ui-input ui-select as-param-select" value={value} onChange={(event) => setValue(event.target.value)} required={param.required}>
            <option value="">{param.placeholder ?? `Any ${param.label.toLowerCase()}`}</option>
            {(param.options ?? []).map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
          </select>
          <button type="submit" className="ui-button ui-button-primary ui-button-sm" disabled={disabled}>Ask</button>
        </form>
      )}
    </div>
  )
}

// Three questions that suit the page the person is on, so the panel starts with something useful instead of a blank box.
function ThisPage({ categories, onAsk, disabled }) {
  const { pathname } = useLocation()
  const questions = pageQuestions(pathname, categories)
  if (questions.length === 0) return null

  return (
    <div className="as-category as-this-page">
      <h4>Ask about this page</h4>
      <div className="as-chips">
        {questions.map((question) => <QuestionButton key={question.key} question={question} onAsk={onAsk} disabled={disabled} />)}
      </div>
    </div>
  )
}

function Questions({ categories, onAsk, disabled }) {
  return categories.map((category) => (
    <div key={category.name} className="as-category">
      <h4>{category.name}</h4>
      <div className="as-chips">
        {category.questions.map((question) => <QuestionButton key={question.key} question={question} onAsk={onAsk} disabled={disabled} />)}
      </div>
    </div>
  ))
}

/**
 * Where a conversation starts. Agency owners and clients see what can be created and the questions behind a toggle;
 * everyone else sees their questions.
 */
export function AssistantHome({ catalog, started, onAsk, onStart, onNavigate, onRetry, disabled }) {
  const { bot, categories } = catalog

  if (catalog.state === 'loading' || catalog.state === 'idle') return <p className="as-muted as-loading"><Spinner size="sm" label="" /> Loading questions…</p>
  if (catalog.state === 'error') {
    return (
      <p className="as-error" role="alert">
        Could not load questions. <button type="button" className="inline-link" onClick={onRetry}>Try again</button>
      </p>
    )
  }

  if (!bot) {
    return (
      <div className="as-suggestions">
        <h3 className="as-suggestions-title">{started ? 'Ask something else' : 'What would you like to know?'}</h3>
        {!started && <ThisPage categories={categories} onAsk={onAsk} disabled={disabled} />}
        <Questions categories={categories} onAsk={onAsk} disabled={disabled} />
      </div>
    )
  }

  return (
    <div className="as-home">
      {!started && <ThisPage categories={categories} onAsk={onAsk} disabled={disabled} />}
      {!started && (
        <>
          <h3 className="as-suggestions-title">What can I do for you?</h3>
          <ul className="as-actions">
            {bot.actions.map((action) => (
              <li key={action.key}>
                <button type="button" className="as-action" disabled={disabled} onClick={() => onStart(action)}>
                  <Icon name={ICONS[action.key] ?? 'chat'} size={20} />
                  <span><strong>{action.title}</strong><small>{action.hint}</small></span>
                </button>
              </li>
            ))}
            {bot.agency && (
              <li>
                <Link className="as-action" to="/agency/messages" onClick={onNavigate}>
                  <Icon name="inbox" size={20} />
                  <span><strong>Message {bot.agency.name}</strong><small>{bot.agency.away ? 'Away now. Your message is saved.' : 'They reply in Messages.'}</small></span>
                </Link>
              </li>
            )}
          </ul>
        </>
      )}
      <details className="as-more">
        <summary>{started ? 'More questions' : 'Questions about your work'}</summary>
        <Questions categories={categories} onAsk={onAsk} disabled={disabled} />
      </details>
      {!started && (
        <details className="as-more">
          <summary>What I do not do</summary>
          <ul className="as-cannot">{bot.cannot.map((line) => <li key={line}>{line}</li>)}</ul>
        </details>
      )}
    </div>
  )
}
