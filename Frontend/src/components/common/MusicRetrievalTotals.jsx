import { useEffect, useState } from 'react'
import { fetchMusicAnalytics } from '../../services/adminService'
import { dailyWindow, percent } from '../../utils/musicAnalytics'
import './MusicAnalytics.css'

const periods = [
  ['today', 'Today'], ['yesterday', 'Yesterday'], ['last7', 'Last 7 days'],
  ['last30', 'Last 30 days'], ['all', 'All time'], ['custom', 'Custom range'],
]
const count = new Intl.NumberFormat('en-IN').format
const short = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', timeZone: 'UTC' })
const full = new Intl.DateTimeFormat('en-GB', { dateStyle: 'medium', timeZone: 'UTC' })
const date = value => full.format(new Date(value))
const range = (from, to) => from === to ? date(to) : date(from) + ' – ' + date(to)

function Summary({ data }) {
  const saved = data.retrievals - data.unknown_videos
  const metrics = [
    ['Total Recommendations', count(data.retrievals)],
    ['Unique Horoscopes', count(data.unique_horoscopes)],
    ['Total Raagas Recommended', count(data.ragas)],
    ['Unique Raagas Recommended', count(data.unique_ragas), 'of 72'],
    ['Videos Recommended', saved || !data.retrievals ? count(data.videos) : '—'],
  ]
  return <>
    <dl className="ma-metrics">
      {metrics.map(([label, value, suffix]) => <div key={label}>
        <dt>{label}</dt><dd>{value} {suffix && <small>{suffix}</small>}</dd>
      </div>)}
    </dl>
    {data.unknown_videos > 0 && <p className="ma-note">Video counts cover {count(saved)} of {count(data.retrievals)} recommendations. The other {count(data.unknown_videos)} had no saved video snapshot.</p>}
  </>
}

function Bar({ label, value, total, preference = false }) {
  const share = percent(value, total)
  return <div className="ma-bar">
    <span>{label}</span>
    <strong>{count(value)}{preference && <small> · {share}%</small>}</strong>
    <div><i style={{ width: share + '%' }} /></div>
  </div>
}

function Preferences({ data }) {
  return <div className="ma-side">
    <section>
      <h3>Recommendation Preferences</h3>
      <Bar label="Current Dasha-Bhukti" value={data.current_period} total={data.retrievals} preference />
      <Bar label="Life Concerns" value={data.life_concern} total={data.retrievals} preference />
    </section>
    <section>
      <h3>Popular Life Concerns</h3>
      {data.concerns.length ? <div className="ma-concerns">
        {data.concerns.map(item => <Bar key={item.code} label={<span lang={item.label ? 'ta' : undefined}>{item.label || item.code}</span>}
          value={item.times} total={data.concerns[0].times} />)}
      </div> : <p className="ma-muted">No life-concern recommendations in this period.</p>}
    </section>
  </div>
}

function Ranking({ rows }) {
  const [all, setAll] = useState(false)
  return <section className="ma-ranking">
    <div className="ma-row">
      <h3>Most Recommended Raagas</h3>
      {rows.length > 5 && <button type="button" aria-expanded={all} onClick={() => setAll(!all)}>
        {all ? 'Top 5' : 'View All (' + rows.length + ')'}
      </button>}
    </div>
    {!rows.length ? <p className="ma-muted">No saved raagas in this period.</p> :
      <div className="ma-table">
        <table aria-label="Raaga recommendation ranking">
          <thead><tr><th>Melakarta</th><th>Raaga</th><th>Times<br />recommended</th><th>Distinct<br />horoscopes</th></tr></thead>
          <tbody>{(all ? rows : rows.slice(0, 5)).map(row => <tr key={row.number}>
            <td><span className="ma-cell-label">#</span>{row.number}</td><td>{row.name || 'Name unavailable'}</td>
            <td>{count(row.times)}<span className="ma-cell-label"> {row.times === 1 ? 'recommendation' : 'recommendations'}</span></td>
            <td>{count(row.horoscopes)}<span className="ma-cell-label"> {row.horoscopes === 1 ? 'horoscope' : 'horoscopes'}</span></td>
          </tr>)}</tbody>
        </table>
      </div>}
  </section>
}

const series = [['retrievals', 'Recommendations'], ['new', 'New calculations'], ['cache', 'Cache hits']]

function Trend({ data }) {
  const [offset, setOffset] = useState(0)
  const [selected, setSelected] = useState(null)
  const { points, older } = dailyWindow(data, offset)
  const active = points.find(p => p.date === selected) || points.at(-1)
  const peak = Math.max(1, ...points.map(p => p.retrievals))
  const step = Math.ceil(points.length / 8)
  const change = delta => { setSelected(null); setOffset(offset + delta) }
  return <section className="ma-trend">
    <div className="ma-row">
      <h3>Recommendation Trend</h3>
      {(older || offset > 0) && <div className="ma-pages">
        <button type="button" disabled={!older} onClick={() => change(1)}>Earlier</button>
        <span>{range(points[0].date, points.at(-1).date)}</span>
        <button type="button" disabled={!offset} onClick={() => change(-1)}>Later</button>
      </div>}
    </div>
    {!data.retrievals ? <p className="ma-muted">No recommendations in this period.</p> : <>
      <div className="ma-legend">
        <strong>{date(active.date)}</strong>
        {series.map(([key, label]) => <span key={key}><i className={'ma-' + key} />{label} <b>{count(active[key])}</b></span>)}
        <span>Life concerns <b>{count(active.concerns)}</b></span>
      </div>
      <div className="ma-scroll">
        <div className="ma-plot" style={{ minWidth: points.length * (points.length > 8 ? 26 : 24) }}>
          <div className="ma-axis"><span>{count(peak)}</span><span>0</span></div>
          {points.map((p, i) => <button type="button" key={p.date} aria-pressed={active.date === p.date}
            aria-label={date(p.date) + ', ' + series.map(([key, label]) => label + ' ' + count(p[key])).join(', ') + ', life concerns ' + count(p.concerns)}
            onFocus={() => setSelected(p.date)} onMouseEnter={() => setSelected(p.date)} onClick={() => setSelected(p.date)}>
            {series.map(([key]) => <i key={key} className={'ma-' + key} style={{ height: (100 * p[key] / peak) + '%' }} />)}
            {i % step === 0 && <span className={i % (step * 2) ? 'ma-extra-tick' : undefined}>{short.format(new Date(p.date))}</span>}
          </button>)}
        </div>
      </div>
      <p className="ma-note">Life concerns count toward recommendations only.
        {data.unknown_origins > 0 && ' Calculation or cache status was unavailable for ' + count(data.unknown_origins) + ' current-period recommendations.'}</p>
    </>}
  </section>
}

function Report({ filters }) {
  const [data, setData] = useState(null)
  const [error, setError] = useState('')
  const [retry, setRetry] = useState(0)
  useEffect(() => {
    const controller = new AbortController()
    fetchMusicAnalytics(filters, controller.signal).then(result => {
      if (!controller.signal.aborted) setData(result)
    }).catch(e => {
      if (!controller.signal.aborted) setError(e.response?.status === 422 ? 'Check the date range.' : 'Music analytics unavailable.')
    })
    return () => controller.abort()
  }, [filters, retry])
  if (error) return <p role="alert">{error} <button type="button" onClick={() => { setError(''); setRetry(retry + 1) }}>Retry</button></p>
  if (!data) return <p role="status">Loading music analytics…</p>
  return <>
    <p className="ma-muted">Public recommendations · {data.from ? range(data.from, data.to) : 'All time'} · IST</p>
    <Summary data={data} />
    <div className="ma-grid"><Ranking rows={data.ranking} /><Preferences data={data} /></div>
    <Trend data={data} />
  </>
}

export default function MusicAnalytics() {
  const [period, setPeriod] = useState('last7')
  const [dates, setDates] = useState({ from: '', to: '' })
  const [filters, setFilters] = useState({ period: 'last7' })
  const today = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Kolkata' }).format(new Date())
  return <section className="music-analytics" aria-label="Music Analytics">
    <div className="ma-row">
      <h2>Music Analytics</h2>
      <form onSubmit={e => { e.preventDefault(); setFilters({ period, ...dates }) }}>
        <select aria-label="Music analytics period" value={period} onChange={e => {
          const next = e.target.value
          setPeriod(next)
          setFilters(next === 'custom' ? null : { period: next })
        }}>
          {periods.map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </select>
        {period === 'custom' && <>
          <label>From<input type="date" value={dates.from} max={dates.to || today} required
            onChange={e => setDates({ ...dates, from: e.target.value })} /></label>
          <label>To<input type="date" value={dates.to} min={dates.from || undefined} max={today} required
            onChange={e => setDates({ ...dates, to: e.target.value })} /></label>
          <button type="submit">Apply</button>
        </>}
      </form>
    </div>
    {filters ? <Report key={JSON.stringify(filters)} filters={filters} /> : <p role="status">Choose a date range in IST.</p>}
  </section>
}
