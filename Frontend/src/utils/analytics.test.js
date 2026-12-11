import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { test } from 'node:test'
import { createContext, SourceTextModule, SyntheticModule } from 'node:vm'

const source = await readFile(new URL('./analytics.js', import.meta.url), 'utf8')
const measurementId = 'G-M13J966HFH'

async function analyticsBrowser(url, { prod = true, mode = 'production', choice } = {}) {
  const scripts = []
  const requests = []
  const storage = new Map(choice ? [['ygt.analytics.v1', JSON.stringify(choice)]] : [])
  const window = {
    location: new URL(url), crypto: globalThis.crypto,
    localStorage: { getItem: (key) => storage.get(key), setItem: (key, value) => storage.set(key, value) },
    dispatchEvent: () => {},
  }
  const context = createContext({
    window, Event,
    document: {
      cookie: '', title: 'A customer name', referrer: 'https://example.com/private?email=person@example.com',
      createElement: () => ({}), head: { append: (script) => scripts.push(script) },
    },
    fetch: async (path, options) => { requests.push({ path, options }); return { ok: true } },
  })
  const module = new SourceTextModule(source, {
    context,
    initializeImportMeta(meta) { meta.env = { PROD: prod, MODE: mode, VITE_GA_MEASUREMENT_ID: measurementId } },
  })
  const config = new SyntheticModule(['default'], function () {
    this.setExport('default', { apiUrl: 'https://api.yourgoodtime.in/api' })
  }, { context })
  await module.link(() => config)
  await module.evaluate()

  return {
    analytics: module.namespace, scripts, window, requests, storage,
    commands: () => Array.from(window.dataLayer || [], (entry) => Array.from(entry)),
  }
}

test('analytics only runs on approved production origins and builds', async () => {
  for (const [url, options] of [
    ['http://localhost:5173/home', {}], ['https://dev.yourgoodtime.in/home', {}],
    ['https://yourgoodtime.in.example.com/home', {}], ['http://yourgoodtime.in/home', {}],
    ['https://www.yourgoodtime.in/home', { prod: false }],
    ['https://yourgoodtime.in/home', { mode: 'development' }],
  ]) {
    const { analytics, scripts } = await analyticsBrowser(url, options)
    analytics.setAnalyticsPreference(true)
    analytics.trackPageView('/home')
    assert.equal(analytics.analyticsAvailable, false)
    assert.equal(analytics.analyticsPaymentOptions(), undefined)
    assert.equal(scripts.length, 0)
  }
})

test('consent loads one async Google tag and route views use sanitized metadata', async () => {
  const { analytics, scripts, commands, window } = await analyticsBrowser('https://www.yourgoodtime.in/home?email=person@example.com#private')
  analytics.trackPageView('/home')
  analytics.trackEvent('prediction_started')
  assert.equal(scripts.length, 0)
  analytics.setAnalyticsPreference(true)
  analytics.trackPageView('/home')
  analytics.trackPageView('/home')
  analytics.trackPageView('/videos/123/private-customer-slug')
  analytics.trackPageView('/admin/users/123/account')
  assert.equal(window[`ga-disable-${measurementId}`], true)
  analytics.trackPageView('/home')

  assert.equal(scripts.length, 1)
  assert.equal(scripts[0].async, true)
  assert.equal(new URL(scripts[0].src).searchParams.get('id'), measurementId)
  assert.equal(commands().filter(([command]) => command === 'config').length, 1)
  assert.equal(commands().find(([command]) => command === 'config')[2].send_page_view, false)
  const pages = commands().filter(([command, event]) => command === 'event' && event === 'page_view')
  assert.deepEqual(pages.map((entry) => entry[2].page_location), [
    'https://www.yourgoodtime.in/home', 'https://www.yourgoodtime.in/videos/watch', 'https://www.yourgoodtime.in/home',
  ])
  assert.equal(pages[0][2].page_referrer, 'https://www.yourgoodtime.in/')
  assert.equal(pages[1][2].page_referrer, 'https://www.yourgoodtime.in/home')
  assert.equal(pages[1][2].page_title, 'Video | Your Good Time')
  assert.doesNotMatch(JSON.stringify(commands()), /person@example|customer-slug|A customer name|#private/)
})

test('returning production visitors keep their previous analytics choice', async () => {
  for (const choice of ['allowed', 'declined']) {
    const { analytics, commands, scripts } = await analyticsBrowser('https://yourgoodtime.in/home', {
      choice: { choice, clientId: '123456.987654' },
    })

    analytics.refreshAnalyticsPreference()
    analytics.trackPageView('/home')
    analytics.trackEvent('prediction_started')

    assert.equal(analytics.getAnalyticsPreference(), choice)
    assert.equal(scripts.length, choice === 'allowed' ? 1 : 0)
    assert.deepEqual(commands().filter(([command]) => command === 'event').map((entry) => entry[1]),
      choice === 'allowed' ? ['page_view', 'prediction_started'] : [])
    assert.equal(analytics.analyticsPaymentOptions()?.headers['X-YGT-Analytics-Client'],
      choice === 'allowed' ? '123456.987654' : undefined)
  }
})

test('custom events accept only known names and withdrawal turns off event and checkout attribution', async () => {
  const { analytics, commands, requests, window } = await analyticsBrowser('https://yourgoodtime.in/past-prediction')
  analytics.setAnalyticsPreference(true)
  const clientId = analytics.analyticsPaymentOptions().headers['X-YGT-Analytics-Client']
  assert.match(clientId, /^\d+\.\d+$/)
  analytics.trackEvent('prediction_submitted', { email: 'private@example.com' })
  analytics.trackEvent('purchase')
  analytics.trackEvent('private@example.com')
  analytics.setAnalyticsPreference(false)
  analytics.trackEvent('future_prediction_viewed')

  assert.deepEqual(commands().filter(([command]) => command === 'event').map((entry) => entry[1]), ['page_view', 'prediction_submitted'])
  assert.doesNotMatch(JSON.stringify(commands()), /private@example.com/)
  assert.equal(window[`ga-disable-${measurementId}`], true)
  assert.equal(analytics.analyticsPaymentOptions(), undefined)
  assert.equal(requests.length, 1)
  assert.equal(requests[0].path, 'https://api.yourgoodtime.in/api/analytics/withdraw')
  assert.deepEqual(JSON.parse(requests[0].options.body), { client_id: clientId })
})
