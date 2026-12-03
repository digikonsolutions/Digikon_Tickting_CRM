import { useCallback, useRef, useState } from 'react'
import { authService, getErrorMessage } from '../../auth/authService'
import { FLOWS } from './flows'

// An answer to one of these decides which questions follow, so changing it forgets the answers that depended on it.
const DECIDES = { service: true, type: true }
const DEPENDS = (id) => id.startsWith('detail:') || ['role', 'hours_per_week', 'duration_weeks', 'broken'].includes(id)

const labelOf = (step, value) => {
  const find = (one) => step.options?.find((o) => o.value === one)?.label ?? String(one)
  if (value === '') return 'Skipped'
  return Array.isArray(value) ? value.map(find).join(', ') : find(value)
}

/** The typed, picked or filled-in answer made ready for its step, or why it cannot be used. */
function read(step, raw) {
  if (step.type === 'choice') {
    const said = String(raw).trim().toLowerCase()
    const found = step.options.find((o) => String(o.value).toLowerCase() === said || o.label.toLowerCase() === said)
      ?? (said.length > 1 ? step.options.filter((o) => o.label.toLowerCase().includes(said)) : []).find((_, __, all) => all.length === 1)
    return found ? { value: found.value } : { problem: 'Choose one of the options.' }
  }
  if (step.type === 'multi') {
    const picked = Array.isArray(raw) ? raw.filter((value) => step.options.some((o) => o.value === value)) : []
    return picked.length ? { value: picked } : { problem: 'Choose at least one, then press Done.' }
  }
  if (step.type === 'number') {
    const text = String(raw).trim().replace(/\s*(h|hours?)$/i, '')
    const number = Number(text)
    if (!/^\d+(\.\d{1,2})?$/.test(text) || number <= 0) return { problem: 'Type a number above zero.' }
    if (step.whole && !Number.isInteger(number)) return { problem: 'Type a whole number.' }
    if (step.max && number > step.max) return { problem: `Type ${step.max} or less.` }
    return { value: number }
  }
  const text = String(raw).trim()
  if (!text) return { problem: 'Type an answer.' }
  return step.max && text.length > step.max ? { problem: `Keep it under ${step.max} characters.` } : { value: text }
}

/** "current" with one answer stored, and without the answers an earlier choice had brought. */
function withAnswer(current, id, value) {
  const values = { ...current, [id]: value }
  if (DECIDES[id] && current[id] !== undefined && current[id] !== value) Object.keys(values).filter(DEPENDS).forEach((other) => delete values[other])
  return values
}

/**
 * Answers filled in elsewhere (by smart fill, or from the typed request) put into the form. Each is checked like a
 * typed one and left out if its question will not take it. A choice can bring new questions, so it goes round again.
 */
function filledIn(definition, context, current, incoming) {
  let values = { ...current }
  for (let round = 0; round < 3; round += 1) {
    for (const step of definition.steps(context, values)) {
      if (incoming[step.id] === undefined) continue
      const { value, problem } = read(step, incoming[step.id])
      if (!problem) values = withAnswer(values, step.id, value)
    }
  }
  return values
}

/**
 * One flow at a time: its questions, the answers so far, the check before sending and the result. Nothing is created
 * until submit() is called by the person.
 */
export function useFlow(onDone) {
  const [flow, setFlow] = useState(null)
  // Replies that arrive after the flow was cancelled or replaced are ignored.
  const run = useRef(0)

  const start = useCallback(async (key, prefill = {}) => {
    const definition = FLOWS[key]
    if (!definition) return
    const id = ++run.current
    setFlow({ key, status: 'loading', values: {} })
    try {
      const context = await definition.load()
      if (id !== run.current) return
      const blocked = definition.blocked(context)
      if (blocked) {
        setFlow({ key, status: 'blocked', values: {}, blocked })
        return
      }
      const only = {}
      for (const step of definition.steps(context, {})) {
        if (step.auto && step.options.length === 1) only[step.id] = step.options[0].value
      }
      setFlow({ key, status: 'open', context, values: filledIn(definition, context, only, prefill), editing: null, problem: null })
    } catch (error) {
      if (id === run.current) setFlow({ key, status: 'failed', values: {}, problem: getErrorMessage(error) })
    }
  }, [])

  const cancel = useCallback(() => { run.current += 1; setFlow(null) }, [])

  const definition = flow ? FLOWS[flow.key] : null
  const steps = flow?.context ? definition.steps(flow.context, flow.values) : []
  const current = flow?.context ? (steps.find((s) => s.id === flow.editing) ?? steps.find((s) => flow.values[s.id] === undefined) ?? null) : null
  const rows = steps.filter((s) => flow.values[s.id] !== undefined).map((s) => ({ id: s.id, label: s.label, shown: labelOf(s, flow.values[s.id]) }))

  function store(step, value) {
    setFlow((now) => ({ ...now, status: 'open', values: withAnswer(now.values, step.id, value), editing: null, problem: null, failed: null }))
  }

  async function answer(raw) {
    if (!current || flow.status === 'sending' || flow.status === 'checking') return false
    const step = current
    const { value, problem } = read(step, raw)
    if (problem) {
      setFlow((now) => ({ ...now, problem }))
      return false
    }
    if (step.scan && String(value).length >= 8) {
      const id = run.current
      setFlow((now) => ({ ...now, status: 'checking', problem: null }))
      // The server refuses passwords where it must; this warns before the answer is even kept.
      const found = await authService.scanSupportText(String(value)).catch(() => null)
      if (id !== run.current) return false
      if (found?.found?.length) {
        setFlow((now) => ({ ...now, status: 'open', problem: 'That looks like it holds a password or key. Remove it and answer again.' }))
        return false
      }
    }
    store(step, value)
    return true
  }

  async function submit() {
    if (!flow || current || flow.status === 'sending') return
    const id = run.current
    setFlow((now) => ({ ...now, status: 'sending', failed: null }))
    try {
      const result = await definition.submit(flow.values)
      if (id !== run.current) return
      setFlow(null)
      onDone({ title: definition.title, ...result })
    } catch (error) {
      if (id !== run.current) return
      const messages = Object.values(error?.errors ?? {}).flat()
      const wrong = Object.keys(error?.errors ?? {}).map((field) => definition.errors[field] ?? (field.startsWith('details.') ? `detail:${field.slice(8)}` : null)).filter(Boolean)
      setFlow((now) => ({ ...now, status: 'open', failed: { messages: messages.length ? messages : [getErrorMessage(error)], wrong } }))
    }
  }

  return {
    flow,
    definition,
    current,
    steps,
    rows,
    start,
    cancel,
    answer,
    submit,
    // Whether typed words are an answer to the open question as they stand.
    fits: (raw) => Boolean(current) && !read(current, raw).problem,
    // The open form as words, so a typed correction can be understood.
    draft: () => (flow?.context ? { form: flow.key, filled: Object.fromEntries(rows.map((row) => [row.label, row.shown])) } : null),
    // More answers for the form on screen, or a new form with them.
    fill: (key, values) => {
      if (flow?.key === key && flow.context) {
        // Cancelled meanwhile: nothing to add to.
        setFlow((now) => (now?.key === key && now.context ? { ...now, status: 'open', values: filledIn(FLOWS[key], now.context, now.values, values), editing: null, problem: null, failed: null } : now))
      } else {
        void start(key, values)
      }
    },
    skip: () => current?.optional && store(current, ''),
    edit: (id) => setFlow((now) => ({ ...now, editing: id, problem: null, failed: null })),
  }
}
