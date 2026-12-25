import { useMemo, useState } from 'react'
import { extractYouTubeVideoId, getValidYouTubeUrl } from '../../utils/youtubeUtils'
import RaagaPlayer from './RaagaPlayer'
import MusicThumbnail from './MusicThumbnail'

const categories = { PIANO: 'Piano', CLASSICAL: 'Classical Music', MOVIE: 'Movie Songs' }
const badges = { ...categories, INSTRUMENTAL: 'Instrumental' }

function filterGroup(category) {
  if (category === 'INSTRUMENTAL') return 'CLASSICAL'
  return Object.hasOwn(categories, category) ? category : 'OTHER'
}

function Track({ video, manual, play }) {
  const [error, setError] = useState(null)
  const id = extractYouTubeVideoId('', video.youtube_video_id)
  const title = video.display_title || video.title || 'Listen'
  const unavailable = video.embed_status === 'UNAVAILABLE' || [2, 100].includes(error)
  const blocked = video.embed_status === 'BLOCKED' || [101, 150].includes(error)
  if (!id) return <p>Video unavailable.</p>
  return <>
    {unavailable || blocked || error ? <div className="rr-fallback" role="status">
      {unavailable ? 'Video unavailable.' : blocked ? 'The owner has disabled embedded playback.' : 'The player could not load.'}
      {!unavailable && <a href={getValidYouTubeUrl('', id)} target="_blank" rel="noopener noreferrer">Watch on YouTube ↗</a>}
      {error && !blocked && !unavailable && <button type="button" onClick={() => { setError(null); play() }}>Retry</button>}
    </div> : manual ? <RaagaPlayer id={id} title={title} onFailure={setError} />
      : <MusicThumbnail embedded videoId={id} label={title} onClick={play} />}
    <strong className="rr-song">{title}</strong>
    {(video.movie_name || video.composer) && <small>{[video.movie_name, video.composer].filter(Boolean).join(' · ')}</small>}
  </>
}

// The API has already applied publication and review filters and ordered the mappings.
// Keep each Raaga/category pair, even when several pairs point at the same recording.
function collectVideos(recommendations) {
  const byId = new Map()
  const groups = { PIANO: new Set(), CLASSICAL: new Set(), MOVIE: new Set(), OTHER: new Set() }
  for (const raga of recommendations) {
    for (const video of raga.videos) {
      const id = extractYouTubeVideoId('', video.youtube_video_id)
      if (!id) continue
      if (!byId.has(id)) byId.set(id, { id, video, associations: new Map() })
      const card = byId.get(id)
      groups[filterGroup(video.category)].add(card)
      if (!card.associations.has(raga.raga_number)) {
        card.associations.set(raga.raga_number, { raga, labels: new Set() })
      }
      card.associations.get(raga.raga_number).labels.add(video.category)
    }
  }
  // Each group retains mapping order. Shared cards appear once in All, at their highest priority.
  return {
    ALL: [...new Set([...groups.PIANO, ...groups.CLASSICAL, ...groups.MOVIE, ...groups.OTHER])],
    PIANO: [...groups.PIANO],
    CLASSICAL: [...groups.CLASSICAL],
    MOVIE: [...groups.MOVIE],
  }
}

function VideoCard({ card, active, manual, play }) {
  return <article className={active ? 'is-playing' : undefined} aria-current={active || undefined}>
    <Track video={card.video} manual={manual} play={play} />
    <div className="rr-associations">
      {[...card.associations.values()].map(({ raga, labels }) => (
        <div key={raga.raga_number}>
          <div className="rr-tags">
            {[...labels].map(key => <span key={key} data-category={key}>
              {Object.hasOwn(badges, key) ? badges[key] : key || 'Other'}
            </span>)}
          </div>
          <h4>{raga.raga_name_en} <span lang="ta">{raga.raga_name_ta}</span></h4>
          <small>Melakarta {raga.raga_number}</small>
        </div>
      ))}
    </div>
  </article>
}

export default function RaagaCollection({ recommendations, section, title, playing, setPlaying }) {
  const [category, setCategory] = useState('ALL')
  const collections = useMemo(() => collectVideos(recommendations), [recommendations])
  const visible = collections[category]

  const playlistSlot = section + ':playlist'
  const inPlaylist = playing === playlistSlot
  const [index, setIndex] = useState(0)
  const [failed, setFailed] = useState(new Set())
  const [notice, setNotice] = useState('')
  const queue = visible.filter(({ video }) => !['BLOCKED', 'UNAVAILABLE'].includes(video.embed_status))
  const current = queue[index]

  function start() {
    setIndex(0)
    setFailed(new Set())
    setNotice('')
    setPlaying(playlistSlot)
  }

  function move(direction, error) {
    const skipped = new Set(failed)
    if (error) {
      skipped.add(index)
      setFailed(skipped)
    }
    let next = index + direction
    while (skipped.has(next)) next += direction
    if (!queue[next]) {
      setPlaying('')
      setNotice(error ? 'No more playable videos in this collection.' : 'Playlist finished.')
      return
    }
    setNotice(error ? 'Skipped a video that could not be played.' : '')
    setIndex(next)
  }

  function selectCategory(key) {
    if (category === key) return
    setNotice('')
    if (playing.startsWith(section + ':') && !collections[key].some(card => playing === section + ':' + card.id)) {
      setPlaying('')
    }
    setCategory(key)
  }

  return <section className="rr-panel rr-collection">
    <div className="rr-heading">
      <h3>{title}</h3>
      <button type="button" className="rr-action" disabled={!queue.length || inPlaylist} onClick={start}>Play All</button>
      <div className="rr-switch" role="group" aria-label={title}>
        {Object.entries({ ALL: 'All', ...categories }).map(([key, name]) => (
          <button type="button" key={key} aria-pressed={category === key} onClick={() => selectCategory(key)}>
            {name} <span>{collections[key].length}</span>
          </button>
        ))}
      </div>
    </div>
    {recommendations.length > 0 && <ol className="rr-picks" aria-label="Raagas in recommendation order">
      {recommendations.map(raga => <li key={raga.position}>{raga.raga_name_en || raga.raga_name_ta}</li>)}
    </ol>}
    {!visible.length && <p role="status">{recommendations.length
      ? 'No videos available in this collection. Try another collection.'
      : 'No matching Raagas are available right now.'}</p>}
    {inPlaylist && <RaagaPlayer id={current.id} title={current.video.display_title || current.video.title || 'Listen'}
      playlist={{
        category: categories[category] || 'All',
        ragas: [...current.associations.values()]
          .filter(({ labels }) => category === 'ALL' || [...labels].some(label => filterGroup(label) === category))
          .map(({ raga }) => raga.raga_name_en || raga.raga_name_ta).join(', '),
        index, total: queue.length, move,
        hasPrevious: queue.some((_, i) => i < index && !failed.has(i)),
        hasNext: queue.some((_, i) => i > index && !failed.has(i)),
        stop: () => { setPlaying(''); setNotice('') },
      }}
      onFailure={code => {
        if (typeof code === 'number') move(1, code)
        else { setPlaying(''); setNotice('YouTube could not load. Try Play All again.') }
      }} />}
    {notice && (!playing || inPlaylist) && <p role="status">{notice}</p>}
    <div className="rr-cards">
      {visible.map(card => {
        const slot = section + ':' + card.id
        return <VideoCard key={card.id} card={card} manual={playing === slot}
          active={playing === slot || (inPlaylist && card.id === current.id)}
          play={() => { setNotice(''); setPlaying(slot) }} />
      })}
    </div>
  </section>
}
