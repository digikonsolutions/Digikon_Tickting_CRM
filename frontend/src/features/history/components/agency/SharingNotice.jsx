import { Alert } from '../../../../components/ui'

// Says plainly who has not yet agreed to share, so an empty screen is never mistaken for an idle employee.
export function SharingNotice({ employees }) {
  const waiting = employees.filter((person) => !person.shared_since).map((person) => person.name)
  if (waiting.length === 0) return null
  const names = waiting.length > 3 ? `${waiting.slice(0, 3).join(', ')} and ${waiting.length - 3} more` : waiting.join(', ')
  return (
    <Alert variant="info" title={`Waiting for ${waiting.length === 1 ? 'one employee' : `${waiting.length} employees`} to accept the updated work notice`}>
      {names}: browsing history and snapshots appear from the moment they accept it at their next sign-in. Nothing recorded earlier is shown.
    </Alert>
  )
}
