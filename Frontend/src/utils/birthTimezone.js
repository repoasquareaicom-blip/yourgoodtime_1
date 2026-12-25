// Mirrors the existing birth-details timezone resolution used by prediction forms.
function isValidTimezone(timezone) {
  if (!timezone || typeof timezone !== 'string') return false

  try {
    Intl.DateTimeFormat('en-US', { timeZone: timezone }).format(new Date())
    return true
  } catch {
    return false
  }
}

export function resolveBirthTimezone(place) {
  if (isValidTimezone(place?.timezone)) return place.timezone

  const countryCode = String(place?.country_code || '').toUpperCase()
  const country = String(place?.country || '').trim().toLowerCase()
  const numericOffset = Number(place?.timezone || place?.time_zone || place?.tzone)

  if (countryCode === 'IN' || country === 'india' || numericOffset === 5.5) {
    return 'Asia/Kolkata'
  }

  const browserTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone
  return isValidTimezone(browserTimezone) ? browserTimezone : ''
}
