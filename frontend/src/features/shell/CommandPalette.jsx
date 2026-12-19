import { useCallback, useEffect, useId, useMemo, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { authService } from '../../auth/authService'
import { isAgencyRole } from '../../auth/roles'
import { Icon, TicketKey } from '../../components/ui'
import { createItemsFor } from './createItems'

const SEARCH_DELAY = 250
const MIN_SEARCH = 2
const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform ?? '')
export const SHORTCUT_LABEL = isMac ? '⌘K' : 'Ctrl K'

const matches = (text, query) => text.toLowerCase().includes(query.toLowerCase())

/**
 * Jump anywhere with the keyboard: Ctrl+K (⌘K on a Mac) or the header search button opens it. It lists the pages this
 * person can open and what they can create, and for agency users it also searches their projects and tickets.
 */
export function CommandPalette({ role, pages }) {
  const [open, setOpen] = useState(false)

  useEffect(() => {
    function onKeyDown(event) {
      if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault()
        setOpen((current) => !current)
      }
    }
    document.addEventListener('keydown', onKeyDown)
    return () => document.removeEventListener('keydown', onKeyDown)
  }, [])

  return (
    <>
      <button type="button" className="shell-search" onClick={() => setOpen(true)} aria-haspopup="dialog" aria-keyshortcuts={isMac ? 'Meta+K' : 'Control+K'}>
        <Icon name="search" size={16} />
        <span className="shell-search-label">Search or jump to…</span>
        <kbd>{SHORTCUT_LABEL}</kbd>
      </button>
      {open && <PaletteDialog role={role} pages={pages} onClose={() => setOpen(false)} />}
    </>
  )
}

function PaletteDialog({ role, pages, onClose }) {
  const navigate = useNavigate()
  const inputRef = useRef(null)
  const returnFocus = useRef(typeof document !== 'undefined' ? document.activeElement : null)
  const listId = useId()
  const [query, setQuery] = useState('')
  const [active, setActive] = useState(0)
  const [found, setFound] = useState({ projects: [], tickets: [], loading: false, error: false })
  const searchable = isAgencyRole(role)

  useEffect(() => {
    inputRef.current?.focus()
    const previous = returnFocus.current
    const overflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'
    return () => {
      document.body.style.overflow = overflow
      previous?.focus?.()
    }
  }, [])

  // Projects and tickets, searched on the server once the reader pauses typing.
  useEffect(() => {
    const term = query.trim()
    if (!searchable || term.length < MIN_SEARCH) {
      setFound({ projects: [], tickets: [], loading: false, error: false })
      return undefined
    }
    let stale = false
    setFound((current) => ({ ...current, loading: true, error: false }))
    const timer = setTimeout(async () => {
      try {
        const [projects, tickets] = await Promise.all([
          authService.listAgencyProjects({ search: term, perPage: 5 }),
          authService.listAgencyTickets(new URLSearchParams({ search: term, per_page: '5' })),
        ])
        if (!stale) setFound({ projects: projects?.projects ?? [], tickets: tickets?.tickets ?? [], loading: false, error: false })
      } catch {
        if (!stale) setFound({ projects: [], tickets: [], loading: false, error: true })
      }
    }, SEARCH_DELAY)
    return () => {
      stale = true
      clearTimeout(timer)
    }
  }, [query, searchable])

  const groups = useMemo(() => {
    const term = query.trim()
    const pageItems = pages.filter((page) => !term || matches(page.label, term)).map((page) => ({ id: `page-${page.to}-${page.label}`, label: page.label, to: page.to, icon: page.icon ?? 'arrow' }))
    const createItems = createItemsFor(role).filter((item) => !term || matches(`Create ${item.label}`, term)).map((item) => ({ id: `create-${item.label}`, label: `Create ${item.label.toLowerCase()}`, hint: item.hint, to: item.to, icon: 'plus' }))
    const projectItems = found.projects.map((project) => ({ id: `project-${project.id}`, label: project.title, hint: project.client_name ?? project.client?.name ?? null, to: `/agency/projects/${project.id}`, icon: 'briefcase' }))
    const ticketItems = found.tickets.map((ticket) => ({ id: `ticket-${ticket.key ?? ticket.id}`, label: ticket.title, ticketKey: ticket.key, hint: ticket.project?.title ?? ticket.project_title ?? null, to: `/tickets/${ticket.key}`, icon: 'ticket' }))
    return [
      ['Projects', projectItems],
      ['Tickets', ticketItems],
      ['Go to', pageItems.slice(0, term ? 8 : 12)],
      ['Create', createItems],
    ].filter(([, items]) => items.length > 0)
  }, [query, pages, role, found])

  const flat = groups.flatMap(([, items]) => items)
  const current = Math.min(active, Math.max(0, flat.length - 1))

  const go = useCallback((item) => {
    if (!item) return
    onClose()
    navigate(item.to)
  }, [navigate, onClose])

  function onKeyDown(event) {
    if (event.key === 'Escape') { event.preventDefault(); onClose() } else if (event.key === 'ArrowDown') { event.preventDefault(); setActive((current + 1) % Math.max(1, flat.length)) } else if (event.key === 'ArrowUp') { event.preventDefault(); setActive((current - 1 + flat.length) % Math.max(1, flat.length)) } else if (event.key === 'Enter') { event.preventDefault(); go(flat[current]) } else if (event.key === 'Tab') event.preventDefault()
  }

  const term = query.trim()
  let index = -1

  return (
    <div className="shell-palette-backdrop" onMouseDown={(event) => { if (event.target === event.currentTarget) onClose() }}>
      <div className="shell-palette" role="dialog" aria-modal="true" aria-label="Search and jump" onKeyDown={onKeyDown}>
        <div className="shell-palette-input">
          <Icon name="search" size={18} />
          <input
            ref={inputRef}
            type="text"
            value={query}
            onChange={(event) => { setQuery(event.target.value); setActive(0) }}
            placeholder={searchable ? 'Search projects and tickets, or type a page name' : 'Type a page name'}
            role="combobox"
            aria-expanded="true"
            aria-controls={listId}
            aria-activedescendant={flat[current] ? `${listId}-${flat[current].id}` : undefined}
            aria-label="Search"
            autoComplete="off"
          />
          <kbd>Esc</kbd>
        </div>
        <div className="shell-palette-results" id={listId} role="listbox" aria-label="Results">
          {groups.map(([title, items]) => (
            <div key={title} role="group" aria-label={title}>
              <p className="shell-palette-group">{title}</p>
              {items.map((item) => {
                index += 1
                const selected = index === current
                const position = index
                return (
                  <div
                    key={item.id}
                    id={`${listId}-${item.id}`}
                    role="option"
                    aria-selected={selected}
                    className={`shell-palette-item${selected ? ' is-active' : ''}`}
                    onMouseEnter={() => setActive(position)}
                    onClick={() => go(item)}
                  >
                    <Icon name={item.icon} size={16} />
                    {item.ticketKey && <TicketKey ticketKey={item.ticketKey} />}
                    <span className="shell-palette-label">{item.label}</span>
                    {item.hint && <small>{item.hint}</small>}
                  </div>
                )
              })}
            </div>
          ))}
          {flat.length === 0 && !found.loading && <p className="shell-palette-empty">{found.error ? 'Search is not available right now.' : `Nothing matches “${term}”.`}</p>}
          {found.loading && <p className="shell-palette-empty" role="status">Searching…</p>}
        </div>
        <p className="shell-palette-foot"><span><kbd>↑</kbd><kbd>↓</kbd> to move</span><span><kbd>Enter</kbd> to open</span><span><kbd>Esc</kbd> to close</span></p>
      </div>
    </div>
  )
}
