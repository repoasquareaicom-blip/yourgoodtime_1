import { useCallback, useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import musicAnnouncement, {
  getAnnouncementStorageKey,
  isMusicAnnouncementEnabled,
  POPUP_DELAY_MS,
} from '../../config/musicAnnouncementConfig'
import { GramophoneArt, VeenaArt, ZodiacWheel } from './MusicBanner'
import musicFonts from './musicFonts.css?inline'
import './MusicAnnouncement.css'

const SPARKLE_COUNT = 12

function markDismissed() {
  try {
    window.localStorage.setItem(getAnnouncementStorageKey(), '1')
  } catch {
    // Storage can be blocked by browser privacy settings; dismissal still works.
  }
}

function wasDismissed() {
  try {
    return window.localStorage.getItem(getAnnouncementStorageKey()) === '1'
  } catch {
    return false
  }
}

/**
 * One-time launch announcement for the Horoscope & Raaga music experience.
 * Rendered by HomePage only: no timer exists on other routes or during splash.
 * Promotional visibility is independent of permanent music availability.
 */
export default function MusicAnnouncement({ homepageReady = false, blocked = false }) {
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const panelRef = useRef(null)
  const closeButtonRef = useRef(null)
  const previouslyFocusedRef = useRef(null)
  const configEnabled = isMusicAnnouncementEnabled()
  const showAnnouncement = configEnabled && homepageReady && !blocked

  const dismiss = useCallback(() => {
    markDismissed()
    setOpen(false)
  }, [])

  useEffect(() => {
    if (!showAnnouncement || wasDismissed()) return undefined
    const timer = window.setTimeout(() => setOpen(true), Math.max(0, Number(POPUP_DELAY_MS) || 2500))
    return () => window.clearTimeout(timer)
  }, [showAnnouncement])

  // If another workflow opens while the popup is waiting, keep it suppressed.
  useEffect(() => {
    if (!showAnnouncement && open) setOpen(false)
  }, [showAnnouncement, open])

  useEffect(() => {
    if (!open) return undefined

    previouslyFocusedRef.current = document.activeElement
    const focusTimer = window.setTimeout(() => closeButtonRef.current?.focus(), 0)

    const handleKeyDown = (event) => {
      if (event.key === 'Escape') {
        event.preventDefault()
        event.stopPropagation()
        dismiss()
        return
      }
      if (event.key !== 'Tab') return

      const focusable = panelRef.current?.querySelectorAll(
        'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
      )
      if (!focusable?.length) return
      const first = focusable[0]
      const last = focusable[focusable.length - 1]
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault()
        last.focus()
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault()
        first.focus()
      }
    }

    document.addEventListener('keydown', handleKeyDown, true)
    return () => {
      window.clearTimeout(focusTimer)
      document.removeEventListener('keydown', handleKeyDown, true)
      if (previouslyFocusedRef.current instanceof HTMLElement) previouslyFocusedRef.current.focus()
    }
  }, [open, dismiss])

  if (!open) return null

  const handleExplore = () => {
    dismiss()
    navigate(musicAnnouncement.destinationRoute)
  }

  return (
    <div className="music-announcement-overlay" onMouseDown={(event) => { if (event.target === event.currentTarget) dismiss() }}>
      <section
        ref={panelRef}
        className="music-announcement"
        role="dialog"
        aria-modal="true"
        aria-labelledby="music-announcement-title"
        aria-describedby="music-announcement-description"
      >
        <style>{musicFonts}</style>
        <div className="music-announcement-sparkles" aria-hidden="true">
          {Array.from({ length: SPARKLE_COUNT }, (_, i) => (
            <span
              key={i}
              className="music-announcement-sparkle"
              style={{
                left: `${(i * 29 + 8) % 100}%`,
                top: `${(i * 37 + 12) % 100}%`,
                animationDelay: `${(i % 6) * 0.55}s`,
                animationDuration: `${2.8 + (i % 4) * 0.6}s`,
              }}
            />
          ))}
        </div>

        <button
          ref={closeButtonRef}
          type="button"
          className="music-announcement-close"
          onClick={dismiss}
          aria-label="Close music announcement"
        >
          <span aria-hidden="true">×</span>
        </button>

        <div className="music-announcement-art" aria-hidden="true">
          <div className="music-banner-glow" />
          <ZodiacWheel />
          <div className="music-banner-instruments">
            <VeenaArt />
            <GramophoneArt />
          </div>
        </div>

        <div className="music-announcement-content">
          <p className="music-announcement-kicker">{musicAnnouncement.highlight}</p>
          <h2 id="music-announcement-title" className="music-announcement-title">
            <span lang="ta">{musicAnnouncement.popupTitle}</span>{' '}
            <span lang="en" className="music-announcement-title-en">– {musicAnnouncement.popupEnglishTitle}</span>
          </h2>
          <div id="music-announcement-description">
            <div className="music-copy-headline">
              <p lang="ta">{musicAnnouncement.popupHeadingTa}</p>
              <p lang="en">{musicAnnouncement.popupHeadingEn}</p>
            </div>
            <div className="music-announcement-description music-copy-description">
              <p lang="ta">{musicAnnouncement.popupDescriptionTa}</p>
              <p lang="en">{musicAnnouncement.popupDescription}</p>
            </div>
          </div>

          <div className="music-announcement-actions">
            <button type="button" className="music-announcement-primary" onClick={handleExplore}>
              {musicAnnouncement.primaryButtonText}
            </button>
            <button type="button" className="music-announcement-secondary" onClick={dismiss}>
              {musicAnnouncement.secondaryButtonText}
            </button>
          </div>
        </div>
      </section>
    </div>
  )
}
