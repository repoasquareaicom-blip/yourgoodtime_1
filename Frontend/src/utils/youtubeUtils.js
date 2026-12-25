const YOUTUBE_HOSTS = new Set([
  'youtube.com',
  'www.youtube.com',
  'm.youtube.com',
  'music.youtube.com',
  'youtu.be',
])

const VIDEO_ID_PATTERN = /^[A-Za-z0-9_-]{11}$/

function parseUrl(value) {
  const raw = typeof value === 'string' || typeof value === 'number' ? String(value).trim() : ''
  if (!raw) return null

  try {
    return new URL(raw)
  } catch {
    try {
      return new URL(`https://${raw}`)
    } catch {
      return null
    }
  }
}

function normalizeVideoId(value) {
  const id = typeof value === 'string' || typeof value === 'number' ? String(value).trim() : ''
  return VIDEO_ID_PATTERN.test(id) ? id : ''
}

/** Extracts an 11-character YouTube video ID from supported URL formats or a stored ID. */
export function extractYouTubeVideoId(value, videoIdValue = '') {
  const storedId = normalizeVideoId(videoIdValue)
  if (storedId) return storedId

  const url = parseUrl(value)
  if (!url || !['http:', 'https:'].includes(url.protocol)) return ''

  const host = url.hostname.toLowerCase().replace(/\.$/, '')
  if (!YOUTUBE_HOSTS.has(host)) return ''

  const parts = url.pathname.split('/').filter(Boolean)
  let candidate = ''

  if (host === 'youtu.be') {
    candidate = parts[0] || ''
  } else if (parts[0] === 'embed' || parts[0] === 'shorts' || parts[0] === 'live') {
    candidate = parts[1] || ''
  } else if (parts.length === 0 || parts[0] === 'watch') {
    candidate = url.searchParams.get('v') || ''
  }

  try {
    candidate = decodeURIComponent(candidate)
  } catch {
    return ''
  }

  candidate = candidate.trim()
  return VIDEO_ID_PATTERN.test(candidate) ? candidate : ''
}

/** Returns a safe, playable YouTube URL. Prefers the stored URL, then falls back to the stored video ID. */
export function getValidYouTubeUrl(value, videoIdValue = '') {
  const url = parseUrl(value)
  if (url) {
    const host = url.hostname.toLowerCase().replace(/\.$/, '')
    if (YOUTUBE_HOSTS.has(host) && ['http:', 'https:'].includes(url.protocol) && extractYouTubeVideoId(String(url), '')) {
      return String(value).trim()
    }
  }

  const id = extractYouTubeVideoId(value, videoIdValue)
  return id ? `https://www.youtube.com/watch?v=${id}` : ''
}

/**
 * Thumbnail candidates, highest quality first. The component falls back once
 * before showing the golden placeholder, so a failed request cannot loop.
 */
export function getYouTubeThumbnailCandidates(value, quality = 'mq', videoIdValue = '') {
  const id = extractYouTubeVideoId(value, videoIdValue)
  if (!id) return []

  if (quality === 'hq') {
    return [
      `https://i.ytimg.com/vi/${id}/hqdefault.jpg`,
      `https://i.ytimg.com/vi/${id}/mqdefault.jpg`,
    ]
  }

  return [
    `https://i.ytimg.com/vi/${id}/mqdefault.jpg`,
    `https://i.ytimg.com/vi/${id}/default.jpg`,
  ]
}
