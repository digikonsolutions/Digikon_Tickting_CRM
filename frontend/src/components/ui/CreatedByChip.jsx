const LABELS = { agency_owner: 'owner', agency_client: 'client' }

// Owners and clients share an agency's projects and tickets; this marks who created one ("Created by owner").
// Renders nothing for anyone else (an admin, a support ticket) or when the creator is unknown.
export function CreatedByChip({ role, name, className = '' }) {
  const label = LABELS[role]
  if (!label) return null
  return (
    <span className={`ui-created-by is-${label} ${className}`.trim()} title={name ? `Created by ${name}` : undefined}>
      Created by {label}
    </span>
  )
}
