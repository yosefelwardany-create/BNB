/**
 * Which Airbnb booking links can be saved on a listing, said before the
 * request goes. The server checks the same rules and is the one that
 * decides (`App\Domain\Listings\Support\AirbnbBookingLink`).
 */

const AIRBNB_HOST = /^(?:www\.)?airbnb\.[a-z]{2,3}(?:\.[a-z]{2})?$/
const SHORT_HOST = 'abnb.me'
const MAX_LENGTH = 500

/** Why a link cannot be saved, in words for the person who typed it, or null when it can. */
export function airbnbLinkProblem(value: string): string | null {
  const url = value.trim()

  if (url === '') return 'Paste the listing’s Airbnb link.'
  if (url.length > MAX_LENGTH) return 'That link is too long.'
  if (/\s/.test(url)) return 'A link has no spaces in it.'

  let parsed: URL
  try {
    parsed = new URL(url)
  } catch {
    return 'That is not a web address. It should start with https://'
  }

  if (!/^[a-z][a-z0-9+.-]*:\/\//i.test(url)) return 'That is not a web address. It should start with https://'
  if (parsed.protocol !== 'https:') return 'Use the https:// address Airbnb gives you.'
  if (parsed.username !== '' || parsed.password !== '' || parsed.port !== '') {
    return 'That link carries a login or a port; copy the plain address from Airbnb.'
  }

  const host = parsed.hostname.toLowerCase().replace(/\.$/, '')
  if (host !== SHORT_HOST && !AIRBNB_HOST.test(host)) {
    return 'Only airbnb.com (or another Airbnb country site) and abnb.me links can be saved here.'
  }

  return null
}
