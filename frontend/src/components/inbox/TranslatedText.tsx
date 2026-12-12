import { useState } from 'react'
import type { Message, ThreadTranslation } from '@/api/types'
import { FlaggedText } from './FlaggedText'
import { colourOf, describe, markClass, marksIn, type Flag } from './flags'

/**
 * A message's words in the language the inbox reads in, with what was really
 * written one click away.
 *
 * A guest's message that was translated shows the translation, with a line
 * saying so and a button back to the original; a reply sent in the guest's
 * language shows what went, with a button to what the person wrote. Which
 * one somebody turned to is remembered per message while the page is open.
 *
 * The tags' highlights are drawn on the original only: they point at the
 * guest's own words, by position, and a translation has different words in
 * different places. On the translation, a mark over the whole message (the
 * agent was unsure of it) still covers the whole of it, and a message with
 * marked words says they are in the original — and carries the tags, so the
 * header's chips still bring it into view.
 *
 * Nothing is ever shown as a translation that is not one. With no model, or
 * after a failed attempt, the original stands and says "Translation
 * unavailable", quietly.
 */

/** Messages turned to their original, for as long as the page is open. */
const turned = new Set<string>()

export function MessageText({
  message,
  flags,
  thread,
}: {
  message: Message
  flags: Flag[]
  /** The opened thread's translation state; null for an older server. */
  thread: ThreadTranslation | null
}) {
  const [original, setOriginal] = useState(() => turned.has(message.id))

  function toggle() {
    setOriginal((was) => {
      if (was) turned.delete(message.id)
      else turned.add(message.id)

      return !was
    })
  }

  const translated = translationOf(message, thread)

  if (translated !== null) {
    const { words, whole } = marksIn(message, flags)
    const tagged = [...new Set(words.flatMap((mark) => mark.flags.map((flag) => flag.key)))]

    return (
      <>
        <div className="bubble__body" lang={original ? (translated.from ?? undefined) : (thread?.target_language ?? undefined)}>
          {original ? (
            <FlaggedText message={message} flags={flags} />
          ) : whole !== null ? (
            <mark
              className={`${markClass(whole)} flag-mark--whole`}
              data-flags={whole.key}
              data-label={whole.label}
              title={describe(whole)}
              tabIndex={-1}
            >
              {translated.text}
            </mark>
          ) : (
            translated.text
          )}
        </div>
        <div className="translation-note small">
          <span>{original ? `Original, in ${translated.name}` : `Translated from ${translated.name}`}</span>
          <span aria-hidden="true">·</span>
          <button type="button" className="translation-note__toggle" aria-pressed={original} onClick={toggle}>
            {original ? 'Show translation' : 'Show original'}
          </button>
          {!original && words[0] !== undefined && (
            <span
              className={`translation-note__marks flag-mark--${colourOf(words[0].flags[0])}`}
              data-flags={tagged.join(' ')}
              tabIndex={-1}
            >
              Marked words are in the original
            </span>
          )}
        </div>
      </>
    )
  }

  const sent = message.sent_translation

  if (sent !== undefined && sent.original.trim() !== '') {
    const into = sent.target_language_name ?? 'the guest’s language'
    const from = sent.source_language_name ?? 'your language'

    return (
      <>
        <div className="bubble__body" lang={original ? (sent.source_language ?? undefined) : (sent.target_language ?? undefined)}>
          {original ? sent.original : <FlaggedText message={message} flags={flags} />}
        </div>
        <div className="translation-note small">
          <span>
            {original ? `Written in ${from}` : `Sent in ${into}`}
            {!original && sent.edited && ', edited after translating'}
          </span>
          <span aria-hidden="true">·</span>
          <button type="button" className="translation-note__toggle" aria-pressed={original} onClick={toggle}>
            {original ? 'Show what was sent' : `Show the ${from}`}
          </button>
        </div>
      </>
    )
  }

  return (
    <>
      <div className="bubble__body">
        <FlaggedText message={message} flags={flags} />
      </div>
      {unavailable(message, thread) && (
        <div className="translation-note translation-note--unavailable small">Translation unavailable</div>
      )}
    </>
  )
}

/** The translation to show instead of the guest's words, if there is one for the language the thread reads in. */
function translationOf(
  message: Message,
  thread: ThreadTranslation | null,
): { text: string; from: string | null; name: string } | null {
  const translation = message.translation

  if (
    translation === undefined ||
    translation.status !== 'translated' ||
    translation.text === null ||
    translation.text.trim() === '' ||
    thread === null ||
    thread.target_language === null ||
    translation.target_language !== thread.target_language
  ) {
    return null
  }

  return {
    text: translation.text,
    from: translation.source_language,
    name: translation.source_language_name ?? translation.source_language?.toUpperCase() ?? 'another language',
  }
}

/**
 * A guest's message the inbox would have translated and could not: tried and
 * failed, or with no model to ask while the channel says the guest writes in
 * another language. Silent when translation is switched off, and for
 * anything already in the account's language.
 */
function unavailable(message: Message, thread: ThreadTranslation | null): boolean {
  if (thread === null || thread.target_language === null) return false
  if (message.direction !== 'inbound' || message.is_internal_note || message.author_type !== 'guest') return false

  const translation = message.translation

  if (translation !== undefined && translation.target_language === thread.target_language) {
    return translation.status === 'failed'
  }

  const language = primary(message.language)

  return !thread.available && language !== null && language !== thread.target_language
}

function primary(code: string | null | undefined): string | null {
  if (code == null || code.trim() === '') return null

  return code.trim().toLowerCase().split(/[-_]/)[0] ?? null
}
