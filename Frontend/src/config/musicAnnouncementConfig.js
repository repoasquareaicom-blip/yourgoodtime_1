/**
 * Central configuration for the Horoscope & Raaga launch announcement.
 *
 * BEFORE PRODUCTION DEPLOYMENT:
 * - Set `officialLaunchDate` to the confirmed production launch date (YYYY-MM-DD).
 * - Keep `enabled: true` only while the announcement/badge should be live.
 *
 * For local verification the announcement can be previewed at any time with
 * `VITE_MUSIC_ANNOUNCEMENT_PREVIEW=true` in a local env file. Preview mode is
 * ignored when `import.meta.env.PROD` is true.
 */

const musicAnnouncementConfig = {
  // Master switch for the popup and the NEW navigation badge.
  enabled: true,

  // Increment this when the message changes and visitors should see it again.
  version: 'v3',

  // REQUIRED BEFORE DEPLOYMENT: confirmed official launch date, YYYY-MM-DD.
  // An empty value hides the popup/badge outside local preview mode.
  officialLaunchDate: '2026-12-17',

  // Both the popup and the NEW badge use the same fixed launch window.
  announcementDurationDays: 30,

  // Popup timing.
  popupDelayMs: 2500,

  // Independent switch for the navigation badge.
  newBadgeEnabled: true,

  // Shared bilingual copy for the homepage banner, announcement and music page.
  popupTitle: 'ஜாதகமும் ராகமும்',
  popupEnglishTitle: 'Horoscope & Raaga',
  highlight: '100% Free · No Login Required',
  popupHeadingTa: 'உங்கள் வாழ்வில் நலம் சேர்க்கும் ராகங்கள்!',
  popupHeadingEn: 'Discover Raagas for a Harmonious Life',
  popupDescriptionTa: 'உங்கள் ஜாதகம், தசா புத்தி மற்றும் வாழ்க்கைச் சூழலுக்கு ஏற்ற ராகங்களை ஜோதிட மரபின் வழியாகக் கண்டறியுங்கள்.',
  popupDescription: 'Explore personalized raagas for peace, positivity and well-being, inspired by your horoscope.',
  primaryButtonText: 'Discover My Raagas',
  secondaryButtonText: 'Maybe Later',

  destinationRoute: '/music',
}

export const ANNOUNCEMENT_DURATION_DAYS = musicAnnouncementConfig.announcementDurationDays
export const POPUP_DELAY_MS = musicAnnouncementConfig.popupDelayMs

export function getAnnouncementStorageKey(version = musicAnnouncementConfig.version) {
  return `ygt_music_announcement_${version}_dismissed`
}

function isLocalPreviewMode() {
  if (import.meta.env.PROD) return false
  return String(import.meta.env.VITE_MUSIC_ANNOUNCEMENT_PREVIEW || '').trim().toLowerCase() === 'true'
}

function parseLaunchDate(value) {
  if (typeof value !== 'string') return null
  const match = value.trim().match(/^(\d{4})-(\d{2})-(\d{2})$/)
  if (!match) return null
  const year = Number(match[1])
  const month = Number(match[2])
  const day = Number(match[3])
  const date = new Date(year, month - 1, day)
  if (date.getFullYear() !== year || date.getMonth() !== month - 1 || date.getDate() !== day) return null
  return date
}

/** True between the official launch date and the final configured day (inclusive). */
export function isAnnouncementWindowActive(now = new Date()) {
  if (isLocalPreviewMode()) return true
  const launchDate = parseLaunchDate(musicAnnouncementConfig.officialLaunchDate)
  if (!launchDate) return false

  const durationDays = Math.max(1, Number(musicAnnouncementConfig.announcementDurationDays) || 1)
  const endOfLastDay = new Date(launchDate)
  endOfLastDay.setDate(endOfLastDay.getDate() + durationDays)
  endOfLastDay.setHours(0, 0, 0, 0)

  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate())
  return today >= launchDate && today < endOfLastDay
}

export function isMusicAnnouncementEnabled() {
  return Boolean(musicAnnouncementConfig.enabled) && isAnnouncementWindowActive()
}

export function isMusicNewBadgeEnabled() {
  return Boolean(musicAnnouncementConfig.enabled && musicAnnouncementConfig.newBadgeEnabled) && isAnnouncementWindowActive()
}

export default musicAnnouncementConfig
