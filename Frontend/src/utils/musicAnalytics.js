const day = 86400000
const iso = time => new Date(time).toISOString().slice(0, 10)

// Treat server-supplied IST calendar dates as day numbers, independent of browser timezone.
export function dailyWindow({ from, to, daily }, offset = 0) {
  if (!from) return { points: [], older: false }
  const first = Date.parse(from)
  const end = Date.parse(to) - offset * 31 * day
  const start = Math.max(first, end - 30 * day)
  const points = []
  for (let time = start; time <= end; time += day) {
    const date = iso(time)
    points.push({ date, retrievals: 0, new: 0, cache: 0, concerns: 0, unknown: 0, ...daily[date] })
  }
  return { points, older: first < start }
}

export function percent(value, total) {
  return total ? Math.round(value * 1000 / total) / 10 : 0
}
