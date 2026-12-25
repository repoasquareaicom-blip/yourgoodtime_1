import { useCallback, useEffect, useState } from 'react'
import SouthIndianHoroscopeChart from '../common/SouthIndianHoroscopeChart'
import {
  getApiHistory,
  getApiHistoryPayload,
  getRagaAnalyticsSummary,
  getRecommendationHistory,
  getRecommendationHistoryRecord,
  validateRecommendation,
  retestRecommendationHistory,
} from '../../services/ragaRecommendationService'

const ACCESS_SOURCES = ['ADMIN_LAB', 'PUBLIC_MUSIC', 'PUBLIC_WEBSITE', 'MOBILE_APP', 'SYSTEM']
const ACTOR_TYPES = ['ADMIN', 'CUSTOMER', 'GUEST']
const INPUT_MODES = ['MANUAL', 'BIRTH_DETAILS']
const ACTION_TYPES = ['DASHA_BHUKTI', 'QUESTION', 'HOROSCOPE_CALCULATION', 'LOAD_BHUKTI', 'LOAD_COMPLETE_TIMELINE', 'RECALCULATE', 'HISTORY_VIEW']
const REC_STATUSES = ['SUCCESS', 'PARTIAL', 'NO_MATCH', 'UNAVAILABLE', 'VALIDATION_ERROR', 'PROVIDER_ERROR', 'SYSTEM_ERROR']
const API_STATUSES = ['SUCCESS', 'FAILED', 'TIMEOUT', 'INVALID_RESPONSE']

const PLANET_LABELS = {
  sun: 'Sun', moon: 'Moon', mars: 'Mars', mercury: 'Mercury', jupiter: 'Jupiter',
  venus: 'Venus', saturn: 'Saturn', rahu: 'Rahu', ketu: 'Ketu',
}

function labelPlanet(code) {
  const k = String(code || '').toLowerCase()
  return PLANET_LABELS[k] || (k ? k.charAt(0).toUpperCase() + k.slice(1) : '-')
}

function statusClass(status) {
  const s = String(status || '').toLowerCase()
  if (s === 'success') return 'is-current'
  if (s === 'partial') return 'is-upcoming'
  if (s === 'no_match' || s === 'unavailable') return 'is-unknown'
  if (s === 'timeout') return 'is-unknown'
  if (s === 'failed' || s.includes('error') || s === 'invalid_response') return 'is-error-pill'
  return ''
}

function JsonBlock({ label, value, defaultOpen = false }) {
  const [copied, setCopied] = useState(false)
  if (value === null || value === undefined) return null
  const text = typeof value === 'string' ? value : JSON.stringify(value, null, 2)
  const copy = async () => {
    try { await navigator.clipboard.writeText(text) } catch { /* ignore */ }
    setCopied(true)
    setTimeout(() => setCopied(false), 1500)
  }
  return (
    <details className="raga-audit-json" open={defaultOpen}>
      <summary>
        <span>{label}</span>
        <button type="button" className="admin-row-action" onClick={(e) => { e.preventDefault(); copy() }}>{copied ? 'Copied' : 'Copy JSON'}</button>
      </summary>
      <pre className="raga-audit-pre">{text}</pre>
    </details>
  )
}

function FilterBar({ filters, onChange, fields, onApply, busy }) {
  return (
    <div className="raga-audit-filters">
      {fields.map((f) => (
        <label key={f.key} className="admin-music-field raga-audit-filter">
          <span>{f.label}</span>
          {f.type === 'select' ? (
            <select value={filters[f.key] || ''} onChange={(e) => onChange(f.key, e.target.value)}>
              <option value="">All</option>
              {f.options.map((o) => <option key={o} value={o}>{f.display ? f.display(o) : o}</option>)}
            </select>
          ) : (
            <input type={f.type || 'text'} value={filters[f.key] || ''} onChange={(e) => onChange(f.key, e.target.value)} placeholder={f.placeholder || ''} />
          )}
        </label>
      ))}
      <button type="button" className="admin-action-btn raga-audit-apply" onClick={onApply} disabled={busy}>{busy ? 'Loading...' : 'Apply'}</button>
    </div>
  )
}

function Pager({ pagination, onPage, busy }) {
  if (!pagination || pagination.last_page <= 1) return null
  return (
    <div className="raga-lab-history-pager">
      <span className="admin-music-muted">Page {pagination.current_page} of {pagination.last_page} · {pagination.total} records</span>
      <div className="admin-music-actions">
        <button type="button" className="admin-row-action" disabled={busy || pagination.current_page <= 1} onClick={() => onPage(pagination.current_page - 1)}>Prev</button>
        <button type="button" className="admin-row-action" disabled={busy || pagination.current_page >= pagination.last_page} onClick={() => onPage(pagination.current_page + 1)}>Next</button>
      </div>
    </div>
  )
}

function AnalyticsSummary({ initialFilters }) {
  const [summary, setSummary] = useState(null)
  const [filters, setFilters] = useState({ from_date: '', to_date: '', access_source: '' })
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async (f) => {
    setBusy(true); setError('')
    try {
      const params = {}
      if (f.from_date) params.from_date = f.from_date
      if (f.to_date) params.to_date = f.to_date
      if (f.access_source) params.access_source = f.access_source
      const res = await getRagaAnalyticsSummary(params)
      setSummary(res.data || null)
    } catch (e) { setError(e?.response?.data?.message || 'Unable to load analytics summary.') }
    finally { setBusy(false) }
  }, [])

  useEffect(() => { load(initialFilters || {}) }, [load]) // eslint-disable-line react-hooks/exhaustive-deps

  const cards = summary ? [
    ['Recommendation attempts', summary.recommendation_attempts],
    ['Successful', summary.successful_recommendations],
    ['No match / unavailable', summary.no_match_or_unavailable],
    ['Errors', summary.errors],
    ['External API calls', summary.total_api_calls],
    ['Avg response time', summary.average_response_time_ms != null ? `${summary.average_response_time_ms} ms` : '-'],
  ] : []

  return (
    <section className="admin-panel raga-audit-analytics">
      <div className="admin-panel-head">
        <div><p>Audit overview</p><h2>Analytics Summary</h2></div>
        <div className="raga-audit-filters raga-audit-analytics-filters">
          <label className="admin-music-field raga-audit-filter"><span>From</span><input type="date" value={filters.from_date} onChange={(e) => setFilters((p) => ({ ...p, from_date: e.target.value }))} /></label>
          <label className="admin-music-field raga-audit-filter"><span>To</span><input type="date" value={filters.to_date} onChange={(e) => setFilters((p) => ({ ...p, to_date: e.target.value }))} /></label>
          <label className="admin-music-field raga-audit-filter"><span>Access source</span>
            <select value={filters.access_source} onChange={(e) => setFilters((p) => ({ ...p, access_source: e.target.value }))}>
              <option value="">All</option>
              {ACCESS_SOURCES.map((s) => <option key={s} value={s}>{s}</option>)}
            </select>
          </label>
          <button type="button" className="admin-row-action" disabled={busy} onClick={() => load(filters)}>{busy ? 'Loading...' : 'Update'}</button>
        </div>
      </div>
      {error ? <div className="admin-music-status is-error">{error}</div> : null}
      {summary ? (
        <>
          <div className="admin-metrics admin-music-metrics">
            {cards.map(([label, value]) => (
              <article key={label} className="admin-metric-card"><div className="admin-metric-copy"><span>{label}</span><strong>{value ?? '-'}</strong></div></article>
            ))}
          </div>
          <p className="admin-music-muted raga-audit-note">
            Recommendation attempts count only Dasha–Bhukti and Question lookups. Horoscope calculations, history views and timeline
            operations are tracked separately. Failed API calls: {summary.failed_api_calls ?? 0}.
          </p>
          {Array.isArray(summary.by_access_source) && summary.by_access_source.length > 0 ? (
            <div className="raga-audit-source-split">
              {summary.by_access_source.map((s) => (
                <span key={s.access_source} className="raga-lab-pill">{s.access_source}: {s.successful}/{s.attempts} successful</span>
              ))}
            </div>
          ) : null}
        </>
      ) : null}
    </section>
  )
}

function VideoCounts({ listing }) {
  return <div>{listing.video_count} videos / {listing.raga_count} ragas ({listing.origin})
    <br /><small>Piano {listing.categories.PIANO} / Classical {listing.categories.CLASSICAL} / Movie {listing.categories.MOVIE}</small>
  </div>
}

const showList = values => values == null ? 'Unavailable' : values.join(', ') || 'None'

function Comparison({ title, data }) {
  return <section>
    <h4>{title}</h4>
    {!data || data.error ? <p>{data?.error || 'No independent snapshot saved.'}</p> : <>
      <strong>{data.matches == null ? 'Video comparison unavailable' : data.matches ? 'Match' : 'Mismatch'}</strong>
      <p>Rule #{data.rule_id} / {data.source} / {data.rule_matches ? 'Rule and order match' : 'Rule or order differs'}</p>
      <p>Expected ragas in order &mdash; {showList(data.raga_numbers)}</p>
      <p>Expected published videos ({data.video_count}) &mdash; {showList(data.video_ids)}</p>
      <p>Missing &mdash; {showList(data.missing)}</p>
      <p>Unexpected &mdash; {showList(data.unexpected)}</p>
      {data.references?.length > 0 && <details><summary>Spreadsheet references</summary>
        {data.references.map(([raga, category, id, source], i) => <p key={i}>#{raga} / {category} / {id} &mdash; {source}</p>)}
      </details>}
    </>}
  </section>
}

function ValidationPanel({ recordId, listing }) {
  const [report, setReport] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const validate = async () => {
    setBusy(true)
    setError('')
    setReport(null)
    try { setReport(await validateRecommendation(recordId)) }
    catch (e) { setError(e.response?.data?.message || 'Validation failed.') }
    finally { setBusy(false) }
  }
  const lookup = report?.lookup
  return <section className="raga-audit-retest" style={{ overflowWrap: 'anywhere' }}>
    <h4>Returned videos</h4>
    {listing ? <>
      <VideoCounts listing={listing} />
      {listing.raga_numbers.filter((n, i, all) => all.indexOf(n) === i).map(n => {
        const counts = listing.by_raga[n]
        return <p key={n}>Raga {n} / Piano {counts.PIANO} / Classical {counts.CLASSICAL} / Movie {counts.MOVIE}</p>
      })}
      <p>{showList(listing.video_ids)}</p>
    </> : <p>Original video IDs and counts unavailable.</p>}
    <button type="button" className="admin-row-action" onClick={validate} disabled={busy}>{busy ? 'Checking...' : 'Validate Recommendation'}</button>
    {error && <p role="alert">{error}</p>}
    {report && <>
      <p>Lagna {lookup.lagna_code} / {lookup.question_code
        ? <>Question {lookup.question_code} / {lookup.lord_planet} in house {lookup.lord_house}</>
        : <>Dasha {lookup.dasha_lord} in house {lookup.dasha_house} / Bhukti {lookup.bhukti_lord} in house {lookup.bhukti_house}</>}</p>
      <p>{report.chart_matches == null ? 'Using saved inputs only.' : report.chart_matches ? 'Saved inputs agree with the horoscope.' : 'Warning: saved inputs differ from the horoscope.'}</p>
      <p>Returned rule #{report.actual.rule_id} / {report.actual.source} / Ragas in order &mdash; {showList(report.actual.raga_numbers)}</p>
      <p>{report.master_changed == null ? 'Master change history unavailable.' : report.master_changed ? 'Master data has changed since retrieval.' : 'No master changes detected.'}</p>
      <div className="raga-audit-retest-compare">
        <Comparison title="At retrieval" data={report.original} />
        <Comparison title="Current master" data={report.current} />
      </div>
    </>}
  </section>
}

function RetestPanel({ recordId, onRetested }) {
  const [result, setResult] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const run = async () => {
    if (busy) return
    setBusy(true); setError('')
    try {
      const res = await retestRecommendationHistory(recordId)
      setResult(res.data || null)
      if (onRetested) onRetested(res.data)
    } catch (e) { setError(e?.response?.data?.message || 'Unable to retest this recommendation.') }
    finally { setBusy(false) }
  }

  const originalRagas = result?.differences?.original_ragas || []
  const retestRagas = result?.differences?.retest_ragas || []
  const changed = result?.differences?.has_differences

  return (
    <div className="raga-audit-retest">
      <button type="button" className="admin-action-btn" onClick={run} disabled={busy}>{busy ? 'Retesting...' : 'Retest Recommendation'}</button>
      <span className="admin-music-muted">Runs saved input against current database rules. No external Astrology API request. Saved as a new history record.</span>
      {error ? <div className="admin-music-status is-error">{error}</div> : null}
      {result ? (
        <div className="raga-audit-retest-compare">
          <div>
            <h5>Original (#{result.original?.history_id})</h5>
            <p className="admin-music-muted" style={{ margin: 0 }}>Status: {result.original?.status || '-'}</p>
            <div className="raga-audit-raga-row">{originalRagas.length ? originalRagas.map((n, i) => <span key={i} className={`raga-lab-pill ${changed && retestRagas[i] !== n ? 'is-diff' : ''}`}>#{n}</span>) : <span className="admin-music-muted">No ragas</span>}</div>
          </div>
          <div>
            <h5>Retest {result.retest?.history_id ? `(new record #${result.retest.history_id})` : ''}</h5>
            <p className="admin-music-muted" style={{ margin: 0 }}>Status: {result.retest?.status || '-'} · {result.retest?.response_time_ms ?? '-'} ms · {result.retest?.api_call_count ?? 0} API calls</p>
            <div className="raga-audit-raga-row">{retestRagas.length ? retestRagas.map((n, i) => <span key={i} className={`raga-lab-pill ${changed && originalRagas[i] !== n ? 'is-diff' : ''}`}>#{n}</span>) : <span className="admin-music-muted">No ragas</span>}</div>
            {result.retest?.error_message ? <div className="admin-music-status is-error">{result.retest.error_message}</div> : null}
          </div>
          <div className="raga-audit-diff-flag">
            {changed
              ? <span className="raga-lab-pill is-error-pill">Differences detected — rule data changed since original</span>
              : <span className="raga-lab-pill is-current">Identical to original recommendation</span>}
          </div>
        </div>
      ) : null}
    </div>
  )
}

function ApiCallRow({ call }) {
  const [open, setOpen] = useState(false)
  const [payload, setPayload] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  const loadPayload = async () => {
    if (busy || payload) return
    setBusy(true); setError('')
    try {
      const res = await getApiHistoryPayload(call.id)
      setPayload(res.data || null)
    } catch (e) { setError(e?.response?.data?.message || 'Unable to load payload.') }
    finally { setBusy(false) }
  }

  return (
    <div className="raga-audit-api-call">
      <button type="button" className="raga-lab-md-toggle" onClick={() => { setOpen((o) => !o); if (!open && !payload && call.payload_available) loadPayload() }}>
        <span className="raga-lab-md-main"><strong>{call.api_name}</strong><small>attempt {call.attempt_no} · {call.provider}</small></span>
        <span className="raga-lab-md-dates">{call.created_at} · {call.response_time_ms ?? '-'} ms · {call.response_size_bytes != null ? `${call.response_size_bytes} B` : '-'}</span>
        <span className={`raga-lab-pill ${statusClass(call.status)}`}>{call.status}{call.http_status ? ` (${call.http_status})` : ''}</span>
        <span className="raga-lab-caret">{open ? '▾' : '▸'}</span>
      </button>
      {open ? (
        <div className="raga-lab-md-body">
          {call.error_message ? <div className="admin-music-status is-error">{call.error_code ? `[${call.error_code}] ` : ''}{call.error_message}</div> : null}
          <p className="admin-music-muted" style={{ margin: '8px 0 4px' }}>Request reference: <code>{call.request_id}</code> · Access source: {call.access_source}</p>
          {busy ? <div className="admin-music-status">Loading payload...</div> : null}
          {error ? <div className="admin-music-status is-error">{error}</div> : null}
          {payload ? (
            <>
              {payload.request_payload_status?.available
                ? <JsonBlock label="Request payload (decrypted)" value={payload.request_payload} />
                : <p className="admin-music-muted">{payload.request_payload_status?.reason || 'Request payload unavailable.'}</p>}
              {payload.response_payload_status?.available
                ? <JsonBlock label="Response payload (decrypted)" value={payload.response_payload} />
                : <p className="admin-music-muted">{payload.response_payload_status?.reason || 'Response payload unavailable.'}</p>}
              {payload.payload_expires_at ? <p className="admin-music-muted">Payload retention expires: {payload.payload_expires_at}</p> : null}
            </>
          ) : !busy && !error && !call.payload_available ? (
            <p className="admin-music-muted">{call.payload_expired ? 'Payload expired per retention policy.' : 'Payload was not captured (full payload capture is disabled or was unavailable).'}</p>
          ) : null}
        </div>
      ) : null}
    </div>
  )
}

function InvestigationDetail({ recordId, lagnaMap, onClose }) {
  const [detail, setDetail] = useState(null)
  const [tab, setTab] = useState('recommendation')
  const [busy, setBusy] = useState(true)
  const [error, setError] = useState('')

  useEffect(() => {
    let mounted = true
    setBusy(true); setError(''); setDetail(null); setTab('recommendation')
    getRecommendationHistoryRecord(recordId)
      .then((res) => { if (mounted) setDetail(res.data || null) })
      .catch((e) => { if (mounted) setError(e?.response?.data?.message || 'Unable to load investigation detail.') })
      .finally(() => { if (mounted) setBusy(false) })
    return () => { mounted = false }
  }, [recordId])

  if (busy) return <div className="admin-music-status raga-lab-loading"><span className="raga-lab-spinner" aria-hidden="true" />Loading investigation detail...</div>
  if (error) return <div className="admin-music-status is-error">{error}</div>
  if (!detail) return null

  const input = detail.input || {}
  const result = detail.result?.dasha_bhukti_recommendation || detail.result || {}
  const horoscope = detail.horoscope || null
  const apiCalls = Array.isArray(detail.api_calls) ? detail.api_calls : []
  const isManual = detail.input_mode === 'MANUAL'
  const lagna = lagnaMap.get(detail.lagna_code) || null
  const lagnaLabel = lagna ? `${lagna.name_en || detail.lagna_code}${lagna.name_ta ? ` (${lagna.name_ta})` : ''}` : (detail.lagna_code || '-')

  return (
    <div className="raga-audit-detail">
      <div className="raga-audit-detail-head">
        <div>
          <p className="admin-music-muted" style={{ margin: 0 }}>Investigation · record #{detail.id} · {detail.created_at} IST</p>
          <h3 className="raga-lab-result-title">{detail.action_type} · <span className={`raga-lab-pill ${statusClass(detail.status)}`}>{detail.status}</span></h3>
          <p className="admin-music-muted" style={{ margin: '4px 0 0' }}>
            {detail.access_source} · {detail.actor_label} · {detail.input_mode} · {detail.api_call_count} API call(s) · {detail.response_time_ms ?? '-'} ms
            {detail.request_id ? <> · ref <code>{detail.request_id}</code></> : null}
          </p>
        </div>
        <button type="button" className="admin-row-action" onClick={onClose}>Close</button>
      </div>

      <div className="raga-lab-subtabs" role="tablist" aria-label="Investigation tabs">
        {[['recommendation', 'Recommendation Details'], ['horoscope', 'Horoscope Data'], ['api', `API Request & Response (${apiCalls.length})`]].map(([k, label]) => (
          <button key={k} type="button" role="tab" aria-selected={tab === k} className={`raga-lab-tab ${tab === k ? 'is-active' : ''}`} onClick={() => setTab(k)}>{label}</button>
        ))}
      </div>

      {tab === 'recommendation' && (
        <div className="raga-audit-tab-body">
          <div className="raga-lab-details-grid">
            <div className="raga-lab-details-row"><span>Action</span><strong>{detail.action_type}</strong></div>
            <div className="raga-lab-details-row"><span>Status</span><strong>{detail.status}</strong></div>
            <div className="raga-lab-details-row"><span>Lagnam</span><strong>{lagnaLabel}</strong></div>
            {detail.question_code ? <div className="raga-lab-details-row"><span>Question</span><strong>{detail.question_code}</strong></div> : null}
            {input.related_house != null ? <div className="raga-lab-details-row"><span>Related house</span><strong>House {input.related_house}</strong></div> : null}
            {result.input?.related_house != null ? <div className="raga-lab-details-row"><span>Related house</span><strong>House {result.input.related_house}</strong></div> : null}
            {(result.input?.lord_planet || input.lord_planet) ? <div className="raga-lab-details-row"><span>Ruling planet</span><strong>{labelPlanet(result.input?.lord_planet || input.lord_planet)}</strong></div> : null}
            {(result.input?.lord_house != null || input.lord_house != null) ? <div className="raga-lab-details-row"><span>Planet natal house</span><strong>House {result.input?.lord_house ?? input.lord_house}</strong></div> : null}
            {(result.input?.dasha_lord || input.dasha_lord) ? <div className="raga-lab-details-row"><span>Dasha</span><strong>{labelPlanet(result.input?.dasha_lord || input.dasha_lord)} (House {result.input?.dasha_house ?? input.dasha_house ?? '-'})</strong></div> : null}
            {(result.input?.bhukti_lord || input.bhukti_lord) ? <div className="raga-lab-details-row"><span>Bhukti</span><strong>{labelPlanet(result.input?.bhukti_lord || input.bhukti_lord)} (House {result.input?.bhukti_house ?? input.bhukti_house ?? '-'})</strong></div> : null}
            <div className="raga-lab-details-row"><span>Matched rule ID</span><strong>{detail.matched_rule_id ?? result.matched_rule?.id ?? '-'}</strong></div>
            <div className="raga-lab-details-row"><span>Excel source reference</span><strong>{result.matched_rule?.source_excel_reference || (result.matched_rule?.source_serial != null ? `Serial #${result.matched_rule.source_serial}` : '-')}</strong></div>
            {detail.horoscope_history_id ? <div className="raga-lab-details-row"><span>Horoscope history</span><strong>#{detail.horoscope_history_id}</strong></div> : null}
          </div>
          {Array.isArray(result.recommendations) && result.recommendations.length > 0 ? (
            <div className="raga-lab-cards" aria-label="Snapshot recommended ragas">
              {result.recommendations.map((r, idx) => (
                <article key={`${r.raga_number}-${idx}`} className="raga-lab-card">
                  <p className="raga-lab-card-kicker">Raga {idx + 1}</p>
                  <div className="raga-lab-card-num">{r.raga_number}</div>
                  <p className="raga-lab-card-name">{r.raga_name_ta || '-'}</p>
                  <p className="raga-lab-card-sub">Melakarta #{r.raga_number}</p>
                </article>
              ))}
            </div>
          ) : <div className="admin-music-status">{result.message || detail.error_message || 'No raga recommendation in this record.'}</div>}
          {detail.error_code || detail.error_message ? (
            <div className="admin-music-status is-error">{detail.error_code ? `[${detail.error_code}] ` : ''}{detail.error_message}</div>
          ) : null}
          {isManual ? <div className="admin-music-status">Manual recommendation — no external Astrology API calls were required.</div> : null}
          <JsonBlock label="Original input parameters (snapshot)" value={input} />
          <JsonBlock label="Recommendation result (snapshot)" value={detail.result} />
          {result.found && <ValidationPanel key={detail.id} recordId={detail.id} listing={detail.retrieval} />}
          {detail.can_retest ? <RetestPanel recordId={detail.id} /> : null}
        </div>
      )}

      {tab === 'horoscope' && (
        <div className="raga-audit-tab-body">
          {horoscope ? (
            <>
              <div className="raga-lab-birth-meta">
                <span><strong>DOB:</strong> {horoscope.birth?.date_of_birth}</span>
                <span><strong>Time:</strong> {String(horoscope.birth?.time_of_birth || '').slice(0, 5)}</span>
                <span><strong>Place:</strong> {horoscope.birth?.place_of_birth || '-'}</span>
                <span><strong>Timezone:</strong> {horoscope.birth?.timezone || '-'}</span>
                <span><strong>Calculated:</strong> {horoscope.calculated_at_display || '-'}</span>
              </div>
              <div className="raga-lab-horoscope-grid">
                <div className="raga-lab-chart-wrap">
                  <SouthIndianHoroscopeChart
                    lagna={horoscope.lagna}
                    positions={horoscope.planetary_positions || []}
                    dashaLord={horoscope.dasha_at_calculation?.lord}
                    bhuktiLord={horoscope.bhukti_at_calculation?.lord}
                  />
                </div>
                <div className="raga-lab-horoscope-info">
                  <div className="raga-lab-periods">
                    <article><p>Dasha at calculation</p><strong>{labelPlanet(horoscope.dasha_at_calculation?.lord)} · House {horoscope.dasha_at_calculation?.house ?? '-'}</strong></article>
                    <article><p>Bhukti at calculation</p><strong>{labelPlanet(horoscope.bhukti_at_calculation?.lord)} · House {horoscope.bhukti_at_calculation?.house ?? '-'}</strong></article>
                  </div>
                  <div className="raga-lab-planet-table-wrap">
                    <table className="raga-lab-planet-table">
                      <thead><tr><th>Planet</th><th>Sign</th><th>House</th><th>Degree</th></tr></thead>
                      <tbody>{(horoscope.planetary_positions || []).map((p) => <tr key={p.planet}><td>{p.label}{p.is_retro ? ' (R)' : ''}</td><td>{p.sign}</td><td>{p.house}</td><td>{p.degree != null ? `${p.degree}°` : '-'}</td></tr>)}</tbody>
                    </table>
                  </div>
                </div>
              </div>
              {horoscope.timeline?.mahadashas?.length ? (
                <details className="raga-audit-json">
                  <summary><span>Dasha–Bhukti timeline (saved, {horoscope.timeline.loaded_bhukti_count || 0}/{horoscope.timeline.total_mahadashas || 0} Bhukti loaded · {horoscope.timeline.dates_complete === false ? 'dates incomplete' : 'dates complete'})</span></summary>
                  {Array.isArray(horoscope.timeline.warnings) && horoscope.timeline.warnings.length > 0 ? (
                    <div className="admin-music-status is-warning" style={{ marginTop: 10 }}><strong>Timeline date warnings:</strong> {horoscope.timeline.warnings.join(' ')}</div>
                  ) : null}
                  <div className="raga-lab-planet-table-wrap">
                    <table className="raga-lab-planet-table">
                      <thead><tr><th>Mahadasha</th><th>House</th><th>Start</th><th>End</th><th>Status</th><th>Bhukti loaded</th></tr></thead>
                      <tbody>
                        {horoscope.timeline.mahadashas.map((md) => {
                          const currentLord = horoscope.timeline.current_mahadasha_lord_as_of || horoscope.timeline.current_mahadasha_lord
                          return (
                            <tr key={md.lord} className={(md.status === 'current' || md.lord === currentLord) ? 'is-current-row' : ''}>
                              <td>{md.lord_label || labelPlanet(md.lord)}</td>
                              <td>{md.house ?? '-'}</td>
                              <td>{md.start_date || '-'}</td>
                              <td>{md.end_date || '-'}</td>
                              <td><span className={`raga-lab-pill is-${md.status || 'unknown'}`}>{md.status || 'unknown'}</span></td>
                              <td>{md.bhuktis_loaded ? `Yes (${(md.bhuktis || []).length})` : 'No'}</td>
                            </tr>
                          )
                        })}
                      </tbody>
                    </table>
                  </div>
                </details>
              ) : <div className="admin-music-status">No timeline data saved with this horoscope.</div>}
            </>
          ) : (
            <div className="admin-music-status">{isManual ? 'Manual recommendation — no horoscope data is associated with this record.' : 'No linked horoscope record is available for this operation.'}</div>
          )}
        </div>
      )}

      {tab === 'api' && (
        <div className="raga-audit-tab-body">
          {apiCalls.length === 0 ? (
            <div className="admin-music-status">{isManual ? 'No external Astrology API calls were required for this operation.' : 'No external Astrology API calls are recorded for this operation reference.'}</div>
          ) : (
            <>
              <p className="admin-music-muted">Provider requests sharing reference <code>{detail.request_id}</code>. Payloads are encrypted at rest and decrypted only here for authorized admins.</p>
              {apiCalls.map((call) => <ApiCallRow key={call.id} call={call} />)}
            </>
          )}
        </div>
      )}
    </div>
  )
}

export default function RagaHistoryAuditPanel({ view, lagnas = [] }) {
  const lagnaMap = new Map(lagnas.map((l) => [l.code, l]))
  const isRec = view === 'recommendation'

  const defaultFilters = isRec
    ? { from_date: '', to_date: '', access_source: '', actor_type: '', input_mode: '', action_type: '', lagna_code: '', status: '', request_id: '', sort: 'created_at', direction: 'desc' }
    : { from_date: '', to_date: '', access_source: '', api_name: '', status: '', request_id: '', horoscope_history_id: '', sort: 'created_at', direction: 'desc' }

  const [filters, setFilters] = useState(defaultFilters)
  const [items, setItems] = useState([])
  const [pagination, setPagination] = useState(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [selectedId, setSelectedId] = useState(null)

  const buildParams = useCallback((f, p) => {
    const params = { page: p, per_page: 10, sort: f.sort, direction: f.direction }
    Object.keys(f).forEach((k) => {
      if (['sort', 'direction'].includes(k)) return
      if (f[k] !== '' && f[k] != null) params[k] = f[k]
    })
    return params
  }, [])

  const load = useCallback(async (f = filters, p = 1) => {
    setBusy(true); setError('')
    try {
      const res = isRec ? await getRecommendationHistory(buildParams(f, p)) : await getApiHistory(buildParams(f, p))
      setItems(Array.isArray(res.data?.items) ? res.data.items : [])
      setPagination(res.data?.pagination || null)
    } catch (e) { setError(e?.response?.data?.message || (isRec ? 'Unable to load recommendation history.' : 'Unable to load API call history.')) }
    finally { setBusy(false) }
  }, [isRec, filters, buildParams])

  useEffect(() => { setSelectedId(null); load(defaultFilters, 1) }, [view]) // eslint-disable-line react-hooks/exhaustive-deps

  const onChange = (key, value) => setFilters((p) => ({ ...p, [key]: value }))

  const recFields = [
    { key: 'from_date', label: 'From date', type: 'date' },
    { key: 'to_date', label: 'To date', type: 'date' },
    { key: 'access_source', label: 'Access source', type: 'select', options: ACCESS_SOURCES },
    { key: 'actor_type', label: 'Actor type', type: 'select', options: ACTOR_TYPES },
    { key: 'input_mode', label: 'Input mode', type: 'select', options: INPUT_MODES },
    { key: 'action_type', label: 'Action', type: 'select', options: ACTION_TYPES },
    { key: 'lagna_code', label: 'Lagnam', type: 'select', options: lagnas.map((l) => l.code), display: (code) => { const l = lagnaMap.get(code); return l ? l.name_en : code } },
    { key: 'status', label: 'Status', type: 'select', options: REC_STATUSES },
    { key: 'request_id', label: 'Request reference', placeholder: 'raga-...' },
    { key: 'sort', label: 'Sort by', type: 'select', options: ['created_at', 'response_time_ms', 'api_call_count', 'status', 'action_type'] },
    { key: 'direction', label: 'Direction', type: 'select', options: ['desc', 'asc'], display: (d) => (d === 'desc' ? 'Newest/highest first' : 'Oldest/lowest first') },
  ]

  const apiFields = [
    { key: 'from_date', label: 'From date', type: 'date' },
    { key: 'to_date', label: 'To date', type: 'date' },
    { key: 'access_source', label: 'Access source', type: 'select', options: ACCESS_SOURCES },
    { key: 'api_name', label: 'API endpoint', placeholder: 'e.g. sub_vdasha' },
    { key: 'status', label: 'Status', type: 'select', options: API_STATUSES },
    { key: 'request_id', label: 'Request reference', placeholder: 'raga-...' },
    { key: 'horoscope_history_id', label: 'Horoscope history ID', placeholder: '#' },
    { key: 'sort', label: 'Sort by', type: 'select', options: ['created_at', 'response_time_ms', 'api_name', 'status'] },
    { key: 'direction', label: 'Direction', type: 'select', options: ['desc', 'asc'], display: (d) => (d === 'desc' ? 'Newest/highest first' : 'Oldest/lowest first') },
  ]

  return (
    <div className="raga-audit-panel">
      <FilterBar filters={filters} onChange={onChange} fields={isRec ? recFields : apiFields} onApply={() => load(filters, 1)} busy={busy} />
      {error ? <div className="admin-music-status is-error">{error}</div> : null}

      {isRec ? (
        <div className="raga-lab-planet-table-wrap">
          <table className="raga-lab-planet-table raga-lab-history-table raga-audit-table">
            <thead>
              <tr><th>Date &amp; time (IST)</th><th>Access source</th><th>Actor</th><th>Input mode</th><th>Type</th><th>Lagnam</th><th>Recommended ragas</th><th>Listed videos</th><th>Status</th><th>API calls</th><th>Response time</th><th>Action</th></tr>
            </thead>
            <tbody>
              {items.map((item) => (
                <tr key={item.id} className={selectedId === item.id ? 'is-current-row' : ''}>
                  <td>{item.created_at || '-'}</td>
                  <td>{item.access_source}</td>
                  <td>{item.actor_label}</td>
                  <td>{item.input_mode}</td>
                  <td>{item.action_type}{item.question_code ? ` · ${item.question_code}` : ''}</td>
                  <td>{item.lagna_code ? (lagnaMap.get(item.lagna_code)?.name_en || item.lagna_code) : '-'}</td>
                  <td>{(item.recommended_ragas || []).length ? (item.recommended_ragas).map((n, i) => <span key={i} className="raga-lab-pill">#{n}</span>) : <span className="admin-music-muted">-</span>}</td>
                  <td>{item.retrieval ? <VideoCounts listing={item.retrieval} /> : item.recommended_ragas?.length ? 'Unavailable' : '-'}</td>
                  <td><span className={`raga-lab-pill ${statusClass(item.status)}`}>{item.status}</span></td>
                  <td>{item.api_call_count}</td>
                  <td>{item.response_time_ms != null ? `${item.response_time_ms} ms` : '-'}</td>
                  <td><button type="button" className="admin-row-action" onClick={() => setSelectedId(item.id)}>View</button></td>
                </tr>
              ))}
              {!busy && items.length === 0 ? <tr><td colSpan="12">No recommendation history found for the current filters.</td></tr> : null}
            </tbody>
          </table>
        </div>
      ) : (
        <div className="raga-lab-planet-table-wrap">
          <table className="raga-lab-planet-table raga-lab-history-table raga-audit-table">
            <thead>
              <tr><th>Date &amp; time (IST)</th><th>Request reference</th><th>Access source</th><th>API endpoint</th><th>Attempt</th><th>HTTP</th><th>Status</th><th>Duration</th><th>Size</th><th>Horoscope #</th><th>Rec #</th><th>Payload</th></tr>
            </thead>
            <tbody>
              {items.map((item) => (
                <tr key={item.id}>
                  <td>{item.created_at || '-'}</td>
                  <td><code className="raga-audit-ref" title={item.request_id}>{String(item.request_id || '').slice(0, 14)}…</code></td>
                  <td>{item.access_source}</td>
                  <td>{item.api_name}</td>
                  <td>{item.attempt_no}</td>
                  <td>{item.http_status ?? '-'}</td>
                  <td><span className={`raga-lab-pill ${statusClass(item.status)}`}>{item.status}</span>{item.error_code ? <small className="admin-music-muted"> {item.error_code}</small> : null}</td>
                  <td>{item.response_time_ms != null ? `${item.response_time_ms} ms` : '-'}</td>
                  <td>{item.response_size_bytes != null ? `${item.response_size_bytes} B` : '-'}</td>
                  <td>{item.horoscope_history_id ?? '-'}</td>
                  <td>{item.recommendation_history_id ?? '-'}</td>
                  <td>{item.payload_available ? <span className="raga-lab-pill is-current">Stored</span> : item.payload_expired ? <span className="raga-lab-pill is-unknown">Expired</span> : <span className="admin-music-muted">Not captured</span>}</td>
                </tr>
              ))}
              {!busy && items.length === 0 ? <tr><td colSpan="12">No API call history found for the current filters.</td></tr> : null}
            </tbody>
          </table>
        </div>
      )}

      <Pager pagination={pagination} onPage={(p) => load(filters, p)} busy={busy} />

      {selectedId ? <InvestigationDetail recordId={selectedId} lagnaMap={lagnaMap} onClose={() => setSelectedId(null)} /> : null}
    </div>
  )
}

export { AnalyticsSummary }
