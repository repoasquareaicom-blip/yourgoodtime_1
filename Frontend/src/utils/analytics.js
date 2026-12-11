import config from '../config/config'

const measurementId = import.meta.env.VITE_GA_MEASUREMENT_ID?.trim()
const preferenceKey = 'ygt.analytics.v1'
export const analyticsPreferenceEvent = 'ygt:analytics-preference'
export const analyticsAvailable = import.meta.env.PROD && import.meta.env.MODE === 'production'
  && /^G-[A-Z0-9]+$/.test(measurementId || '')
  && ['https://yourgoodtime.in', 'https://www.yourgoodtime.in'].includes(window.location.origin)

const pageTitles = new Map([
  ['/splash', 'Welcome'], ['/language', 'Language'], ['/intro', 'Introduction'], ['/home', 'Home'],
  ['/login', 'Sign In'], ['/account-loading', 'Account Loading'], ['/account', 'Account'],
  ['/dashboard', 'Dashboard'], ['/profile', 'Profile'], ['/my-predictions', 'My Predictions'],
  ['/future', 'Future Predictions'], ['/remedy', 'Temple Remedies'], ['/appointment', 'Consultations'],
  ['/daily', 'Daily'], ['/videos', 'Video Library'], ['/videos/watch', 'Video'],
  ['/past-prediction', 'Past Prediction'], ['/settings', 'Settings'],
  ['/terms-and-conditions', 'Terms and Conditions'], ['/privacy-policy', 'Privacy Policy'],
  ['/refund-policy', 'Refund Policy'], ['/disclaimer', 'Disclaimer'],
])

const eventNames = new Set([
  'prediction_started', 'prediction_submitted', 'past_prediction_viewed', 'unlock_future_clicked',
  'payment_qr_viewed', 'payment_verification_submitted', 'future_prediction_viewed', 'whatsapp_clicked',
])
const adConsent = { ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied' }
let preference = {}
let initialized = false
let activeClientId
let lastPathname
let contextPathname
let pageContext
let processingWithdrawal = false

export function analyticsPage(pathname) {
  const path = /^\/videos\/[^/]+(?:\/[^/]+)?\/?$/.test(pathname)
    ? '/videos/watch'
    : pathname.replace(/\/$/, '')
  return pageTitles.has(path) ? { path, title: pageTitles.get(path) } : null
}

export function refreshAnalyticsPreference() {
  if (!analyticsAvailable) return
  const previousClientId = analyticsClientId()
  try {
    preference = JSON.parse(window.localStorage.getItem(preferenceKey) || '{}') || {}
  } catch {
    // A browser may disable persistent storage.
  }
  if (previousClientId !== analyticsClientId()) clearPageContext()
  syncCollection()
  retryAnalyticsWithdrawal()
}

export function getAnalyticsPreference() {
  return preference.choice ?? null
}

function savePreference() {
  try {
    window.localStorage.setItem(preferenceKey, JSON.stringify(preference))
  } catch {
    // The current page can still honor the choice in memory.
  }
}

function newClientId() {
  const values = window.crypto.getRandomValues(new Uint32Array(4))
  return `${(values[0] & 0xfffff) * 2 ** 32 + values[1]}.${(values[2] & 0xfffff) * 2 ** 32 + values[3]}`
}

export function setAnalyticsPreference(allowed) {
  if (!analyticsAvailable) return
  try {
    const pending = Array.isArray(preference.pending) ? preference.pending : []
    if (!allowed && validClientId(preference.clientId)) pending.push(preference.clientId)
    preference = {
      choice: allowed ? 'allowed' : 'declined',
      clientId: allowed ? analyticsClientId() || newClientId() : undefined,
      pending: [...new Set(pending)],
    }
    savePreference()
    syncCollection()
    if (!allowed) {
      clearPageContext()
      for (const cookie of document.cookie.split(';')) {
        const name = cookie.split('=')[0].trim()
        if (/^_?ygt_ga(?:_[A-Z0-9]+)?$/.test(name)) {
          document.cookie = `${name}=; Max-Age=0; Path=/; Secure; SameSite=Lax`
        }
      }
    }
  } catch {
    // Analytics settings must not interrupt the application.
  } finally {
    window.dispatchEvent(new Event(analyticsPreferenceEvent))
    retryAnalyticsWithdrawal()
  }
}

function clearPageContext() {
  lastPathname = undefined
  contextPathname = undefined
  pageContext = undefined
}

function validClientId(value) {
  return typeof value === 'string' && /^\d{1,16}\.\d{1,16}$/.test(value)
}

export function analyticsClientId() {
  return analyticsAvailable && preference.choice === 'allowed' && validClientId(preference.clientId)
    ? preference.clientId : undefined
}

export function analyticsPaymentOptions() {
  const clientId = analyticsClientId()
  return clientId ? { headers: { 'X-YGT-Analytics-Client': clientId } } : undefined
}

export async function retryAnalyticsWithdrawal() {
  if (!analyticsAvailable || processingWithdrawal || !Array.isArray(preference.pending)) return
  processingWithdrawal = true
  try {
    for (const clientId of preference.pending.filter(validClientId)) {
      const response = await fetch(`${config.apiUrl.replace(/\/$/, '')}/analytics/withdraw`, {
        method: 'POST', keepalive: true, credentials: 'omit',
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ client_id: clientId }),
      })
      if (response.ok) {
        preference.pending = (preference.pending || []).filter((id) => id !== clientId)
        savePreference()
      }
    }
  } catch {
    // Keep unconfirmed withdrawals for the next online visit.
  } finally {
    processingWithdrawal = false
  }
}

function syncCollection() {
  try {
    const allowed = Boolean(analyticsClientId())
    window[`ga-disable-${measurementId}`] = !allowed || !analyticsPage(window.location.pathname)
    if (initialized) window.gtag('consent', 'update', { ...adConsent, analytics_storage: allowed ? 'granted' : 'denied' })
  } catch {
    // Consent and tag failures stay isolated from product behavior.
  }
}

function setPageContext(pathname) {
  const page = analyticsPage(pathname)
  window[`ga-disable-${measurementId}`] = !page
  if (!page) {
    lastPathname = undefined
    return false
  }
  if (contextPathname === pathname) return true

  const origin = window.location.origin
  pageContext = {
    page_location: origin + page.path,
    page_referrer: pageContext?.page_location || `${origin}/`,
    page_title: `${page.title} | Your Good Time`,
  }
  window.gtag('set', pageContext)
  contextPathname = pathname
  return true
}

function ensureTag(pathname) {
  const clientId = analyticsClientId()
  if (!clientId || !analyticsPage(pathname)) return false
  if (!initialized) {
    window.dataLayer ||= []
    window.gtag = function () { window.dataLayer.push(arguments) }
    window.gtag('consent', 'default', { ...adConsent, analytics_storage: 'denied' })
    window.gtag('consent', 'update', { ...adConsent, analytics_storage: 'granted' })
    window.gtag('js', new Date())
    setPageContext(pathname)
    window.gtag('config', measurementId, {
      client_id: clientId, send_page_view: false, ignore_referrer: true, allow_google_signals: false,
      allow_ad_personalization_signals: false, allow_user_data: false, cookie_prefix: 'ygt', cookie_domain: 'none',
      cookie_flags: 'SameSite=Lax;Secure',
    })
    initialized = true
    activeClientId = clientId

    const script = document.createElement('script')
    script.async = true
    script.referrerPolicy = 'no-referrer'
    script.src = `https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(measurementId)}`
    document.head.append(script)
  } else if (clientId !== activeClientId) {
    lastPathname = undefined
    window.gtag('config', measurementId, { client_id: clientId, send_page_view: false, update: true })
    activeClientId = clientId
  }
  return true
}

export function trackPageView(pathname) {
  try {
    if (!analyticsClientId()) return
    if (!analyticsPage(pathname)) {
      window[`ga-disable-${measurementId}`] = true
      lastPathname = undefined
      return
    }
    if (!ensureTag(pathname) || lastPathname === pathname || !setPageContext(pathname)) return
    window.gtag('event', 'page_view', { ...pageContext, send_to: measurementId })
    lastPathname = pathname
  } catch {
    // Tracking is best-effort and never part of routing.
  }
}

export function trackEvent(name) {
  try {
    if (!analyticsAvailable || !eventNames.has(name)) return
    trackPageView(window.location.pathname)
    if (!analyticsClientId() || !initialized || !analyticsPage(window.location.pathname)) return
    window.gtag('event', name, { ...pageContext, send_to: measurementId })
    return true
  } catch {
    // Analytics failures must not change the result of a user action.
  }
}
