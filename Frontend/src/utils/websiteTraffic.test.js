import assert from 'node:assert/strict'
import test from 'node:test'
import { createWebsitePageTracker } from './websiteTraffic.js'

test('counts initial loads, public navigation, browser back and full refreshes without duplicate renders', async () => {
  const views = []
  const fetch = async (url, request) => views.push(JSON.parse(request.body).page)
  const track = createWebsitePageTracker(fetch, '/api')

  for (const path of ['/', '/splash', '/splash', '/intro', '/home', '/home/', '/videos',
    '/videos/1', '/videos/2/example', '/videos/2/example', '/videos/1', '/admin/website-analytics', '/videos/1',
    '/account', '/admin-login', '/ashtakavarga-test', '/unmapped']) {
    await track(path)
  }
  await createWebsitePageTracker(fetch, '/api')('/videos/1')

  assert.deepEqual(views, ['welcome', 'introduction', 'home', 'video_library', 'video', 'video', 'video', 'video', 'video'])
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
