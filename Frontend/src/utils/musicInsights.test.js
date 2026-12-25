import assert from 'node:assert/strict'
import test from 'node:test'
import { createRasiViewTracker, filterByDirector, getDirectorCounts } from './musicInsights.js'

const song = (song_id, music_director_id, music_director_name_en, extra = {}) =>
  ({ song_id, music_director_id, music_director_name_en, ...extra })
const songs = [
  song(1, 10, 'Director A', { is_cinema: true }),
  song(2, 20, 'Director B', { is_cinema: true }),
  song(3, 10, 'Director A', { is_lyricist: true, youtube_url: null }),
  song(3, 10, 'Director A', { is_lyricist: true }),
  song(4, null, null, { is_carnatic: true }),
  song(5, 30, '', { music_director_name_ta: 'இசையமைப்பாளர்', is_cinema: true }),
]

test('counts unique songs by director ID, includes unavailable links and omits unassigned songs', () => {
  const results = getDirectorCounts(songs)
  assert.deepEqual(results[0], { id: 10, name: 'Director A', count: 2 })
  assert.equal(results.length, 3)
  assert.equal(results.find(d => d.id === 30).name, 'இசையமைப்பாளர்')
  assert.equal(results.reduce((sum, d) => sum + d.count, 0), 4)
})

test('counts are category-scoped, director selection can be cleared, and filtering does not mutate the list', () => {
  const cinema = songs.filter(s => s.is_cinema)
  assert.equal(getDirectorCounts(cinema).find(d => d.id === 10).count, 1)
  assert.equal(filterByDirector(cinema, 10).length, 1)
  assert.equal(filterByDirector(cinema, 999).length, 0)
  assert.equal(filterByDirector(cinema, null).length, 3)
  assert.equal(cinema.length, 3)
  assert.deepEqual(getDirectorCounts([]), [])
})

test('initial view and successful Rasi changes are counted, repeated renders and invalid codes are ignored', () => {
  const events = []
  const track = createRasiViewTracker((...args) => events.push(args))
  for (const code of ['', 'invalid code', 'mesham', 'mesham', 'rishabam', 'rishabam', 'mesham']) track(code)
  assert.deepEqual(events, [['mesham', 'INITIAL'], ['rishabam', 'SELECTION'], ['mesham', 'SELECTION']])
  createRasiViewTracker((...args) => events.push(args))('mesham')
  assert.deepEqual(events.at(-1), ['mesham', 'INITIAL'])
})

test('failed analytics do not throw or retry the same view', async () => {
  const events = []
  const track = createRasiViewTracker((...args) => {
    events.push(args)
    if (args[0] === 'mesham') throw new Error('network failure')
    return Promise.reject(new Error('network failure'))
  })
  assert.doesNotThrow(() => { track('mesham'); track('mesham'); track('rishabam') })
  await Promise.resolve()
  assert.deepEqual(events, [['mesham', 'INITIAL'], ['rishabam', 'SELECTION']])
})
