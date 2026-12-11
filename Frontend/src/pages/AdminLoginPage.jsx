import { useState } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { loginAdmin, sendAdminOtp, setAdminPin, verifyAdminOtp } from '../services/adminService'
import { saveAdminToken, saveAdminUser } from '../utils/auth'
import './AdminLoginPage.css'

function PinField({ label, value, onChange, autoComplete, autoFocus }) {
  return (
    <label>
      {label}
      <input
        type="password"
        inputMode="numeric"
        autoComplete={autoComplete}
        pattern="[0-9]{4}"
        maxLength={4}
        value={value}
        onChange={(event) => onChange(event.target.value.replace(/\D/g, ''))}
        autoFocus={autoFocus}
        required
      />
    </label>
  )
}

function AdminLoginPage() {
  const navigate = useNavigate()
  const [searchParams] = useSearchParams()
  const redirectTo = searchParams.get('redirect') || '/admin'
  const [step, setStep] = useState('login')
  const [email, setEmail] = useState('')
  const [otp, setOtp] = useState('')
  const [setupToken, setSetupToken] = useState('')
  const [pin, setPin] = useState('')
  const [confirmedPin, setConfirmedPin] = useState('')
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState('')
  const [errorMessage, setErrorMessage] = useState('')

  const goTo = (nextStep) => {
    setStep(nextStep)
    setOtp('')
    setSetupToken('')
    setPin('')
    setConfirmedPin('')
    setNotice('')
    setErrorMessage('')
  }

  const sendCode = async () => {
    const response = await sendAdminOtp(email.trim())
    goTo('otp')
    setNotice(`${response.message} The code expires in five minutes.`)
  }

  const verifyCode = async () => {
    const response = await verifyAdminOtp(email.trim(), otp)
    goTo('newPin')
    setSetupToken(response.setup_token)
  }

  const savePin = async () => {
    if (pin !== confirmedPin) {
      setErrorMessage('The PINs do not match.')
      return
    }

    await setAdminPin(email.trim(), setupToken, pin)
    setEmail('')
    goTo('login')
    setNotice('Your PIN is ready. Enter it to sign in.')
  }

  const signIn = async () => {
    const response = await loginAdmin(pin)
    saveAdminToken(response.token)
    saveAdminUser(response.user)
    navigate(redirectTo, { replace: true })
  }

  const actions = {
    login: { submit: signIn, label: 'Log in to Admin', busyLabel: 'Signing in...' },
    email: { submit: sendCode, label: 'Send verification code', busyLabel: 'Sending...' },
    otp: { submit: verifyCode, label: 'Verify email', busyLabel: 'Verifying...' },
    newPin: { submit: savePin, label: 'Save PIN', busyLabel: 'Saving...' },
  }
  const action = actions[step]

  const run = async (submit) => {
    setBusy(true)
    setErrorMessage('')
    try {
      await submit()
    } catch (error) {
      const status = error.response?.status
      if (status === 410 && step === 'newPin') {
        goTo('email')
      }
      setErrorMessage(status === 429
        ? 'Too many attempts. Wait a few minutes before trying again.'
        : error.response?.data?.message || 'Something went wrong. Please try again.')
    } finally {
      setBusy(false)
    }
  }

  return (
    <main className="admin-login-shell">
      <section className="admin-login-card">
        <div className="admin-login-brand">
          <span>YGT</span>
          <div>
            <p>Your Good Time</p>
            <h1>Admin Access</h1>
          </div>
        </div>

        <form className="admin-login-form" onSubmit={(event) => {
          event.preventDefault()
          if (!busy) run(action.submit)
        }}>
          <fieldset disabled={busy}>
            {notice && <p className="admin-login-hint" role="status">{notice}</p>}
            {step === 'login' && <PinField label="Four-digit PIN" value={pin} onChange={setPin} autoComplete="current-password" autoFocus />}
            {step === 'email' && (
              <label>
                Admin email
                <input type="email" value={email} onChange={(event) => setEmail(event.target.value)} autoComplete="email" required autoFocus />
              </label>
            )}
            {step === 'otp' && (
              <label>
                Four-digit verification code
                <input
                  type="text"
                  inputMode="numeric"
                  autoComplete="one-time-code"
                  pattern="[0-9]{4}"
                  maxLength={4}
                  value={otp}
                  onChange={(event) => setOtp(event.target.value.replace(/\D/g, ''))}
                  required
                  autoFocus
                />
              </label>
            )}
            {step === 'newPin' && (
              <>
                <PinField label="New four-digit PIN" value={pin} onChange={setPin} autoComplete="new-password" autoFocus />
                <PinField label="Confirm PIN" value={confirmedPin} onChange={setConfirmedPin} autoComplete="new-password" />
              </>
            )}
            {errorMessage && <p className="admin-login-error" role="alert">{errorMessage}</p>}
            <button type="submit">{busy ? action.busyLabel : action.label}</button>
            <div className="admin-login-actions">
              {step === 'login' ? (
                <button type="button" onClick={() => goTo('email')}>Set or reset PIN</button>
              ) : (
                <button type="button" onClick={() => goTo('login')}>Back to PIN login</button>
              )}
              {step === 'otp' && <button type="button" onClick={() => run(sendCode)}>Resend code</button>}
            </div>
          </fieldset>
        </form>

        <button type="button" className="admin-login-home" onClick={() => navigate('/home')}>
          Back to website
        </button>
      </section>
    </main>
  )
}

export default AdminLoginPage
