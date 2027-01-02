import type { Suggestion } from '@/components/home/suggestions'

/**
 * Things people ask every day, one press from the box. A press writes the
 * whole question and sends nothing, so it can be changed first.
 */
export function Starters({ suggestions, onPick }: { suggestions: Suggestion[]; onPick: (words: string) => void }) {
  return (
    <ul className="home-starters" aria-label="Things to ask">
      {suggestions.map((one) => (
        <li key={one.label}>
          <button type="button" title={one.words} onClick={() => onPick(one.words)}>
            {one.label}
          </button>
        </li>
      ))}
    </ul>
  )
}
