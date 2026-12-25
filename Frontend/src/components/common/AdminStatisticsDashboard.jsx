import MusicAnalytics from './MusicRetrievalTotals'
import { useEffect, useMemo, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import { adminEmailCohorts, fetchAdminEmailRecipients, fetchAdminStatistics, fetchAdminWebsiteTraffic, fetchRecentAdminPayments } from '../../services/adminService'
import { formatCalendarDate } from '../../utils/birthDetails'
import { trafficPeriods } from '../../utils/websiteTraffic'
import { TodayPageTrafficTable, WebsiteTrafficTimeline } from './WebsiteTrafficChart'
import './AdminStatisticsDashboard.css'

const series = [
  { key: 'registrations', label: 'Registered users', color: '#245bc5' },
  { key: 'future_predictions', label: 'Future predictions', color: '#7947b9' },
  { key: 'temple_remedies', label: 'Temple remedies', color: '#aa550f' },
  { key: 'appointments', label: 'Talk to Astrologer', color: '#087e73' },
]

const periods = [
  ['all', 'All time'],
  ['today', 'Today'],
  ['week', 'This week'],
  ['month', 'This month'],
  ['year', 'This year'],
  ['custom', 'Custom date range'],
]

const serviceNames = {
  future_prediction: 'Future Prediction',
  temple_remedy: 'Temple Remedy',
  appointment: 'Talk to Astrologer',
}

const providerNames = {
  razorpay: 'Razorpay',
  manual_gpay_qr: 'Manual QR',
  manual_prediction: 'Manual prediction',
}

const timeZone = 'Asia/Kolkata'
const count = new Intl.NumberFormat('en-IN')
const shortDate = new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', timeZone })
const fullDate = new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone })
const monthDate = new Intl.DateTimeFormat('en-IN', { month: 'short', year: 'numeric', timeZone })
const hourDate = new Intl.DateTimeFormat('en-IN', { hour: 'numeric', timeZone })
const paymentDate = new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone })
const birthdaysToday = { cohort: 'birthdays-today' }
const birthdaysTomorrow = { cohort: 'birthdays-tomorrow' }
const customerEmailSummary = { cohort: 'recent', summary: 1, limit: 1 }
const emailFollowUpCohorts = new Set(['unsent', 'today-unsent', 'birthdays-today'])
const websiteToday = { period: 'today' }
const recentUserLimits = [10, 25, 100]

function reportDate(value) {
  return new Date(value.length === 10 ? `${value}T00:00:00+05:30` : `${value.replace(' ', 'T')}+05:30`)
}

function pointLabel(value, unit, detailed = false) {
  if (unit === 'year') return value.slice(0, 4)
  const date = reportDate(value)
  if (unit === 'hour') return detailed ? `${fullDate.format(date)}, ${hourDate.format(date)}` : hourDate.format(date)
  if (unit === 'month') return monthDate.format(date)
  return (detailed ? fullDate : shortDate).format(date)
}

function useReport(fetchReport, input) {
  const [state, setState] = useState({ input, data: null, error: '' })
  const [attempt, setAttempt] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    setState({ input, data: null, error: '' })
    fetchReport(input, controller.signal)
      .then((data) => {
        if (!controller.signal.aborted) setState({ input, data, error: '' })
      })
      .catch((error) => {
        if (!controller.signal.aborted) setState({ input, data: null, error: error.response?.data?.message || 'Unable to load this report.' })
      })
    return () => controller.abort()
  }, [attempt, fetchReport, input])

  return {
    data: state.input === input ? state.data : null,
    error: state.input === input ? state.error : '',
    retry: () => setAttempt((current) => current + 1),
  }
}

function ReportStatus({ error, retry, loading }) {
  return error ? (
    <div className="admin-statistics-status" role="alert">
      <p>{error}</p>
      <button type="button" onClick={retry}>Retry</button>
    </div>
  ) : <p className="admin-statistics-status" role="status">{loading}</p>
}

const plot = { left: 42, right: 16, top: 20, bottom: 26 }

function xPosition(index, length, width) {
  const usable = width - plot.left - plot.right
  return length > 1 ? plot.left + index * usable / (length - 1) : plot.left + usable / 2
}

function axisStep(points) {
  const maximum = points.reduce((highest, point) => Math.max(highest, ...series.map(({ key }) => point[key])), 0)
  const target = Math.max(1, maximum / 4)
  const magnitude = 10 ** Math.floor(Math.log10(target))
  return [1, 2, 5, 10].find((step) => step * magnitude >= target) * magnitude
}

function ActivityChart({ points, unit }) {
  const canvasRef = useRef(null)
  const [selection, setSelection] = useState(null)
  const selected = selection ?? points.length - 1
  const point = points[selected]
  const step = axisStep(points)

  useEffect(() => {
    const canvas = canvasRef.current
    const draw = () => {
      const { width, height } = canvas.getBoundingClientRect()
      if (width <= plot.left + plot.right) return
      const dpr = window.devicePixelRatio || 1
      canvas.width = Math.round(width * dpr)
      canvas.height = Math.round(height * dpr)
      const ctx = canvas.getContext('2d')
      if (!ctx) return
      ctx.scale(dpr, dpr)
      ctx.font = '11px system-ui, sans-serif'
      const baseline = height - plot.bottom
      const y = (value) => baseline - value * (baseline - plot.top) / (step * 4)

      ctx.textAlign = 'right'
      ctx.textBaseline = 'middle'
      ctx.fillStyle = '#516078'
      ctx.strokeStyle = '#e1e8f1'
      for (let tick = 0; tick <= 4; tick++) {
        const position = y(tick * step)
        ctx.beginPath()
        ctx.moveTo(plot.left, position)
        ctx.lineTo(width - plot.right, position)
        ctx.stroke()
        ctx.fillText(count.format(tick * step), plot.left - 9, position)
      }

      const intervals = Math.min(points.length - 1, Math.max(1, Math.floor((width - plot.left - plot.right) / 104)))
      ctx.textBaseline = 'top'
      for (let tick = 0; tick <= intervals; tick++) {
        const index = intervals ? Math.round(tick * (points.length - 1) / intervals) : 0
        ctx.textAlign = intervals && tick === intervals ? 'right' : tick === 0 && intervals ? 'left' : 'center'
        ctx.fillText(pointLabel(points[index].date, unit), xPosition(index, points.length, width), baseline + 8)
      }

      const marker = xPosition(selected, points.length, width)
      ctx.beginPath()
      ctx.moveTo(marker, plot.top)
      ctx.lineTo(marker, baseline)
      ctx.strokeStyle = '#a4b1c4'
      ctx.setLineDash([3, 4])
      ctx.stroke()
      ctx.setLineDash([])

      for (const { key, color } of series) {
        ctx.strokeStyle = color
        ctx.lineWidth = 2.25
        ctx.lineJoin = 'round'
        ctx.beginPath()
        points.forEach((entry, index) => {
          const position = xPosition(index, points.length, width)
          if (index === 0) ctx.moveTo(position, y(entry[key]))
          else ctx.lineTo(position, y(entry[key]))
        })
        ctx.stroke()
        ctx.fillStyle = color
        points.forEach((entry, index) => {
          if (!entry[key] && index !== selected) return
          ctx.beginPath()
          ctx.arc(xPosition(index, points.length, width), y(entry[key]), index === selected ? 4 : 2.5, 0, Math.PI * 2)
          ctx.fill()
        })
      }

      ctx.font = '600 11px system-ui, sans-serif'
      ctx.textAlign = 'center'
      ctx.textBaseline = 'middle'
      ctx.strokeStyle = '#fff'
      ctx.lineWidth = 3
      const placedLabels = []
      for (const index of new Set([selected, ...points.keys()])) {
        const values = new Map(series.map(({ key, color }) => [points[index][key], color]))
        for (const [value, color] of values) {
          if (!value && index !== selected) continue
          const text = count.format(value)
          const halfWidth = ctx.measureText(text).width / 2 + 3
          const x = Math.min(width - halfWidth, Math.max(halfWidth, xPosition(index, points.length, width)))
          const offset = [y(value) - 12, y(value) + 12].find((labelY) => (
            labelY >= 7 && labelY < baseline + 8 && !placedLabels.some(({ left, right, middle }) => (
              x - halfWidth < right && x + halfWidth > left && Math.abs(labelY - middle) < 13
            ))
          ))
          if (offset === undefined) continue
          placedLabels.push({ left: x - halfWidth, right: x + halfWidth, middle: offset })
          ctx.fillStyle = color
          ctx.strokeText(text, x, offset)
          ctx.fillText(text, x, offset)
        }
      }
    }
    draw()
    const observer = new ResizeObserver(draw)
    observer.observe(canvas)
    return () => observer.disconnect()
  }, [point, points, selected, step, unit])

  return (
    <figure className="admin-statistics-plot">
      <canvas
        ref={canvasRef}
        tabIndex={0}
        aria-label="Activity line chart. Use the left and right arrow keys to explore the timeline."
        onPointerMove={(event) => {
          const { left, width } = event.currentTarget.getBoundingClientRect()
          const index = Math.round((event.clientX - left - plot.left) / (width - plot.left - plot.right) * (points.length - 1))
          setSelection(Math.min(points.length - 1, Math.max(0, index)))
        }}
        onKeyDown={(event) => {
          if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return
          event.preventDefault()
          setSelection(Math.min(points.length - 1, Math.max(0, selected + (event.key === 'ArrowLeft' ? -1 : 1))))
        }}
      />
      <figcaption>
        <strong>{pointLabel(point.date, unit, true)}</strong>
        <ul>
          {series.map(({ key, label, color }) => (
            <li key={key}>
              <span aria-hidden="true" style={{ background: color }} />
              {label} <strong>{count.format(point[key])}</strong>
            </li>
          ))}
        </ul>
      </figcaption>
    </figure>
  )
}

function AgeStatistics({ values, total }) {
  return (
    <section className="admin-statistics-card">
      <h2>Users by age</h2>
      <p className="admin-statistics-note">From saved birth profiles for users registered in the selected period.</p>
      {total ? <dl className="admin-statistics-distribution">
        {Object.entries(values).map(([label, value]) => {
          const percent = value / total * 100
          return (
            <div key={label}>
              <dt>{label}</dt>
              <dd>
                <div className="admin-statistics-track" aria-hidden="true"><span style={{ width: `${percent}%` }} /></div>
                <strong>{count.format(value)}</strong>
                <span>{percent.toFixed(1)}%</span>
              </dd>
            </div>
          )
        })}
      </dl> : <p className="admin-statistics-status">{values ? 'No registrations in this period.' : 'Age breakdown appears with the activity report.'}</p>}
    </section>
  )
}

function RecentPayments() {
  const [limit, setLimit] = useState(10)
  const report = useReport(fetchRecentAdminPayments, limit)

  return (
    <section className="admin-statistics-card">
      <div className="admin-statistics-heading">
        <h2>Recent payment transactions</h2>
        <form onSubmit={(event) => {
          event.preventDefault()
          setLimit(Number(new FormData(event.currentTarget).get('limit')))
        }}>
          <label>Transactions<input type="number" name="limit" min="1" max="100" defaultValue={10} required /></label>
          <button type="submit">Update</button>
        </form>
      </div>
      {report.data?.length ? (
        <div className="admin-statistics-table-wrap">
          <table>
            <thead><tr><th scope="col">Transaction</th><th scope="col">Service</th><th scope="col">Amount</th><th scope="col">Created (IST)</th></tr></thead>
            <tbody>
              {report.data.map((payment) => (
                <tr key={payment.id}>
                  <td>
                    {payment.provider === 'razorpay' ? <Link to={`/admin/payment-transactions?transaction=${payment.id}`}>#{payment.id}</Link> : `#${payment.id}`}
                    <small>{payment.customer || '—'}</small>
                  </td>
                  <td>
                    {serviceNames[payment.service] || payment.service}
                    <small>{providerNames[payment.provider] || payment.provider}</small>
                  </td>
                  <td>
                    {new Intl.NumberFormat('en-IN', { style: 'currency', currency: payment.currency }).format(payment.amount_minor / 100)}
                    <small><span className="admin-statistics-payment-status" data-status={payment.status}>{payment.status?.replaceAll('_', ' ').toLowerCase() || 'Unknown'}</span></small>
                  </td>
                  <td>{payment.created_at ? paymentDate.format(new Date(payment.created_at)) : '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : report.data ? <p className="admin-statistics-status">No payment transactions yet.</p> : <ReportStatus {...report} loading="Loading recent transactions…" />}
    </section>
  )
}

function CustomerEmail() {
  const summary = useReport(fetchAdminEmailRecipients, customerEmailSummary)
  const today = useReport(fetchAdminEmailRecipients, birthdaysToday)
  const tomorrow = useReport(fetchAdminEmailRecipients, birthdaysTomorrow)
  const totals = {
    ...summary.data?.counts,
    'birthdays-today': today.data?.recipients.total,
    'birthdays-tomorrow': tomorrow.data?.recipients.total,
  }

  return (
    <section className="admin-statistics-card admin-statistics-email-followups" aria-labelledby="customer-email-heading">
      <h2 id="customer-email-heading">Customer email</h2>
      <div className="admin-statistics-email-counters">
        {Object.entries(adminEmailCohorts).map(([cohort, label]) => {
          const total = totals[cohort]
          return (
            <Link key={cohort} to={`/admin/email?cohort=${cohort}`} data-pending={emailFollowUpCohorts.has(cohort) && total > 0}>
              <span>{label}</span>
              <strong>{total == null ? '—' : count.format(total)}</strong>
            </Link>
          )
        })}
      </div>
      {summary.error && <ReportStatus {...summary} error="Unable to load email counts." />}
      {today.error && <ReportStatus {...today} error="Unable to load today's birthdays." />}
      {tomorrow.error && <ReportStatus {...tomorrow} error="Unable to load tomorrow's birthdays." />}
    </section>
  )
}

function RecentUsers() {
  const [limit, setLimit] = useState(10)
  const request = useMemo(() => ({ cohort: 'recent', limit }), [limit])
  const report = useReport(fetchAdminEmailRecipients, request)
  const users = report.data?.recipients.data

  return (
    <section className="admin-statistics-card">
      <div className="admin-statistics-heading">
        <div>
          <h2>Recent users</h2>
          {report.data && <p>Showing {count.format(users.length)} of {count.format(report.data.recipients.total)} registered users</p>}
        </div>
        <label className="admin-statistics-rows">
          Rows
          <select value={limit} onChange={(event) => setLimit(Number(event.target.value))}>
            {recentUserLimits.map((size) => <option key={size} value={size}>{size}</option>)}
          </select>
        </label>
      </div>
      {users?.length ? (
        <div className="admin-statistics-table-wrap admin-statistics-recent-users" role="region" aria-label="Recent users table" tabIndex={0}>
          <table>
            <thead><tr><th scope="col">User</th><th scope="col">Date of birth</th><th scope="col">Registered (IST)</th><th scope="col">Email status</th><th scope="col">Action</th></tr></thead>
            <tbody>
              {users.map((user) => (
                <tr key={user.id}>
                  <td>
                    <Link to={`/admin/users/${user.id}/account`}>{user.name || `User #${user.id}`}</Link>
                    <small>{user.email}</small>
                  </td>
                  <td>{formatCalendarDate(user.date_of_birth)}</td>
                  <td>{user.created_at ? paymentDate.format(new Date(user.created_at)) : '—'}</td>
                  <td>{user.sent_email_templates.length ? user.sent_email_templates.join(', ') : user.email_sent ? 'Sent' : 'Unsent'}</td>
                  <td><Link to={`/admin/email?user_id=${user.id}`} state={{ fromDashboard: true }}>Send email</Link></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : users ? <p className="admin-statistics-status">No registered users yet.</p> : <ReportStatus {...report} loading="Loading recent users…" />}
    </section>
  )
}

function DashboardTotals({ activity, activityScope, traffic }) {
  return (
    <div className="admin-statistics-kpi-scroll" role="region" aria-label="Dashboard totals" tabIndex={0}>
      <dl className="admin-statistics-totals">
        {series.map(({ key, label, color }) => (
          <div key={key} style={{ '--kpi-color': color }}>
            <dt>{label}</dt>
            <dd>{activity ? count.format(activity.totals[key]) : '—'}</dd>
            <dd className="admin-statistics-kpi-scope">{activityScope}</dd>
          </div>
        ))}
        <div style={{ '--kpi-color': '#166d59' }}>
          <dt><Link to="/admin/website-analytics">Website page views</Link></dt>
          <dd>{traffic ? count.format(traffic.page_views) : '—'}</dd>
          <dd className="admin-statistics-kpi-scope">Today · IST</dd>
        </div>
      </dl>
    </div>
  )
}

function WebsiteTrafficReport({ today }) {
  const [period, setPeriod] = useState('last7')
  const [dates, setDates] = useState({ from: '', to: '' })
  const [filters, setFilters] = useState({ period })
  const report = useReport(fetchAdminWebsiteTraffic, filters)
  const data = report.data
  const awaitingDates = period === 'custom' && filters.period !== 'custom'
  const controls = (
    <form onSubmit={(event) => {
      event.preventDefault()
      if (period === 'custom') setFilters({ period, ...dates })
    }}>
      <select aria-label="Website traffic period" value={period} onChange={(event) => {
        const next = event.target.value
        setPeriod(next)
        if (next !== 'custom') setFilters({ period: next })
      }}>
        {trafficPeriods.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
      </select>
      {period === 'custom' && <>
        <label>From<input type="date" value={dates.from} max={dates.to || today} required
          onChange={(event) => setDates({ ...dates, from: event.target.value })} /></label>
        <label>To<input type="date" value={dates.to} min={dates.from || undefined} max={today} required
          onChange={(event) => setDates({ ...dates, to: event.target.value })} /></label>
        <button type="submit">Apply dates</button>
      </>}
    </form>
  )

  return (
    <section className="admin-statistics-card">
      <div className="admin-statistics-heading admin-statistics-chart-heading">
        <div>
          <h2>Website traffic</h2>
          {!awaitingDates && data && <p>{count.format(data.page_views)} page views · {count.format(data.registrations)} registered users · IST</p>}
        </div>
        {controls}
      </div>
      {awaitingDates ? <p role="status">Choose a start and end date.</p> : data ? (
        <WebsiteTrafficTimeline className="admin-statistics-traffic-chart" title="Website traffic chart"
          showHeading={false} data={data} period={filters.period} />
      ) : <ReportStatus {...report} loading="Loading website traffic…" />}
    </section>
  )
}

function TodaysWebsitePages({ report }) {
  const pages = report.data?.pages
  return (
    <section className="admin-statistics-card">
      <div className="admin-statistics-heading">
        <div>
          <h2>Today’s page views by page</h2>
          {report.data && <p>{fullDate.format(reportDate(report.data.today))} · IST</p>}
        </div>
        <Link className="admin-statistics-link" to="/admin/website-analytics">Website Analytics →</Link>
      </div>
      {!pages ? <ReportStatus {...report} loading="Loading today’s page views…" /> : pages.length ? (
        <TodayPageTrafficTable pages={pages} rasiDate={report.data.today} />
      ) : <p className="admin-statistics-status">No page views recorded today.</p>}
    </section>
  )
}

function RatingAnalytics({ ratings, status }) {
  const services = [
    ['past', 'Past predictions'],
    ['future', 'Future predictions'],
    ['temple_remedy', 'Temple remedies'],
  ]
  const overall = ratings?.overall

  return (
    <section className="admin-statistics-card admin-statistics-ratings">
      <div className="admin-statistics-heading">
        <div>
          <h2>Rating analytics</h2>
          <p>All time</p>
        </div>
        {overall?.count > 0 && (
          <p><strong>{overall.average.toFixed(1)} / 5</strong> · {count.format(overall.count)} {overall.count === 1 ? 'rating' : 'ratings'}</p>
        )}
      </div>
      {overall?.count > 0 ? (
        <>
          <table>
            <thead><tr><th scope="col">Service</th><th scope="col">Average</th><th scope="col">Ratings</th></tr></thead>
            <tbody>
              {services.map(([key, label]) => (
                <tr key={key}>
                  <th scope="row">{label}</th>
                  <td>{ratings[key].average == null ? '—' : `${ratings[key].average.toFixed(1)} / 5`}</td>
                  <td>{count.format(ratings[key].count)}</td>
                </tr>
              ))}
            </tbody>
          </table>
          {ratings.distribution && (
            <dl className="admin-statistics-rating-distribution" aria-label="Ratings by star">
              {[5, 4, 3, 2, 1].map((stars) => {
                const total = ratings.distribution[stars - 1]
                return (
                  <div key={stars}>
                    <dt>{stars} {stars === 1 ? 'star' : 'stars'}</dt>
                    <dd>
                      <div className="admin-statistics-track" aria-hidden="true">
                        <span style={{ width: `${total / overall.count * 100}%` }} />
                      </div>
                      <strong>{count.format(total)}</strong>
                    </dd>
                  </div>
                )
              })}
            </dl>
          )}
        </>
      ) : (
        <p className="admin-statistics-status" role="status">
          {overall ? 'No ratings received yet.' : status === 'loading' ? 'Loading ratings…' : 'Unable to load ratings.'}
        </p>
      )}
    </section>
  )
}

export default function AdminStatisticsDashboard({ ratings, overviewStatus }) {
  const [period, setPeriod] = useState('all')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [filters, setFilters] = useState({ period: 'all' })
  const report = useReport(fetchAdminStatistics, filters)
  const trafficToday = useReport(fetchAdminWebsiteTraffic, websiteToday)
  const data = report.data
  const activityScope = periods.find(([value]) => value === filters.period)[1]

  return (
    <div className="admin-statistics">
      <DashboardTotals activity={data} activityScope={activityScope} traffic={trafficToday.data} />
      <CustomerEmail />
      <div className="admin-statistics-grid admin-statistics-chart-row">
        <section className="admin-statistics-card">
          <div className="admin-statistics-heading admin-statistics-chart-heading">
            <div>
              <h2>Service activity</h2>
              {data ? <p>{fullDate.format(reportDate(data.from))} – {fullDate.format(reportDate(data.to))} · IST</p> : null}
            </div>
            <form onSubmit={(event) => {
              event.preventDefault()
              setFilters({ period: 'custom', from, to })
            }}>
              <select aria-label="Service activity date range" value={period} onChange={(event) => {
                const next = event.target.value
                setPeriod(next)
                if (next !== 'custom') setFilters({ period: next })
              }}>
                {periods.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
              </select>
              {period === 'custom' ? <>
                <label>From<input type="date" value={from} max={to || undefined} required onChange={(event) => setFrom(event.target.value)} /></label>
                <label>To<input type="date" value={to} min={from || undefined} required onChange={(event) => setTo(event.target.value)} /></label>
                <button type="submit">Apply</button>
              </> : null}
            </form>
          </div>

          {data ? <ActivityChart key={`${data.from}:${data.to}:${data.unit}`} points={data.points} unit={data.unit} /> : <ReportStatus {...report} loading="Loading activity…" />}
        </section>
        <RatingAnalytics ratings={ratings} status={overviewStatus} />
        <WebsiteTrafficReport today={trafficToday.data?.today} />
      </div>
      <MusicAnalytics />
      <div className="admin-statistics-grid admin-statistics-details-row">
        <TodaysWebsitePages report={trafficToday} />
        <AgeStatistics values={data?.demographics.age} total={data?.totals.registrations} />
      </div>
      <RecentUsers />
      <RecentPayments />
    </div>
  )
}
