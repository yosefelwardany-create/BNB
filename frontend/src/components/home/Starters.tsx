import { useState } from 'react'
import { RefreshCw } from 'lucide-react'

/**
 * Things people ask every day, one press from the box.
 *
 * Only as many as the middle of the room has height for; the rest come round
 * with "Other questions". A press writes the words and sends nothing, so they
 * can be changed first.
 */
export function Starters({ words, limit, onPick }: { words: string[]; limit: number; onPick: (words: string) => void }) {
  const [from, setFrom] = useState(0)
  const more = words.length > limit
  const start = more ? from % words.length : 0
  const shown = more ? [...words, ...words].slice(start, start + limit) : words

  return (
    <ul className="home-starters" aria-label="Things to ask">
      {shown.map((item) => (
        <li key={item}>
          <button type="button" onClick={() => onPick(item)}>
            {item}
          </button>
        </li>
      ))}
      {more && (
        <li>
          <button type="button" className="home-starters__more" onClick={() => setFrom(start + limit)}>
            <RefreshCw size={12} aria-hidden /> Other questions
          </button>
        </li>
      )}
    </ul>
  )
}
