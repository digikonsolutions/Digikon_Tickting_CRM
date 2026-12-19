import { isAgencyRole } from '../../auth/roles'
import { Badge } from './Badge'
import { Icon } from './Icon'
import './statusStepper.css'

const STEPS = [
  { key: 'todo', label: 'To do', caption: 'Queued' },
  { key: 'in_progress', label: 'In progress', caption: 'Active work' },
  { key: 'in_review', label: 'In review', caption: 'Verification' },
  { key: 'done', label: 'Done', caption: 'Delivered' },
]

function sideStateMeta(status, role) {
  const isAgency = isAgencyRole(role)
  switch (status) {
    case 'blocked':
      return {
        label: 'Blocked',
        variant: 'danger',
        parentStep: 'in_progress',
        description: 'Work is paused until the blocker is resolved.',
      }
    case 'waiting_on_client':
      return {
        label: isAgency ? 'Waiting on you' : 'Waiting on client',
        variant: 'warning',
        parentStep: 'in_progress',
        description: isAgency ? 'Waiting for your reply to continue work.' : 'Awaiting client response or clarification.',
      }
    case 'changes_requested':
      return {
        label: 'Changes requested',
        variant: 'orange',
        parentStep: 'in_review',
        description: isAgency ? 'Revisions requested before final approval.' : 'Client requested revisions before approval.',
      }
    default:
      return null
  }
}

export function StatusStepper({ status, role = null, className = '' }) {
  // Our own check sits on the review step.
  const raw = String(status ?? 'todo').toLowerCase()
  const currentStatus = raw === 'in_internal_review' ? 'in_review' : raw
  const sideState = sideStateMeta(currentStatus, role)

  const matchedIndex = sideState
    ? STEPS.findIndex((step) => step.key === sideState.parentStep)
    : STEPS.findIndex((step) => step.key === currentStatus)
  const activeIndex = matchedIndex >= 0 ? matchedIndex : 0
  const currentStep = STEPS[activeIndex]
  const progressPercent = currentStatus === 'done'
    ? 100
    : Math.round(((activeIndex + (sideState ? 0.5 : 0.35)) / STEPS.length) * 100)

  return (
    <div className={`ui-status-stepper ${className}`.trim()} role="group" aria-label="Ticket progress">
      <div className="ui-status-stepper-head">
        <div className="ui-status-stepper-title">
          <span className="ui-status-stepper-eyebrow">Workflow</span>
          <strong className="ui-status-stepper-current">
            {sideState ? `${currentStep.label} · ${sideState.label}` : currentStep.label}
          </strong>
        </div>
        <span className="ui-status-stepper-stage">
          Stage {activeIndex + 1} of {STEPS.length}
        </span>
      </div>

      <div className="ui-status-stepper-rail" aria-hidden="true">
        <span style={{ width: `${progressPercent}%` }} />
      </div>

      <ol className="ui-status-stepper-steps">
        {STEPS.map((step, index) => {
          const isDone = activeIndex > index || currentStatus === 'done'
          const isCurrent = activeIndex === index && !sideState
          const isParentOfSide = sideState && activeIndex === index

          let stateClass = 'is-upcoming'
          if (isDone && !isParentOfSide) stateClass = 'is-done'
          else if (isCurrent) stateClass = 'is-current'
          else if (isParentOfSide) stateClass = `is-paused is-side-${sideState.variant}`

          return (
            <li key={step.key} className={`ui-status-step ${stateClass}`} aria-current={isCurrent ? 'step' : undefined}>
              <span className="ui-status-step-indicator" aria-hidden="true">
                {isDone && !isParentOfSide
                  ? <Icon name="check" size={12} />
                  : <span className="ui-status-step-dot" />}
              </span>
              <span className="ui-status-step-body">
                <span className="ui-status-step-label">{step.label}</span>
                <span className="ui-status-step-caption">{step.caption}</span>
              </span>
            </li>
          )
        })}
      </ol>

      {sideState && (
        <div className={`ui-status-stepper-side is-${sideState.variant}`} role="status">
          <div className="ui-status-stepper-side-branch">
            <Badge status={currentStatus} variant={sideState.variant}>
              {sideState.label}
            </Badge>
            <span className="ui-status-stepper-side-desc">{sideState.description}</span>
          </div>
        </div>
      )}
    </div>
  )
}
