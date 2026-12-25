import test from 'node:test'
import assert from 'node:assert/strict'
import { rasiAnalyticsParams, sortedRasiViews } from './rasiAnalytics.js'

test('website presets and custom periods use the exact server-provided date window', () => {
  for (const period of ['today', 'yesterday', 'last7', 'last30', 'week', 'month', 'custom']) {
    assert.deepEqual(rasiAnalyticsParams('2026-12-01', '2026-12-19', period), {
      params: { period: 'custom', date_from: '2026-12-01', date_to: '2026-12-19' },
    })
  }
})
test('no hourly or invalid range is sent to the daily aggregate endpoint', () => {
  assert.equal(rasiAnalyticsParams('2026-12-19', '2026-12-19', 'last_hour').reason, 'hourly')
  assert.equal(rasiAnalyticsParams('', '', 'custom').reason, 'missing')
  assert.equal(rasiAnalyticsParams('2026-12-20', '2026-12-19', 'custom').reason, 'missing')
  assert.equal(rasiAnalyticsParams('2026-02-30', '2026-03-01', 'custom').reason, 'missing')
  assert.equal(rasiAnalyticsParams('2025-01-01', '2026-12-19', 'custom').reason, 'range')
  assert.ok(rasiAnalyticsParams('2025-12-19', '2026-12-19', 'custom').params)
})
test('dashboard shows only positive Rasi counts, sorted, without changing source data', () => {
  const list = [{id:1,total_views:1},{id:2,total_views:0},{id:3,total_views:4}]
  assert.deepEqual(sortedRasiViews(list,{onlyViewed:true}).map(row=>row.id), [3,1])
  assert.deepEqual(list.map(row=>row.id), [1,2,3])
})
test('website report retains zero rows and supports zodiac ordering', () => {
  const list = [{id:1,total_views:0},{id:2,total_views:3}]
  assert.deepEqual(sortedRasiViews(list).map(row=>row.id), [2,1])
  assert.deepEqual(sortedRasiViews(list,{sortBy:'rasi'}).map(row=>row.id), [1,2])
  assert.deepEqual(sortedRasiViews(null), [])
})
