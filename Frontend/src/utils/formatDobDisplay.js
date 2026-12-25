export function formatDobDisplay(value) {
  if (!value || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return ''
  const [year, month, day] = value.split('-').map(Number)
  const date = new Date(year, month - 1, day)
  if (date.getFullYear() !== year || date.getMonth() !== month - 1 || date.getDate() !== day) return ''
  const weekday = date.toLocaleDateString('en-GB', { weekday: 'long' })
  const monthName = date.toLocaleDateString('en-GB', { month: 'long' })
  const mod100 = day % 100
  const suffix = (mod100 >= 11 && mod100 <= 13) ? 'th' : ({ 1: 'st', 2: 'nd', 3: 'rd' }[day % 10] || 'th')
  return `${weekday}, ${day}${suffix} ${monthName} ${year}`
}
