const pageNames = new Map([
  ['/splash', 'welcome'],
  ['/intro', 'introduction'],
  ['/home', 'home'],
  ['/login', 'sign_in'],
  ['/daily', 'daily'],
  ['/videos', 'video_library'],
  ['/past-prediction', 'past_prediction'],
  ['/settings', 'settings'],
  ['/terms-and-conditions', 'terms'],
  ['/privacy-policy', 'privacy'],
  ['/refund-policy', 'refund'],
  ['/disclaimer', 'disclaimer'],
])

export function createWebsitePageTracker(fetchPageView, apiUrl) {
  const endpoint = `${apiUrl.replace(/\/$/, '')}/website-traffic/page-view`
  let previousPath

  return async (pathname) => {
    const path = pathname.replace(/\/+$/, '')
    const page = /^\/videos\/[^/]+(?:\/[^/]+)?$/i.test(path)
      ? 'video'
      : pageNames.get(path.toLowerCase())
    if (!page) {
      previousPath = undefined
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
