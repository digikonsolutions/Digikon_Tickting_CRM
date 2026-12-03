/** Seconds of working time and of the current break, from the server's own clock. */
export function liveSeconds(record, now) {
  if (!record?.check_in_at) return { worked: 0, onBreak: 0 }
  const start = new Date(record.check_in_at).getTime()
  const end = record.check_out_at ? new Date(record.check_out_at).getTime() : now
  let breakSeconds = 0
  let openBreak = 0
  record.breaks.forEach((item) => {
    const from = new Date(item.started_at).getTime()
    const to = item.ended_at ? new Date(item.ended_at).getTime() : Math.min(now, end)
    const seconds = Math.max(0, (to - from) / 1000)
    breakSeconds += seconds
    if (!item.ended_at) openBreak = seconds
  })
  return { worked: Math.max(0, (end - start) / 1000 - breakSeconds), onBreak: openBreak }
}