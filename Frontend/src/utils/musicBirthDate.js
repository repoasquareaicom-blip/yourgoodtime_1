import { formatDobDisplay } from './formatDobDisplay.js'

export function displayBirthDate(iso) {
  return /^\d{4}-\d{2}-\d{2}$/.test(iso) ? iso.split('-').reverse().join('/') : ''
}

export function birthDateInput(value) {
  // Insert separators for numeric keyboards, but keep pasted dates in their supplied order.
  if (!/^[\d/]*$/.test(value)) return null
  return value.replace(/^(\d{2})(\d)/, '$1/$2').replace(/^(\d{2}\/\d{2})(\d)/, '$1/$2')
}

export function birthDateToday(timeZone) {
  return new Intl.DateTimeFormat('sv-SE', {
    timeZone: timeZone || undefined, year: 'numeric', month: '2-digit', day: '2-digit',
  }).format(new Date())
}

export function checkBirthDate(text, today) {
  const iso = /^\d{2}\/\d{2}\/\d{4}$/.test(text) ? text.split('/').reverse().join('-') : ''
  const preview = formatDobDisplay(iso)
  if (!preview) return { error: 'Enter a valid date in DD/MM/YYYY format.' }
  if (iso > today) return { error: 'Date of birth cannot be in the future.' }
  return { iso, preview }
}
