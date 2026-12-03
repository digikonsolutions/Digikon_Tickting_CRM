import assert from 'node:assert/strict'
import { test } from 'node:test'
import { problemText } from '../src/problem.js'
import { runSync } from '../src/sync.js'

const cookies = { get: async () => null }
const answer = (status, json) => async () => ({ status, ok: status >= 200 && status < 300, json })
const check = (fetchImpl) => runSync({ apiBase: 'https://x.test', queue: [], cookies, fetchImpl })

test('each failure is named for what it is, not as "signed out"', async () => {
  const cases = [
    [answer(404, async () => ({})), /ends in \/api/],
    [answer(500, async () => ({})), /error 500/],
    [answer(200, async () => { throw new SyntaxError('a web page') }), /is not the Digikon API/],
    [answer(403, async () => ({})), /as an employee/],
    [async () => { throw new TypeError('Failed to fetch') }, /Cannot reach/],
  ]
  for (const [fetchImpl, expected] of cases) {
    const { status } = await check(fetchImpl)
    assert.match(problemText(status, 'https://x.test'), expected)
  }
})

test('a signed-out or working session has no problem text', async () => {
  for (const fetchImpl of [answer(401, async () => ({})), answer(200, async () => ({ tracking_allowed: true }))]) {
    const { status } = await check(fetchImpl)
    assert.equal(problemText(status, 'https://x.test'), null)
  }
})
