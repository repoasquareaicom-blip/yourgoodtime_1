import MusicAnalytics from '../components/common/MusicRetrievalTotals'
import { useEffect, useRef, useState } from 'react'
import { Link, useLocation } from 'react-router-dom'
import { TodayPageTrafficTable, TrafficChart, TrafficTable, WebsiteTrafficTimeline } from '../components/common/WebsiteTrafficChart'
import { RasiAnalyticsReport } from '../components/common/RasiAnalytics'
import { fetchAdminWebsiteTraffic } from '../services/adminService'
import { trafficPeriods } from '../utils/websiteTraffic'
import './AdminPromotionsPage.css'
import './AdminWebsiteAnalyticsPage.css'

const periods = [
  ['today', 'Today'],
  ['yesterday', 'Yesterday'],
  ['last7', 'Last 7 days'],
  ['last30', 'Last 30 days'],
]
const count = new Intl.NumberFormat('en-IN')
const date = new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone: 'Asia/Kolkata' })
const calendarDate = (value) => date.format(new Date(`${value}T00:00:00+05:30`))
const clockHour = (hour) => `${String(hour).padStart(2, '0')}:00`
const deviceNames = { mobile: 'Mobile', desktop: 'Desktop', tablet: 'Tablet', unknown: 'Unknown' }

function TrafficReport({ data, period }) {
  const hourly = data.hourly.map((row) => ({
    ...row, key: row.hour, label: clockHour(row.hour), tick: clockHour(row.hour),
  }))

  return (
    <>
      <p className="traffic-selection">
        <strong>{count.format(data.page_views)} page views</strong>
        <strong>{count.format(data.registrations)} registered users</strong>
        <span>{calendarDate(data.from)}{data.from !== data.to && ` – ${calendarDate(data.to)}`} · IST</span>
      </p>
      {!data.page_views && <p className="traffic-empty" role="status">No page views were recorded in this date range.</p>}
      <div className="traffic-grid">
        <WebsiteTrafficTimeline title="Website traffic" data={data} period={period} />
        {period !== 'today' && period !== 'last_hour' && <TrafficChart title="Page views by hour of day" dimension="Hour of day (IST)" rows={hourly} />}
        <section className="promotions-panel" aria-label="Page-wise traffic">
          <h2>Page-wise traffic</h2>
          {data.pages.length === 0 ? <p className="traffic-empty">No pages recorded.</p> : period === 'today' ? (
            <TodayPageTrafficTable pages={data.pages} />
          ) : <TrafficTable heading="Page" rows={data.pages.map((row) => ({ ...row, key: row.page, label: row.name }))} />}
        </section>
        <section className="promotions-panel" aria-label="Device breakdown">
          <h2>Device breakdown</h2>
          <TrafficTable heading="Device" rows={data.devices.map((row) => ({ ...row, label: deviceNames[row.device] }))} />
        </section>
      </div>
      <RasiAnalyticsReport from={data.from} to={data.to} period={period} />
    </>
  )
}

export default function AdminWebsiteAnalyticsPage() {
  const { hash } = useLocation()
  const scrolledToRasi = useRef(false)
  const [selected, setSelected] = useState('last7')
  const [filters, setFilters] = useState({ period: 'last7' })
  const [summary, setSummary] = useState(null)
  const [dates, setDates] = useState({ from: '', to: '' })
  const [result, setResult] = useState(null)
  const [retry, setRetry] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    fetchAdminWebsiteTraffic(filters, controller.signal).then((data) => {
      if (controller.signal.aborted) return
      setSummary({ today: data.today, counts: data.summary })
      setResult({ filters, retry, data })
    }).catch((error) => {
      if (controller.signal.aborted) return
      const response = error.response
      const showMessage = response?.status === 422 || response?.data?.code === 'website_traffic_setup_required'
      setResult({ filters, retry, error: (showMessage && response.data.message) || 'Unable to load website analytics.' })
    })
    return () => controller.abort()
  }, [filters, retry])

  const report = result?.filters === filters && result.retry === retry ? result : null
  const awaitingDates = selected === 'custom' && filters.period !== 'custom'

  useEffect(() => {
    if (hash !== '#music-rasi-analytics') {
      scrolledToRasi.current = false
      return
    }
    if (!awaitingDates && report?.data && !scrolledToRasi.current) {
      const section = document.getElementById('music-rasi-analytics')
      if (section) {
        section.scrollIntoView({ block: 'start' })
        scrolledToRasi.current = true
      }
    }
  }, [hash, report?.data, awaitingDates])

  function selectPeriod(period) {
    setSelected(period)
    if (period !== 'custom' && filters.period !== period) setFilters({ period })
  }

  return (
    <main className="promotions-page traffic-page">
      <header className="promotions-topbar">
        <div className="promotions-container promotions-topbar-inner">
          <Link className="promotions-brand" to="/admin">Your Good Time</Link>
          <nav aria-label="Admin sections">
            <Link to="/admin">Dashboard</Link>
            <Link to="/admin/email">Email</Link>
            <Link to="/admin/promotions">Promotions</Link>
            <Link to="/admin/payment-transactions">Payment Transactions</Link>
            <Link to="/admin/website-analytics" aria-current="page">Website Analytics</Link>
        <Link to="/admin/music">Music Management</Link>
        <Link to="/admin/raga-recommendations">Raga Recommendation Lab</Link>
          </nav>
        </div>
      </header>
      <div className="promotions-container promotions-content">
        <h1>Website Analytics</h1>
        <p className="traffic-intro">Page views and registrations · India Standard Time</p>
        <div className="traffic-periods" aria-label="Page views by period" role="group">
          {periods.map(([period, label]) => (
            <button type="button" key={period} aria-pressed={selected === period} onClick={() => selectPeriod(period)}>
              <span>{label}</span>
              <strong>{summary ? count.format(summary.counts[period]) : '–'}</strong>
              <span>Page views</span>
            </button>
          ))}
        </div>
        <div className="traffic-filters">
          <div className="promotions-ranges">
            {trafficPeriods.filter(([period]) => !periods.some(([key]) => key === period)).map(([period, label]) => (
              <button type="button" key={period} aria-pressed={selected === period} onClick={() => selectPeriod(period)}>
                {label}
              </button>
            ))}
          </div>
          {selected === 'custom' && (
            <form className="promotions-dates" onSubmit={(event) => {
              event.preventDefault()
              setFilters({ period: 'custom', ...dates })
            }}>
              <label>From<input type="date" value={dates.from} max={dates.to || summary?.today}
                onChange={(event) => setDates({ ...dates, from: event.target.value })} required /></label>
              <label>To<input type="date" value={dates.to} min={dates.from || undefined} max={summary?.today}
                onChange={(event) => setDates({ ...dates, to: event.target.value })} required /></label>
              <button type="submit" className="promotions-button promotions-button-primary">Apply dates</button>
            </form>
          )}
        </div>
        {awaitingDates && <p role="status">Choose a start and end date.</p>}
        {!awaitingDates && !report && <p role="status">Loading website analytics…</p>}
        {!awaitingDates && report?.error && (
          <div role="alert" className="traffic-error">
            <p>{report.error}</p>
            <button type="button" className="promotions-button" onClick={() => setRetry((value) => value + 1)}>Retry</button>
          </div>
        )}
        {!awaitingDates && report?.data && <TrafficReport data={report.data} period={filters.period} />}
        <MusicAnalytics />
      </div>
    </main>
  )
}
