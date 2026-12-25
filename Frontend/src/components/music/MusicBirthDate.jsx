import { useState } from 'react'
import { birthDateInput, checkBirthDate, displayBirthDate } from '../../utils/musicBirthDate'

function openCalendar(event) {
  const picker = event.currentTarget
  if (!picker.showPicker) return
  try {
    picker.showPicker()
    event.preventDefault()
  } catch {
    // Leave the native click behavior intact when the browser restricts showPicker.
  }
}

export default function MusicBirthDate({ value, disabled, today, onChange }) {
  const [touched, setTouched] = useState(false)
  const { iso, preview, error } = checkBirthDate(value, today)
  const showError = Boolean(error && (touched || value.length === 10))

  function typeDate(event) {
    const next = birthDateInput(event.currentTarget.value)
    if (next === null || next.length > 10) return
    setTouched(false)
    onChange(next)
  }

  return <div className="rr-dob">
    <label htmlFor="rr-dob">Date of birth</label>
    <div className="rr-dob-field">
      <input id="rr-dob" type="text" inputMode="numeric" placeholder="DD/MM/YYYY"
        required disabled={disabled} autoComplete="off" value={value}
        aria-describedby="rr-dob-help" aria-invalid={showError}
        ref={input => { input?.setCustomValidity(error || '') }}
        onChange={typeDate} onBlur={() => setTouched(true)} onInvalid={() => setTouched(true)} />
      <span className="rr-calendar">
        <svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round">
          <rect x="3" y="5" width="18" height="16" rx="3" />
          <path d="M7 3v4m10-4v4M3 10h18M8 14h2m4 0h2m-8 3h2" />
        </svg>
        {/* Only the calendar launcher uses the native date control. */}
        <input type="date" aria-label="Choose birth date from calendar" max={today} disabled={disabled}
          value={iso || ''} onChange={e => onChange(displayBirthDate(e.target.value))}
          onClick={openCalendar} onKeyDown={event => {
            if (event.key === 'Enter' || event.key === ' ') openCalendar(event)
          }} />
      </span>
    </div>
    <small id="rr-dob-help" aria-live="polite">{showError ? error : preview}</small>
  </div>
}
