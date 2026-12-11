import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { fetchAdminWebsiteTraffic } from '../services/adminService'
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
const shortDate = new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', timeZone: 'Asia/Kolkata' })
const calendarDate = (value, formatter = date) => formatter.format(new Date(`${value}T00:00:00+05:30`))
const clockHour = (hour) => `${String(hour).padStart(2, '0')}:00`
const deviceNames = { mobile: 'Mobile', desktop: 'Desktop', tablet: 'Tablet', unknown: 'Unknown' }

function TrafficTable({ heading, rows }) {
  return (
    <div className="promotions-table-wrap">
      <table>
        <thead><tr><th scope="col">{heading}</th><th scope="col">Page views</th></tr></thead>
        <tbody>
          {rows.map(({ label, key = label, page_views: views }) => (
            <tr key={key}><th scope="row">{label}</th><td>{count.format(views)}</td></tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

function TrafficChart({ title, dimension, rows }) {
  const highest = Math.max(1, ...rows.map((row) => row.page_views))
  const interval = Math.ceil(highest / 4)
  const max = interval * 4
  const last = rows.length - 1
  const spacing = Math.max(1, Math.ceil(last / 4))
  const ticks = [...new Set([0, spacing, spacing * 2, spacing * 3, last])].filter((index) => index <= last)

  return (
    <section className="promotions-panel traffic-chart" aria-label={title}>
      <h2>{title}</h2>
      <div className="traffic-plot" aria-hidden="true">
        <div className="traffic-axis">
          {[4, 3, 2, 1, 0].map((tick) => <span key={tick}>{count.format(tick * interval)}</span>)}
        </div>
        <div className="traffic-plot-data">
          <div className="traffic-bars" style={{ gridTemplateColumns: `repeat(${rows.length}, minmax(0, 1fr))` }}>
            {rows.map(({ key, label, page_views: views }) => (
              <div key={key} className="traffic-bar-slot" title={`${label} · ${count.format(views)} page views`}>
                <span style={{ height: `${views / max * 100}%` }} />
              </div>
            ))}
          </div>
          <div className="traffic-ticks">
            {ticks.map((index) => <span key={index}>{rows[index].tick}</span>)}
          </div>
        </div>
      </div>
      <details>
        <summary>View {title.toLowerCase()} data</summary>
        <TrafficTable heading={dimension} rows={rows} />
      </details>
    </section>
  )
}

function TrafficReport({ data }) {
  const daily = data.daily.map((row) => ({
    ...row, key: row.date, label: calendarDate(row.date), tick: calendarDate(row.date, shortDate),
  }))
  const hourly = data.hourly.map((row) => ({
    ...row, key: row.hour, label: clockHour(row.hour), tick: clockHour(row.hour),
  }))

  return (
    <>
      <p className="traffic-selection">
        <strong>{count.format(data.page_views)} page views</strong>
        <span>{calendarDate(data.from)}{data.from !== data.to && ` – ${calendarDate(data.to)}`} · IST</span>
      </p>
      {!data.page_views && <p className="traffic-empty" role="status">No page views were recorded in this date range.</p>}
      <div className="traffic-grid">
        <TrafficChart title="Daily traffic" dimension="Date" rows={daily} />
        <TrafficChart title="Hourly traffic" dimension="Hour of day (IST)" rows={hourly} />
        <section className="promotions-panel" aria-label="Page-wise traffic">
          <h2>Page-wise traffic</h2>
          {data.pages.length
            ? <TrafficTable heading="Page" rows={data.pages.map((row) => ({ ...row, key: row.page, label: row.name }))} />
            : <p className="traffic-empty">No pages recorded.</p>}
        </section>
        <section className="promotions-panel" aria-label="Device breakdown">
          <h2>Device breakdown</h2>
          <TrafficTable heading="Device" rows={data.devices.map((row) => ({ ...row, label: deviceNames[row.device] }))} />
        </section>
      </div>
    </>
  )
}

export default function AdminWebsiteAnalyticsPage() {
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
          </nav>
        </div>
      </header>
      <div className="promotions-container promotions-content">
        <h1>Website Analytics</h1>
        <p className="traffic-intro">Public website page views · India Standard Time</p>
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
            <button type="button" aria-pressed={selected === 'custom'} onClick={() => selectPeriod('custom')}>
              Custom date range
            </button>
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
        {!awaitingDates && !report && <p role="status">Loading page views…</p>}
        {!awaitingDates && report?.error && (
          <div role="alert" className="traffic-error">
            <p>{report.error}</p>
            <button type="button" className="promotions-button" onClick={() => setRetry((value) => value + 1)}>Retry</button>
          </div>
        )}
        {!awaitingDates && report?.data && <TrafficReport data={report.data} />}
      </div>
    </main>
  )
}
