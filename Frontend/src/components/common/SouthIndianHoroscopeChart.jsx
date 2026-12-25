import { useState } from 'react'
import './SouthIndianHoroscopeChart.css'

const PLANET_ABBR = {
  sun: 'Su', moon: 'Mo', mars: 'Ma', mercury: 'Me', jupiter: 'Ju',
  venus: 'Ve', saturn: 'Sa', rahu: 'Ra', ketu: 'Ke',
}

const SIGNS = 'Aries Taurus Gemini Cancer Leo Virgo Libra Scorpio Sagittarius Capricorn Aquarius Pisces'.split(' ')
const GRID_SIGNS = [12, 1, 2, 3, 11, 0, 0, 4, 10, 0, 0, 5, 9, 8, 7, 6]

export default function SouthIndianHoroscopeChart({
  lagna,
  positions = [],
  dashaLord = '',
  bhuktiLord = '',
}) {
  const [detail, setDetail] = useState('')
  const ascendant = SIGNS.findIndex(sign => sign.toLowerCase() === lagna?.sign?.toLowerCase()) + 1

  return (
    <div className="south-chart" aria-label="South Indian natal horoscope chart">
      <div className="south-chart-head">
        <strong>South Indian Rasi Chart (D1)</strong>
        <span>{lagna?.sign || '-'} Lagna</span>
      </div>
      <div className="south-chart-grid">
        <svg className="south-chart-lines" viewBox="0 0 4 4" preserveAspectRatio="none" aria-hidden="true">
          <polygon points="2,1 3,2 2,3 1,2" />
        </svg>
        {GRID_SIGNS.map((sign, idx) => {
          if (!sign) return <div key={`center-${idx}`} className="south-chart-center" />
          const house = (sign - ascendant + 12) % 12 + 1
          const items = positions.filter(p => Number(p.sign_number || SIGNS.indexOf(p.sign) + 1) === sign)
          return (
            <div key={house} className={`south-chart-cell ${house === 1 ? 'is-lagna' : ''}`}>
              <span className="south-chart-house" title={SIGNS[sign - 1]}>{SIGNS[sign - 1].slice(0, 3)} · {house}</span>
              <div className="south-chart-planets">
                {house === 1 ? <span className="south-chart-tag is-lagna-tag">Lagna</span> : null}
                {items.map((p) => {
                  const key = String(p.planet || '').toLowerCase()
                  const cls = (key === dashaLord ? ' is-dasha' : '') + (key === bhuktiLord ? ' is-bhukti' : '')
                  const name = (p.label || key) + ' · ' + SIGNS[sign - 1] + ' · House ' + house
                  return (
                    <button type="button" aria-label={name} onClick={() => setDetail(name)} onFocus={() => setDetail(name)} onMouseEnter={() => setDetail(name)}
                      key={key}
                      className={`south-chart-tag${cls}`}
                      title={`${p.label || key} in House ${house}${p.degree != null ? ` (${p.degree}°)` : ''}`}
                    >
                      {PLANET_ABBR[key] || (p.label || key).slice(0, 2)}
                    </button>
                  )
                })}
              </div>
            </div>
          )
        })}
      </div>
      <div className="south-chart-info" aria-live="polite">{detail || "Tap a planet for its name"}</div>
      <div className="south-chart-legend">
        <span><i className="is-dasha" /> Dasha lord</span>
        <span><i className="is-bhukti" /> Bhukti lord</span>
      </div>
    </div>
  )
}
