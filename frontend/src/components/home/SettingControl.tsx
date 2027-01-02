import { useId, useState } from 'react'
import type { HomeBlock } from '@/api/home'
import { useHomeTools } from '@/components/home/HomeContext'
import { messageOf } from '@/components/home/useConversation'

/**
 * A setting, as it really is now.
 *
 * Turning it asks for a preview; the switch itself moves only when the server
 * says the setting has changed, so it can never show a change that was not made.
 */
export function SettingControl({ block }: { block: Extract<HomeBlock, { type: 'setting' }> }) {
  const { prepare, readOnly } = useHomeTools()
  // What was asked for stands only while the setting is still what it was then.
  const [request, setRequest] = useState<{ state: 'preparing' | 'ready'; from: string | boolean | null } | null>(null)
  const asked = request !== null && request.from === block.value ? request.state : null
  const [error, setError] = useState<string | null>(null)
  const id = useId()
  // On for some apartments and off for others is neither side of a switch.
  const isSwitch =
    block.value !== 'mixed' && block.options.length === 2 && block.options.every((option) => typeof option.value === 'boolean')
  const locked = readOnly || !block.editable || asked === 'preparing'

  const change = async (value: string | boolean) => {
    if (value === block.value) return
    setRequest({ state: 'preparing', from: block.value })
    setError(null)
    try {
      await prepare('agent_setting', { setting: block.setting, value }, [block.property_id])
      setRequest({ state: 'ready', from: block.value })
    } catch (failure) {
      setRequest(null)
      setError(messageOf(failure, 'Nothing was changed. Try again in a moment.'))
    }
  }

  return (
    <section className="home-setting" aria-label={`${block.label} at ${block.property_name}`}>
      <div className="home-setting__head">
        <div>
          <strong id={`${id}-label`}>{block.label}</strong>
          <span className="small faint">{block.property_name}</span>
        </div>
        {isSwitch ? (
          <label className="home-setting__switch">
            <span>{block.value_label}</span>
            <input
              type="checkbox"
              role="switch"
              className="switch"
              checked={block.value === true}
              disabled={locked || block.value === null}
              aria-labelledby={`${id}-label`}
              aria-describedby={`${id}-what`}
              onChange={() => void change(block.value !== true)}
            />
          </label>
        ) : (
          <span className="home-setting__now">Now: {block.value_label}</span>
        )}
      </div>

      <p className="small muted" id={`${id}-what`}>
        {block.controls}
      </p>
      {block.caveat !== null && <p className="home-setting__caveat">{block.caveat}</p>}

      {!isSwitch && !readOnly && block.editable && (
        <div className="home-buttons" role="group" aria-labelledby={`${id}-label`}>
          {block.options.map((option) => (
            <button
              key={String(option.value)}
              type="button"
              className="btn btn--sm"
              aria-pressed={option.value === block.value}
              disabled={locked || option.value === block.value}
              onClick={() => void change(option.value)}
            >
              {option.label}
            </button>
          ))}
        </div>
      )}

      {!block.editable && block.why_not !== null && <p className="small muted">{block.why_not}</p>}
      <div aria-live="polite" className="small">
        {asked === 'preparing' && 'Getting a preview…'}
        {asked === 'ready' && 'A preview is ready below. Nothing changes until you confirm it.'}
      </div>
      {error !== null && (
        <p className="home-error" role="alert">
          {error}
        </p>
      )}
    </section>
  )
}
