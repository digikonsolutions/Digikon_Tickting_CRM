import { Button } from '../../components/ui'

const EXAMPLES = {
  ticket: 'For example: booking reminders stopped on the dentist site, about 2 hours, high priority.',
  project: 'For example: an email campaign to follow up new leads, with Demo.',
  support: 'For example: our forms stopped sending since this morning and customers are affected.',
  request: 'For example: we need an automation specialist 20 hours a week for 8 weeks.',
}

/** Smart fill's one question: say it all in one go, or be asked step by step instead (which uses no AI). */
export function DescribeCard({ action, onSteps, onCancel }) {
  return (
    <section className="as-slip" aria-label={action.title}>
      <header className="as-slip-head">
        <h3>{action.title}</h3>
        <span>Smart fill</span>
      </header>
      <div className="as-slip-body">
        <p className="as-slip-question">Tell me what you need, in your own words.</p>
        <p className="as-slip-note">{EXAMPLES[action.key]}</p>
        <div className="as-slip-actions">
          <Button type="button" size="sm" variant="secondary" onClick={onSteps}>Ask me step by step</Button>
          <Button type="button" size="sm" variant="ghost" onClick={onCancel}>Cancel</Button>
        </div>
      </div>
    </section>
  )
}
