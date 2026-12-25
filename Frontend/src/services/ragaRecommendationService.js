import adminApi from './adminApi'

export async function getRagaRecommendationConfig() {
  const { data } = await adminApi.get('/admin/raga-recommendations/config')
  return data
}

export async function getRagaRecommendationQuestions() {
  const { data } = await adminApi.get('/admin/raga-recommendations/questions')
  return data
}

export async function getRagaQuestionContext(params) {
  const { data } = await adminApi.get('/admin/raga-recommendations/question-context', { params })
  return data
}

export async function recommendDashaBhukti(payload) {
  const { data } = await adminApi.post('/admin/raga-recommendations/dasha-bhukti', payload)
  return data
}

export async function recommendQuestionBased(payload) {
  const { data } = await adminApi.post('/admin/raga-recommendations/question', payload)
  return data
}

export async function calculateRagaHoroscope(payload) {
  const { data } = await adminApi.post('/admin/raga-recommendations/horoscope', payload, {
    timeout: 120000,
  })
  return data
}

export async function recommendHoroscopeQuestion(payload) {
  const { data } = await adminApi.post('/admin/raga-recommendations/horoscope-question', payload)
  return data
}

export async function getRagaHistory(params) {
  const { data } = await adminApi.get('/admin/raga-recommendations/history', { params })
  return data
}

export async function getRagaHistoryRecord(id) {
  const { data } = await adminApi.get(`/admin/raga-recommendations/history/${id}`)
  return data
}

export async function loadRagaHistoryBhukti(id, payload) {
  const { data } = await adminApi.post(`/admin/raga-recommendations/history/${id}/load-bhukti`, payload, { timeout: 120000 })
  return data
}

export async function loadRagaCompleteTimeline(id) {
  const { data } = await adminApi.post(`/admin/raga-recommendations/history/${id}/load-complete-timeline`, {}, { timeout: 180000 })
  return data
}

export async function recalculateRagaHistory(id) {
  const { data } = await adminApi.post(`/admin/raga-recommendations/history/${id}/recalculate`, {}, { timeout: 120000 })
  return data
}

export async function getRecommendationHistory(params) {
  const { data } = await adminApi.get('/admin/raga-recommendations/recommendation-history', { params })
  return data
}

export async function getRecommendationHistoryRecord(id) {
  const { data } = await adminApi.get(`/admin/raga-recommendations/recommendation-history/${id}`)
  return data
}

export async function validateRecommendation(id) {
  const { data } = await adminApi.get('/admin/raga-recommendations/recommendation-history/' + id + '/validate')
  return data.data
}

export async function retestRecommendationHistory(id) {
  const { data } = await adminApi.post(`/admin/raga-recommendations/recommendation-history/${id}/retest`, {}, { timeout: 60000 })
  return data
}

export async function getApiHistory(params) {
  const { data } = await adminApi.get('/admin/raga-recommendations/api-history', { params })
  return data
}

export async function getApiHistoryPayload(id) {
  const { data } = await adminApi.get(`/admin/raga-recommendations/api-history/${id}/payload`, { timeout: 60000 })
  return data
}

export async function getRagaAnalyticsSummary(params) {
  const { data } = await adminApi.get('/admin/raga-recommendations/analytics-summary', { params })
  return data
}
