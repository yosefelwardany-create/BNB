import { diffWords } from '@/lib/textDiff'

/** Before and after, with what goes struck through and what arrives marked. */
export function TextChange({ before, after }: { before: string | null; after: string }) {
  const pieces = diffWords(before ?? '', after)
  const pane = { whiteSpace: 'pre-wrap', overflowWrap: 'anywhere', margin: 0 } as const

  return (
    <div className="row row--wrap gap-2" style={{ alignItems: 'stretch' }}>
      <figure className="bordered p-2 small" style={{ flex: '1 1 16rem', margin: 0 }} aria-label="Before">
        <figcaption className="faint">Before</figcaption>
        {before === null ? (
          <p className="faint" style={pane}>
            No entry yet.
          </p>
        ) : (
          <p style={pane}>
            {pieces
              .filter((piece) => piece.type !== 'added')
              .map((piece, index) =>
                piece.type === 'removed' ? (
                  <del key={index} style={{ background: 'var(--rose-subtle)' }}>
                    {piece.text}
                  </del>
                ) : (
                  <span key={index}>{piece.text}</span>
                ),
              )}
          </p>
        )}
      </figure>
      <figure className="bordered p-2 small" style={{ flex: '1 1 16rem', margin: 0 }} aria-label="After">
        <figcaption className="faint">After</figcaption>
        <p style={pane}>
          {pieces
            .filter((piece) => piece.type !== 'removed')
            .map((piece, index) =>
              piece.type === 'added' ? (
                <ins key={index} style={{ background: 'var(--emerald-subtle)', textDecoration: 'none' }}>
                  {piece.text}
                </ins>
              ) : (
                <span key={index}>{piece.text}</span>
              ),
            )}
        </p>
      </figure>
    </div>
  )
}
