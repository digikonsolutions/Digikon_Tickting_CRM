/**
 * A link such as "/agency/dashboard#plan" points at a card on the page that is already open, so the router has nothing to
 * load and the click seems to do nothing. After the click, scroll that card into view and move focus to it.
 */
export function jumpTo(link) {
  const id = typeof link === 'string' && link.includes('#') ? link.split('#')[1] : ''
  if (!id) return
  window.setTimeout(() => {
    const target = document.getElementById(id)
    if (!target) return
    target.scrollIntoView({ behavior: 'smooth', block: 'center' })
    target.focus({ preventScroll: true })
  }, 0)
}