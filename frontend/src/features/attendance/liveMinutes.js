/** Working and break minutes of a record "now" (for a day that is still open they keep counting). */
export function liveMinutes(record, now) {
  if (!record?.check_in_at) return { worked: 0, breaks: 0 }
  if (record.check_out_at) return { worked: record.worked_minutes, breaks: record.break_minutes }
  const start = new Date(record.check_in_at).getTime()
  let breaks = 0
  record.breaks.forEach((item) => {
    const from = new Date(item.started_at).getTime()
    const to = item.ended_at ? new Date(item.ended_at).getTime() : now
    breaks += Math.max(0, (to - from) / 60000)
  })
  const span = Math.max(0, (now - start) / 60000)
  return { worked: Math.max(0, Math.floor(span - breaks)), breaks: Math.floor(breaks) }
}
