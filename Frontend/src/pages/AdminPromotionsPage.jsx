import { useEffect, useState } from 'react'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import { fetchAdminPromotionBirthdays } from '../services/adminService'
import { formatCalendarDate } from '../utils/birthDetails'
import './AdminPromotionsPage.css'

const dateRanges = [
  ['full-month', 'Full month'],
  ['upcoming', 'Upcoming this month'],
  ['today', 'Today'],
  ['tomorrow', 'Tomorrow'],
  ['next-7-days', 'Next 7 days'],
  ['custom', 'Custom range'],
]

const fullDate = new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeZone: 'UTC' })

function formatPeriod(from, to) {
  if (from === to) return fullDate.format(new Date(from))
  return fullDate.formatRange(new Date(from), new Date(to))
}

function CustomDates({ from, to, defaults, onApply }) {
  const [start, setStart] = useState(from || defaults?.from || '')
  const [end, setEnd] = useState(to || defaults?.to || '')

  return (
    <form className="promotions-dates" onSubmit={(event) => {
      event.preventDefault()
      onApply(start, end)
    }}>
      <label>From<input type="date" value={start} onChange={(event) => setStart(event.target.value)} required /></label>
      <label>To<input type="date" min={start || undefined} value={end} onChange={(event) => setEnd(event.target.value)} required /></label>
      <button className="promotions-button promotions-button-primary" type="submit">Apply dates</button>
    </form>
  )
}

function RecipientSearch({ search, onSearch }) {
  const [value, setValue] = useState(search)

  return (
    <form className="promotions-search" role="search" onSubmit={(event) => {
      event.preventDefault()
      onSearch(value.trim())
    }}>
      <input aria-label="Search recipients" type="search" value={value} maxLength={254}
        placeholder="Search name or email" onChange={(event) => {
          setValue(event.target.value)
          if (!event.target.value && search) onSearch('')
        }} />
      <button className="promotions-button" type="submit">Search</button>
    </form>
  )
}

export default function AdminPromotionsPage() {
  const location = useLocation()
  const [params, setParams] = useSearchParams()
  const requestedRange = params.get('range')
  const range = dateRanges.some(([id]) => id === requestedRange) ? requestedRange : 'full-month'
  const search = params.get('search') || ''
  const from = range === 'custom' ? params.get('from') : null
  const to = range === 'custom' ? params.get('to') : null
  const page = Math.max(1, Number.parseInt(params.get('page'), 10) || 1)
  const needsDates = range === 'custom' && (!from || !to)
  const [result, setResult] = useState(null)
  const [lastPeriod, setLastPeriod] = useState(null)
  const [retry, setRetry] = useState(0)
  const query = JSON.stringify([range, search, from, to, page, retry])
  const report = result?.query === query ? result.report : null
  const error = result?.query === query ? result.error : null
  const recipients = report?.recipients

  useEffect(() => {
    if (needsDates) return undefined
    const controller = new AbortController()
    fetchAdminPromotionBirthdays({ range, search: search || undefined, from, to, page }, controller.signal)
      .then((data) => {
        if (controller.signal.aborted) return
        setResult({ query, report: data })
        setLastPeriod({ from: data.from, to: data.to })
      })
      .catch((requestError) => {
        if (controller.signal.aborted) return
        const message = requestError.response?.data?.message || 'Could not load birthday recipients.'
        setResult({ query, error: message })
      })
    return () => controller.abort()
  }, [range, search, from, to, page, needsDates, query])

  function updateFilters(changes) {
    const next = new URLSearchParams(params)
    next.delete('page')
    for (const [key, value] of Object.entries(changes)) {
      if (value) next.set(key, value)
      else next.delete(key)
    }
    setParams(next)
  }

  return (
    <main className="promotions-page">
      <header className="promotions-topbar">
        <div className="promotions-container promotions-topbar-inner">
          <Link className="promotions-brand" to="/admin">Your Good Time</Link>
          <nav aria-label="Admin sections">
            <Link to="/admin">Admin home</Link>
            <Link to="/admin/email">Email</Link>
            <Link to="/admin/promotions" aria-current="page">Promotions</Link>
        <Link to="/admin/music">Music Management</Link>
        <Link to="/admin/raga-recommendations">Raga Recommendation Lab</Link>
          </nav>
        </div>
      </header>

      <div className="promotions-container promotions-content">
        <h1>Promotions</h1>
        <section className="promotions-hero" aria-labelledby="birthday-heading">
          <div>
            <h2 id="birthday-heading">Birthday wishes</h2>
            <p>Find customers by birthday and send a personal message using your email templates.</p>
          </div>
          {report && (
            <div className="promotions-hero-date">
              <span>Date window · IST</span>
              <strong>{formatPeriod(report.from, report.to)}</strong>
            </div>
          )}
        </section>

        <section className="promotions-panel" aria-labelledby="recipient-heading">
          <header className="promotions-panel-heading">
            <div>
              <h2 id="recipient-heading">Birthday recipients</h2>
              {recipients && <p role="status">{recipients.total} {recipients.total === 1 ? 'customer' : 'customers'} matched</p>}
            </div>
            <RecipientSearch key={search} search={search} onSearch={(value) => updateFilters({ search: value })} />
          </header>

          <div className="promotions-filters">
            <div className="promotions-ranges" role="group" aria-label="Birthday date range">
              {dateRanges.map(([id, label]) => (
                <button type="button" key={id} aria-pressed={range === id}
                  onClick={() => { if (range !== id) updateFilters({ range: id === 'full-month' ? null : id, from: null, to: null }) }}>
                  {label}
                </button>
              ))}
            </div>
            {range === 'custom' && (
              <CustomDates key={`${from}-${to}`} from={from} to={to} defaults={lastPeriod}
                onApply={(start, end) => updateFilters({ from: start, to: end })} />
            )}
          </div>

          {error && <div className="promotions-state" role="alert">
            <p>{error}</p>
            <button className="promotions-button" type="button" onClick={() => setRetry(retry + 1)}>Retry</button>
          </div>}
          {needsDates && <p className="promotions-state">Choose a start and end date to see birthdays.</p>}
          {!report && !error && !needsDates && <p className="promotions-state" role="status">Loading birthday recipients…</p>}
          {recipients?.total === 0 && <p className="promotions-state">
            {search ? 'No birthday recipients match your search in this date range.' : 'No birthday recipients in this date range.'}
          </p>}
          {recipients?.total > 0 && (
            <>
              <div className="promotions-table-wrap">
                <table className="promotions-table">
                  <thead><tr><th scope="col">Customer</th><th scope="col">Birthday</th><th scope="col">Email</th></tr></thead>
                  <tbody>
                    {recipients.data.map((customer) => (
                      <tr key={customer.id}>
                        <td><strong>{customer.name}</strong><span>{customer.email}</span></td>
                        <td>
                          <time dateTime={customer.birthday}>{formatCalendarDate(customer.birthday)}</time>
                          {customer.birthday === report.today && <span className="promotions-today">Today</span>}
                        </td>
                        <td>
                          <Link className="promotions-button promotions-compose-link" to={`/admin/email?user_id=${customer.id}`}
                            state={{ birthdayFilters: location.search }} aria-label={`Write to ${customer.name}`}>
                            Write email <span aria-hidden="true">↗</span>
                          </Link>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              {recipients.last_page > 1 && (
                <footer className="promotions-pagination">
                  <span>Page {recipients.current_page} of {recipients.last_page}</span>
                  <button className="promotions-button" type="button" disabled={page <= 1}
                    onClick={() => updateFilters({ page: page > 2 ? page - 1 : null })}>Previous</button>
                  <button className="promotions-button" type="button" disabled={page >= recipients.last_page}
                    onClick={() => updateFilters({ page: page + 1 })}>Next</button>
                </footer>
              )}
            </>
          )}
        </section>
      </div>
    </main>
  )
}
