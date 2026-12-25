import music from '../config/musicAnnouncementConfig'
import musicFonts from '../components/music/musicFonts.css?inline'
import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import HeaderAuthActions from '../components/common/HeaderAuthActions'
import PrimaryNav from '../components/common/PrimaryNav'
import PlaceAutocomplete from '../components/common/PlaceAutocomplete'
import SouthIndianHoroscopeChart from '../components/common/SouthIndianHoroscopeChart'
import RaagaCollection from '../components/music/RaagaCollection'
import ygtLogo from '../assets/yt-logo.png'
import api from '../services/api'
import { resolveBirthTimezone } from '../utils/birthTimezone'
import { birthDateToday, checkBirthDate, displayBirthDate } from '../utils/musicBirthDate'
import MusicBirthDate from '../components/music/MusicBirthDate'
import { scrollPageToTop } from '../utils/scrollPageToTop'
import './HomePage.css'
import './MusicPage.css'

const root = '/music/personalized/'
const services = [
  ['Free Past Prediction', '/past-prediction'], ['Know Your Future', '/future'],
  ['Temple Remedies', '/home?openTempleRemedy=1'], ['Talk to an Astrologer', '/home?openTalkToAstrologer=1'],
]

const concernIcons = {
  Q1: '💍', Q2: '🤝', Q3: '🌿', Q4: '👪', Q5: '♥',
  Q6: '💰', Q7: '🧾', Q8: '💼', Q9: '📈', Q10: '🏠',
}

function RecommendationModes({ mode, disabled, onSelect }) {
  return <section className="rr-panel rr-recommendation-modes" aria-label="Recommendation options">
    <h3>Discover Your Personalized Raagas</h3>
    <div className="rr-mode-grid" role="group" aria-label="Choose recommendation type">
      <button type="button" className="rr-mode-card" aria-pressed={mode === 'birth'}
        disabled={disabled} onClick={() => onSelect('birth')}>
        <span className="rr-mode-icon" aria-hidden="true">♫</span>
        <span className="rr-mode-copy">
          <strong>Raagas for Your Current Period</strong>
          <span>Discover raagas based on your current Dasha and Bhukti.</span>
          <span className="rr-mode-action">{mode === 'birth' ? 'Showing your Raagas' : 'View My Raagas'} <span aria-hidden="true">↓</span></span>
        </span>
      </button>
      <button type="button" className="rr-mode-card rr-mode-concern" aria-pressed={mode === 'concern'}
        disabled={disabled} onClick={() => onSelect('concern')}>
        <span className="rr-mode-icon" aria-hidden="true">♡</span>
        <span className="rr-mode-copy">
          <strong>Raagas for Your Life Concerns</strong>
          <span>Explore raagas inspired by your horoscope and personal concerns.</span>
          <span className="rr-mode-action">Choose a Life Concern <span aria-hidden="true">↓</span></span>
        </span>
      </button>
    </div>
  </section>
}

function ConcernSelector({ questions, code, disabled, pending, questionError, onSelect }) {
  return <section className="rr-panel rr-concern" aria-busy={pending === 'question'}>
    <h3>What Is on Your Mind?</h3>
    <p>Select a concern to discover personalized raagas inspired by your birth chart.</p>
    {questions.length ? <div className="rr-concern-grid" role="group" aria-label="Choose a life concern">
      {questions.map(q => <button type="button" key={q.code} className="rr-concern-card"
        aria-pressed={code === q.code} disabled={disabled} onClick={event => onSelect(event, q.code)}>
        <span className="rr-concern-icon" aria-hidden="true">{concernIcons[q.code] || '♡'}</span>
        <span>{q.label}</span>
      </button>)}
    </div> : <p role="status">Life concerns are not available right now.</p>}
    {pending === 'question' && <div className="rr-loading" role="status">Finding your recommended Raagas…</div>}
    {questionError && <div role="alert">{questionError}</div>}
    <small>Inspired by traditional astrology. Music offers no guarantee of health, financial or other outcomes.</small>
  </section>
}

function Summary({ chart }) {
  const { lagna, current_dasha, current_bhukti } = chart
  return <section className="rr-panel rr-summary">
    <div>
      <h3>Your Birth Chart</h3>
      <p>Lagnam<strong><span lang="ta">{lagna.name_ta}</span> · {lagna.name_en} ({lagna.sign})</strong></p>
      {[current_dasha, current_bhukti].map((period, i) => <p key={i}>
        Current {i ? 'Bhukti' : 'Dasha'}<strong>{period.lord_label}</strong>
        {period.start_date} – {period.end_date}
      </p>)}
    </div>
    <SouthIndianHoroscopeChart lagna={lagna} positions={chart.planetary_positions}
      dashaLord={current_dasha.lord} bhuktiLord={current_bhukti.lord} />
  </section>
}

function Promotion({ registered }) {
  return <section className="rr-panel rr-promo">
    <h3>Your Horoscope Has More to Tell</h3>
    {!registered && <p>Create a free account and explore additional personalized astrological services.</p>}
    <div>{services.map(([label, path]) => registered ? <Link key={path} to={path}>{label}</Link> : <span key={path}>{label}</span>)}</div>
    {!registered && <Link className="rr-action" to="/login?mode=register&redirect=%2Fmusic">Create Free Account</Link>}
    <small>{!registered && 'Registration is optional. '}Selected premium services are chargeable.</small>
  </section>
}

function MusicPage() {
  const navigate = useNavigate()
  const [setup, setSetup] = useState(null)
  const [retry, setRetry] = useState(0)
  const [birth, setBirth] = useState({ date: '', time: '', query: '', place: null })
  const [chart, setChart] = useState(null)
  const [code, setCode] = useState('')
  const [extra, setExtra] = useState(null)
  const [mode, setMode] = useState('birth')
  const [scrollRequest, setScrollRequest] = useState(null)
  const [playing, setPlaying] = useState('')
  const [pending, setPending] = useState('')
  const [error, setError] = useState('')
  const [questionError, setQuestionError] = useState('')
  const busy = useRef(false)
  const summary = useRef(null)
  const concerns = useRef(null)
  const result = useRef(null)

  // Scroll only after React has mounted the requested section.
  function showResults(target) { setScrollRequest({ target }) }
  useEffect(() => {
    if (!scrollRequest) return
    const frame = requestAnimationFrame(() => scrollRequest.target.current?.scrollIntoView({
      behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth',
      block: 'start',
    }))
    return () => cancelAnimationFrame(frame)
  }, [scrollRequest])

  useEffect(() => {
    const previous = document.title
    const stopPlayback = () => setPlaying('')
    window.addEventListener('pagehide', stopPlayback)
    document.title = music.popupTitle + ' – ' + music.popupEnglishTitle + ' | Your Good Time'
    return () => {
      window.removeEventListener('pagehide', stopPlayback)
      document.title = previous
    }
  }, [])

  useEffect(() => {
    scrollPageToTop()
    const controller = new AbortController()
    let session
    try { session = sessionStorage.getItem('ygt_music_session') } catch { /* memory only */ }
    api.get(root + 'questions', { signal: controller.signal, headers: { 'X-Music-Session': session } })
      .then(({ data }) => {
        if (controller.signal.aborted) return
        if (data.guest_session) {
          try { sessionStorage.setItem('ygt_music_session', data.guest_session) } catch { /* memory only */ }
        }
        const p = data.profile
        if (p) setBirth({ date: displayBirthDate(p.date_of_birth), time: p.time_of_birth, query: p.place_of_birth || '',
          place: { ...p, place_name: p.place_of_birth } })
        setSetup(data)
      }).catch(() => {
        if (!controller.signal.aborted) setError('Unable to load the music page. Check your connection and try again.')
      })
    return () => controller.abort()
  }, [retry])

  function clearQuestion() {
    setExtra(null)
    setQuestionError('')
    setPlaying(current => current.startsWith('concern:') ? '' : current)
  }

  function edit(change) {
    setBirth(current => ({ ...current, ...change }))
    setChart(null)
    setError('')
    setCode('')
    setMode('birth')
    clearQuestion()
    setPlaying('')
  }

  function selectMode(next) {
    if (busy.current) return
    if (next !== mode) setPlaying('')
    setMode(next)
    showResults(next === 'concern' ? concerns : result)
  }

  async function submit(event, questionCode = '') {
    event.preventDefault()
    const question = Boolean(questionCode)
    if (!setup || busy.current || (question && !chart)) return
    if (question && questionCode === code && extra) {
      showResults(result)
      return
    }
    const { date, time, place } = birth
    const timezone = resolveBirthTimezone(place)
    const dob = checkBirthDate(date, birthDateToday(timezone))
    if (!question && dob.error) {
      setError(dob.error)
      return
    }
    if (!question && (!place?.place_name || !timezone || !time)) {
      setError('Enter a valid date and time and choose a birthplace from the suggestions.')
      return
    }
    busy.current = true
    setPending(question ? 'question' : 'chart')
    setError('')
    clearQuestion()
    if (question) setCode(questionCode)
    else { setChart(null); setPlaying(''); setCode(''); setMode('birth') }
    try {
      const payload = question ? { context: chart.context, question_code: questionCode } : {
        date_of_birth: dob.iso, time_of_birth: time, timezone, place_of_birth: place.place_name,
        latitude: place.latitude, longitude: place.longitude, country: place.country, country_code: place.country_code,
      }
      const { data } = await api.post(root + (question ? 'question' : 'horoscope'), payload, {
        headers: { 'X-Music-Session': setup.guest_session }, timeout: 280000,
      })
      if (question) { setExtra(data); showResults(result) }
      else { setChart(data); showResults(summary) }
    } catch (err) {
      const status = err.response?.status
      const message = status === 429 ? 'Request limit reached. Please try again later.'
        : [410, 409, 422].includes(status) ? err.response.data.message
          : 'Unable to load your Raagas. Check your connection and try again.'
      if (question) setQuestionError(message)
      else setError(message)
    } finally {
      busy.current = false
      setPending('')
    }
  }

  const disabled = !setup || Boolean(pending)
  return (
    <main className="music-page">
      <section className="music-page-shell">
        <header className="home-hero-header music-page-topbar">
          <div className="home-hero-brand" onClick={() => navigate('/home')} role="button" tabIndex={0} onKeyDown={e => { if (e.key === 'Enter') navigate('/home') }}>
            <img src={ygtLogo} alt="YGT" className="home-hero-logo" />
            <div className="home-hero-brand-copy">
              <h1>Your Good Time</h1>
              <p>Your Journey Written in the Stars</p>
            </div>
          </div>
          <PrimaryNav inlineHeader />
          <HeaderAuthActions showCreateAccount={setup?.registered === false} redirectTo="/music" />
        </header>
        <style>{musicFonts}</style>
        <div className="rr-hero">
          <strong>{music.highlight}</strong>
          <h2><span lang="ta">{music.popupTitle}</span> <span lang="en" className="music-hero-title-en">– {music.popupEnglishTitle}</span></h2>
          <div className="music-copy-headline">
            <p lang="ta">{music.popupHeadingTa}</p>
            <p lang="en">{music.popupHeadingEn}</p>
          </div>
          <div className="music-copy-description">
            <p lang="ta">{music.popupDescriptionTa}</p>
            <p lang="en">{music.popupDescription}</p>
          </div>
        </div>
        <form className="rr-panel rr-birth" onSubmit={event => submit(event)}>
          <MusicBirthDate value={birth.date} disabled={disabled} today={birthDateToday(resolveBirthTimezone(birth.place))}
            onChange={date => edit({ date })} />
          <label>Time of birth
            <input type="time" required disabled={disabled} value={birth.time} onChange={e => edit({ time: e.target.value })} />
          </label>
          <div className="rr-place">Place of birth
            <PlaceAutocomplete required disabled={disabled} value={birth.query}
              placeholder="Select place of birth" describedBy="rr-place-help"
              onChange={query => edit({ query, place: null })} onSelect={place => edit({ place })} />
            <small id="rr-place-help">Not listed? Select the nearest main city.</small>
          </div>
          <button className="rr-action" disabled={disabled}>Find My Raagas</button>
          {pending === 'chart' && <div className="rr-loading" role="status">Discovering your personalized Raagas…</div>}
          {error && <div role="alert">{error} {!setup && <button type="button" onClick={() => { setError(''); setRetry(retry + 1) }}>Retry</button>}</div>}
        </form>
        {chart && <div ref={summary} className="rr-results">
          <Summary chart={chart} />
          <RecommendationModes mode={mode} disabled={disabled} onSelect={selectMode} />
          {mode === 'concern' && <div className="rr-results" ref={concerns}>
            <ConcernSelector questions={setup.questions || []} code={code} disabled={disabled}
              pending={pending} questionError={questionError} onSelect={submit} />
          </div>}
          {(mode === 'birth' || extra) && <div className="rr-results" ref={result}>
            {mode === 'concern' && <div className="rr-result-navigation">
              <button type="button" disabled={disabled} onClick={() => selectMode('birth')}>← Current Period Raagas</button>
              <button type="button" disabled={disabled} onClick={() => showResults(concerns)}>Change Life Concern ↑</button>
            </div>}
            {mode === 'birth'
              ? <RaagaCollection key="birth" section="birth" title="Your Recommended Raagas" recommendations={chart.recommendations} {...{ playing, setPlaying }} />
              : <RaagaCollection key={code} section="concern" title={setup.questions.find(q => q.code === code)?.label || 'Recommended Raagas'}
                recommendations={extra.recommendations} {...{ playing, setPlaying }} />}
          </div>}
          <Promotion registered={setup.registered} />
        </div>}
      </section>
    </main>
  )
}

export default MusicPage
