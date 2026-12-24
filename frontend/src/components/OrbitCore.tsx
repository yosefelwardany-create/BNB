import bot from '@/assets/brand/habitat-bot.webp'
import blink from '@/assets/brand/habitat-bot-blink.mp4'
import { useLively } from '@/lib/motionLevel'

/**
 * The Habitat bot, held in rings of light that turn at their own pace, with a
 * radar's sweep crossing them: the dashboard's hero and the sign-in panel each
 * carry one.
 *
 * With `live`, the bot is the logo pack's short clip, turning its head and
 * blinking; otherwise, and whenever motion is calmed or the tab is hidden, it
 * is the still render. Decoration only: hidden from assistive technology, and
 * the rings stand still on Calm motion (future/motion.css) and for anybody who
 * asked for less motion.
 */
export function OrbitCore({ className, live = false }: { className?: string; live?: boolean }) {
  const lively = useLively()
  const playing = live && lively

  return (
    <div className={`orbit-core${className === undefined ? '' : ` ${className}`}`} aria-hidden="true">
      <span className="orbit__sweep" />
      <span className="orbit orbit--1">
        <i />
      </span>
      <span className="orbit orbit--2">
        <i />
        <i />
      </span>
      <span className="orbit orbit--3">
        <i />
      </span>
      <span className="orbit__core">
        {playing ? (
          <video
            className="orbit__bot orbit__bot--live"
            src={blink}
            poster={bot}
            autoPlay
            muted
            loop
            playsInline
            preload="auto"
            data-testid="orbit-bot-live"
          />
        ) : (
          <img className="orbit__bot" src={bot} alt="" decoding="async" draggable={false} data-testid="orbit-bot" />
        )}
      </span>
    </div>
  )
}
