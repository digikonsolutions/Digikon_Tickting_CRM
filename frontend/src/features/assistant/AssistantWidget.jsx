import { useCallback, useEffect, useId, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { useBranding } from '../../branding/useBranding'
import { Icon, Spinner } from '../../components/ui'
import { AnswerBlocks } from './AnswerBlocks'
import { AssistantHome } from './AssistantHome'
import { ChatReply } from './ChatReply'
import { DescribeCard } from './DescribeCard'
import { FlowCard } from './FlowCard'
import { TurnFeedback } from './TurnFeedback'
import { useFlow } from './useFlow'

const calm = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

// The latest lines of the conversation, in the shape the server takes them.
function historyOf(thread) {
  return thread.filter((entry) => entry.status === 'done').flatMap((entry) => {
    if (entry.created) return [{ role: 'assistant', text: entry.created.text }]
    const said = entry.typed ? entry.result.reply ?? entry.result.answer?.title : entry.answer?.title
    return [{ role: 'user', text: entry.question }, ...(said ? [{ role: 'assistant', text: said }] : [])]
  }).slice(-8)
}

/**
 * The assistant shown on every page for every role. Preset questions are answered from live data. Agency owners and
 * clients may also type, and be taken through creating a ticket, a project, a support ticket or a request: the same
 * requests the screens send, only after the person presses the button.
 *
 * Without the AI conversation, rules do all of it and only the "Ask Claude" button sends typed words outside. With it
 * (the server says so), typed words are answered by the model, which can look things up and fill a form in from one
 * sentence ("smart fill"). Pressed buttons and picked options stay free either way.
 */
export function AssistantWidget() {
  const { displayName } = useBranding()
  const [open, setOpen] = useState(false)
  const [catalog, setCatalog] = useState({ state: 'idle', categories: [], bot: null, error: null })
  const [thread, setThread] = useState([])
  const [busy, setBusy] = useState(false)
  const [draft, setDraft] = useState('')
  const [ai, setAi] = useState(null)
  // The form chosen for smart fill, while its one sentence is awaited.
  const [describing, setDescribing] = useState(null)
  // Goes up on "start over", so a reply to the old conversation is dropped.
  const conversation = useRef(0)
  const launcherRef = useRef(null)
  const panelRef = useRef(null)
  const inputRef = useRef(null)
  const lastRef = useRef(null)
  const flowRef = useRef(null)
  const panelId = useId()
  const inputId = useId()
  const name = displayName || 'Digikon Solutions'

  const engine = useFlow((result) => setThread((t) => [...t, { id: `done-${Date.now()}`, question: result.title, status: 'done', created: result }]))
  const { flow, current } = engine
  const typing = flow?.status === 'open' || flow?.status === 'checking'
  const talking = Boolean(ai?.talk)

  const loadQuestions = useCallback(async () => {
    setCatalog((c) => ({ ...c, state: 'loading', error: null }))
    try {
      const data = await authService.getAssistantQuestions()
      setCatalog({ state: 'ready', categories: data.categories ?? [], chat: Boolean(data.chat), bot: data.bot ?? null, error: null })
      if (data.chat) {
        // Whether AI help is on, and how much is left. Without it, typing still works.
        try {
          setAi(await authService.getAssistantAiStatus())
        } catch {
          setAi(null)
        }
      }
    } catch (error) {
      setCatalog({ state: 'error', categories: [], bot: null, error })
    }
  }, [])

  function toggle() {
    const next = !open
    setOpen(next)
    if (next && catalog.state === 'idle') void loadQuestions()
  }

  const close = useCallback(() => {
    setOpen(false)
    launcherRef.current?.focus()
  }, [])

  useEffect(() => {
    if (!open) return undefined
    panelRef.current?.focus()
    const onKey = (event) => { if (event.key === 'Escape') close() }
    document.addEventListener('keydown', onKey)
    return () => document.removeEventListener('keydown', onKey)
  }, [open, close])

  // A new answer is read from its top; a flow is followed to its newest question.
  useEffect(() => {
    lastRef.current?.scrollIntoView?.({ block: 'start', behavior: calm() ? 'auto' : 'smooth' })
  }, [thread])
  useEffect(() => {
    const slip = flowRef.current
    // A slip taller than the panel is read from its top, where the answers already filled in are.
    const tall = slip && slip.offsetHeight > (slip.parentElement?.clientHeight ?? Infinity)
    slip?.scrollIntoView?.({ block: tall ? 'start' : 'end', behavior: calm() ? 'auto' : 'smooth' })
  }, [flow?.status, flow?.values, current?.id, flow?.problem, flow?.failed, describing])

  async function ask(question, params, paramLabel) {
    const id = `${question.key}-${Date.now()}`
    setThread((t) => [...t, { id, question: paramLabel ? `${question.label} (${paramLabel})` : question.label, status: 'loading', question_key: question.key, params }])
    setBusy(true)
    try {
      const answer = await authService.askAssistant(question.key, params)
      setThread((t) => t.map((entry) => (entry.id === id ? { ...entry, status: 'done', answer } : entry)))
    } catch (error) {
      setThread((t) => t.map((entry) => (entry.id === id ? { ...entry, status: 'error', error } : entry)))
    } finally {
      setBusy(false)
    }
  }

  // Open a form with what is already known, or add to the one on screen.
  function openFlow({ key, prefill = {} }) {
    setDescribing(null)
    engine.fill(key, prefill)
    inputRef.current?.focus()
  }

  // Something chosen to create. With the AI conversation, one sentence is asked for first.
  function choose(action) {
    if (!talking) {
      void engine.start(action.key, action.prefill)
      setDescribing(null)
    } else {
      engine.cancel()
      setDescribing(action)
    }
    inputRef.current?.focus()
  }

  // A typed message. With useAi it replaces the entry that was not understood; "about" is the form it speaks of.
  async function send(message, { useAi = false, replace = null, about = null } = {}) {
    const id = replace ?? `typed-${Date.now()}`
    const loading = { id, question: message, status: 'loading', typed: true, useAi, about }
    const history = historyOf(thread)
    const asked = conversation.current
    setThread((t) => (replace ? t.map((entry) => (entry.id === replace ? loading : entry)) : [...t, loading]))
    setBusy(true)
    try {
      let result
      if (useAi) result = await authService.askAssistantAi(message)
      else if (talking) result = await authService.talkToAssistant({ message, history, ...(about ? { draft: about } : {}) })
      else result = await authService.sendAssistantMessage(message)
      if (result.usage) setAi((now) => ({ ...now, usage: result.usage }))
      if (asked !== conversation.current) return
      setThread((t) => t.map((entry) => (entry.id === id ? { ...loading, status: 'done', result: { ...result, fromAi: useAi } } : entry)))
      // Something to create, with nothing else to read first: begin at once.
      if (result.flow && !result.answer) openFlow(result.flow)
      // Smart fill could not start the form that was asked for: ask step by step.
      else if (about && !engine.flow && !result.flow && result.notice) openFlow({ key: about.form })
    } catch (error) {
      setThread((t) => t.map((entry) => (entry.id === id ? { ...loading, status: 'error', error } : entry)))
    } finally {
      setBusy(false)
    }
  }

  async function submit(event) {
    event.preventDefault()
    const message = draft.trim()
    if (!message || busy) return
    if ((describing || (typing && current)) && message.toLowerCase() === 'cancel') {
      setDescribing(null)
      engine.cancel()
      setDraft('')
      return
    }
    if (describing) {
      setDraft('')
      const about = { form: describing.key, filled: {} }
      setDescribing(null)
      void send(message, { about })
      return
    }
    // While a question is open, what is typed answers it. With the AI conversation, words that are not an answer (a
    // change, or a question) go to it instead, along with the form.
    if (typing && current && (!talking || engine.fits(message))) {
      if (await engine.answer(message)) setDraft('')
      return
    }
    setDraft('')
    // Typing something new leaves a finished slip unsent but still there.
    void send(message, { about: talking ? engine.draft() : null })
  }

  function retry(entry) {
    setThread((t) => t.filter((e) => e.id !== entry.id))
    if (entry.typed) void send(entry.question, { useAi: entry.useAi, about: entry.about })
    else void ask({ key: entry.question_key, label: entry.question }, entry.params)
  }

  function startOver() {
    conversation.current += 1
    engine.cancel()
    setDescribing(null)
    setThread([])
    setDraft('')
  }

  // On phones the panel covers the page, so following a link closes it.
  const onNavigate = () => { if (window.matchMedia?.('(max-width: 760px)').matches) setOpen(false) }
  const lastStatus = thread.at(-1)?.status
  const { bot } = catalog
  const started = thread.length > 0 || Boolean(flow) || Boolean(describing)
  const supportNote = bot && ['support', 'request'].includes(flow?.key) && !bot.support.open ? bot.support.note : null
  const answering = typing && current
  const inputLabel = describing ? 'Describe what you need' : answering ? 'Your answer' : 'Type your question'
  const placeholder = describing ? 'Say it in your own words' : answering ? 'Type your answer' : talking ? 'Ask anything' :'Ask, or say what to do'
  const long = describing || (answering && current.type === 'long')

  return (
    <>
      <button
        ref={launcherRef}
        type="button"
        className={`as-launcher${open ? ' is-open' : ''}`}
        aria-label={open ? 'Close assistant' : 'Ask the assistant'}
        aria-expanded={open}
        aria-controls={panelId}
        onClick={toggle}
      >
        <Icon name={open ? 'close' : 'chat'} size={20} />
        <span className="as-launcher-label">{open ? 'Close' : 'Ask'}</span>
      </button>

      <section
        ref={panelRef}
        id={panelId}
        className={`as-panel${catalog.chat ? ' is-chat' : ''}`}
        role="dialog"
        aria-modal="false"
        aria-labelledby={`${panelId}-title`}
        tabIndex={-1}
        hidden={!open}
      >
        <header className="as-header">
          <span className="as-mark" aria-hidden="true"><Icon name="chat" size={20} /></span>
          <div className="as-header-text">
            <h2 id={`${panelId}-title`}>{bot?.name ?? `Ask ${name}`}</h2>
            {bot
              ? <p className="as-status"><span className="as-dot" aria-hidden="true" />Always on. {bot.support.open ? 'Support is working now.' : 'Support is away.'}</p>
              : <p>Answers come straight from your live workspace data.</p>}
          </div>
          {started && <button type="button" className="as-icon-btn" aria-label="Start over" title="Start over" onClick={startOver}><Icon name="restart" size={18} /></button>}
          <button type="button" className="as-icon-btn" aria-label="Close assistant" onClick={close}><Icon name="close" size={18} /></button>
        </header>

        <div className="as-body">
          {bot && !bot.support.open && !started && <p className="as-away">{bot.support.note}</p>}
          {thread.length > 0 && (
            <ol className="as-thread" aria-label="Conversation">
              {thread.map((entry, index) => (
                <li key={entry.id} className="as-turn" ref={index === thread.length - 1 ? lastRef : undefined}>
                  {!entry.created && <p className="as-question"><span className="sr-only">You asked: </span>{entry.question}</p>}
                  <div className={`as-answer${entry.created ? ' is-created' : ''}`}>
                    {entry.status === 'loading' && <p className="as-muted as-loading"><Spinner size="sm" label="" /> Looking that up…</p>}
                    {entry.status === 'error' && (
                      <p className="as-error" role="alert">
                        {entry.error?.message ?? 'Something went wrong.'}{' '}
                        <button type="button" className="inline-link" onClick={() => retry(entry)}>Try again</button>
                      </p>
                    )}
                    {entry.created && (
                      <>
                        <p className="as-created"><Icon name="check" size={18} /> {entry.created.text}</p>
                        {entry.created.href && <Link className="inline-link" to={entry.created.href} onClick={onNavigate}>{entry.created.link}</Link>}
                      </>
                    )}
                    {entry.status === 'done' && entry.answer && (
                      <>
                        <h3 className="as-answer-title">{entry.answer.title}</h3>
                        <AnswerBlocks answer={entry.answer} onNavigate={onNavigate} />
                      </>
                    )}
                    {entry.status === 'done' && entry.typed && (
                      <ChatReply
                        result={entry.result}
                        ai={ai}
                        disabled={busy}
                        onNavigate={onNavigate}
                        onStart={choose}
                        onPick={(suggestion) => ask(suggestion, {})}
                        onAskAi={() => send(entry.question, { useAi: true, replace: entry.id })}
                      />
                    )}
                    {entry.status === 'done' && entry.typed && <TurnFeedback key={entry.result?.turn} turn={entry.result?.turn} />}
                  </div>
                </li>
              ))}
            </ol>
          )}

          {describing && <div ref={flowRef}><DescribeCard action={describing} onSteps={() => openFlow({ key: describing.key })} onCancel={() => setDescribing(null)} /></div>}
          {flow && <div ref={flowRef}><FlowCard engine={engine} note={supportNote} onNavigate={onNavigate} /></div>}
          {!flow && !describing && <AssistantHome catalog={catalog} started={thread.length > 0} onAsk={ask} onStart={choose} onNavigate={onNavigate} onRetry={loadQuestions} disabled={busy} />}
        </div>

        {catalog.chat && (
          <div className="as-composer">
            {bot && thread.length > 0 && !flow && !describing && (
              <div className="as-quick" role="group" aria-label="Create">
                {bot.actions.map((action) => <button key={action.key} type="button" className="as-chip" disabled={busy} onClick={() => choose(action)}>{action.title}</button>)}
              </div>
            )}
            <form className="as-input" onSubmit={submit}>
              <label htmlFor={inputId} className="sr-only">{inputLabel}</label>
              <textarea
                ref={inputRef}
                id={inputId}
                className="ui-input"
                rows={long ? 3 : 1}
                maxLength={talking ? Math.max(1000, answering ? current.max ?? 0 : 0) : answering ? current.max ?? 300 : 300}
                inputMode={answering && current.type === 'number' && !talking ? 'decimal' : undefined}
                placeholder={placeholder}
                value={draft}
                onChange={(event) => setDraft(event.target.value)}
                onKeyDown={(event) => {
                  if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) void submit(event)
                }}
              />
              <button type="submit" className="ui-button ui-button-primary" disabled={busy || !draft.trim()}>Send</button>
            </form>
            {talking && (
              <p className="as-privacy">
                {ai.test_mode ? 'AI chat in test mode: nothing is sent out.' : 'AI chat: what you write, and details looked up for it, go to Anthropic. Never type passwords.'}
                {ai.usage && ` ${ai.usage.left} AI replies left today.`}
              </p>
            )}
          </div>
        )}
        <p className="sr-only" aria-live="polite">{answering ? current.question : lastStatus === 'loading' ? 'Looking that up.' : lastStatus === 'done' ? 'Answer ready.' : ''}</p>
      </section>
    </>
  )
}
