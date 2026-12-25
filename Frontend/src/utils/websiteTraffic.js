export const trafficPeriods = [
  ['last_hour', 'Last one hour'],
  ['today', 'Today'],
  ['last7', 'Last 7 days'],
  ['week', 'This week'],
  ['month', 'This month'],
  ['custom', 'Custom date range'],
]

const pageNames = new Map([
  ['/', 'site_entry'],
  // Splash, language and intro now redirect to Home; they are not page views.
  ['/home', 'home'],
  ['/login', 'sign_in'],
  ['/daily', 'daily'],
  ['/videos', 'video_library'],
  ['/music', 'music'],
  ['/past-prediction', 'past_prediction'],
  ['/ashtakavarga-test', 'ashtakavarga'],
  ['/settings', 'settings'],
  ['/terms-and-conditions', 'terms'],
  ['/privacy-policy', 'privacy'],
  ['/refund-policy', 'refund'],
  ['/disclaimer', 'disclaimer'],
])

const customerPageNames = new Map([
  ['/account-loading', 'customer_account_loading'],
  ['/account', 'customer_dashboard'],
  ['/dashboard', 'customer_dashboard'],
  ['/profile', 'customer_profile'],
  ['/my-predictions', 'customer_predictions'],
  ['/future', 'customer_future_predictions'],
  ['/remedy', 'customer_remedies'],
  ['/appointment', 'customer_appointments'],
])

export function createWebsitePageTracker(fetchPageView, apiUrl) {
  const endpoint = `${apiUrl.replace(/\/$/, '')}/website-traffic/page-view`
  let previousPath

  return async (pathname, customer = false) => {
    const path = pathname.split(/[?#]/, 1)[0].replace(/\/+$/, '') || '/'
    const route = path.toLowerCase()
    const customerPage = customerPageNames.get(route)
    // Protected routes record a view once their authentication guard renders the page.
    if (customerPage && !customer) return

    const page = customer ? customerPage : pageNames.get(route) ?? (
      /^\/videos\/[^/]+(?:\/[^/]+)?$/i.test(path) ? 'video' : undefined
    )
    if (!page) {
      if (!customer) previousPath = undefined
      return
    }
    if (previousPath === path) return
    previousPath = path

    try {
      await fetchPageView(endpoint, {
        method: 'POST',
        credentials: 'omit',
        referrerPolicy: 'no-referrer',
        keepalive: true,
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ page }),
      })
    } catch {
      // Page view collection is best effort.
    }
  }
}
