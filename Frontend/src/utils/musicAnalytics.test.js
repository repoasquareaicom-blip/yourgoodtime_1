import test from 'node:test'
import assert from 'node:assert/strict'
import { dailyWindow, percent } from './musicAnalytics.js'

test('preference shares use retrieval counts and avoid dividing by zero', () => {
  assert.equal(percent(0, 0), 0)
  assert.equal(percent(6, 18), 33.3)
  assert.equal(percent(12, 18), 66.7)
})

test('daily windows preserve server dates and zero-fill missing calendar days', () => {
  const report = { from: '2024-02-28', to: '2024-03-01', daily: { '2024-03-01': { retrievals: 2, concerns: 2 } } }
  const { points, older } = dailyWindow(report)
  assert.equal(older, false)
  assert.deepEqual(points.map(p => p.date), ['2024-02-28', '2024-02-29', '2024-03-01'])
  assert.deepEqual(points.map(p => p.retrievals), [0, 0, 2])
  assert.equal(points[2].cache, 0)
  assert.equal(points[2].concerns, 2)
  assert.deepEqual(dailyWindow({ from: null }).points, [])
})

test('long periods use contiguous daily windows with no double counting', () => {
  const report = { from: '2026-12-31', to: '2027-01-31', daily: {} }
  assert.equal(dailyWindow(report).points.length, 31)
  assert.equal(dailyWindow(report).older, true)
  assert.equal(dailyWindow(report, 1).points[0].date, report.from)
  assert.equal(dailyWindow(report, 1).older, false)
})
