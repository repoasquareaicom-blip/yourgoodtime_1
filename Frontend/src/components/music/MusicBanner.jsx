import { useEffect, useState } from 'react'
import { getMusicConfig } from '../../services/musicService'
import { useNavigate } from 'react-router-dom'
import music from '../../config/musicAnnouncementConfig'
import musicFonts from './musicFonts.css?inline'
import './MusicBanner.css'

export function VeenaArt() {
  return (
    <svg className="music-art-veena" viewBox="0 0 120 220" aria-hidden="true" focusable="false">
      <defs>
        <linearGradient id="veenaGold" x1="0%" y1="0%" x2="100%" y2="100%">
          <stop offset="0%" stopColor="#f8e7a0" />
          <stop offset="45%" stopColor="#d8a93a" />
          <stop offset="100%" stopColor="#8a5a12" />
        </linearGradient>
        <linearGradient id="veenaWood" x1="0%" y1="0%" x2="0%" y2="100%">
          <stop offset="0%" stopColor="#7a4a1e" />
          <stop offset="100%" stopColor="#3d220d" />
        </linearGradient>
      </defs>
      <ellipse cx="60" cy="182" rx="34" ry="28" fill="url(#veenaWood)" stroke="url(#veenaGold)" strokeWidth="2.5" />
      <ellipse cx="60" cy="182" rx="24" ry="19" fill="none" stroke="#f0d77a" strokeWidth="1" opacity="0.7" />
      <path d="M56 28 C56 20 64 20 64 28 L66 156 L54 156 Z" fill="url(#veenaWood)" stroke="url(#veenaGold)" strokeWidth="2" />
      <path d="M48 24 L72 24 L70 36 L50 36 Z" fill="#5a3315" stroke="url(#veenaGold)" strokeWidth="1.5" />
      <circle cx="60" cy="18" r="10" fill="url(#veenaWood)" stroke="url(#veenaGold)" strokeWidth="2" />
      <circle cx="60" cy="18" r="4" fill="#f2d36a" opacity="0.8" />
      <g stroke="#f3d978" strokeWidth="1" fill="none" opacity="0.9">
        <path d="M57 36 L57 158" />
        <path d="M60 36 L60 158" />
        <path d="M63 36 L63 158" />
      </g>
      <g fill="url(#veenaGold)">
        <rect x="44" y="52" width="5" height="10" rx="1.5" />
        <rect x="71" y="52" width="5" height="10" rx="1.5" />
        <rect x="44" y="74" width="5" height="10" rx="1.5" />
        <rect x="71" y="74" width="5" height="10" rx="1.5" />
      </g>
      <path d="M38 150 C30 150 26 164 32 176" fill="none" stroke="url(#veenaGold)" strokeWidth="2" />
      <path d="M82 150 C90 150 94 164 88 176" fill="none" stroke="url(#veenaGold)" strokeWidth="2" />
      <ellipse cx="60" cy="182" rx="10" ry="7" fill="#f2d36a" opacity="0.18" />
    </svg>
  )
}

export function GramophoneArt() {
  return (
    <svg className="music-art-gramophone" viewBox="0 0 140 140" aria-hidden="true" focusable="false">
      <defs>
        <linearGradient id="gramGold" x1="0%" y1="0%" x2="100%" y2="100%">
          <stop offset="0%" stopColor="#f8e7a0" />
          <stop offset="50%" stopColor="#d4a437" />
          <stop offset="100%" stopColor="#7a5210" />
        </linearGradient>
      </defs>
      <path d="M28 34 L86 18 L98 54 L52 78 Z" fill="url(#gramGold)" opacity="0.9" />
      <path d="M32 38 L82 24 L90 52 L54 72 Z" fill="#4a2a10" opacity="0.35" />
      <ellipse cx="28" cy="36" rx="10" ry="12" fill="url(#gramGold)" />
      <ellipse cx="28" cy="36" rx="5" ry="7" fill="#4a2a10" opacity="0.5" />
      <path d="M52 76 L64 96" stroke="url(#gramGold)" strokeWidth="6" strokeLinecap="round" />
      <rect x="44" y="94" width="54" height="10" rx="4" fill="url(#gramGold)" />
      <rect x="30" y="104" width="82" height="14" rx="5" fill="#5a3315" stroke="url(#gramGold)" strokeWidth="1.5" />
      <circle cx="71" cy="111" r="4" fill="#f2d36a" opacity="0.8" />
      <path d="M92 60 C104 66 108 80 100 90" fill="none" stroke="url(#gramGold)" strokeWidth="2.5" strokeLinecap="round" />
      <circle cx="100" cy="92" r="3" fill="url(#gramGold)" />
    </svg>
  )
}

export function ZodiacWheel() {
  const symbols = ['♈', '♉', '♊', '♋', '♌', '♍', '♎', '♏', '♐', '♑', '♒', '♓']
  return (
    <div className="music-art-wheel" aria-hidden="true">
      <svg viewBox="0 0 200 200" className="music-art-wheel-svg">
        <defs>
          <linearGradient id="wheelGold" x1="0%" y1="0%" x2="100%" y2="100%">
            <stop offset="0%" stopColor="#f8e7a0" />
            <stop offset="50%" stopColor="#d4a437" />
            <stop offset="100%" stopColor="#8a5a12" />
          </linearGradient>
        </defs>
        <circle cx="100" cy="100" r="92" fill="none" stroke="url(#wheelGold)" strokeWidth="2.5" />
        <circle cx="100" cy="100" r="74" fill="none" stroke="url(#wheelGold)" strokeWidth="1.2" opacity="0.8" />
        <circle cx="100" cy="100" r="48" fill="none" stroke="url(#wheelGold)" strokeWidth="1" opacity="0.7" />
        <circle cx="100" cy="100" r="28" fill="rgba(212,164,55,0.08)" stroke="url(#wheelGold)" strokeWidth="1.2" />
        {symbols.map((_, i) => {
          const a = (i * 30 * Math.PI) / 180
          const x1 = 100 + 48 * Math.cos(a)
          const y1 = 100 + 48 * Math.sin(a)
          const x2 = 100 + 92 * Math.cos(a)
          const y2 = 100 + 92 * Math.sin(a)
          return <line key={i} x1={x1} y1={y1} x2={x2} y2={y2} stroke="#d4a437" strokeWidth="0.8" opacity="0.7" />
        })}
        {symbols.map((sym, i) => {
          const a = ((i * 30 - 90 + 15) * Math.PI) / 180
          const x = 100 + 61 * Math.cos(a)
          const y = 100 + 61 * Math.sin(a)
          return (
            <text key={sym + i} x={x} y={y} textAnchor="middle" dominantBaseline="central" fill="#f3d978" fontSize="11" fontFamily="serif">
              {sym}
            </text>
          )
        })}
        <circle cx="100" cy="100" r="5" fill="#f3d978" />
        <path d="M100 72 L100 38 M100 72 L112 60 M100 72 L88 60" stroke="#f3d978" strokeWidth="1.5" fill="none" strokeLinecap="round" />
      </svg>
    </div>
  )
}

const NOTE_ICONS = ['♪', '♫', '♩', '♬', '♪', '♫']

export default function MusicBanner() {
  const navigate = useNavigate()
  const [sparkleEnabled, setSparkleEnabled] = useState(true)
  useEffect(() => {
    getMusicConfig().then(config => setSparkleEnabled(config.sparkle_animation_enabled !== false)).catch(() => {})
  }, [])

  return (
    <section className={`music-banner ${sparkleEnabled ? 'has-sparkle' : ''}`} aria-label={music.popupEnglishTitle}>
      <style>{musicFonts}</style>
      <div className="music-banner-sparkles" aria-hidden="true">
        {Array.from({ length: 18 }).map((_, i) => (
          <span key={i} className="music-sparkle" style={{ left: `${(i * 37) % 100}%`, top: `${(i * 23) % 100}%`, animationDelay: `${(i % 9) * 0.6}s`, animationDuration: `${2.8 + (i % 5) * 0.7}s` }} />
        ))}
      </div>
      <div className="music-banner-notes" aria-hidden="true">
        {NOTE_ICONS.map((n, i) => (
          <span key={i} className="music-note" style={{ left: `${8 + i * 15}%`, animationDelay: `${i * 0.9}s` }}>{n}</span>
        ))}
      </div>

      <div className="music-banner-inner">
        <div className="music-banner-art" aria-hidden="true">
          <div className="music-banner-glow" />
          <ZodiacWheel />
          <div className="music-banner-instruments">
            <VeenaArt />
            <GramophoneArt />
          </div>
        </div>

        <div className="music-banner-content">
          <p className="music-banner-kicker">{music.highlight}</p>
          <h2 className="music-banner-title"><span lang="ta">{music.popupTitle}</span> <span lang="en" className="music-banner-title-en">– {music.popupEnglishTitle}</span></h2>
          <div className="music-copy-headline">
            <p lang="ta">{music.popupHeadingTa}</p>
            <p lang="en">{music.popupHeadingEn}</p>
          </div>
          <div className="music-banner-desc music-copy-description">
            <p lang="ta">{music.popupDescriptionTa}</p>
            <p lang="en">{music.popupDescription}</p>
          </div>
        </div>
        <div className="music-banner-controls">
          <button type="button" className="music-banner-cta" onClick={() => navigate(music.destinationRoute)}>
            <span className="music-banner-cta-icon" aria-hidden="true">♪</span>
            <span>{music.primaryButtonText}</span>
          </button>
        </div>
      </div>
    </section>
  )
}
