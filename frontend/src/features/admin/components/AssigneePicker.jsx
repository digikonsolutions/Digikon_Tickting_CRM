import { useCallback, useEffect, useState } from 'react'
import { authService } from '../../../auth/authService'
import { useAsync } from '../../../hooks/useAsync'
import { Avatar, Button, EmptyState, Icon, Modal, Pagination, Skeleton } from '../../../components/ui'

// Everyone who has open tickets in view, busiest first. Searchable and paged (20 at a time), so it works the
// same for 5 people or 5,000. Picking a person filters the ticket list to them.
export function AssigneePicker({ filters, selectedId, onPick, onClose }) {
  const [nameInput, setNameInput] = useState('')
  const [name, setName] = useState('')
  const [page, setPage] = useState(1)

  // Wait a moment after typing before searching.
  useEffect(() => {
    const timer = window.setTimeout(() => { setName(nameInput.trim()); setPage(1) }, 300)
    return () => window.clearTimeout(timer)
  }, [nameInput])

  const load = useCallback(() => authService.listAdminTicketAssignees(filters, { name, page }), [filters, name, page])
  const { data, error, isLoading } = useAsync(load)
  const people = data?.people ?? []
  const pagination = data?.pagination ?? { current_page: page, last_page: 1, total: 0 }

  return (
    <Modal open onClose={onClose} title="Assigned to">
      <div className="atk-picker">
        <label className="atk-search">
          <Icon name="search" size={15} />
          <input type="search" aria-label="Search people" placeholder="Search by name" value={nameInput} onChange={(event) => setNameInput(event.target.value)} autoFocus />
        </label>
        <p className="atk-muted" role="status">{data ? `${pagination.total} ${pagination.total === 1 ? 'person' : 'people'} with open tickets` : 'Loading…'}</p>
        {error && <p className="atk-muted" role="alert">{error.message}</p>}
        {isLoading && !data && <div className="atk-loading"><Skeleton variant="row" /><Skeleton variant="row" /></div>}
        {data && people.length === 0 && <EmptyState title="No one found">Try another name.</EmptyState>}
        {people.length > 0 && (
          <ul className="atk-picker-list">
            {people.map((row) => {
              const active = row.user && String(row.user.id) === String(selectedId)
              return (
                <li key={row.user?.id ?? 'none'}>
                  <button type="button" className={`atk-picker-row${active ? ' is-active' : ''}`} disabled={!row.user} onClick={() => onPick(row.user)}>
                    {row.user ? <Avatar name={row.user.name} size="sm" /> : <span className="atk-picker-none" aria-hidden="true">?</span>}
                    <span className="atk-picker-name">{row.user?.name ?? 'Unassigned'}</span>
                    <span className="atk-picker-counts">
                      <strong>{row.open}</strong> open
                      {row.overdue > 0 && <span className="atk-late"> · {row.overdue} late</span>}
                    </span>
                  </button>
                </li>
              )
            })}
          </ul>
        )}
        {pagination.last_page > 1 && (
          <Pagination page={pagination.current_page} lastPage={pagination.last_page} loading={isLoading} onPrevious={() => setPage((value) => value - 1)} onNext={() => setPage((value) => value + 1)} />
        )}
        {selectedId && <Button type="button" variant="ghost" size="sm" onClick={() => onPick(null)}>Show everyone</Button>}
      </div>
    </Modal>
  )
}
