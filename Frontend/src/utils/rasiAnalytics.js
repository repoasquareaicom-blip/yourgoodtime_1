// Rasi statistics are aggregated daily in IST. Align exact dates with the
// website report rather than independently interpreting its preset labels.
export function rasiAnalyticsParams(from, to, period) {
  if (period === 'last_hour') return { reason: 'hourly' }
  if (!from || !to || !/^\d{4}-\d{2}-\d{2}$/.test(from) || !/^\d{4}-\d{2}-\d{2}$/.test(to)) {
    return { reason: 'missing' }
  }
  const start = Date.parse(from + 'T00:00:00Z')
  const end = Date.parse(to + 'T00:00:00Z')
  if (!Number.isFinite(start) || !Number.isFinite(end) || end < start
    || new Date(start).toISOString().slice(0, 10) !== from
    || new Date(end).toISOString().slice(0, 10) !== to) return { reason: 'missing' }
  if (end - start > 365 * 86400000) return { reason: 'range' }
  return { params: { period: 'custom', date_from: from, date_to: to } }
}

export function sortedRasiViews(rows, { onlyViewed = false, sortBy = 'views' } = {}) {
  const list = Array.isArray(rows) ? rows : []
  const visible = onlyViewed ? list.filter(row => Number(row.total_views) > 0) : [...list]
  return sortBy === 'views' ? visible.sort((a, b) => Number(b.total_views) - Number(a.total_views)) : visible
}
