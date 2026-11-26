import { useEffect, useRef, useState } from 'react'
import { Input } from '../../../components/ui'

const DELAY = 350

// A search box that waits for a pause in typing before it searches, and follows the value when it changes from outside
// (Clear filters, a saved view, the back button).
export function SearchField({ value, onSearch, label = 'Search', ...props }) {
  const [text, setText] = useState(value)
  const [seen, setSeen] = useState(value)
  const timer = useRef(null)

  if (value !== seen) {
    setSeen(value)
    // Our own search coming back keeps what is typed (including a trailing space).
    if (value !== text.trim()) setText(value)
  }

  useEffect(() => () => window.clearTimeout(timer.current), [])

  function change(next) {
    setText(next)
    window.clearTimeout(timer.current)
    timer.current = window.setTimeout(() => onSearch(next.trim()), DELAY)
  }

  return <Input label={label} type="search" value={text} onChange={(event) => change(event.target.value)} {...props} />
}
