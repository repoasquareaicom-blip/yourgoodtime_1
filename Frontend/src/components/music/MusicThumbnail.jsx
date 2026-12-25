import { useEffect, useMemo, useState } from 'react'
import { getValidYouTubeUrl, getYouTubeThumbnailCandidates } from '../../utils/youtubeUtils'
import './MusicThumbnail.css'

function GoldenDiscIcon() {
  return (
    <svg viewBox="0 0 24 24" focusable="false" aria-hidden="true">
      <path d="M12 3a9 9 0 1 0 9 9 9 9 0 0 0-9-9Zm0 14.2A5.2 5.2 0 1 1 17.2 12 5.21 5.21 0 0 1 12 17.2Zm0-7.4A2.2 2.2 0 1 0 14.2 12 2.2 2.2 0 0 0 12 9.8Z" fill="currentColor" />
    </svg>
  )
}

function PlayOverlay() {
  return (
    <span className="music-thumbnail-play" aria-hidden="true">
      <svg viewBox="0 0 24 24" focusable="false">
        <path d="M9 7.5v9l7.5-4.5Z" fill="currentColor" />
      </svg>
    </span>
  )
}

/**
 * Reusable, lazy YouTube thumbnail with a golden music fallback.
 * `videoUrl` may be a raw stored URL; validation is centralised in youtubeUtils.
 */
export default function MusicThumbnail({ videoUrl, videoId = '', quality = 'mq', embedded = false, label = 'YouTube video', className = '', onClick }) {
  const validUrl = useMemo(() => getValidYouTubeUrl(videoUrl, videoId), [videoUrl, videoId])
  const candidates = useMemo(() => getYouTubeThumbnailCandidates(videoUrl, quality, videoId), [videoUrl, quality, videoId])
  const [attempt, setAttempt] = useState(0)
  const [loaded, setLoaded] = useState(false)

  useEffect(() => {
    setAttempt(0)
    setLoaded(false)
  }, [videoUrl, videoId, quality])

  const src = candidates[attempt]
  const placeholder = (
    <span className="music-thumbnail-fallback"><GoldenDiscIcon /></span>
  )

  const content = (
    <span className="music-thumbnail-media">
      {src ? (
        <img
          src={src}
          alt=""
          width="480"
          height="270"
          loading="lazy"
          decoding="async"
          className={loaded ? 'is-loaded' : ''}
          onLoad={() => setLoaded(true)}
          onError={() => setAttempt((value) => Math.min(value + 1, candidates.length))}
        />
      ) : placeholder}
      {validUrl ? <PlayOverlay /> : null}
    </span>
  )

  const classes = `music-thumbnail ${className}`.trim()

  if (!validUrl) {
    return <span className={`${classes} music-thumbnail-static`} aria-hidden="true">{content}</span>
  }

  return (
    <button
      type="button"
      className={`${classes} music-thumbnail-button`}
      onClick={onClick}
      aria-label={embedded ? 'Play ' + label : 'Open ' + label + ' on YouTube'}
      title={embedded ? 'Play ' + label : 'Open ' + label + ' on YouTube'}
    >
      {content}
    </button>
  )
}
