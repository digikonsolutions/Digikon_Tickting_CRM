import { useAuth } from '../../auth/useAuth'
import { ROLES } from '../../auth/roles'
import { ClientDesk } from './ClientDesk'
import { OwnerDesk } from './OwnerDesk'
import './awayDesk.css'

/** /agency/messages: the away desk for an owner, and the conversation with the agency for a client. */
export function AgencyMessagesPage() {
  const { user } = useAuth()
  return user.role === ROLES.AGENCY_OWNER ? <OwnerDesk /> : <ClientDesk />
}
