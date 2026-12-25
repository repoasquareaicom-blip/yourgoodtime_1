import api from './api'

// v2 ignores cached v1 enablement flags from before music became permanent.
// Legacy flags may still be present in the API response for compatibility, but
// no frontend component uses them to hide the banner, navigation or music page.
const CONFIG_CACHE_KEY = 'ygt_music_config_v2'
const CONFIG_TTL_MS = 60 * 1000

function readCachedConfig() {
  try {
    const raw = window.sessionStorage.getItem(CONFIG_CACHE_KEY)
    if (!raw) return null
    const parsed = JSON.parse(raw)
    if (!parsed || typeof parsed !== 'object') return null
    if (!parsed.cachedAt || (Date.now() - parsed.cachedAt) > CONFIG_TTL_MS) return null
    return parsed.data || null
  } catch {
    return null
  }
}

function writeCachedConfig(data) {
  try {
    window.sessionStorage.setItem(CONFIG_CACHE_KEY, JSON.stringify({ cachedAt: Date.now(), data }))
  } catch {
    // ignore
  }
}

export async function getMusicConfig({ force = false } = {}) {
  if (!force) {
    const cached = readCachedConfig()
    if (cached) return cached
  }
  const response = await api.get('/music/config')
  const data = response.data?.data || {}
  writeCachedConfig(data)
  return data
}

export async function getMusicRasis() {
  const response = await api.get('/music/rasis')
  return Array.isArray(response.data?.data) ? response.data.data : []
}

export async function getMusicRasi(rasiCode) {
  const response = await api.get(`/music/rasis/${encodeURIComponent(rasiCode)}`)
  return response.data?.data || null
}

export async function getMusicRasiSongs(rasiCode, { search = '', directorId = '' } = {}) {
  const params = {}
  if (search && String(search).trim()) params.search = String(search).trim()
  if (directorId) params.director_id = directorId
  const response = await api.get(`/music/rasis/${encodeURIComponent(rasiCode)}/songs`, { params })
  return response.data?.data || { rasi: null, filters: {}, directors: [], songs: [] }
}

export async function getMusicBannerMessages() {
  const response = await api.get('/music/banner-messages')
  return response.data?.data || { rotation_enabled: false, interval_seconds: 6, messages: [] }
}

export function getMusicRasiLabel(rasi, languageCode) {
  if (!rasi) return ''
  const ta = (rasi.name_ta || '').trim()
  const en = (rasi.name_en || rasi.code || '').trim()
  if (languageCode === 'ta' && ta) return ta
  return en || ta
}

export function getMusicRasiOptionLabel(rasi) {
  const en = (rasi?.name_en || '').trim()
  const ta = (rasi?.name_ta || '').trim()
  if (en && ta) return `${ta} – ${en}`
  return en || ta || rasi?.code || ''
}

export function pickLang(languageCode, taValue, enValue) {
  const ta = (taValue ?? '').toString().trim()
  const en = (enValue ?? '').toString().trim()
  if (languageCode === 'ta' && ta) return ta
  return en || ta
}

// Do not use the authenticated Axios interceptor for anonymous traffic events.
export async function recordMusicRasiView(rasiCode, viewType) {
  const base = String(api.defaults.baseURL || '/api').replace(/\/$/, '')
  try {
    await fetch(`${base}/music/rasi-view`, {
      method: 'POST',
      credentials: 'omit',
      referrerPolicy: 'no-referrer',
      keepalive: true,
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ rasi_code: rasiCode, view_type: viewType }),
    })
  } catch {
    // Analytics is best effort; never interrupt music browsing.
  }
}
