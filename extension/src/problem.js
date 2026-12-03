// Says in plain words why the extension cannot work, or null when the server answered normally.
export function problemText(status, apiBase) {
  const error = status?.error
  if (!error) return null
  if (error === 'offline') return `Cannot reach ${apiBase}. Check the connection, the address and its https certificate.`
  if (error === 'not api') return `${apiBase} is not the Digikon API. Use the API address, which ends in /api.`
  if (error === 'not employee') return 'This account is not tracked. Sign in to Digikon as an employee.'
  if (error === 'server 404') return `Nothing was found at ${apiBase}. Check that the address ends in /api.`
  if (error.startsWith('server ')) return `The Digikon server answered with error ${error.slice(7)}. Ask an administrator to check the server and its database updates.`

  return null // other notes (consent, rate limit) are covered by the normal states
}
