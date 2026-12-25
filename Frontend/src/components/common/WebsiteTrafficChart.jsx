import { Fragment, useEffect, useId, useRef, useState } from 'react'
import { RasiAnalyticsToday } from './RasiAnalytics'
import './WebsiteTrafficChart.css'

const count = new Intl.NumberFormat('en-IN')
const timeZone = 'Asia/Kolkata'
const fullDate = new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone })
const shortDate = new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', timeZone })
const clock = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', timeZone })
const metrics = [
  { key: 'page_views', label: 'Page views', color: 'var(--traffic-bar, #2d7752)' },
  { key: 'registrations', label: 'Registered users', color: '#7545b2' },
]

export function TrafficTable({ heading, rows, showRegistrations = false }) {
  return (
    <div className="traffic-table-wrap">
      <table>
        <thead>
          <tr>
            <th scope="col">{heading}</th>
            <th scope="col">Page views</th>
            {showRegistrations && <th scope="col">Registered users</th>}
          </tr>
        </thead>
        <tbody>
          {rows.map(({ label, key = label, page_views: views, registrations }) => (
            <tr key={key}>
              <th scope="row">{label}</th>
              <td>{count.format(views)}</td>
              {showRegistrations && <td>{count.format(registrations)}</td>}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

export function TodayPageTrafficTable({ pages, rasiDate }) {
  const [sort, setSort] = useState({ key: 'last_view_at', direction: 'descending' })
  const [musicExpanded, setMusicExpanded] = useState(true)
  const musicDetailsId = useId()
  const columns = [['last_view_at', 'Latest view (IST)'], ['page_views', 'Views']]
  const rows = pages.map((page) => ({
    ...page, time: page.last_view_at ? new Date(page.last_view_at) : null,
  })).sort((a, b) => {
    const direction = sort.direction === 'ascending' ? 1 : -1
    const byTime = (a.time?.getTime() ?? 0) - (b.time?.getTime() ?? 0)
    const byViews = a.page_views - b.page_views
    const byName = () => a.name.localeCompare(b.name)
    if (sort.key === 'page_views') return direction * byViews || -byTime || byName()
    if (!a.time && b.time) return 1
    if (a.time && !b.time) return -1
    return direction * byTime || -byViews || byName()
  })

  return (
    <div className="traffic-table-wrap">
      <table className="traffic-today-table">
        <thead>
          <tr>
            <th scope="col">Page</th>
            {columns.map(([key, label]) => (
              <th key={key} scope="col" aria-sort={sort.key === key ? sort.direction : undefined}>
                <button type="button" className="traffic-sort" onClick={() => setSort((current) => ({
                  key, direction: current.key === key && current.direction === 'descending' ? 'ascending' : 'descending',
                }))}>
                  {label} <span aria-hidden="true">{sort.key === key ? (sort.direction === 'descending' ? '↓' : '↑') : '↕'}</span>
                </button>
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map(({ page, name, page_views: views, last_view_at: timestamp, last_view_precision: precision, time }) => {
            const expandable = page === 'music' && Boolean(rasiDate)
            return (
              <Fragment key={page}>
                <tr>
                  <th scope="row">{expandable ? (
                    <button type="button" className="rasi-analytics-toggle" aria-expanded={musicExpanded}
                      aria-controls={musicExpanded ? musicDetailsId : undefined}
                      aria-label={musicExpanded ? 'Music: collapse Rasi views' : 'Music: expand Rasi views'}
                      onClick={() => setMusicExpanded(value => !value)}>
                      <span className="rasi-analytics-toggle-icon" aria-hidden="true">{musicExpanded ? '▾' : '▸'}</span>{name}
                    </button>
                  ) : name}</th>
                  <td>{time ? (
                    <time dateTime={timestamp}>
                      {fullDate.format(time)}, {clock.format(time)}
                      {precision === 'hour' && `–${clock.format(new Date(time.getTime() + 59 * 60_000))}`}
                    </time>
                  ) : '—'}</td>
                  <td>{count.format(views)}</td>
                </tr>
                {expandable && musicExpanded && (
                  <tr className="rasi-analytics-expanded-row" id={musicDetailsId}>
                    <td colSpan={3}><RasiAnalyticsToday today={rasiDate} /></td>
                  </tr>
                )}
              </Fragment>
            )
          })}
        </tbody>
      </table>
    </div>
  )
}

function TrafficLines({ rows, max }) {
  const canvasRef = useRef(null)

  useEffect(() => {
    const canvas = canvasRef.current
    const draw = () => {
      const { width, height } = canvas.getBoundingClientRect()
      if (!width || !height) return
      const scale = window.devicePixelRatio || 1
      canvas.width = Math.round(width * scale)
      canvas.height = Math.round(height * scale)
      const context = canvas.getContext('2d')
      if (!context) return
      context.scale(scale, scale)
      const pageColor = getComputedStyle(canvas).getPropertyValue('--traffic-bar').trim() || '#2d7752'

      for (const { key, color } of metrics) {
        const points = rows.map((row, index) => [
          (index + 0.5) * width / rows.length,
          Math.min(height - 3, height - row[key] / max * height),
        ])
        context.strokeStyle = context.fillStyle = key === 'page_views' ? pageColor : color
        context.lineWidth = 2.5
        context.setLineDash(key === 'registrations' ? [4, 3] : [])
        context.beginPath()
        points.forEach(([x, y], index) => index ? context.lineTo(x, y) : context.moveTo(x, y))
        context.stroke()
        points.forEach(([x, y]) => {
          context.beginPath()
          context.arc(x, y, key === 'registrations' ? 2 : 3, 0, 2 * Math.PI)
          context.fill()
        })
      }
    }
    draw()
    const observer = new ResizeObserver(draw)
    observer.observe(canvas)
    return () => observer.disconnect()
  }, [max, rows])

  return <canvas className="traffic-lines" ref={canvasRef} />
}

export function TrafficChart({ title, dimension, rows, showHeading = true, line = false, showRegistrations = false, dataLabel = `View ${title.toLowerCase()} data`, className = 'promotions-panel' }) {
  const visibleMetrics = showRegistrations ? metrics : metrics.slice(0, 1)
  const highest = Math.max(1, ...rows.flatMap((row) => visibleMetrics.map(({ key }) => row[key])))
  const interval = Math.ceil(highest / 4)
  const max = interval * 4
  const last = rows.length - 1
  const intervals = Math.min(4, last)
  const ticks = intervals ? Array.from({ length: intervals + 1 }, (_, index) => Math.round(index * last / intervals)) : [0]

  return (
    <section className={`${className} traffic-chart`} aria-label={title}>
      {showHeading && <header className="traffic-chart-heading"><h2>{title}</h2></header>}
      {showRegistrations && (
        <ul className="traffic-legend">
          {metrics.map(({ key, color, label }) => <li key={key}><span style={{ '--metric-color': color }} />{label}</li>)}
        </ul>
      )}
      <div className="traffic-plot" aria-hidden="true">
        <div className="traffic-axis">
          {[4, 3, 2, 1, 0].map((tick) => <span key={tick}>{count.format(tick * interval)}</span>)}
        </div>
        <div className="traffic-plot-data">
          <div className="traffic-bars" style={{ gridTemplateColumns: `repeat(${rows.length}, minmax(0, 1fr))` }}>
            {line && <TrafficLines rows={rows} max={max} />}
            {rows.map((row) => (
              <div key={row.key} className="traffic-bar-slot" title={`${row.label} · ${visibleMetrics.map(({ key, label }) => `${count.format(row[key])} ${label.toLowerCase()}`).join(' · ')}`}>
                {!line && visibleMetrics.map(({ key, color }) => (
                  <span key={key} style={{ height: `${row[key] / max * 100}%`, background: color }} />
                ))}
              </div>
            ))}
          </div>
          <div className="traffic-ticks">
            {ticks.map((index) => (
              <span key={index} style={{ '--tick-position': `${(index + 0.5) / rows.length * 100}%` }}>{rows[index].tick}</span>
            ))}
          </div>
        </div>
      </div>
      <details>
        <summary>{dataLabel}</summary>
        <TrafficTable heading={dimension} rows={rows} showRegistrations={showRegistrations} />
      </details>
    </section>
  )
}

export function WebsiteTrafficTimeline({ data, period, ...props }) {
  const line = period === 'today' || period === 'last_hour'
  const rows = line ? data.timeline.map((row) => {
    const time = new Date(row.timestamp)
    return { ...row, key: row.timestamp, label: `${fullDate.format(time)}, ${clock.format(time)}`, tick: clock.format(time) }
  }) : data.daily.map((row) => {
    const date = new Date(`${row.date}T00:00:00+05:30`)
    return { ...row, key: row.date, label: fullDate.format(date), tick: shortDate.format(date) }
  })

  return (
    <TrafficChart
      {...props}
      rows={rows}
      line={line}
      showRegistrations
      dimension={line ? 'Interval start (IST)' : 'Date (IST)'}
      dataLabel="View page views and registrations"
    />
  )
}
