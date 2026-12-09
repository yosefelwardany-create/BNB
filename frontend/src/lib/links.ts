/**
 * What a link is, worked out from its address alone.
 *
 * Kept apart from the chip that draws it so the rules can be tested, and
 * reused by anything else that wants to name a link without showing it.
 */

export type LinkKind = 'doc' | 'sheet' | 'slides' | 'drive' | 'image' | 'link'

export const LINK_NOUNS: Record<LinkKind, string> = {
  doc: 'Document',
  sheet: 'Spreadsheet',
  slides: 'Presentation',
  drive: 'Drive file',
  image: 'Image',
  link: 'Link',
}

const IMAGE = /\.(png|jpe?g|gif|webp|avif|svg)$/i

export interface DescribedLink {
  kind: LinkKind
  /** The host without `www.`, or null for something that is not a URL. */
  host: string | null
  /** What the chip says when no title is known. */
  label: string
  /**
   * Whether it may be opened from a chip. Only web addresses: anything else
   * pasted into a link box is shown, never followed.
   */
  openable: boolean
}

/** What kind of link this is, and a short name for it. */
export function describeLink(url: string): DescribedLink {
  let parsed: URL

  try {
    parsed = new URL(url.trim())
  } catch {
    return { kind: 'link', host: null, label: shorten(url.trim(), 36), openable: false }
  }

  const openable = parsed.protocol === 'https:' || parsed.protocol === 'http:'

  // Not a web address, so there is no host to name: show what was typed.
  if (!openable) {
    return { kind: 'link', host: null, label: shorten(url.trim(), 36), openable }
  }

  const host = parsed.hostname.replace(/^www\./, '')
  const path = parsed.pathname

  const kind: LinkKind =
    host === 'docs.google.com' && path.startsWith('/document')
      ? 'doc'
      : host === 'docs.google.com' && path.startsWith('/spreadsheets')
        ? 'sheet'
        : host === 'docs.google.com' && path.startsWith('/presentation')
          ? 'slides'
          : host === 'drive.google.com'
            ? 'drive'
            : IMAGE.test(path)
              ? 'image'
              : 'link'

  if (kind === 'image') {
    const file = decode(path.split('/').filter(Boolean).pop() ?? '')

    return { kind, host, openable, label: file === '' ? host : `${host} · ${shorten(file, 24)}` }
  }

  if (kind !== 'link') {
    return { kind, host, openable, label: `${host} · ${LINK_NOUNS[kind]}` }
  }

  // The first part of the path usually says what it is ("/house-manual");
  // the rest is an id nobody reads.
  const first = path.split('/').filter(Boolean)[0]

  return {
    kind,
    host,
    openable,
    label: first === undefined ? host : `${host} · ${shorten(decode(first), 22)}`,
  }
}

// A malformed escape in somebody's pasted link is shown as typed rather than
// taking the settings screen down with it.
function decode(text: string): string {
  try {
    return decodeURIComponent(text)
  } catch {
    return text
  }
}

function shorten(text: string, max: number): string {
  return text.length > max ? `${text.slice(0, max - 1)}…` : text
}
