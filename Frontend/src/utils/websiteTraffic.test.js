import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { createWebsitePageTracker } from './websiteTraffic.js'

test('counts initial loads, public navigation, browser back and full refreshes without duplicate renders', async () => {
  const views = []
  const fetch = async (url, request) => views.push(JSON.parse(request.body).page)
  const track = createWebsitePageTracker(fetch, '/api')

  for (const path of ['/', '/splash', '/splash', '/language', '/intro', '/home', '/home/', '/videos',
    '/videos/1', '/videos/2/example', '/videos/2/example', '/videos/1', '/admin/website-analytics', '/videos/1',
    '/account', '/admin-login', '/ashtakavarga-test', '/unmapped']) {
    await track(path)
  }
  await createWebsitePageTracker(fetch, '/api')('/videos/1')

  assert.deepEqual(views, ['site_entry', 'home', 'video_library',
    'video', 'video', 'video', 'video', 'ashtakavarga', 'video'])
})

test('counts customer pages and loading routes after the guard renders them', async () => {
  const views = []
  const fetch = async (_url, request) => views.push(JSON.parse(request.body).page)
  const track = createWebsitePageTracker(fetch, '/api')

  await track('/dashboard')
  assert.deepEqual(views, [])
  await track('/dashboard', true)
  await track('/dashboard', true)
  await track('/dashboard')
  await track('/admin/users/123/account')
  await track('/admin-login')
  await track('/account-loading', true)
  await track('/future', true)
  await track('/account', true)
  await track('/profile', true)
  await track('/my-predictions', true)
  await track('/remedy', true)
  await track('/appointment', true)
  await createWebsitePageTracker(fetch, '/api')('/dashboard', true)

  assert.deepEqual(views, [
    'customer_dashboard', 'customer_account_loading', 'customer_future_predictions', 'customer_dashboard',
    'customer_profile', 'customer_predictions',
    'customer_remedies', 'customer_appointments', 'customer_dashboard',
  ])
})

test('covers the declared pages in App.jsx and excludes the protected admin routes', async () => {
  const app = await readFile(new URL('../App.jsx', import.meta.url), 'utf8')
  const routes = new Map(Array.from(app.matchAll(/<Route\s+path=["']([^"']+)["']([^\r\n]*)/g),
    ([, path, element]) => [path, element.includes('<AdminProtectedRoute>')]))
  assert.equal(routes.get('/admin'), true)
  assert.equal(routes.get('/admin-login'), false)
  assert.equal(routes.get('/admin/music'), true)
  assert.equal(routes.get('/music'), false)
  const redirectOnlyRoutes = new Set(['/splash', '/language', '/intro'])

  for (const [route, protectedAdmin] of routes) {
    if (route === '*') continue
    const pathname = route.replace(/:[\w-]+/g, 'example')
    const tracked = []
    const track = createWebsitePageTracker(async (_url, request) => tracked.push(JSON.parse(request.body)), '/api')
    await track(pathname)
    await track(pathname, true)

    assert.equal(tracked.length, protectedAdmin || route === '/admin-login' || redirectOnlyRoutes.has(route) ? 0 : 1, route)
  }
})

test('tracks Music once per visit, ignores Rasi changes and excludes admin Music', async () => {
  const views = []
  const fetch = async (_url, request) => views.push(JSON.parse(request.body).page)
  const track = createWebsitePageTracker(fetch, '/api')

  await track('/music?rasi=mesham')
  await track('/music?rasi=rishabam')
  await track('/music/')
  await track('/music#songs')
  assert.deepEqual(views, ['music'])

  await track('/admin/music')
  await track('/admin/music', true)
  assert.deepEqual(views, ['music'])
  await track('/music')
  await track('/home')
  await track('/music')
  await createWebsitePageTracker(fetch, '/api')('/music?rasi=mesham')
  assert.deepEqual(views, ['music', 'music', 'home', 'music', 'music'])
})

test('direct homepage entry and legacy redirects do not count splash or intro views', async () => {
  const views = []
  const track = createWebsitePageTracker(async (_url, request) => {
    views.push(JSON.parse(request.body).page)
  }, '/api')

  await track('/?utm_source=youtube')
  await track('/splash')
  await track('/language')
  await track('/intro')
  await track('/home?utm_source=youtube')
  assert.deepEqual(views, ['site_entry', 'home'])
})

test('sends only a fixed page name and keeps network failures isolated', async () => {
  const requests = []
  const track = createWebsitePageTracker(async (...args) => requests.push(args), 'https://api.example/api/')
  await track('/videos/42/a-private-looking-value')
  assert.deepEqual(requests, [['https://api.example/api/website-traffic/page-view', {
    method: 'POST',
    credentials: 'omit',
    referrerPolicy: 'no-referrer',
    keepalive: true,
    headers: { 'Content-Type': 'application/json' },
    body: '{"page":"video"}',
  }]])
  await createWebsitePageTracker(() => { throw new Error('Network unavailable') }, '/api')('/home')
})
