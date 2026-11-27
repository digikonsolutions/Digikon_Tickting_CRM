import { useEffect, useState } from 'react'

/**
 * Server time, ticking every second. The offset is measured from the server's own clock when it is sent, so a wrong
 * laptop clock does not change the counter.
 */
export function useServerNow(serverTime) {
  const [now, setNow] = useState(() => Date.now())
  useEffect(() => {
    const offset = serverTime ? new Date(serverTime).getTime() - Date.now() : 0
    const tick = () => setNow(Date.now() + offset)
    const first = window.setTimeout(tick, 0)
    const id = window.setInterval(tick, 1000)
    return () => { window.clearTimeout(first); window.clearInterval(id) }
  }, [serverTime])
  return now
}