let pending

export function loadYouTubeIframeApi() {
  if (window.YT?.Player) return Promise.resolve(window.YT)
  if (pending) return pending

  pending = new Promise((resolve, reject) => {
    const previous = window.onYouTubeIframeAPIReady
    const existing = document.querySelector('script[data-ygt-yt-api="1"]')
    const script = existing || document.createElement('script')
    const timer = window.setTimeout(() => finish(), 12000)

    function finish() {
      window.clearTimeout(timer)
      window.onYouTubeIframeAPIReady = previous
      script.removeEventListener('error', finish)
      pending = null
      if (window.YT?.Player) resolve(window.YT)
      else {
        script.remove()
        reject(new Error('YouTube player unavailable'))
      }
    }

    window.onYouTubeIframeAPIReady = () => {
      try { previous?.() } finally { finish() }
    }
    script.addEventListener('error', finish)
    if (!existing) {
      script.src = 'https://www.youtube.com/iframe_api'
      script.async = true
      script.dataset.ygtYtApi = '1'
      document.head.appendChild(script)
    }
  })
  return pending
}
