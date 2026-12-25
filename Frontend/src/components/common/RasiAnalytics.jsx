import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { getMusicAnalytics } from '../../services/adminMusicService'
import { rasiAnalyticsParams, sortedRasiViews } from '../../utils/rasiAnalytics'
import './RasiAnalytics.css'

const number = new Intl.NumberFormat('en-IN')
const count = value => number.format(Number(value ?? 0))
const date = new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone: 'Asia/Kolkata' })
const calendarDate = value => date.format(new Date(`${value}T00:00:00+05:30`))

// Separate result state: an analytics failure must not hide page traffic.
function useRasiAnalytics({ from, to, period, enabled = true }) {
  const [retry, setRetry] = useState(0)
  const [result, setResult] = useState(null)
  const { params, reason } = rasiAnalyticsParams(from, to, period)
  const active = enabled && Boolean(params)
  const key = `${from}:${to}:${retry}`

  useEffect(() => {
    if (!active) return
    let current = true
    getMusicAnalytics({ period: 'custom', date_from: from, date_to: to })
      .then(response => {
        if (!current) return
        if (!response?.success || !Array.isArray(response?.data?.rasis)) throw new Error('Invalid analytics response')
        setResult({ key, data: response.data })
      })
      .catch(error => {
        if (!current) return
        setResult({ key, error: error?.response?.data?.message || 'Unable to load Rasi views.' })
      })
    return () => { current = false }
  }, [active, from, to, key])

  const visible = active && result?.key === key ? result : null
  return { data: visible?.data, error: visible?.error, busy: active && !visible, reason, refresh: () => setRetry(n => n + 1) }
}

function AnalyticsStatus({ busy, error, reason, refresh }) {
  if (reason === 'hourly') return <p className="rasi-analytics-note">Rasi views are recorded by date, not by hour. Select Today or another date range to see the breakdown.</p>
  if (reason === 'range') return <p className="rasi-analytics-note">Choose a date range of 366 days or less to view Rasi statistics.</p>
  if (reason === 'missing') return <p className="rasi-analytics-note">Select a valid date range to view Rasi statistics.</p>
  if (busy) return <p className="rasi-analytics-note" role="status">Loading Rasi views…</p>
  if (error) return <div className="rasi-analytics-error" role="alert">{error} <button type="button" className="rasi-analytics-button" onClick={refresh}>Retry</button></div>
  return null
}

export function RasiAnalyticsReport({ from, to, period }) {
  const state = useRasiAnalytics({ from, to, period })
  const [sort, setSort] = useState('views')
  const data = state.data
  const rows = sortedRasiViews(data?.rasis, { sortBy: sort })
  return (
    <section id="music-rasi-analytics" className="promotions-panel rasi-analytics-report" aria-label="Music Rasi analytics">
      <div className="rasi-analytics-header">
        <div><h2>Music · Rasi-wise views</h2><p className="rasi-analytics-note">{data ? `${calendarDate(data.date_from)}${data.date_from !== data.date_to ? ` – ${calendarDate(data.date_to)}` : ''} · IST` : 'Daily Rasi activity · IST'}</p></div>
        {data && <button type="button" className="rasi-analytics-button" onClick={state.refresh}>Refresh</button>}
      </div>
      <AnalyticsStatus {...state} />
      {data && <>
        <div className="rasi-analytics-metrics">
          {[
            ['Music page views', data.music_page_views],
            ['Initial Rasi views', data.initial_views],
            ['Rasi selection views', data.selection_views],
            ['Total Rasi views', data.total_views],
          ].map(([label, value]) => <div className="rasi-analytics-metric" key={label}><span>{label}</span><strong>{count(value)}</strong></div>)}
        </div>
        <p className="rasi-analytics-note">Initial = first loaded Rasi per visit. Selection = change to another Rasi. Total Rasi views are separate from music page views and are not unique visitors.</p>
        {Number(data.total_views) === 0 && <p className="rasi-analytics-note" role="status">No Rasi views recorded in this date range.</p>}
        <div className="rasi-analytics-sort">
          <label>Sort by <select value={sort} onChange={event => setSort(event.target.value)}><option value="views">Most viewed</option><option value="rasi">Rasi order</option></select></label>
        </div>
        <div className="rasi-analytics-table-scroll">
          <table className="rasi-analytics-table">
            <thead><tr><th scope="col">Rasi</th><th scope="col">Initial</th><th scope="col">Selection</th><th scope="col">Total</th><th scope="col">Share of views</th></tr></thead>
            <tbody>{rows.map(row => (
              <tr key={row.id}>
                <th scope="row">{row.zodiac_symbol} {row.name_en || row.name_ta}</th>
                <td>{count(row.initial_views)}</td><td>{count(row.selection_views)}</td><td><strong>{count(row.total_views)}</strong></td>
                <td><div className="rasi-analytics-share"><span className="rasi-analytics-track" aria-hidden="true"><span style={{ width: `${Math.min(100, Math.max(0, Number(row.percentage) || 0))}%` }} /></span><span>{(Number(row.percentage) || 0).toFixed(1)}%</span></div></td>
              </tr>
            ))}</tbody>
          </table>
        </div>
      </>}
    </section>
  )
}

// A lightweight, separate summary for the expandable Music row on the
// dashboard. The caller supplies today's IST date from the traffic API.
export function RasiAnalyticsToday({ today }) {
  const state = useRasiAnalytics({ from: today, to: today, period: 'today' })
  const data = state.data
  const rows = sortedRasiViews(data?.rasis, { onlyViewed: true })
  const max = Math.max(1, ...rows.map(row => Number(row.total_views) || 0))
  return (
    <div className="rasi-analytics-mini">
      <div className="rasi-analytics-mini-head"><strong>Today's Rasi views</strong>{data && <span>{count(data.total_views)} total</span>}</div>
      <AnalyticsStatus {...state} />
      {data && <>
        {rows.length === 0 ? <p className="rasi-analytics-note">No Rasi views recorded today.</p> : <ul className="rasi-analytics-mini-list">{rows.map(row => <li key={row.id}>
          <span>{row.zodiac_symbol} {row.name_en || row.name_ta}</span>
          <span className="rasi-analytics-track" aria-hidden="true"><span style={{ width: `${100 * Number(row.total_views) / max}%` }} /></span>
          <strong>{count(row.total_views)}</strong>
        </li>)}</ul>}
        <p className="rasi-analytics-note">{count(data.initial_views)} initial · {count(data.selection_views)} selection views</p>
      </>}
      <Link className="rasi-analytics-mini-link" to="/admin/website-analytics#music-rasi-analytics">View detailed analytics →</Link>
    </div>
  )
}
