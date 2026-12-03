import { AnswerBlocks } from './AnswerBlocks'

function AskClaude({ ai, onAskAi, disabled }) {
  const { usage, test_mode: testMode } = ai
  if (usage && usage.left <= 0) {
    return <p className="as-muted">{usage.paused ? 'AI help is paused.' : 'No AI uses are left today.'}</p>
  }
  return (
    <div className="as-ai">
      <button type="button" className="ui-button ui-button-secondary ui-button-sm" disabled={disabled} onClick={onAskAi}>
        Ask Claude to understand this
      </button>
      <p className="as-muted">
        {testMode ? 'Test mode: nothing is sent and no money is spent.' : 'Sends only your typed question to Anthropic.'}
        {usage && ` Uses 1 AI use; ${usage.left} left today.`}
      </p>
    </div>
  )
}

/**
 * What came back for a typed message: an answer, or some words with questions to pick from. The AI button appears only
 * when the message was not understood, AI help is on for this agency and it has not been tried already. A how-to answer
 * may offer to start the flow it explains.
 */
export function ChatReply({ result, ai, onPick, onAskAi, onStart, onNavigate, disabled }) {
  const { answer, answers = [], reply, flow, notice, suggestions = [] } = result

  return (
    <>
      {notice && <p className="as-muted">{notice} Answered without AI.</p>}
      {/* A conversation reply comes first, with what was looked up under it. */}
      {answers.length > 0 && reply && <p className="as-text">{reply}</p>}
      {answers.map((found, index) => (
        <div key={`${found.question_key}-${index}`} className="as-found">
          <h3 className="as-answer-title">{found.title}</h3>
          <AnswerBlocks answer={found} onNavigate={onNavigate} />
        </div>
      ))}
      {answer && (
        <>
          <h3 className="as-answer-title">{answer.title}</h3>
          <AnswerBlocks answer={answer} onNavigate={onNavigate} />
        </>
      )}
      {answers.length === 0 && reply && <p className="as-text">{reply}</p>}
      {answer && flow && (
        <div className="as-offer"><button type="button" className="ui-button ui-button-primary ui-button-sm" disabled={disabled} onClick={() => onStart(flow)}>{flow.title}</button></div>
      )}
      {suggestions.length > 0 && (
        <div className="as-chips">
          {suggestions.map((s) => (
            <button key={s.key} type="button" className="as-chip" disabled={disabled} onClick={() => onPick({ ...s })}>{s.label}</button>
          ))}
        </div>
      )}
      {!result.understood && !result.fromAi && !notice && ai?.available && <AskClaude ai={ai} onAskAi={onAskAi} disabled={disabled} />}
    </>
  )
}
