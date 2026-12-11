import { useEffect, useState } from 'react'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import AdminCustomerEmailComposer from '../components/common/AdminCustomerEmailComposer'
import { FormattedEmailBody } from '../components/common/AdminEmailMessageEditor'
import { adminEmailCohorts, fetchAdminEmailRecipients, fetchAdminSentEmail, fetchAdminSentEmails } from '../services/adminService'
import { formatCalendarDate } from '../utils/birthDetails'
import './AdminEmailPage.css'

const dateTime = new Intl.DateTimeFormat('en-IN', {
  dateStyle: 'medium',
  timeStyle: 'short',
  timeZone: 'Asia/Kolkata',
})

function SentEmail({ id, onBack }) {
  const [message, setMessage] = useState(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    const controller = new AbortController()
    fetchAdminSentEmail(id, controller.signal)
      .then((data) => { if (!controller.signal.aborted) setMessage(data) })
      .catch(() => { if (!controller.signal.aborted) setError(true) })
    return () => controller.abort()
  }, [id])

  return (
    <article className="email-surface email-message">
      <button type="button" className="email-button" onClick={onBack}>← All sent emails</button>
      {error && <p role="alert" className="email-feedback" data-tone="error">Unable to load this email.</p>}
      {!message && !error && <p role="status">Loading email…</p>}
      {message && (
        <>
          <h2>{message.subject}</h2>
          <dl className="email-message-meta">
            <div><dt>From</dt><dd>{message.sender_name} <span>{message.sender_email}</span></dd></div>
            <div><dt>To</dt><dd>{message.recipient_name && `${message.recipient_name} · `}{message.recipient_email}</dd></div>
            <div><dt>Sent by</dt><dd>{message.admin_name}</dd></div>
            <div><dt>Sent at</dt><dd><time dateTime={message.sent_at}>{dateTime.format(new Date(message.sent_at))} IST</time></dd></div>
          </dl>
          <div className="email-message-body"><FormattedEmailBody body={message.body} styles={message.body_styles} /></div>
        </>
      )}
    </article>
  )
}

function SentHistory({ selectedId, onSelect }) {
  const [page, setPage] = useState(1)
  const [search, setSearch] = useState('')
  const [searchInput, setSearchInput] = useState('')
  const [report, setReport] = useState(null)
  const [error, setError] = useState(false)

  useEffect(() => {
    if (selectedId) return undefined
    const controller = new AbortController()
    setReport(null)
    setError(false)
    fetchAdminSentEmails({ page, search }, controller.signal)
      .then((data) => { if (!controller.signal.aborted) setReport(data) })
      .catch(() => { if (!controller.signal.aborted) setError(true) })
    return () => controller.abort()
  }, [page, search, selectedId])

  if (selectedId) {
    return <SentEmail key={selectedId} id={selectedId} onBack={() => onSelect(null)} />
  }

  return (
    <section className="email-surface email-history" aria-label="Sent emails">
      <form className="email-history-search" onSubmit={(event) => {
        event.preventDefault()
        setPage(1)
        setSearch(searchInput.trim())
      }}>
        <label>
          Search sent emails
          <input type="search" placeholder="Recipient or subject" value={searchInput} maxLength={254}
            onChange={(event) => setSearchInput(event.target.value)} />
        </label>
        <button type="submit" className="email-button">Search</button>
      </form>
      {error && <p className="email-feedback" data-tone="error" role="alert">Unable to load sent history.</p>}
      {!report && !error && <p className="email-history-empty" role="status">Loading sent history…</p>}
      {report?.data.length === 0 && (
        <p className="email-history-empty">{search ? 'No sent emails match your search.' : 'No sent emails yet.'}</p>
      )}
      {report?.data.length > 0 && (
        <div className="email-history-table">
          <table>
            <thead><tr><th>Subject</th><th>Recipient</th><th>Sent by</th><th>Sent at</th></tr></thead>
            <tbody>
              {report.data.map((message) => (
                <tr key={message.id}>
                  <td><button type="button" onClick={() => onSelect(message.id)}>{message.subject}</button></td>
                  <td>
                    {message.recipient_name && <strong>{message.recipient_name}</strong>}
                    <span>{message.recipient_email}</span>
                  </td>
                  <td>{message.admin_name}</td>
                  <td><time dateTime={message.sent_at}>{dateTime.format(new Date(message.sent_at))}</time></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {report?.last_page > 1 && (
        <footer className="email-history-pages">
          <span>Page {report.current_page} of {report.last_page}</span>
          <button className="email-button" type="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>Previous</button>
          <button className="email-button" type="button" disabled={page >= report.last_page} onClick={() => setPage(page + 1)}>Next</button>
        </footer>
      )}
    </section>
  )
}

function EmailRecipients({ cohort, page, onPage }) {
  const [report, setReport] = useState(null)
  const [error, setError] = useState(false)
  const [attempt, setAttempt] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    fetchAdminEmailRecipients({ cohort, page }, controller.signal)
      .then(({ recipients }) => {
        if (!controller.signal.aborted) setReport(recipients)
      })
      .catch(() => {
        if (!controller.signal.aborted) setError(true)
      })
    return () => controller.abort()
  }, [attempt, cohort, page])

  return (
    <section className="email-surface email-history" aria-label="Email recipients">
      {error && <div className="email-feedback" data-tone="error" role="alert">
        <p>Unable to load recipients.</p>
        <button type="button" className="email-button" onClick={() => {
          setError(false)
          setAttempt((current) => current + 1)
        }}>Retry</button>
      </div>}
      {!report && !error && <p className="email-history-empty" role="status">Loading recipients…</p>}
      {report && <RecipientRows report={report} cohort={cohort} page={page} onPage={onPage} />}
    </section>
  )
}

function RecipientRows({ report, cohort, page, onPage }) {
  const isBirthday = cohort.startsWith('birthdays-')
  return (
    <>
      {report.data.length === 0 ? <p className="email-history-empty">No recipients on this page.</p> : (
        <div className="email-history-table">
          <table>
            <thead><tr><th scope="col">Recipient</th><th scope="col">{isBirthday ? 'Birthday' : 'Email status'}</th><th scope="col">Action</th></tr></thead>
            <tbody>
              {report.data.map((user) => (
                <tr key={user.id}>
                  <td><strong>{user.name}</strong><span>{user.email}</span></td>
                  <td>{isBirthday ? formatCalendarDate(user.birthday) : user.sent_email_templates?.join(', ') || (user.email_sent ? 'Sent' : 'Unsent')}</td>
                  <td><Link className="email-button" to={`/admin/email?cohort=${cohort}&page=${page}&user_id=${user.id}`}>Compose email</Link></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {(report.last_page > 1 || page > 1) && <footer className="email-history-pages">
        <span>Page {page} of {report.last_page}</span>
        <button type="button" className="email-button" disabled={page <= 1} onClick={() => onPage(page - 1)}>Previous</button>
        <button type="button" className="email-button" disabled={page >= report.last_page} onClick={() => onPage(page + 1)}>Next</button>
      </footer>}
    </>
  )
}

export default function AdminEmailPage() {
  const location = useLocation()
  const [searchParams, setSearchParams] = useSearchParams()
  const userId = searchParams.get('user_id')
  const requestedCohort = searchParams.get('cohort')
  const cohort = Object.hasOwn(adminEmailCohorts, requestedCohort) ? requestedCohort : null
  const requestedPage = Number(searchParams.get('page'))
  const page = Number.isSafeInteger(requestedPage) && requestedPage > 0 ? requestedPage : 1
  const birthdayFilters = location.state?.birthdayFilters
  const [view, setView] = useState('compose')
  const [selectedId, setSelectedId] = useState(null)
  const [draftVersion, setDraftVersion] = useState(0)
  const isCompose = view === 'compose'
  const hasRecipientList = Boolean(cohort && !userId)
  const isPickingRecipient = isCompose && hasRecipientList
  const recipientsUrl = `/admin/email?cohort=${cohort}&page=${page}`

  function openSent(id) {
    setSelectedId(id ?? null)
    setView('sent')
  }

  function newEmail() {
    setDraftVersion((current) => current + 1)
    if (userId || cohort) setSearchParams({})
    setView('compose')
  }

  return (
    <main className="email-workspace">
      <aside className="email-sidebar">
        <Link to="/admin" className="email-brand">Your Good Time</Link>
        <nav aria-label="Email workspace">
          <button type="button" aria-current={isCompose ? 'page' : undefined} onClick={() => setView('compose')}>Compose</button>
          <button type="button" aria-current={!isCompose ? 'page' : undefined} onClick={() => openSent()}>Sent history</button>
        </nav>
        {typeof birthdayFilters === 'string' ? (
          <Link className="email-back" to={{ pathname: '/admin/promotions', search: birthdayFilters }}>← Back to Promotions</Link>
        ) : (
          <Link className="email-back" to={userId && !cohort && !location.state?.fromDashboard ? '/admin?tab=users' : '/admin'}>
            ← {userId && !cohort && !location.state?.fromDashboard ? 'Back to Users' : 'Back to Admin'}
          </Link>
        )}
      </aside>
      <div className="email-workspace-content">
        <header className="email-workspace-heading">
          <h1>{isPickingRecipient ? adminEmailCohorts[cohort] : isCompose ? 'Compose email' : 'Sent history'}</h1>
          {isCompose && cohort && userId && <Link className="email-button" to={recipientsUrl}>Back to recipients</Link>}
          {isCompose && !cohort && userId && <Link className="email-button" to="/admin/email">Enter another address</Link>}
          {!isCompose && <button type="button" className="email-button email-primary" onClick={newEmail}>New email</button>}
        </header>
        {isPickingRecipient && <EmailRecipients key={`${cohort}-${page}`} cohort={cohort} page={page}
          onPage={(nextPage) => setSearchParams({ cohort, page: String(nextPage) })} />}
        {!hasRecipientList && <div hidden={!isCompose}>
          <AdminCustomerEmailComposer key={`${userId ?? 'manual'}-${draftVersion}`} userId={userId}
            onViewSent={openSent} onNewEmail={newEmail} />
        </div>}
        {!isCompose && <SentHistory selectedId={selectedId} onSelect={setSelectedId} />}
      </div>
    </main>
  )
}
