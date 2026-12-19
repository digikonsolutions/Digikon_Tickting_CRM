import { useEffect, useId, useRef, useState } from 'react'
import { getErrorMessage } from '../../auth/authService'
import { Alert, Button } from '../../components/ui'
import { AnswerBlocks } from '../assistant/AnswerBlocks'
import '../assistant/assistant.css'
import './awayDesk.css'
import { appLocale } from '../../lib/locale'

const when = (iso) => new Date(iso).toLocaleString(appLocale(), { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })

function Message({ message, mine }) {
  return (
    <li className={`desk-message${mine ? ' is-mine' : ''} from-${message.from}`}>
      <p className="desk-meta">{mine ? 'You' : message.name ?? 'Former user'} · {when(message.at)}</p>
      <div className="desk-bubble">
        <p>{message.text}</p>
        {message.answer && <AnswerBlocks answer={message.answer} />}
      </div>
    </li>
  )
}

/**
 * One away desk conversation and its message box (left out without "onSend"). "me" is the sender shown on the right:
 * client or owner. Suggested questions are offered to a client under the assistant's latest message only.
 */
export function DeskConversation({ messages, me, onSend, label, placeholder, emptyText, suggestions, suggestReply }) {
  const [draft, setDraft] = useState('')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState(null)
  const [suggesting, setSuggesting] = useState(false)
  const [note, setNote] = useState(null)
  const inputId = useId()
  const listRef = useRef(null)
  const lastId = messages.at(-1)?.id

  useEffect(() => {
    // Only the conversation scrolls, never the page.
    if (listRef.current) listRef.current.scrollTop = listRef.current.scrollHeight
  }, [lastId])

  async function send(text) {
    if (!text || busy) return
    setBusy(true)
    setError(null)
    try {
      await onSend(text)
      setDraft('')
    } catch (reason) {
      setError(getErrorMessage(reason))
    } finally {
      setBusy(false)
    }
  }

  // "Suggest a reply" (owner only, where the server offers it): the draft lands in the message box to read and change.
  async function suggest() {
    if (suggesting) return
    setSuggesting(true)
    setError(null)
    setNote(null)
    try {
      const result = await suggestReply()
      if (result.reply) {
        setDraft(result.reply)
        setNote('Suggested reply added below. Read it and change it before you send.')
      } else {
        setNote(result.message ?? 'No reply could be suggested.')
      }
    } catch (reason) {
      setError(getErrorMessage(reason))
    } finally {
      setSuggesting(false)
    }
  }

  const last = messages.at(-1)
  const offered = me !== 'client' || !onSend ? [] :last?.from === 'bot' && last.suggestions.length ? last.suggestions : messages.length ? [] : suggestions ?? []

  return (
    <div className="desk-conversation">
      <ol className="desk-messages" ref={listRef} aria-label="Messages" aria-live="polite" tabIndex={0}>
        {messages.length === 0 && <li className="desk-empty">{emptyText}</li>}
        {messages.map((message) => <Message key={message.id} message={message} mine={message.from === me} />)}
      </ol>
      {offered.length > 0 && (
        <div className="desk-suggestions">
          {offered.map((s) => <button key={s.key} type="button" className="as-chip" disabled={busy} onClick={() => send(s.label)}>{s.label}</button>)}
        </div>
      )}
      {error && <Alert variant="error">{error}</Alert>}
      {suggestReply && (
        <div className="desk-suggest">
          <Button type="button" size="sm" variant="secondary" loading={suggesting} loadingText="Writing…" onClick={suggest}>Suggest a reply</Button>
          <span className="desk-note" aria-live="polite">{note}</span>
        </div>
      )}
      {onSend && <form className="desk-form" onSubmit={(event) => { event.preventDefault(); void send(draft.trim()) }}>
        <label htmlFor={inputId} className="sr-only">{label}</label>
        <textarea
          id={inputId}
          className="ui-input ui-textarea"
          rows={2}
          maxLength={1000}
          placeholder={placeholder}
          value={draft}
          onChange={(event) => setDraft(event.target.value)}
          onKeyDown={(event) => {
            if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
              event.preventDefault()
              void send(draft.trim())
            }
          }}
        />
        <Button type="submit" disabled={busy || !draft.trim()}>Send</Button>
      </form>}
    </div>
  )
}
