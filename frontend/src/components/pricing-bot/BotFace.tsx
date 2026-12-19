import { Fragment } from 'react'
import { BotAvatarGlyph } from '@/components/BotAvatarGlyph'
import { textBlocks } from './format'

/** What the pricing bot is called wherever it speaks. */
export const PRICING_BOT_NAME = 'Pricing bot'

/**
 * The pricing bot's one face. It is the same bot beside every property, so it
 * wears the same face everywhere: drawn from the agents' set, in the brand's
 * olive, so it reads as one of the bots without being mistaken for a
 * property's own agent.
 */
const FACE = 'visor-olive'

export function PricingBotFace({ size = 32, className }: { size?: number; className?: string }) {
  return <BotAvatarGlyph avatar={FACE} size={size} className={['pb-face', className].filter(Boolean).join(' ')} />
}

/**
 * The bot's plain text: paragraphs keep their line breaks, and lines that
 * start with "- " (or a number) become a list. Nothing in it is read as
 * markup, so a stray asterisk or angle bracket shows as itself.
 */
export function MessageText({ content }: { content: string }) {
  return (
    <div className="pb-text">
      {textBlocks(content).map((block, index) =>
        block.type === 'p' ? (
          <p key={index}>
            {block.lines.map((line, lineIndex) => (
              <Fragment key={lineIndex}>
                {lineIndex > 0 && <br />}
                {line}
              </Fragment>
            ))}
          </p>
        ) : block.type === 'ul' ? (
          <ul key={index}>
            {block.items.map((item, itemIndex) => (
              <li key={itemIndex}>{item}</li>
            ))}
          </ul>
        ) : (
          <ol key={index}>
            {block.items.map((item, itemIndex) => (
              <li key={itemIndex}>{item}</li>
            ))}
          </ol>
        ),
      )}
    </div>
  )
}
