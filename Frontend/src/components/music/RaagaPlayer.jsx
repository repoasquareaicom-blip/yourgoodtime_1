import { useEffect, useEffectEvent, useRef, useState } from 'react'
import { loadYouTubeIframeApi } from '../../utils/youtubePlayer'

export default function RaagaPlayer({ id, title, playlist, onFailure }) {
  const host = useRef(null)
  const player = useRef(null)
  const loaded = useRef(id)
  const started = useRef(false)
  const [ready, setReady] = useState(false)
  const [status, setStatus] = useState('loading')

  // Keep the iframe alive across tracks while reading the current queue in API callbacks.
  const fail = useEffectEvent(code => onFailure(code))
  const ended = useEffectEvent(() => playlist?.move(1))

  useEffect(() => {
    const container = host.current
    let cancelled = false
    const timer = setTimeout(() => fail('timeout'), 22000)
    loadYouTubeIframeApi().then(YT => {
      if (cancelled) return
      const frame = document.createElement('iframe')
      frame.src = 'https://www.youtube-nocookie.com/embed/' + loaded.current +
        '?enablejsapi=1&autoplay=1&controls=1&playsinline=1&origin=' + encodeURIComponent(window.location.origin)
      frame.title = container.getAttribute('aria-label')
      frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen'
      frame.allowFullscreen = true
      frame.referrerPolicy = 'strict-origin-when-cross-origin'
      container.replaceChildren(frame)

      function current(event) {
        if (cancelled) return false
        const videoId = event.target?.getVideoData?.()?.video_id
        return !videoId || videoId === loaded.current
      }

      player.current = new YT.Player(frame, { events: {
        onReady() {
          clearTimeout(timer)
          if (!cancelled) setReady(true)
        },
        onError(event) {
          if (current(event)) fail(event.data)
        },
        onAutoplayBlocked() {
          if (!cancelled) setStatus('blocked')
        },
        onStateChange(event) {
          if (!current(event)) return
          const states = YT.PlayerState
          if (event.data === states.PLAYING) {
            started.current = true
            setStatus('playing')
          } else if (event.data === states.PAUSED) {
            setStatus(previous => previous === 'blocked' ? previous : 'paused')
          } else if (event.data === states.ENDED && started.current) {
            started.current = false
            ended()
          }
        },
      } })
    }).catch(() => { if (!cancelled) fail('network') })
    return () => {
      cancelled = true
      clearTimeout(timer)
      player.current?.destroy()
      player.current = null
      container.replaceChildren()
    }
  }, [])

  useEffect(() => {
    if (!ready || loaded.current === id) return
    loaded.current = id
    started.current = false
    host.current.firstChild.title = title
    setStatus('loading')
    player.current.loadVideoById(id)
  }, [ready, id, title])

  const video = <div className="rr-player" aria-label={title} ref={host} />
  const playing = status === 'playing'
  const toggle = <button type="button" className="rr-action" disabled={!ready}
    onClick={() => playing ? player.current.pauseVideo() : player.current.playVideo()}>
    {status === 'blocked' ? 'Continue Playing' : playing ? 'Pause' : 'Play'}
  </button>
  if (!playlist) return <>{video}{status === 'blocked' && toggle}</>

  return <div className="rr-playlist">
    {video}
    <div>
      <div aria-live="polite" aria-atomic="true">
        <strong>Now Playing · {playlist.category} · {playlist.index + 1} of {playlist.total}</strong>
        <h4>{title}</h4>
        <p>{playlist.ragas}</p>
      </div>
      <div className="rr-controls">
        <button type="button" disabled={!ready || !playlist.hasPrevious} onClick={() => playlist.move(-1)}>Previous</button>
        {toggle}
        <button type="button" disabled={!ready || !playlist.hasNext} onClick={() => playlist.move(1)}>Next</button>
        <button type="button" onClick={playlist.stop}>Stop Playlist</button>
      </div>
    </div>
  </div>
}
