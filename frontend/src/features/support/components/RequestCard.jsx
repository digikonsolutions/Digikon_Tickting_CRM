import { Card, PlainText, StructuredText } from '../../../components/ui'

// What was asked for, in reading order: the description, the expected result, then the answers to the type's questions
// under the same questions the form showed. Agency and staff read the same card.
export function RequestCard({ ticket }) {
  const answers = ticket.answers ?? []
  return (
    <Card title="Request">
      <div className="sup-request">
        <section>
          <h3>Description</h3>
          <StructuredText text={ticket.description} />
        </section>
        {ticket.expected_result && (
          <section>
            <h3>Expected result</h3>
            <StructuredText text={ticket.expected_result} />
          </section>
        )}
        {answers.length > 0 && (
          <dl className="sup-answers">
            {answers.map((answer) => <div key={answer.label}><dt>{answer.label}</dt><dd><PlainText text={answer.value} /></dd></div>)}
          </dl>
        )}
      </div>
    </Card>
  )
}
