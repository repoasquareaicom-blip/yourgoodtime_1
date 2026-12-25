import adminApi from './adminApi'

export async function getMusicDashboard() {
  const { data } = await adminApi.get('/admin/music/dashboard')
  return data
}

export async function getMusicFilters() {
  const { data } = await adminApi.get('/admin/music/filters')
  return data
}

export async function getMusicSongs(params = {}) {
  const { data } = await adminApi.get('/admin/music/songs', { params })
  return data
}

export async function getMusicSong(id) {
  const { data } = await adminApi.get(`/admin/music/songs/${id}`)
  return data
}

export async function updateMusicSong(id, payload) {
  const { data } = await adminApi.put(`/admin/music/songs/${id}`, payload)
  return data
}

export async function getMusicRasis() {
  const { data } = await adminApi.get('/admin/music/rasis')
  return data
}

export async function updateMusicRasi(id, payload) {
  const { data } = await adminApi.put(`/admin/music/rasis/${id}`, payload)
  return data
}

export async function getMusicRagas() {
  const { data } = await adminApi.get('/admin/music/ragas')
  return data
}

export async function createMusicRaga(payload) {
  const { data } = await adminApi.post('/admin/music/ragas', payload)
  return data
}

export async function updateMusicRaga(id, payload) {
  const { data } = await adminApi.put(`/admin/music/ragas/${id}`, payload)
  return data
}

export async function getMusicDirectors() {
  const { data } = await adminApi.get('/admin/music/directors')
  return data
}

export async function createMusicDirector(payload) {
  const { data } = await adminApi.post('/admin/music/directors', payload)
  return data
}

export async function updateMusicDirector(id, payload) {
  const { data } = await adminApi.put(`/admin/music/directors/${id}`, payload)
  return data
}

export async function getMusicImportHistory(params = {}) {
  const { data } = await adminApi.get('/admin/music/imports/history', { params })
  return data
}

export async function getMusicImportHistoryItem(id) {
  const { data } = await adminApi.get(`/admin/music/imports/history/${id}`)
  return data
}

export function downloadMusicImportErrorsUrl(id) {
  const base = (import.meta.env.VITE_API_URL || '').replace(/\/$/, '')
  return `${base}/admin/music/imports/history/${id}/errors`
}

export async function downloadMusicTemplate(rasiId) {
  const response = await adminApi.post('/admin/music/imports/template', { rasi_id: rasiId }, { responseType: 'blob' })
  return response
}

export async function validateMusicImport(formData) {
  const { data } = await adminApi.post('/admin/music/imports/validate', formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
  })
  return data
}

export async function confirmMusicImport(payload) {
  const { data } = await adminApi.post('/admin/music/imports/confirm', payload)
  return data
}

export async function getMusicAnalytics(params = {}) {
  const { data } = await adminApi.get('/admin/music/analytics', { params })
  return data
}
