// All counts are scoped to the unique published songs already returned for this Rasi.
export function getDirectorCounts(songs) {
  const directors = new Map()
  const seenSongs = new Set()
  for (const song of songs) {
    const songId = Number(song?.song_id)
    const id = Number(song?.music_director_id)
    const name = String(song?.music_director_name_en || '').trim()
      || String(song?.music_director_name_ta || '').trim()
    if (!songId || !id || !name || seenSongs.has(songId)) continue
    seenSongs.add(songId)
    const director = directors.get(id) || { id, name, count: 0 }
    director.count++
    directors.set(id, director)
  }
  return [...directors.values()].sort((a, b) => b.count - a.count || a.name.localeCompare(b.name) || a.id - b.id)
}

export function filterByDirector(songs, directorId) {
  return directorId ? songs.filter(song => Number(song.music_director_id) === Number(directorId)) : songs
}

// One instance per MusicPage mount. Call only after the selected collection loads
// successfully. Re-renders, retries of the same collection, and search don't count.
export function createRasiViewTracker(sendView) {
  let previousCode = ''
  return (code) => {
    if (typeof code !== 'string' || !/^[a-z]{3,30}$/.test(code) || code === previousCode) return
    const viewType = previousCode ? 'SELECTION' : 'INITIAL'
    previousCode = code
    // Analytics must never block or break browsing; no retry after an uncertain result.
    try {
      void Promise.resolve(sendView(code, viewType)).catch(() => {})
    } catch { /* best effort */ }
  }
}
