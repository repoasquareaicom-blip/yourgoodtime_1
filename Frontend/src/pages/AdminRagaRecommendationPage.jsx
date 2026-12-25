import { formatDobDisplay } from '../utils/formatDobDisplay'
import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import { getAdminUser, removeAdminToken, removeAdminUser } from '../utils/auth'
import {
  calculateRagaHoroscope,
  getRagaHistory,
  getRagaHistoryRecord,
  getRagaQuestionContext,
  getRagaRecommendationConfig,
  getRagaRecommendationQuestions,
  loadRagaCompleteTimeline,
  loadRagaHistoryBhukti,
  recalculateRagaHistory,
  recommendDashaBhukti,
  recommendHoroscopeQuestion,
  recommendQuestionBased,
} from '../services/ragaRecommendationService'
import { resolveBirthTimezone } from '../utils/birthTimezone'
import PlaceAutocomplete from '../components/common/PlaceAutocomplete'
import SouthIndianHoroscopeChart from '../components/common/SouthIndianHoroscopeChart'
import RagaHistoryAuditPanel, { AnalyticsSummary } from '../components/admin/RagaHistoryAuditPanel'
import './AdminMusicPage.css'
import './AdminRagaRecommendationPage.css'

const PLANET_LABELS = {
  sun: 'Sun', moon: 'Moon', mars: 'Mars', mercury: 'Mercury', jupiter: 'Jupiter',
  venus: 'Venus', saturn: 'Saturn', rahu: 'Rahu', ketu: 'Ketu',
}
const HOUSES = [1,2,3,4,5,6,7,8,9,10,11,12]

function labelPlanet(code) {
  const k = String(code || '').toLowerCase()
  return PLANET_LABELS[k] || (k ? k.charAt(0).toUpperCase() + k.slice(1) : '-')
}

function lagnaLabel(l) {
  if (!l) return '-'
  const ta = (l.name_ta || '').trim()
  const en = (l.name_en || l.code || '').trim()
  return ta && en ? `${en} (${ta})` : (en || ta)
}

function formatPeriodRange(period) {
  if (!period) return '-'
  const start = period.start_date || (period.start ? String(period.start).slice(0, 10) : '')
  const end = period.end_date || (period.end ? String(period.end).slice(0, 10) : '')
  if (start && end) return `${start} → ${end}`
  if (start) return `From ${start} (end unavailable)`
  if (end) return `Until ${end} (start unavailable)`
  return 'Dates unavailable'
}

function statusLabel(s) {
  if (s === 'current') return 'Current'
  if (s === 'past') return 'Past'
  if (s === 'upcoming') return 'Upcoming'
  return 'Unknown'
}

function ResultCards({ result }) {
  if (!result) return null
  const recs = Array.isArray(result.recommendations) ? result.recommendations : []
  if (!recs.length) return null
  return (
    <div className="raga-lab-cards" aria-label="Recommended ragas">
      {recs.map((r, idx) => (
        <article key={`${r.position}-${r.raga_number}-${idx}`} className="raga-lab-card">
          <p className="raga-lab-card-kicker">Raga {idx + 1}</p>
          <div className="raga-lab-card-num">{r.raga_number}</div>
          <p className="raga-lab-card-name">{r.raga_name_ta || '-'}</p>
          <p className="raga-lab-card-sub">Melakarta #{r.raga_number}</p>
        </article>
      ))}
    </div>
  )
}

function RuleDetails({ result, lagnaMap }) {
  if (!result || !result.found) return null
  const input = result.input || {}
  const rule = result.matched_rule || {}
  const lagna = lagnaMap.get(input.lagna_code) || { name_en: input.lagna_code, name_ta: '' }
  const rows = [['Selected Lagna', lagnaLabel(lagna)]]
  if (result.recommendation_type === 'dasha_bhukti') {
    rows.push(['Current Dasha', `${labelPlanet(input.dasha_lord)} (House ${input.dasha_house})`])
    rows.push(['Current Bhukti', `${labelPlanet(input.bhukti_lord)} (House ${input.bhukti_house})`])
  } else {
    rows.push(['Question', `${input.question_code || '-'} - ${input.question_ta || '-'}`])
    rows.push(['Related House', input.related_house != null ? String(input.related_house) : '-'])
    rows.push(['Relevant Ruling Planet', labelPlanet(input.lord_planet)])
    rows.push(["Planet's Actual House", input.lord_house != null ? String(input.lord_house) : '-'])
  }
  rows.push(['Database Rule ID', rule.id != null ? String(rule.id) : '-'])
  rows.push(['Source Excel Reference', rule.source_excel_reference || (rule.source_serial != null ? `Serial #${rule.source_serial}` : rule.source_excel_row != null ? `Excel row ${rule.source_excel_row}` : '-')])
  return (
    <details className="raga-lab-details">
      <summary>Rule Match Details</summary>
      <div className="raga-lab-details-grid">
        {rows.map(([k, v]) => <div key={k} className="raga-lab-details-row"><span>{k}</span><strong>{v}</strong></div>)}
      </div>
    </details>
  )
}

export default function AdminRagaRecommendationPage() {
  const user = useMemo(() => getAdminUser(), [])
  const [mode, setMode] = useState('manual')
  const [tab, setTab] = useState('dasha')
  const [config, setConfig] = useState(null)
  const [questions, setQuestions] = useState([])
  const [loadingConfig, setLoadingConfig] = useState(true)
  const [configError, setConfigError] = useState('')

  // Manual Dasha
  const [dLagna, setDLagna] = useState('')
  const [dDashaLord, setDDashaLord] = useState('')
  const [dDashaHouse, setDDashaHouse] = useState('')
  const [dBhuktiLord, setDBhuktiLord] = useState('')
  const [dBhuktiHouse, setDBhuktiHouse] = useState('')
  const [dResult, setDResult] = useState(null)
  const [dError, setDError] = useState('')
  const [dLoading, setDLoading] = useState(false)

  // Manual Question
  const [qLagna, setQLagna] = useState('')
  const [qCode, setQCode] = useState('')
  const [qContext, setQContext] = useState(null)
  const [qContextError, setQContextError] = useState('')
  const [qContextLoading, setQContextLoading] = useState(false)
  const [qLordHouse, setQLordHouse] = useState('')
  const [qResult, setQResult] = useState(null)
  const [qError, setQError] = useState('')
  const [qLoading, setQLoading] = useState(false)

  // Birth
  const [bDate, setBDate] = useState('')
  const [bTime, setBTime] = useState('')
  const [bPlaceQuery, setBPlaceQuery] = useState('')
  const [bPlace, setBPlace] = useState(null)
  const [bLoading, setBLoading] = useState(false)
  const [bError, setBError] = useState('')
  const [horoscope, setHoroscope] = useState(null)
  const [bQuestionCode, setBQuestionCode] = useState('')
  const [bQuestionLoading, setBQuestionLoading] = useState(false)
  const [bQuestionError, setBQuestionError] = useState('')
  const [bQuestionResult, setBQuestionResult] = useState(null)
  const [copyMsg, setCopyMsg] = useState('')

  // Timeline / period recommendation (shared by birth + history)
  const [openMahadashas, setOpenMahadashas] = useState({})
  const [bhuktiLoadBusy, setBhuktiLoadBusy] = useState({})
  const [timelineBusy, setTimelineBusy] = useState(false)
  const [timelineError, setTimelineError] = useState('')
  const [periodResult, setPeriodResult] = useState(null)
  const [periodLoading, setPeriodLoading] = useState(false)
  const [periodError, setPeriodError] = useState('')

  // History
  const [historyView, setHistoryView] = useState('horoscope')
  const [hQuery, setHQuery] = useState('')
  const [hPage, setHPage] = useState(1)
  const [hItems, setHItems] = useState([])
  const [hPagination, setHPagination] = useState(null)
  const [hLoading, setHLoading] = useState(false)
  const [hError, setHError] = useState('')
  const [hSelected, setHSelected] = useState(null)
  const [hDetailLoading, setHDetailLoading] = useState(false)
  const [hDetailError, setHDetailError] = useState('')
  const [hRecalcLoading, setHRecalcLoading] = useState(false)
  const [hQuestionCode, setHQuestionCode] = useState('')
  const [hQuestionLoading, setHQuestionLoading] = useState(false)
  const [hQuestionError, setHQuestionError] = useState('')
  const [hQuestionResult, setHQuestionResult] = useState(null)

  useEffect(() => {
    let mounted = true
    setLoadingConfig(true)
    Promise.all([getRagaRecommendationConfig(), getRagaRecommendationQuestions()])
      .then(([cfgRes, qRes]) => { if (!mounted) return; setConfig(cfgRes.data || null); setQuestions(Array.isArray(qRes.data) ? qRes.data : []) })
      .catch((e) => { if (mounted) setConfigError(e?.response?.data?.message || 'Unable to load Raga Recommendation Lab.') })
      .finally(() => { if (mounted) setLoadingConfig(false) })
    return () => { mounted = false }
  }, [])

  const lagnas = useMemo(() => Array.isArray(config?.lagnas) ? config.lagnas : [], [config])
  const lagnaMap = useMemo(() => new Map(lagnas.map(l => [l.code, l])), [lagnas])
  const dashaAvailable = new Set(config?.availability?.dasha_bhukti_lagnas || [])
  const questionAvailable = new Set(config?.availability?.question_lagnas || [])
  const dashaAvailableForSelected = dLagna ? dashaAvailable.has(dLagna) : true
  const questionAvailableForSelected = qLagna ? questionAvailable.has(qLagna) : true
  const resolvedTimezone = useMemo(() => resolveBirthTimezone(bPlace), [bPlace])
  const bDobDisplay = formatDobDisplay(bDate)
  const manualSamePlanet = Boolean(dDashaLord && dDashaLord === dBhuktiLord)

  useEffect(() => {
    let mounted = true
    setQContext(null); setQContextError('')
    if (!qLagna || !qCode) return undefined
    setQContextLoading(true)
    getRagaQuestionContext({ lagna_code: qLagna, question_code: qCode })
      .then((res) => { if (mounted) setQContext(res.data || null) })
      .catch((e) => { if (mounted) setQContextError(e?.response?.data?.message || 'Unable to resolve question context.') })
      .finally(() => { if (mounted) setQContextLoading(false) })
    return () => { mounted = false }
  }, [qLagna, qCode])

  const logout = () => { removeAdminToken(); removeAdminUser(); window.location.href = '/admin-login' }
  const resetDasha = () => { setDLagna(''); setDDashaLord(''); setDDashaHouse(''); setDBhuktiLord(''); setDBhuktiHouse(''); setDResult(null); setDError(''); setCopyMsg('') }
  const resetQuestion = () => { setQLagna(''); setQCode(''); setQContext(null); setQContextError(''); setQLordHouse(''); setQResult(null); setQError(''); setCopyMsg('') }
  const clearHoroscopeResult = () => { setHoroscope(null); setBQuestionCode(''); setBQuestionResult(null); setBQuestionError(''); setBError(''); setCopyMsg(''); setPeriodResult(null); setPeriodError(''); setTimelineError(''); setOpenMahadashas({}) }
  const resetBirth = () => { setBDate(''); setBTime(''); setBPlaceQuery(''); setBPlace(null); clearHoroscopeResult() }

  const onDashaLordChange = (value) => { setDDashaLord(value); setDResult(null); setDError(''); setCopyMsg(''); if (value && value === dBhuktiLord) setDBhuktiHouse(dDashaHouse) }
  const onBhuktiLordChange = (value) => { setDBhuktiLord(value); setDResult(null); setDError(''); setCopyMsg(''); if (value && value === dDashaLord) setDBhuktiHouse(dDashaHouse) }
  const onDashaHouseChange = (value) => { setDDashaHouse(value); setDResult(null); setDError(''); setCopyMsg(''); if (dDashaLord && dDashaLord === dBhuktiLord) setDBhuktiHouse(value) }

  const submitDasha = async (e) => {
    e.preventDefault(); setDError(''); setDResult(null); setCopyMsg('')
    if (!dLagna || !dDashaLord || !dDashaHouse || !dBhuktiLord || !dBhuktiHouse) { setDError('Please select all Dasha & Bhukti fields.'); return }
    if (dDashaLord === dBhuktiLord && dDashaHouse !== dBhuktiHouse) { setDError('When Dasha and Bhukti planets are the same, their natal house positions must also be the same.'); return }
    if (!dashaAvailableForSelected) { setDError('Recommendation data for this Lagnam is not yet available.'); return }
    setDLoading(true)
    try {
      const res = await recommendDashaBhukti({ lagna_code: dLagna, dasha_lord: dDashaLord, dasha_house: Number(dDashaHouse), bhukti_lord: dBhuktiLord, bhukti_house: Number(dBhuktiHouse) })
      setDResult(res.data || null)
      if (res.data && !res.data.found) setDError(res.data.message || 'No exact matching recommendation rule was found.')
    } catch (err) { setDError(err?.response?.data?.message || 'Unable to find recommendation.') }
    finally { setDLoading(false) }
  }

  const submitQuestion = async (e) => {
    e.preventDefault(); setQError(''); setQResult(null); setCopyMsg('')
    if (!qLagna || !qCode || !qLordHouse) { setQError("Please select Lagnam, question and the planet's actual house."); return }
    if (!questionAvailableForSelected) { setQError('Recommendation data for this Lagnam is not yet available.'); return }
    if (qContextError) { setQError(qContextError); return }
    setQLoading(true)
    try {
      const res = await recommendQuestionBased({ lagna_code: qLagna, question_code: qCode, lord_house: Number(qLordHouse) })
      setQResult(res.data || null)
      if (res.data && !res.data.found) setQError(res.data.message || 'No exact matching recommendation rule was found.')
    } catch (err) { setQError(err?.response?.data?.message || 'Unable to find recommendation.') }
    finally { setQLoading(false) }
  }

  const initTimelineOpenState = (timeline) => {
    const next = {}
    for (const md of (timeline?.mahadashas || [])) {
      if (md.status === 'current' || md.lord === timeline?.current_mahadasha_lord) next[md.lord] = true
    }
    if (!Object.keys(next).length && timeline?.mahadashas?.[0]?.lord) next[timeline.mahadashas[0].lord] = true
    setOpenMahadashas(next)
  }

  const submitHoroscope = async (e) => {
    e.preventDefault(); if (bLoading) return
    setBError(''); setHoroscope(null); setBQuestionCode(''); setBQuestionResult(null); setBQuestionError(''); setCopyMsg(''); setPeriodResult(null); setPeriodError(''); setTimelineError('')
    if (!bDate || !bTime || !bPlace || !Number.isFinite(Number(bPlace.latitude)) || !Number.isFinite(Number(bPlace.longitude)) || !resolvedTimezone) {
      setBError('Please enter date of birth, time of birth and select a place from the autocomplete list.'); return
    }
    setBLoading(true)
    try {
      const res = await calculateRagaHoroscope({ date_of_birth: bDate, time_of_birth: bTime, timezone: resolvedTimezone, latitude: Number(bPlace.latitude), longitude: Number(bPlace.longitude), place_of_birth: bPlace.place_name || bPlaceQuery, country: bPlace.country || '', country_code: bPlace.country_code || '' })
      const data = res.data || null
      setHoroscope(data)
      initTimelineOpenState(data?.timeline)
    } catch (err) { setBError(err?.response?.data?.message || 'Unable to calculate horoscope. Please check birth details and try again.') }
    finally { setBLoading(false) }
  }

  const handleBirthQuestionChange = async (code) => {
    setBQuestionCode(code); setBQuestionResult(null); setBQuestionError(''); setCopyMsg('')
    if (!code || !horoscope?.horoscope_context_token) return
    setBQuestionLoading(true)
    try {
      const res = await recommendHoroscopeQuestion({ horoscope_context_token: horoscope.horoscope_context_token, question_code: code })
      setBQuestionResult(res.data || null)
      if (res.data && !res.data.found) setBQuestionError(res.data.message || 'No exact matching recommendation rule was found.')
    } catch (err) { setBQuestionError(err?.response?.data?.message || 'Unable to find question-based recommendation.') }
    finally { setBQuestionLoading(false) }
  }

  // --- History ---
  const loadHistory = async (page = 1, q = hQuery) => {
    setHLoading(true); setHError('')
    try {
      const res = await getRagaHistory({ q: q || undefined, page, per_page: 10 })
      setHItems(Array.isArray(res.data?.items) ? res.data.items : [])
      setHPagination(res.data?.pagination || null)
      setHPage(page)
    } catch (err) { setHError(err?.response?.data?.message || 'Unable to load calculation history.') }
    finally { setHLoading(false) }
  }

  useEffect(() => { if (mode === 'history') loadHistory(1, hQuery) }, [mode]) // eslint-disable-line react-hooks/exhaustive-deps

  const openHistoryRecord = async (id) => {
    setHDetailLoading(true); setHDetailError(''); setHQuestionCode(''); setHQuestionResult(null); setHQuestionError(''); setPeriodResult(null); setPeriodError(''); setTimelineError('')
    try {
      const res = await getRagaHistoryRecord(id)
      setHSelected(res.data || null)
      initTimelineOpenState(res.data?.timeline)
    } catch (err) { setHDetailError(err?.response?.data?.message || 'Unable to load history record.') }
    finally { setHDetailLoading(false) }
  }

  const recalculateSelected = async () => {
    if (!hSelected?.id || hRecalcLoading) return
    setHRecalcLoading(true); setHDetailError('')
    try {
      const res = await recalculateRagaHistory(hSelected.id)
      setHSelected(res.data || null)
      initTimelineOpenState(res.data?.timeline)
      loadHistory(1, hQuery)
    } catch (err) { setHDetailError(err?.response?.data?.message || 'Unable to recalculate horoscope.') }
    finally { setHRecalcLoading(false) }
  }

  const updateRetrievals = (id, retrievals) => {
    if (!retrievals) return
    const update = row => row?.id === id ? { ...row, retrievals } : row
    setHSelected(update)
    setHItems(rows => rows.map(update))
  }

  const handleHistoryQuestionChange = async (code) => {
    setHQuestionCode(code); setHQuestionResult(null); setHQuestionError(''); setCopyMsg('')
    if (!code || !hSelected?.horoscope_context_token) return
    setHQuestionLoading(true)
    try {
      const res = await recommendHoroscopeQuestion({ horoscope_context_token: hSelected.horoscope_context_token, question_code: code })
      updateRetrievals(hSelected.id, res.data?.retrievals)
      setHQuestionResult(res.data || null)
      if (res.data && !res.data.found) setHQuestionError(res.data.message || 'No exact matching recommendation rule was found.')
    } catch (err) { setHQuestionError(err?.response?.data?.message || 'Unable to find question-based recommendation.') }
    finally { setHQuestionLoading(false) }
  }

  // --- Timeline actions (birth/history shared) ---
  const activeTimelineRecord = mode === 'history' ? hSelected : horoscope
  const setActiveTimelineRecord = (updater) => {
    if (mode === 'history') setHSelected(prev => typeof updater === 'function' ? updater(prev) : updater)
    else setHoroscope(prev => typeof updater === 'function' ? updater(prev) : updater)
  }

  const loadBhukti = async (mahaLord) => {
    const rec = activeTimelineRecord
    if (!rec?.id || bhuktiLoadBusy[mahaLord]) return
    setBhuktiLoadBusy(prev => ({ ...prev, [mahaLord]: true })); setTimelineError('')
    try {
      const res = await loadRagaHistoryBhukti(rec.id, { maha_lord: mahaLord })
      setActiveTimelineRecord(prev => prev ? { ...prev, timeline: res.data?.timeline || prev.timeline, api_call_count: res.data?.total_api_call_count ?? prev.api_call_count } : prev)
      if (res.data?.partial_error) setTimelineError(`Bhukti details for ${labelPlanet(mahaLord)} could not be loaded. Saved timeline preserved. (${res.data.partial_error})`)
    } catch (err) { setTimelineError(err?.response?.data?.message || `Unable to load Bhukti details for ${labelPlanet(mahaLord)}.`) }
    finally { setBhuktiLoadBusy(prev => ({ ...prev, [mahaLord]: false })) }
  }

  const loadCompleteTimeline = async () => {
    const rec = activeTimelineRecord
    const remaining = rec?.timeline?.remaining_bhukti_count || 0
    if (!rec?.id || remaining <= 0 || timelineBusy) return
    if (!window.confirm(`Load Bhukti details for ${remaining} remaining Mahadasha period(s)? This will make ${remaining} external AstrologyAPI call(s).`)) return
    setTimelineBusy(true); setTimelineError('')
    try {
      const res = await loadRagaCompleteTimeline(rec.id)
      setActiveTimelineRecord(prev => prev ? { ...prev, timeline: res.data?.timeline || prev.timeline, api_call_count: res.data?.total_api_call_count ?? prev.api_call_count } : prev)
      if (Array.isArray(res.data?.errors) && res.data.errors.length) setTimelineError(res.data.errors.join(' '))
    } catch (err) { setTimelineError(err?.response?.data?.message || 'Unable to load complete timeline.') }
    finally { setTimelineBusy(false) }
  }

  const viewPeriodRagas = async (md, bhukti) => {
    const rec = activeTimelineRecord
    if (!rec?.lagna?.code || !rec?.planet_houses) return
    const lagnaCode = rec.lagna.code
    const dashaHouse = rec.planet_houses[md.lord]
    const bhuktiHouse = rec.planet_houses[bhukti.lord]
    setPeriodLoading(true); setPeriodError(''); setPeriodResult(null); setCopyMsg('')
    try {
      const res = await recommendDashaBhukti({ horoscope_context_token: rec.horoscope_context_token, lagna_code: lagnaCode, dasha_lord: md.lord, dasha_house: dashaHouse, bhukti_lord: bhukti.lord, bhukti_house: bhuktiHouse })
      const data = res.data || null
      if (mode === 'history') updateRetrievals(rec.id, data?.retrievals)
      setPeriodResult(data ? { ...data, _period: { md, bhukti } } : null)
      if (data && !data.found) setPeriodError(data.message || 'No exact matching recommendation rule was found.')
    } catch (err) { setPeriodError(err?.response?.data?.message || 'Unable to find recommendation for selected period.') }
    finally { setPeriodLoading(false) }
  }

  const activeResult = mode === 'birth'
    ? (periodResult || bQuestionResult || horoscope?.dasha_bhukti_recommendation || null)
    : mode === 'history'
      ? (periodResult || hQuestionResult || null)
      : (tab === 'dasha' ? dResult : qResult)

  const copyResult = async () => {
    const r = activeResult
    if (!r || !r.found) return
    const lagna = lagnaMap.get(r.input?.lagna_code)
    const lines = []
    lines.push(`Raga Recommendation Lab (${r.recommendation_type === 'dasha_bhukti' ? 'Dasha & Bhukti' : 'Question Based'})`)
    lines.push(`Lagna: ${lagnaLabel(lagna)}`)
    if (r.recommendation_type === 'dasha_bhukti') {
      lines.push(`Dasha: ${labelPlanet(r.input?.dasha_lord)} (House ${r.input?.dasha_house})`)
      lines.push(`Bhukti: ${labelPlanet(r.input?.bhukti_lord)} (House ${r.input?.bhukti_house})`)
      lines.push(`Source: ${r.matched_rule?.source_excel_reference || ''}`)
    } else {
      lines.push(`Question: ${r.input?.question_code} - ${r.input?.question_ta || ''}`)
      lines.push(`Related House: ${r.input?.related_house}`)
      lines.push(`Ruling Planet: ${labelPlanet(r.input?.lord_planet)}`)
      lines.push(`Planet Actual House: ${r.input?.lord_house}`)
      lines.push(`Source: ${r.matched_rule?.source_excel_reference || ''}`)
    }
    ;(r.recommendations || []).forEach((rec, i) => lines.push(`Raga ${i + 1}: ${rec.raga_number} - ${rec.raga_name_ta}`))
    const text = lines.join('\n')
    try { await navigator.clipboard.writeText(text); setCopyMsg('Result copied.') }
    catch { const ta = document.createElement('textarea'); ta.value = text; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); document.body.removeChild(ta); setCopyMsg('Result copied.') }
    setTimeout(() => setCopyMsg(''), 2000)
  }

  const renderTimeline = (rec) => {
    const timeline = rec?.timeline
    if (!timeline) return <div className="admin-music-status">Timeline is not available. Use Recalculate to fetch a fresh timeline.</div>
    const mds = Array.isArray(timeline.mahadashas) ? timeline.mahadashas : []
    const remaining = timeline.remaining_bhukti_count || 0
    const activeMahaLord = timeline.current_mahadasha_lord_as_of || timeline.current_mahadasha_lord
    const activeBhuktiLord = timeline.current_antardasha_lord_as_of || timeline.current_antardasha_lord
    const warnings = Array.isArray(timeline.warnings) ? timeline.warnings : []
    const timelineState = timeline.timeline_fetched === false
      ? { label: 'Timeline unavailable', cls: 'is-error-pill' }
      : timeline.dates_complete === false
        ? { label: 'Timeline fetched · dates incomplete', cls: 'is-unknown' }
        : { label: 'Timeline fetched · dates complete', cls: 'is-current' }
    return (
      <div className="raga-lab-timeline">
        <div className="raga-lab-timeline-head">
          <div>
            <h4>Vimshottari Dasha Timeline</h4>
            <p className="admin-music-muted" style={{margin:0}}>Mahadasha periods shown from provider timeline. Expand a period to view Bhuktis. No external API call on expand/view when data is loaded.</p>
          </div>
          <div className="raga-lab-timeline-actions">
            <span className={`raga-lab-pill ${timelineState.cls}`}>{timelineState.label}</span>
            <span className="admin-music-muted">Loaded Bhukti: {timeline.loaded_bhukti_count || 0}/{timeline.total_mahadashas || 0}</span>
            {remaining > 0 ? <button type="button" className="admin-row-action" disabled={timelineBusy} onClick={loadCompleteTimeline}>{timelineBusy ? 'Loading...' : `Load Complete Timeline (${remaining})`}</button> : <span className="raga-lab-pill is-ok">All Bhuktis loaded</span>}
          </div>
        </div>
        {timelineError ? <div className="admin-music-status is-error">{timelineError}</div> : null}
        {Array.isArray(timeline.errors) && timeline.errors.length > 0 ? <div className="admin-music-status is-error">{timeline.errors.join(' ')}</div> : null}
        {warnings.length > 0 ? <div className="admin-music-status is-warning"><strong>Timeline date warnings:</strong> {warnings.join(' ')}</div> : null}
        <div className="raga-lab-md-list">
          {mds.map((md) => {
            const open = !!openMahadashas[md.lord]
            const isCurrent = md.status === 'current' || md.lord === activeMahaLord
            return (
              <div key={md.lord} className={`raga-lab-md ${isCurrent ? 'is-current' : ''}`}>
                <button type="button" className="raga-lab-md-toggle" onClick={() => setOpenMahadashas(prev => ({ ...prev, [md.lord]: !prev[md.lord] }))}>
                  <span className="raga-lab-md-main"><strong>{md.lord_label || labelPlanet(md.lord)}</strong><small>House {md.house ?? '-'}</small></span>
                  <span className="raga-lab-md-dates">{formatPeriodRange(md)}</span>
                  <span className={`raga-lab-pill is-${md.status || 'unknown'}`}>{statusLabel(md.status)}</span>
                  <span className="raga-lab-caret">{open ? '▾' : '▸'}</span>
                </button>
                {open && (
                  <div className="raga-lab-md-body">
                    {!md.bhuktis_loaded ? (
                      <div className="raga-lab-bhukti-empty">
                        <span>{md.bhuktis_error || 'Bhukti details not loaded for this Mahadasha.'}</span>
                        <button type="button" className="admin-row-action" disabled={!!bhuktiLoadBusy[md.lord]} onClick={() => loadBhukti(md.lord)}>{bhuktiLoadBusy[md.lord] ? 'Loading...' : (md.bhuktis_error ? 'Retry Load' : 'Load Bhukti Details')}</button>
                      </div>
                    ) : (
                      <div className="raga-lab-planet-table-wrap">
                        <table className="raga-lab-planet-table raga-lab-bhukti-table">
                          <thead><tr><th>Bhukti planet</th><th>Start</th><th>End</th><th>Natal house</th><th>Status</th><th>Action</th></tr></thead>
                          <tbody>
                            {(md.bhuktis || []).map((b, idx) => {
                              const isCurrentBhukti = b.status === 'current' || (!!activeBhuktiLord && md.lord === activeMahaLord && b.lord === activeBhuktiLord)
                              return (
                                <tr key={`${md.lord}-${b.lord}-${idx}`} className={isCurrentBhukti ? 'is-current-row' : ''}>
                                  <td>{b.lord_label || labelPlanet(b.lord)}</td>
                                  <td>{b.start_date || '-'}</td>
                                  <td>{b.end_date || '-'}</td>
                                  <td>{b.house ?? '-'}</td>
                                  <td><span className={`raga-lab-pill is-${b.status || 'unknown'}`}>{statusLabel(b.status)}</span></td>
                                  <td><button type="button" className="admin-row-action" disabled={periodLoading} onClick={() => viewPeriodRagas(md, b)}>View Ragas</button></td>
                                </tr>
                              )
                            })}
                          </tbody>
                        </table>
                      </div>
                    )}
                  </div>
                )}
              </div>
            )
          })}
        </div>
      </div>
    )
  }

  const renderPeriodResult = (rec) => {
    if (periodLoading) return <div className="admin-music-status raga-lab-loading"><span className="raga-lab-spinner" aria-hidden="true" />Finding recommendation for selected period...</div>
    if (periodError) return <div className="admin-music-status is-error">{periodError}</div>
    if (!periodResult?.found) return null
    const p = periodResult._period
    return (
      <div className="raga-lab-result">
        <div className="raga-lab-result-head">
          <div>
            <p className="admin-music-muted" style={{margin:0}}>Selected period recommendation (no API call)</p>
            <h3 className="raga-lab-result-title">Recommended Ragas</h3>
            {p ? <p className="admin-music-muted" style={{margin:'4px 0 0'}}>Dasha: {labelPlanet(p.md.lord)} ({formatPeriodRange(p.md)}) · Bhukti: {labelPlanet(p.bhukti.lord)} ({formatPeriodRange(p.bhukti)})</p> : null}
          </div>
          <div className="admin-music-actions"><button type="button" className="admin-row-action" onClick={copyResult}>Copy Result</button>{copyMsg ? <span className="admin-music-muted">{copyMsg}</span> : null}</div>
        </div>
        <ResultCards result={periodResult} />
        <RuleDetails result={periodResult} lagnaMap={lagnaMap} />
      </div>
    )
  }

  return (
    <div className="admin-shell">
      <aside className="admin-sidebar">
        <div className="admin-sidebar-header"><div className="admin-brand"><span>Your Good Time</span><strong>Admin</strong></div></div>
        <div className="admin-sidebar-menu" data-open="true">
          <nav className="admin-tabs" aria-label="Admin sections">
            <Link to="/admin" className="admin-sidebar-link">← Admin Home</Link>
            <Link to="/admin/music" className="admin-sidebar-link">Music Management</Link>
            <span className="admin-sidebar-link is-active">Raga Recommendation Lab</span>
          </nav>
          <button type="button" className="admin-sidebar-logout" onClick={logout}>Logout</button>
        </div>
      </aside>

      <section className="admin-main">
        <header className="admin-header">
          <div><p>Admin workspace</p><h1>Raga Recommendation Lab</h1></div>
          <div className="admin-user-chip"><span>{user?.name?.charAt(0)?.toUpperCase() || 'A'}</span><div><strong>{user?.name || 'Admin'}</strong><small>{user?.email}</small></div><button type="button" onClick={logout}>Logout</button></div>
        </header>

        {loadingConfig ? <div className="admin-music-status">Loading recommendation data...</div> : null}
        {configError ? <div className="admin-music-status is-error">{configError}</div> : null}

        {config && (
          <section className="admin-panel raga-lab-summary">
            <div className="admin-panel-head"><div><p>Live database coverage</p><h2>Data Availability</h2></div></div>
            <div className="admin-metrics admin-music-metrics">
              {[['Melakarta Ragas', config.counts?.melakarta_ragas], ['Questions', config.counts?.questions], ['Dasha–Bhukti Rules', config.counts?.dasha_bhukti_rules], ['Question Rules', config.counts?.question_rules]].map(([label, value]) => (
                <article key={label} className="admin-metric-card"><div className="admin-metric-copy"><span>{label}</span><strong>{value ?? '-'}</strong></div></article>
              ))}
            </div>
            <div className="raga-lab-availability">
              <p><strong>Dasha–Bhukti available for:</strong> {lagnas.filter(l => dashaAvailable.has(l.code)).map(l => l.name_en).join(', ') || 'None'}</p>
              <p><strong>Question-based available for:</strong> {lagnas.filter(l => questionAvailable.has(l.code)).map(l => l.name_en).join(', ') || 'None'}</p>
            </div>
          </section>
        )}

        <section className="admin-panel">
          <div className="admin-panel-head">
            <div><p>Internal testing tool</p><h2>Recommendation Lookup</h2></div>
            <div className="raga-lab-mode-tabs" role="tablist" aria-label="Input mode">
              {[['manual','Manual Testing'],['birth','Birth Details'],['history','History']].map(([k,label]) => (
                <button key={k} type="button" role="tab" aria-selected={mode===k} className={`raga-lab-tab ${mode===k?'is-active':''}`} onClick={() => { setMode(k); setCopyMsg(''); setPeriodResult(null); setPeriodError('') }}>{label}</button>
              ))}
            </div>
          </div>

          {mode === 'manual' && (
            <>
              <div className="raga-lab-subtabs" role="tablist" aria-label="Recommendation mode">
                <button type="button" role="tab" aria-selected={tab==='dasha'} className={`raga-lab-tab ${tab==='dasha'?'is-active':''}`} onClick={() => { setTab('dasha'); setCopyMsg('') }}>Dasha & Bhukti</button>
                <button type="button" role="tab" aria-selected={tab==='question'} className={`raga-lab-tab ${tab==='question'?'is-active':''}`} onClick={() => { setTab('question'); setCopyMsg('') }}>Question Based</button>
              </div>

              {tab === 'dasha' && (
                <form className="raga-lab-form" onSubmit={submitDasha}>
                  <div className="raga-lab-grid">
                    <label className="admin-music-field"><span>Lagnam</span><select value={dLagna} onChange={e => { setDLagna(e.target.value); setDResult(null); setDError(''); setCopyMsg('') }}><option value="">Select Lagnam</option>{lagnas.map(l => <option key={l.code} value={l.code}>{lagnaLabel(l)}</option>)}</select></label>
                    <label className="admin-music-field"><span>Current Dasha</span><select value={dDashaLord} onChange={e => onDashaLordChange(e.target.value)}><option value="">Select planet</option>{Object.entries(PLANET_LABELS).map(([k,v]) => <option key={k} value={k}>{v}</option>)}</select></label>
                    <label className="admin-music-field"><span>Dasha planet house</span><select value={dDashaHouse} onChange={e => onDashaHouseChange(e.target.value)}><option value="">Select house</option>{HOUSES.map(h => <option key={h} value={h}>House {h}</option>)}</select></label>
                    <label className="admin-music-field"><span>Current Bhukti</span><select value={dBhuktiLord} onChange={e => onBhuktiLordChange(e.target.value)}><option value="">Select planet</option>{Object.entries(PLANET_LABELS).map(([k,v]) => <option key={k} value={k}>{v}</option>)}</select></label>
                    <label className="admin-music-field"><span>Bhukti planet house</span><select value={dBhuktiHouse} disabled={manualSamePlanet} onChange={e => { setDBhuktiHouse(e.target.value); setDResult(null); setDError('') }}><option value="">Select house</option>{HOUSES.map(h => <option key={h} value={h}>House {h}</option>)}</select>{manualSamePlanet ? <small className="admin-music-muted">Synced with Dasha house (same planet)</small> : null}</label>
                  </div>
                  {dLagna && !dashaAvailableForSelected && <div className="admin-music-status is-error">Recommendation data for this Lagnam is not yet available.</div>}
                  <div className="admin-music-form-actions raga-lab-actions"><button type="button" className="admin-row-action" onClick={resetDasha}>Reset</button><button type="submit" className="admin-action-btn" disabled={dLoading || (dLagna !== '' && !dashaAvailableForSelected)}>{dLoading ? 'Finding...' : 'Find Recommended Ragas'}</button></div>
                </form>
              )}

              {tab === 'question' && (
                <form className="raga-lab-form" onSubmit={submitQuestion}>
                  <div className="raga-lab-grid">
                    <label className="admin-music-field"><span>Lagnam</span><select value={qLagna} onChange={e => { setQLagna(e.target.value); setQResult(null); setQError(''); setCopyMsg('') }}><option value="">Select Lagnam</option>{lagnas.map(l => <option key={l.code} value={l.code}>{lagnaLabel(l)}</option>)}</select></label>
                    <label className="admin-music-field raga-lab-span-2"><span>Question</span><select value={qCode} onChange={e => { setQCode(e.target.value); setQResult(null); setQError(''); setCopyMsg('') }}><option value="">Select question</option>{questions.map(q => <option key={q.question_code} value={q.question_code}>{q.question_code} - {q.question_ta}</option>)}</select></label>
                    <label className="admin-music-field"><span>Related house</span><input value={qContext?.related_house != null ? `House ${qContext.related_house}` : (qCode ? (questions.find(q=>q.question_code===qCode)?.related_house ? `House ${questions.find(q=>q.question_code===qCode).related_house}` : '') : '')} readOnly placeholder="Auto" /></label>
                    <label className="admin-music-field"><span>Relevant ruling planet</span><input value={qContext?.lord_planet_label || (qContextLoading ? 'Resolving...' : '')} readOnly placeholder="Auto" /></label>
                    <label className="admin-music-field"><span>Planet's actual house</span><select value={qLordHouse} onChange={e => { setQLordHouse(e.target.value); setQResult(null); setQError(''); setCopyMsg('') }}><option value="">Select house</option>{HOUSES.map(h => <option key={h} value={h}>House {h}</option>)}</select></label>
                  </div>
                  {qLagna && !questionAvailableForSelected && <div className="admin-music-status is-error">Recommendation data for this Lagnam is not yet available.</div>}
                  {qContextError ? <div className="admin-music-status is-error">{qContextError}</div> : null}
                  <div className="admin-music-form-actions raga-lab-actions"><button type="button" className="admin-row-action" onClick={resetQuestion}>Reset</button><button type="submit" className="admin-action-btn" disabled={qLoading || qContextLoading || (qLagna !== '' && !questionAvailableForSelected) || !!qContextError}>{qLoading ? 'Finding...' : 'Find Recommended Ragas'}</button></div>
                </form>
              )}

              {(tab === 'dasha' ? dError : qError) ? <div className="admin-music-status is-error">{tab === 'dasha' ? dError : qError}</div> : null}
              {(tab === 'dasha' ? dLoading : qLoading) ? <div className="admin-music-status">Finding recommended ragas...</div> : null}

              {activeResult?.found && mode === 'manual' && (
                <div className="raga-lab-result">
                  <div className="raga-lab-result-head">
                    <div><p className="admin-music-muted" style={{margin:0}}>Exact rule match found</p><h3 className="raga-lab-result-title">Recommended Ragas</h3></div>
                    <div className="admin-music-actions"><button type="button" className="admin-row-action" onClick={copyResult}>Copy Result</button>{copyMsg ? <span className="admin-music-muted">{copyMsg}</span> : null}</div>
                  </div>
                  <ResultCards result={activeResult} />
                  <RuleDetails result={activeResult} lagnaMap={lagnaMap} />
                </div>
              )}
            </>
          )}

          {mode === 'birth' && (
            <div className="raga-lab-birth">
              <form className="raga-lab-form" onSubmit={submitHoroscope}>
                <div className="raga-lab-grid raga-lab-birth-grid">
                  <label className="admin-music-field">
                    <span>Date of birth</span>
                    <input type="date" value={bDate} max={new Date().toISOString().slice(0, 10)} onChange={e => { setBDate(e.target.value); clearHoroscopeResult() }} />
                    {bDobDisplay ? <small className="raga-lab-dob-display">{bDobDisplay}</small> : null}
                  </label>
                  <label className="admin-music-field"><span>Time of birth</span><input type="time" value={bTime} onChange={e => { setBTime(e.target.value); clearHoroscopeResult() }} /></label>
                  <label className="admin-music-field raga-lab-span-2"><span>Place of birth</span><PlaceAutocomplete value={bPlaceQuery} onChange={(v) => { setBPlaceQuery(v); if (v !== bPlace?.place_name) setBPlace(null); clearHoroscopeResult() }} onSelect={(place) => { setBPlace(place); clearHoroscopeResult() }} /></label>
                </div>
                <div className="raga-lab-birth-meta"><span><strong>Timezone:</strong> {resolvedTimezone || 'Resolve from selected place'}</span><span><strong>Coordinates:</strong> {bPlace ? `${Number(bPlace.latitude).toFixed(4)}, ${Number(bPlace.longitude).toFixed(4)}` : 'Select a place'}</span></div>
                {bError ? <div className="admin-music-status is-error">{bError}</div> : null}
                {bLoading ? <div className="admin-music-status raga-lab-loading"><span className="raga-lab-spinner" aria-hidden="true" />Calculating horoscope from AstrologyAPI...</div> : null}
                <div className="admin-music-form-actions raga-lab-actions"><button type="button" className="admin-row-action" onClick={resetBirth} disabled={bLoading}>Reset</button><button type="submit" className="admin-action-btn" disabled={bLoading}>{bLoading ? 'Calculating...' : 'Calculate Horoscope'}</button></div>
              </form>

              {horoscope && (
                <div className="raga-lab-horoscope">
                  <div className="raga-lab-horoscope-head">
                    <div><p className="admin-music-muted" style={{margin:0}}>Calculated natal chart</p><h3 className="raga-lab-result-title">Horoscope Summary</h3></div>
                    <div className="raga-lab-calc-date"><span>Calculation date</span><strong>{horoscope.calculation_date}</strong><small>Dasha & Bhukti evaluated as of this date ({horoscope.calculation_timezone})</small>{horoscope.history_id ? <small>Saved to history #{horoscope.history_id}</small> : null}</div>
                  </div>
                  <div className="raga-lab-horoscope-grid">
                    <div className="raga-lab-chart-wrap"><SouthIndianHoroscopeChart lagna={horoscope.lagna} positions={horoscope.planetary_positions || []} dashaLord={horoscope.current_dasha?.lord} bhuktiLord={horoscope.current_bhukti?.lord} /></div>
                    <div className="raga-lab-horoscope-info">
                      <div className="raga-lab-info-line"><div><span>Lagnam</span><strong>{lagnaLabel(horoscope.lagna)}</strong></div><div><span>Provider endpoints</span><strong>{horoscope.api_call_count} calls</strong></div></div>
                      <div className="raga-lab-periods">
                        <article><p>Current Mahadasha (at calculation)</p><strong>{labelPlanet(horoscope.current_dasha?.lord)} · House {horoscope.current_dasha?.house ?? '-'}</strong><small>{formatPeriodRange(horoscope.current_dasha)}</small></article>
                        <article><p>Current Antardasha (at calculation)</p><strong>{labelPlanet(horoscope.current_bhukti?.lord)} · House {horoscope.current_bhukti?.house ?? '-'}</strong><small>{formatPeriodRange(horoscope.current_bhukti)}</small></article>
                      </div>
                      <div className="raga-lab-planet-table-wrap"><table className="raga-lab-planet-table"><thead><tr><th>Planet</th><th>Sign</th><th>House</th><th>Degree</th></tr></thead><tbody>{(horoscope.planetary_positions || []).map(p => <tr key={p.planet}><td>{p.label}{p.is_retro ? ' (R)' : ''}</td><td>{p.sign}</td><td>{p.house}</td><td>{p.degree != null ? `${p.degree}°` : '-'}</td></tr>)}</tbody></table></div>
                    </div>
                  </div>

                  {renderTimeline(horoscope)}
                  {renderPeriodResult(horoscope)}

                  <div className="raga-lab-auto-results">
                    {horoscope.dasha_bhukti_availability?.available ? (
                      <>
                        <h4>Automatic Dasha–Bhukti Recommendations (at calculation)</h4>
                        {horoscope.dasha_bhukti_recommendation?.found ? (<><ResultCards result={horoscope.dasha_bhukti_recommendation} /><RuleDetails result={horoscope.dasha_bhukti_recommendation} lagnaMap={lagnaMap} /></>) : <div className="admin-music-status">{horoscope.dasha_bhukti_message || 'No exact matching recommendation rule was found.'}</div>}
                      </>
                    ) : <div className="admin-music-status"><strong>Horoscope calculated successfully.</strong> Recommendation data for this Lagnam is not yet available. Mesham rules are not applied.</div>}
                  </div>

                  <div className="raga-lab-auto-question">
                    <div className="raga-lab-question-head">
                      <div><h4>Automatic Question-Based Recommendations</h4><p className="admin-music-muted" style={{margin:0}}>Select a question; related house, ruling planet and natal house are resolved on the backend without new AstrologyAPI calls.</p></div>
                      <label className="admin-music-field raga-lab-question-select"><span>Question</span><select value={bQuestionCode} onChange={e => handleBirthQuestionChange(e.target.value)} disabled={bQuestionLoading}><option value="">Select question</option>{questions.map(q => <option key={q.question_code} value={q.question_code}>{q.question_code} - {q.question_ta}</option>)}</select></label>
                    </div>
                    {bQuestionLoading ? <div className="admin-music-status raga-lab-loading"><span className="raga-lab-spinner" aria-hidden="true" />Resolving question rule...</div> : null}
                    {bQuestionError ? <div className="admin-music-status is-error">{bQuestionError}</div> : null}
                    {bQuestionResult?.found ? <div className="raga-lab-result"><div className="raga-lab-question-context"><span>Related House: <strong>{bQuestionResult.input?.related_house}</strong></span><span>Ruling Planet: <strong>{labelPlanet(bQuestionResult.input?.lord_planet)}</strong></span><span>Natal House: <strong>{bQuestionResult.input?.lord_house}</strong></span></div><ResultCards result={bQuestionResult} /><RuleDetails result={bQuestionResult} lagnaMap={lagnaMap} /></div> : null}
                  </div>
                </div>
              )}
            </div>
          )}

          {mode === 'history' && (
            <div className="raga-lab-history">
              <div className="raga-lab-subtabs" role="tablist" aria-label="History views">
                {[['horoscope','Horoscope History'],['recommendation','Recommendation History'],['api','API Call History']].map(([k,label]) => (
                  <button key={k} type="button" role="tab" aria-selected={historyView===k} className={`raga-lab-tab ${historyView===k?'is-active':''}`} onClick={() => setHistoryView(k)}>{label}</button>
                ))}
              </div>
              <AnalyticsSummary />
              {historyView === 'recommendation' && <RagaHistoryAuditPanel view="recommendation" lagnas={lagnas} />}
              {historyView === 'api' && <RagaHistoryAuditPanel view="api" lagnas={lagnas} />}
              {historyView === 'horoscope' && (<>
              <div className="raga-lab-history-toolbar">
                <label className="admin-music-field raga-lab-history-search"><span>Search history</span><input value={hQuery} onChange={e => setHQuery(e.target.value)} placeholder="Birthplace or date of birth (YYYY-MM-DD)" /></label>
                <button type="button" className="admin-action-btn" onClick={() => loadHistory(1, hQuery)} disabled={hLoading}>{hLoading ? 'Loading...' : 'Search'}</button>
              </div>
              {hError ? <div className="admin-music-status is-error">{hError}</div> : null}
              <div className="raga-lab-planet-table-wrap">
                <table className="raga-lab-planet-table raga-lab-history-table">
                  <thead><tr><th>Calculated</th><th>Retrievals</th><th>Last retrieved (IST)</th><th>Date of birth</th><th>Time</th><th>Birthplace</th><th>Lagnam</th><th>Dasha (at calc)</th><th>Bhukti (at calc)</th><th>Action</th></tr></thead>
                  <tbody>
                    {hItems.map(item => (
                      <tr key={item.id} className={hSelected?.id === item.id ? 'is-current-row' : ''}>
                        <td>{item.calculated_at_display || '-'}<br /><small>{item.access_source}</small></td>
                        <td>{item.retrievals?.total ?? '-'}</td><td>{item.retrievals?.last_ist || '-'}</td>
                        <td>{item.date_of_birth || '-'}</td>
                        <td>{String(item.time_of_birth || '').slice(0,5) || '-'}</td>
                        <td>{item.place_of_birth || '-'}</td>
                        <td>{lagnaLabel(item.lagna)}</td>
                        <td>{item.dasha_at_calculation || '-'}</td>
                        <td>{item.bhukti_at_calculation || '-'}</td>
                        <td><button type="button" className="admin-row-action" onClick={() => openHistoryRecord(item.id)}>View</button></td>
                      </tr>
                    ))}
                    {!hLoading && hItems.length === 0 ? <tr><td colSpan="10">No calculation history found.</td></tr> : null}
                  </tbody>
                </table>
              </div>
              {hPagination && <div className="raga-lab-history-pager"><span className="admin-music-muted">Page {hPagination.current_page} of {hPagination.last_page} · {hPagination.total} records</span><div className="admin-music-actions"><button type="button" className="admin-row-action" disabled={hLoading || hPagination.current_page <= 1} onClick={() => loadHistory(hPagination.current_page - 1)}>Prev</button><button type="button" className="admin-row-action" disabled={hLoading || hPagination.current_page >= hPagination.last_page} onClick={() => loadHistory(hPagination.current_page + 1)}>Next</button></div></div>}

              {hDetailLoading ? <div className="admin-music-status raga-lab-loading"><span className="raga-lab-spinner" aria-hidden="true" />Loading saved calculation...</div> : null}
              {hDetailError ? <div className="admin-music-status is-error">{hDetailError}</div> : null}

              {hSelected && !hDetailLoading && (
                <div className="raga-lab-horoscope">
                  <div className="raga-lab-horoscope-head">
                    <div><p className="admin-music-muted" style={{margin:0}}>Restored from history (no external API call)</p><h3 className="raga-lab-result-title">Saved Horoscope</h3></div>
                    <div className="raga-lab-calc-date"><span>Original calculation</span><strong>{hSelected.calculated_at_display || hSelected.calculated_at}</strong><small>{hSelected.calculation_timezone}</small><small>API calls recorded: {hSelected.api_call_count ?? 0}</small>
                      {hSelected.retrievals && <><strong>{hSelected.retrievals.total} retrievals</strong>
                        <small>Last retrieved (IST) {hSelected.retrievals.last_ist || '-'}</small>
                        <small>Public {hSelected.retrievals.public} / Admin {hSelected.retrievals.admin}</small>
                        <small>Cache hits {hSelected.retrievals.cache} / New calculations {hSelected.retrievals.new} / Unknown {hSelected.retrievals.unknown}</small></>}</div>
                  </div>
                  <div className="raga-lab-birth-meta"><span><strong>DOB:</strong> {hSelected.birth?.date_of_birth}</span><span><strong>Time:</strong> {String(hSelected.birth?.time_of_birth || '').slice(0,5)}</span><span><strong>Place:</strong> {hSelected.birth?.place_of_birth || '-'}</span><span><strong>Timezone:</strong> {hSelected.birth?.timezone || '-'}</span></div>
                  <div className="raga-lab-horoscope-grid">
                    <div className="raga-lab-chart-wrap"><SouthIndianHoroscopeChart lagna={hSelected.lagna} positions={hSelected.planetary_positions || []} dashaLord={hSelected.active_now?.mahadasha?.lord || hSelected.dasha_at_calculation?.lord} bhuktiLord={hSelected.active_now?.bhukti?.lord || hSelected.bhukti_at_calculation?.lord} /></div>
                    <div className="raga-lab-horoscope-info">
                      <div className="raga-lab-info-line"><div><span>Lagnam</span><strong>{lagnaLabel(hSelected.lagna)}</strong></div><div><span>Source</span><strong>History #{hSelected.id}</strong></div></div>
                      <div className="raga-lab-periods">
                        <article><p>Dasha at original calculation</p><strong>{labelPlanet(hSelected.dasha_at_calculation?.lord)} · House {hSelected.dasha_at_calculation?.house ?? '-'}</strong><small>{formatPeriodRange(hSelected.dasha_at_calculation)}</small></article>
                        <article><p>Bhukti at original calculation</p><strong>{labelPlanet(hSelected.bhukti_at_calculation?.lord)} · House {hSelected.bhukti_at_calculation?.house ?? '-'}</strong><small>{formatPeriodRange(hSelected.bhukti_at_calculation)}</small></article>
                      </div>
                      <div className={`admin-music-status ${hSelected.active_now?.available ? '' : 'is-error'}`} style={{marginTop:0}}>
                        {hSelected.active_now?.available
                          ? <span><strong>Active now (from timeline, {hSelected.active_now.as_of_date}):</strong> {labelPlanet(hSelected.active_now.mahadasha?.lord)} / {labelPlanet(hSelected.active_now.bhukti?.lord)}. This may differ from the original calculation-time period.</span>
                          : <span><strong>Active-now status:</strong> {hSelected.active_now?.reason || 'Unavailable.'}</span>}
                      </div>
                      <div className="raga-lab-planet-table-wrap"><table className="raga-lab-planet-table"><thead><tr><th>Planet</th><th>Sign</th><th>House</th><th>Degree</th></tr></thead><tbody>{(hSelected.planetary_positions || []).map(p => <tr key={p.planet}><td>{p.label}{p.is_retro ? ' (R)' : ''}</td><td>{p.sign}</td><td>{p.house}</td><td>{p.degree != null ? `${p.degree}°` : '-'}</td></tr>)}</tbody></table></div>
                    </div>
                  </div>

                  {renderTimeline(hSelected)}
                  {renderPeriodResult(hSelected)}

                  <div className="raga-lab-auto-question">
                    <div className="raga-lab-question-head">
                      <div><h4>Question-Based Recommendations (restored horoscope)</h4><p className="admin-music-muted" style={{margin:0}}>Uses saved natal houses. No external AstrologyAPI call.</p></div>
                      <label className="admin-music-field raga-lab-question-select"><span>Question</span><select value={hQuestionCode} onChange={e => handleHistoryQuestionChange(e.target.value)} disabled={hQuestionLoading}><option value="">Select question</option>{questions.map(q => <option key={q.question_code} value={q.question_code}>{q.question_code} - {q.question_ta}</option>)}</select></label>
                    </div>
                    {hQuestionLoading ? <div className="admin-music-status raga-lab-loading"><span className="raga-lab-spinner" aria-hidden="true" />Resolving question rule...</div> : null}
                    {hQuestionError ? <div className="admin-music-status is-error">{hQuestionError}</div> : null}
                    {hQuestionResult?.found ? <div className="raga-lab-result"><div className="raga-lab-question-context"><span>Related House: <strong>{hQuestionResult.input?.related_house}</strong></span><span>Ruling Planet: <strong>{labelPlanet(hQuestionResult.input?.lord_planet)}</strong></span><span>Natal House: <strong>{hQuestionResult.input?.lord_house}</strong></span></div><ResultCards result={hQuestionResult} /><RuleDetails result={hQuestionResult} lagnaMap={lagnaMap} /></div> : null}
                  </div>

                  <div className="admin-music-form-actions raga-lab-actions"><button type="button" className="admin-row-action" onClick={recalculateSelected} disabled={hRecalcLoading}>{hRecalcLoading ? 'Recalculating...' : 'Recalculate (new API calls)'}</button><span className="admin-music-muted">Recalculate fetches fresh provider data and saves a new history record.</span></div>
                </div>
              )}
              </>)}
            </div>
          )}
        </section>
      </section>
    </div>
  )
}
