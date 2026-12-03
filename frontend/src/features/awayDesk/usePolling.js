import { useEffect } from 'react'

// Runs "refresh" every "ms" while the page is on screen, so a reply shows without reloading.
export function usePolling(refresh, ms = 20000) {
  useEffect(() => {
    const timer = window.setInterval(() => { if (document.visibilityState !== 'hidden') void refresh() }, ms)
    return () => window.clearInterval(timer)
  }, [refresh, ms])
}
