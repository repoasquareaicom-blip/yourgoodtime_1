import { useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { fetchAdminPaymentTransaction, fetchAdminPaymentTransactions, refreshAdminPaymentStatus } from '../services/adminService'
import './AdminPaymentTransactionsPage.css'

const services = {
  future_prediction: 'Future Prediction',
  appointment: 'Talk to Astrologer',
  temple_remedy: 'Temple Remedy',
}

const paymentStatuses = {
  PENDING: ['No payment confirmation', 'pending'],
  CHECKOUT_OPENED: ['Checkout launched', 'pending'],
  CHECKOUT_DISMISSED: ['Checkout closed', 'neutral'],
  CAPTURED: ['Captured locally', 'success'],
  FAILED: ['Failed locally', 'failed'],
}

const checkoutActivity = {
  'checkout.opened': 'Checkout launched',
  'checkout.dismissed': 'Checkout closed',
}

const paymentMethods = { upi: 'UPI', emi: 'EMI', netbanking: 'Net banking' }
const failureFields = ['error_description', 'error_code', 'error_source', 'error_step', 'error_reason']

const pendingPaymentNotes = {
  PENDING: 'The app has no record of a checkout launch, exit, or payment confirmation for this order.',
  CHECKOUT_OPENED: 'The browser launched Razorpay checkout. The app has no recorded exit or payment confirmation.',
  CHECKOUT_DISMISSED: 'The browser reported that Razorpay checkout closed. The app has no payment confirmation for this order.',
}

const dateTime = new Intl.DateTimeFormat('en-IN', {
  dateStyle: 'medium',
  timeStyle: 'short',
  timeZone: 'Asia/Kolkata',
})
const countFormat = new Intl.NumberFormat('en-IN')

function formatTime(value) {
  return value ? dateTime.format(new Date(value)) : '—'
}

function formatAmount({ amount_minor, currency }) {
  return new Intl.NumberFormat('en-IN', { style: 'currency', currency }).format(amount_minor / 100)
}

function statusLabel(status) {
  return status?.toLowerCase().replaceAll('_', ' ').replace(/^./, (letter) => letter.toUpperCase()) || '—'
}

function predictionProgress(fulfillment) {
  if (!fulfillment.entitlement_id) return ['Access not granted', 'neutral']
  if (fulfillment.watch_ready) return ['Ready in My Account', 'success']
  if (!fulfillment.account_visible) return ['Access unavailable in My Account', 'pending']
  if (!fulfillment.result_id) return ['Access active · No result recorded', 'pending']
  if (fulfillment.result_status === 'failed') return ['Prediction generation failed', 'failed']
  if (!fulfillment.has_reading_videos) return ['No reading videos available', 'pending']
  return ['Admin playback preview unavailable', 'pending']
}

function fulfillmentSummary({ service, fulfillment }) {
  if (service === 'future_prediction') return predictionProgress(fulfillment)
  if (!fulfillment.id) return ['Service request unavailable', 'neutral']
  if (fulfillment.payment_status !== 'PAID') {
    return ['Service payment · ' + statusLabel(fulfillment.payment_status), fulfillment.payment_status === 'FAILED' ? 'failed' : 'neutral']
  }
  if (fulfillment.status === 'COMPLETED' || fulfillment.status === 'completed') return ['Completed', 'success']
  if (service === 'temple_remedy') return ['Awaiting remedy completion', 'pending']
  if (fulfillment.status === 'cancelled') return ['Appointment cancelled', 'failed']
  if (['slot_fixed', 'booked', 'upcoming'].includes(fulfillment.status)) return ['Paid · ' + statusLabel(fulfillment.status), 'success']
  return ['Paid · ' + statusLabel(fulfillment.status), 'pending']
}

function PaymentStatus({ status }) {
  const [label, tone] = paymentStatuses[status] || [statusLabel(status), 'neutral']
  return <span className="payment-report-status" data-tone={tone}>{label}</span>
}

function FulfillmentStatus({ payment }) {
  const [label, tone] = fulfillmentSummary(payment)
  return <span className="payment-report-progress" data-tone={tone}>{label}</span>
}

function loadError(error, fallback) {
  return error.response?.data?.message || fallback
}

function TransactionList({ params, setParams }) {
  const [report, setReport] = useState(null)
  const [error, setError] = useState('')
  const [refresh, setRefresh] = useState(0)
  const query = params.toString()
  const userId = params.get('user_id')
  const hasFilters = ['search', 'service', 'status', 'from', 'to'].some((field) => params.has(field))

  useEffect(() => {
    const controller = new AbortController()
    setError('')
    setReport(null)
    fetchAdminPaymentTransactions(Object.fromEntries(new URLSearchParams(query)), controller.signal)
      .then((data) => { if (!controller.signal.aborted) setReport(data) })
      .catch((failure) => {
        if (!controller.signal.aborted) setError(loadError(failure, 'Unable to load Razorpay transactions.'))
      })
    return () => controller.abort()
  }, [query, refresh])

  function submitFilters(event) {
    event.preventDefault()
    const filters = new URLSearchParams()
    for (const [name, value] of new FormData(event.currentTarget)) {
      if (value.trim()) filters.set(name, value.trim())
    }
    if (userId) filters.set('user_id', userId)
    if (filters.toString() === query) setRefresh((count) => count + 1)
    else setParams(filters)
  }

  function changePage(page) {
    const next = new URLSearchParams(params)
    next.set('page', page)
    setParams(next)
  }

  function detailsLink(id) {
    const next = new URLSearchParams(params)
    next.set('transaction', id)
    return '?' + next
  }

  return (
    <>
      {userId && (
        <div className="payment-report-scope">
          <Link to={'/admin/users/' + userId + '/account'}>User #{userId} dashboard</Link>
          <Link to="/admin/payment-transactions">Show all users <span aria-hidden="true">→</span></Link>
        </div>
      )}
      <form className="payment-report-filters" onSubmit={submitFilters} key={query}>
        <label className="payment-report-search">Search
          <input type="search" name="search" maxLength={120} defaultValue={params.get('search') || ''} placeholder="Name, email, phone, or transaction ID" />
        </label>
        <label>Service
          <select name="service" defaultValue={params.get('service') || ''}>
            <option value="">All services</option>
            {Object.entries(services).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
          </select>
        </label>
        <label>Payment status
          <select name="status" defaultValue={params.get('status') || ''}>
            <option value="">All statuses</option>
            {Object.entries(paymentStatuses).map(([key, [label]]) => <option key={key} value={key}>{label}</option>)}
          </select>
        </label>
        <label>From (IST)<input type="date" name="from" defaultValue={params.get('from') || ''} /></label>
        <label>To (IST)<input type="date" name="to" defaultValue={params.get('to') || ''} /></label>
        <button className="payment-report-button is-primary" type="submit">Apply filters</button>
      </form>
      <div className="payment-report-list-heading">
        <h2>{report ? countFormat.format(report.pagination.total) + (report.pagination.total === 1 ? ' transaction' : ' transactions') : 'Transactions'}</h2>
        {hasFilters && <button type="button" className="payment-report-text-button" onClick={() => setParams(userId ? { user_id: userId } : {})}>Clear filters</button>}
      </div>
      {error && (
        <div className="payment-report-message is-error" role="alert">
          {error}
          <button type="button" className="payment-report-button" onClick={() => setRefresh((count) => count + 1)}>Retry</button>
        </div>
      )}
      {!report && !error && <p className="payment-report-message" role="status">Loading Razorpay transactions…</p>}
      {report && (
        <>
          {report.data.length ? (
            <div className="payment-report-table-wrap">
              <table className="payment-report-table" role="table" aria-label="Razorpay transactions">
                <thead role="rowgroup"><tr role="row">
                  <th role="columnheader" scope="col">Transaction</th><th role="columnheader" scope="col">Customer</th><th role="columnheader" scope="col">Service</th>
                  <th role="columnheader" scope="col" className="payment-report-amount">Amount</th><th role="columnheader" scope="col">Payment</th><th role="columnheader" scope="col">Fulfillment</th>
                  <th role="columnheader" scope="col">Details</th>
                </tr></thead>
                <tbody role="rowgroup">
                  {report.data.map((payment) => (
                    <tr role="row" key={payment.id}>
                      <td role="cell" className="payment-report-reference"><strong>#{payment.id}</strong><small>{formatTime(payment.created_at)}</small></td>
                      <td role="cell" className="payment-report-customer"><strong>{payment.user?.name || 'User unavailable'}</strong><small>{payment.user?.email}</small></td>
                      <td role="cell" className="payment-report-service"><span className="payment-report-mobile-label" aria-hidden="true">Service</span>{services[payment.service]}</td>
                      <td role="cell" className="payment-report-amount">{formatAmount(payment)}</td>
                      <td role="cell" className="payment-report-payment"><span className="payment-report-mobile-label" aria-hidden="true">Payment</span><PaymentStatus status={payment.report_status ?? payment.status} /></td>
                      <td role="cell" className="payment-report-fulfillment"><span className="payment-report-mobile-label" aria-hidden="true">Fulfillment</span><FulfillmentStatus payment={payment} /></td>
                      <td role="cell" className="payment-report-view"><Link className="payment-report-row-link" to={detailsLink(payment.id)} aria-label={'View transaction #' + payment.id}>View details <span aria-hidden="true">→</span></Link></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : <p className="payment-report-message">No Razorpay transactions on this page.</p>}
          {report.pagination.last_page > 1 || report.pagination.page > 1 ? (
              <nav className="payment-report-pagination" aria-label="Transaction pages">
                <button type="button" className="payment-report-button" disabled={report.pagination.page <= 1} onClick={() => changePage(report.pagination.page - 1)}>Previous</button>
                <span>Page {report.pagination.page} of {report.pagination.last_page}</span>
                <button type="button" className="payment-report-button" disabled={report.pagination.page >= report.pagination.last_page} onClick={() => changePage(report.pagination.page + 1)}>Next</button>
              </nav>
          ) : null}
        </>
      )}
    </>
  )
}

function Fields({ items }) {
  return (
    <dl className="payment-report-fields">
      {items.map(([label, value]) => (
        <div key={label}><dt>{label}</dt><dd>{value ?? '—'}</dd></div>
      ))}
    </dl>
  )
}

function Fulfillment({ payment }) {
  const { service, fulfillment: detail } = payment
  let fields

  if (service === 'future_prediction') {
    fields = [
      ['Prediction request', detail.prediction_request_id],
      ['Access', detail.access_status ? statusLabel(detail.access_status) : 'No access record'],
      ['Purchased years', detail.start_year ? detail.start_year + '–' + detail.end_year : null],
      ['Access granted (IST)', formatTime(detail.access_granted_at)],
      ['Prediction result', detail.result_id ? '#' + detail.result_id + ' · ' + statusLabel(detail.result_status) : 'No result recorded'],
      ['Result recorded (IST)', formatTime(detail.result_at)],
      ['My Account', detail.account_visible ? 'Purchase visible' : 'Purchase unavailable'],
      ['Playback readiness', detail.watch_ready ? 'Reading videos available' : 'Unavailable'],
    ]
  } else if (service === 'appointment') {
    fields = [
      ['Appointment', detail.number || detail.id],
      ['Appointment status', statusLabel(detail.status)],
      ['Appointment payment', statusLabel(detail.payment_status)],
      ['Appointment payment transaction', detail.linked_transaction_id],
      ['Appointment marked paid (IST)', formatTime(detail.paid_at)],
      ['Confirmed slot (IST)', formatTime(detail.slot_start_at)],
      ['Slot confirmed at (IST)', formatTime(detail.confirmed_at)],
      ['Meeting link', detail.has_meeting_link ? 'Available' : 'Unavailable'],
      ['Meeting email sent (IST)', formatTime(detail.meeting_email_sent_at)],
      ['Completed (IST)', formatTime(detail.completed_at)],
      ['Cancelled (IST)', formatTime(detail.cancelled_at)],
    ]
  } else {
    fields = [
      ['Remedy request', detail.request_id],
      ['Request status', statusLabel(detail.status)],
      ['Request payment', statusLabel(detail.payment_status)],
      ['Request marked paid (IST)', formatTime(detail.paid_at)],
      ['Remedy file or link', detail.has_remedy ? 'Available' : 'Unavailable'],
      ['Remedy uploaded (IST)', formatTime(detail.remedy_uploaded_at)],
      ['Completed (IST)', formatTime(detail.completed_at)],
    ]
  }

  return (
    <section className="payment-report-section">
      <h2>Service fulfillment</h2>
      <p><FulfillmentStatus payment={payment} /></p>
      <Fields items={fields} />
    </section>
  )
}

function PaymentId({ id }) {
  if (!id) return null

  return (
    <a className="payment-report-payment-link" href={`https://dashboard.razorpay.com/app/payments/${encodeURIComponent(id)}`} target="_blank" rel="noopener noreferrer">
      {id} <span aria-label="(opens in a new tab)">↗</span>
    </a>
  )
}

function isFailedWebhook(event) {
  return event.event_type === 'payment.failed'
}

function WebhookStatus({ event }) {
  const browserActivity = checkoutActivity[event.event_type]
  if (browserActivity) return <p>Reported by the customer’s browser</p>

  const verification = event.signature_verified ? 'Signature verified' : 'Signature unverified'
  return (
    <p>
      {[
        `${event.event_type.startsWith('checkout.') ? 'Checkout' : 'Webhook'} processing: ${statusLabel(event.processing_status)}`,
        verification,
        event.processed_at && 'Processed at ' + formatTime(event.processed_at),
        event.provider_event_id,
        event.error_message,
      ].filter(Boolean).join(' · ')}
    </p>
  )
}

function FailureDetails({ failure, historical = false, children }) {
  const technical = [
    ['Error code', failure?.error_code],
    ['Source', failure?.error_source],
    ['Step', failure?.error_step],
    ['Reason', failure?.error_reason],
  ].filter(([, value]) => value)

  return (
    <>
      <p className="payment-report-failure">
        {historical && 'Earlier failure: '}
        {failure?.error_description || 'Failure details unavailable'}
      </p>
      {children}
      {technical.length > 0 && (
        <details className="payment-report-technical">
          <summary>Technical error details</summary>
          <Fields items={technical} />
        </details>
      )}
    </>
  )
}

function PaymentAttempt({ snapshot, fromApi, events, failure }) {
  const amount = Number.isFinite(snapshot.amount) && snapshot.currency
    ? formatAmount({ amount_minor: snapshot.amount, currency: snapshot.currency })
    : null
  const method = Object.hasOwn(paymentMethods, snapshot.method)
    ? paymentMethods[snapshot.method]
    : snapshot.method ? statusLabel(snapshot.method) : 'Method unavailable'

  const metadata = (
    <p className="payment-report-attempt-meta">
      <span>{method}</span>
      {amount && <span>{amount}</span>}
      <PaymentId id={snapshot.id} />
    </p>
  )

  return (
    <>
      {failure ? <FailureDetails failure={failure} historical={snapshot.status !== 'failed'}>{metadata}</FailureDetails> : metadata}
      {fromApi && <p>{events.length ? 'Status from Razorpay API' : 'Razorpay API · No matching webhook in YGAdmin'}</p>}
      {events.map((event) => {
        const hasDifferentFailure = isFailedWebhook(event)
          && failureFields.some((field) => event.payment[field] && event.payment[field] !== failure?.[field])
        return (
          <div className="payment-report-webhook" key={event.id}>
            <span>{event.event_type} · <time dateTime={event.created_at}>{formatTime(event.created_at)}</time></span>
            <WebhookStatus event={event} />
            {hasDifferentFailure && <FailureDetails failure={event.payment} historical />}
          </div>
        )
      })}
    </>
  )
}

function paymentTimeline(payment, refreshedAttempts) {
  const attempts = new Map()
  const webhookOnly = []
  for (const event of payment.events) {
    if (!event.payment?.id) {
      webhookOnly.push(event)
      continue
    }
    const entry = attempts.get(event.payment.id) ?? { events: [] }
    entry.events.push(event)
    attempts.set(event.payment.id, entry)
  }
  for (const attempt of refreshedAttempts) {
    attempts.set(attempt.id, { events: [], ...attempts.get(attempt.id), api: attempt })
  }

  const timeline = [
    { label: payment.razorpay_order_id ? 'Razorpay order created' : 'Local order created', time: payment.created_at },
    { label: 'Payment recorded locally', time: payment.paid_at },
    { label: 'Verification recorded locally', time: payment.verified_at },
    ...webhookOnly.map((event) => {
      const browserActivity = checkoutActivity[event.event_type]
      return {
        key: 'event-' + event.id,
        tone: isFailedWebhook(event) || event.processing_status === 'FAILED' ? 'failed' : 'neutral',
        label: browserActivity ?? (event.event_type.startsWith('checkout.') ? 'Checkout' : 'Webhook') + ' · ' + event.event_type,
        time: event.created_at,
        details: <>
          {isFailedWebhook(event) && <FailureDetails />}
          <WebhookStatus event={event} />
        </>,
      }
    }),
    ...Array.from(attempts, ([id, { events, api }]) => {
      const latest = events.findLast((event) => event.signature_verified) ?? events.at(-1)
      const recordedFailure = events.findLast((event) => event.signature_verified && isFailedWebhook(event))
        ?? events.findLast(isFailedWebhook)
      const recorded = latest?.payment
      const status = api?.status ?? recorded?.status ?? (latest && isFailedWebhook(latest) ? 'failed' : null)
      const snapshot = {
        ...recorded,
        ...api,
        id,
        status,
        method: api?.method ?? recorded?.method,
        amount: api?.amount ?? recorded?.amount,
        currency: api?.currency ?? recorded?.currency ?? payment.currency,
      }
      const failure = status === 'failed'
        ? Object.fromEntries(failureFields.map((field) => [field, api?.[field] ?? recordedFailure?.payment[field] ?? recorded?.[field]]))
        : recordedFailure?.payment
      return {
        key: id,
        label: status ? 'Payment · ' + statusLabel(status) : 'Payment attempt',
        tone: status === 'failed' ? 'failed' : status === 'captured' ? 'success' : 'pending',
        time: api?.created_at ?? recorded?.created_at ?? events[0]?.created_at,
        details: <PaymentAttempt snapshot={snapshot} fromApi={Boolean(api)} events={events} failure={failure} />,
      }
    }),
  ]

  return timeline.filter((item) => item.time || item.key)
    .sort((first, second) => (Date.parse(first.time) || Infinity) - (Date.parse(second.time) || Infinity))
}

function TransactionTimeline({ payment, id }) {
  const [refresh, setRefresh] = useState(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const request = useRef(null)
  const timeline = paymentTimeline(payment, refresh?.attempts ?? [])

  useEffect(() => () => request.current?.abort(), [])

  async function refreshStatus() {
    if (request.current) return
    const controller = new AbortController()
    request.current = controller
    setLoading(true)
    setError('')
    try {
      const data = await refreshAdminPaymentStatus(id, controller.signal)
      if (!controller.signal.aborted) setRefresh(data)
    } catch (failure) {
      if (!controller.signal.aborted) setError(loadError(failure, 'Unable to refresh payment status from Razorpay.'))
    } finally {
      request.current = null
      if (!controller.signal.aborted) setLoading(false)
    }
  }

  return (
    <section className="payment-report-section">
      <div className="payment-report-activity-heading">
        <h2>Payment activity <small>IST</small></h2>
        <button className="payment-report-button" type="button" disabled={loading || !payment.razorpay_order_id} onClick={refreshStatus}>
          Refresh Payment Status
        </button>
      </div>
      <div className="payment-report-refresh-status" role="status">
        {loading && <p>Fetching payment attempts from Razorpay…</p>}
        {refresh && <p>Last refreshed <time dateTime={refresh.refreshed_at}>{formatTime(refresh.refreshed_at)} IST</time></p>}
        {refresh && !refresh.attempts.length && <p>Razorpay returned no payment attempts for this order.</p>}
      </div>
      {error && <p className="payment-report-refresh-error" role="alert">{error}</p>}
      <ol className="payment-report-timeline">
        {timeline.map((event) => (
          <li key={event.key ?? event.label} data-tone={event.tone || 'neutral'}>
            <strong>{event.label}</strong>
            {event.time && <time dateTime={event.time}>{formatTime(event.time)}</time>}
            {event.details}
          </li>
        ))}
      </ol>
      {!payment.events.length && !refresh?.attempts.length && <p className="payment-report-activity-note">No further activity recorded.</p>}
    </section>
  )
}

function TransactionDetails({ id }) {
  const [payment, setPayment] = useState(null)
  const [error, setError] = useState('')
  const [refresh, setRefresh] = useState(0)
  const reportStatus = payment?.report_status ?? payment?.status

  useEffect(() => {
    const controller = new AbortController()
    setError('')
    setPayment(null)
    fetchAdminPaymentTransaction(id, controller.signal)
      .then((data) => { if (!controller.signal.aborted) setPayment(data) })
      .catch((failure) => {
        if (!controller.signal.aborted) {
          setError(failure.response?.status === 404 ? 'Razorpay transaction not found.' : loadError(failure, 'Unable to load this transaction.'))
        }
      })
    return () => controller.abort()
  }, [id, refresh])

  return (
    <>
      {error && <div className="payment-report-message is-error" role="alert">
        {error}
        <button className="payment-report-button" type="button" onClick={() => setRefresh((count) => count + 1)}>Retry</button>
      </div>}
      {!payment && !error && <p className="payment-report-message" role="status">Loading transaction…</p>}
      {payment && (
        <>
          <section className="payment-report-section">
            <div className="payment-report-detail-heading">
              <div>
                <h2>{services[payment.service]}</h2>
                <div className="payment-report-detail-amount">{formatAmount(payment)} <PaymentStatus status={reportStatus} /></div>
              </div>
              <div className="payment-report-actions">
                {payment.user && <Link className="payment-report-button" to={'/admin/users/' + payment.user.id + '/account'}>View user dashboard</Link>}
                <button className="payment-report-button" type="button" onClick={() => setRefresh((count) => count + 1)}>Refresh</button>
              </div>
            </div>
            {pendingPaymentNotes[reportStatus] && <p className="payment-report-outcome">{pendingPaymentNotes[reportStatus]}</p>}
            <Fields items={[
              ['User', payment.user?.name],
              ['Email', payment.user?.email],
              ['Phone', payment.user?.phone_e164],
              ['Razorpay order ID', payment.razorpay_order_id],
              ['Razorpay payment ID', payment.razorpay_payment_id && <PaymentId key={payment.razorpay_payment_id} id={payment.razorpay_payment_id} />],
              ['Recorded failure', [payment.failure_code, payment.failure_description].filter(Boolean).join(' · ') || 'None recorded'],
            ]} />
          </section>
          <div className="payment-report-detail-grid">
            <TransactionTimeline payment={payment} id={id} />
            <Fulfillment payment={payment} />
          </div>
        </>
      )}
    </>
  )
}

export default function AdminPaymentTransactionsPage() {
  const [params, setParams] = useSearchParams()
  const transaction = params.get('transaction')
  const listParams = new URLSearchParams(params)
  listParams.delete('transaction')
  const listPath = '/admin/payment-transactions' + (listParams.size ? '?' + listParams : '')

  return (
    <main className="payment-report">
      <header className="payment-report-header">
        <div>
          <Link className="payment-report-back" to={transaction ? listPath : '/admin'}>
            <span aria-hidden="true">←</span> {transaction ? 'Payment transactions' : 'Admin dashboard'}
          </Link>
          <h1>{transaction ? 'Transaction #' + transaction : 'Payment transactions'}</h1>
          {!transaction && <p>Track Razorpay payments and the fulfillment of each purchase.</p>}
        </div>
      </header>
      {transaction
        ? <TransactionDetails key={transaction} id={encodeURIComponent(transaction)} />
        : <section className="payment-report-list" aria-label="Razorpay transaction report">
            <TransactionList params={listParams} setParams={setParams} />
          </section>}
    </main>
  )
}
