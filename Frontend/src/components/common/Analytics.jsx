import { useEffect, useRef, useSyncExternalStore } from 'react'
import { Link, useLocation } from 'react-router-dom'
import {
  analyticsAvailable, analyticsPreferenceEvent, getAnalyticsPreference,
  refreshAnalyticsPreference, retryAnalyticsWithdrawal, setAnalyticsPreference, trackPageView,
} from '../../utils/analytics'

const preferencesId = 'analytics-preferences'

export function AnalyticsSettingsLink() {
  if (!analyticsAvailable) return null

  return <Link to={`/settings#${preferencesId}`}>Analytics preferences</Link>
}

function subscribeToAnalyticsPreference(listener) {
  window.addEventListener(analyticsPreferenceEvent, listener)
  return () => window.removeEventListener(analyticsPreferenceEvent, listener)
}

export function AnalyticsSettings() {
  const { hash, key } = useLocation()
  const preference = useSyncExternalStore(subscribeToAnalyticsPreference, getAnalyticsPreference)
  const section = useRef(null)

  useEffect(() => {
    if (hash === `#${preferencesId}`) section.current?.focus()
  }, [hash, key])

  if (!analyticsAvailable) return null

  return (
    <article ref={section} id={preferencesId} className="settings-card settings-analytics" aria-labelledby="analytics-heading" tabIndex={-1}>
      <div className="settings-card-head"><h3 id="analytics-heading">Analytics preferences</h3></div>
      <p>Optional Google Analytics measures visits, feature usage and verified purchases. You can change your choice here at any time.</p>
      <div className="settings-analytics-choices" role="group" aria-labelledby="analytics-heading">
        <button className="settings-option" type="button" aria-pressed={preference === 'allowed'} onClick={() => setAnalyticsPreference(true)}>Allow analytics</button>
        <button className="settings-option" type="button" aria-pressed={preference === 'declined'} onClick={() => setAnalyticsPreference(false)}>Decline analytics</button>
      </div>
    </article>
  )
}

export default function Analytics() {
  const { pathname } = useLocation()
  const preference = useSyncExternalStore(subscribeToAnalyticsPreference, getAnalyticsPreference)

  useEffect(() => {
    if (!analyticsAvailable) return undefined
    const sync = () => {
      refreshAnalyticsPreference()
      window.dispatchEvent(new Event(analyticsPreferenceEvent))
    }
    sync()
    window.addEventListener('storage', sync)
    window.addEventListener('online', retryAnalyticsWithdrawal)
    return () => {
      window.removeEventListener('storage', sync)
      window.removeEventListener('online', retryAnalyticsWithdrawal)
    }
  }, [])

  useEffect(() => {
    trackPageView(pathname)
  }, [pathname, preference])

  return null
}
