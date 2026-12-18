import { useRef, type KeyboardEvent, type ReactNode } from 'react'
import { Check } from 'lucide-react'

/** One button in the row. */
export interface ToggleOption<T extends string | number> {
  value: T
  label: ReactNode
  /** Said on hover: what the option does, or the whole of a long label. */
  title?: string
  /** The name read aloud, where the label alone would not say enough. */
  ariaLabel?: string
  disabled?: boolean
}

interface Common<T extends string | number> {
  options: ToggleOption<T>[]
  /** The id of the visible label that names the group. */
  labelledBy?: string
  /** The group's name, where nothing on screen names it. */
  label?: string
  describedBy?: string
  /** Nobody may press anything: not allowed to change it, or nothing loaded yet. */
  disabled?: boolean
  /** A save is on its way: pressing does nothing until it is back. */
  busy?: boolean
  /** Coloured for the forest surfaces: the agent stage and the multi-select bar. */
  tone?: 'surface' | 'chrome'
  className?: string
}

interface OneChoice<T extends string | number> extends Common<T> {
  multiple?: false
  /** The option in force; null while nothing has been chosen yet. */
  value: T | null
  onChange: (value: T) => void
}

interface SeveralChoices<T extends string | number> extends Common<T> {
  multiple: true
  value: T[]
  onChange: (value: T[]) => void
}

const STEPS: Record<string, 1 | -1> = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }

/**
 * A row of toggle buttons: every option in view, the ones in force lit up and
 * the rest dimmed, instead of a dropdown that hides all but one.
 *
 * Each option is a real button with aria-pressed, so Tab reaches every one
 * and Space or Enter presses it; the arrow keys, Home and End move along the
 * row as well. With one choice, pressing another moves it there and pressing
 * the one in force does nothing; with several, each turns on and off by
 * itself. A tick marks a pressed button, so the state is not told by colour
 * alone.
 *
 * While `busy`, the buttons stay focusable but do nothing, so a keyboard keeps
 * its place through a save instead of being thrown back to the top of the page
 * by a button that disappeared under it.
 */
export function ToggleButtons<T extends string | number>(props: OneChoice<T> | SeveralChoices<T>) {
  const { options, labelledBy, label, describedBy, disabled = false, busy = false, tone = 'surface', className } = props
  const group = useRef<HTMLDivElement>(null)

  const pressed = (value: T) => (props.multiple === true ? props.value.includes(value) : props.value === value)

  const press = (value: T) => {
    if (busy) return

    if (props.multiple === true) {
      const next = pressed(value) ? props.value.filter((one) => one !== value) : [...props.value, value]
      // In the order they are offered, whatever order they were pressed in.
      props.onChange(options.map((option) => option.value).filter((one) => next.includes(one)))
    } else if (props.value !== value) {
      props.onChange(value)
    }
  }

  function onKeyDown(event: KeyboardEvent<HTMLDivElement>) {
    const buttons = Array.from(group.current?.querySelectorAll<HTMLButtonElement>('button:not(:disabled)') ?? [])
    const at = buttons.findIndex((button) => button === document.activeElement)
    if (at === -1) return

    const step = STEPS[event.key]
    const next =
      step !== undefined
        ? (at + step + buttons.length) % buttons.length
        : event.key === 'Home'
          ? 0
          : event.key === 'End'
            ? buttons.length - 1
            : null
    if (next === null) return

    event.preventDefault()
    buttons[next]?.focus()
  }

  const classes = ['toggle-buttons', tone === 'chrome' ? 'toggle-buttons--chrome' : '', className ?? '']

  return (
    <div
      ref={group}
      role="group"
      aria-labelledby={labelledBy}
      aria-label={labelledBy === undefined ? label : undefined}
      aria-describedby={describedBy}
      aria-busy={busy || undefined}
      className={classes.filter((name) => name !== '').join(' ')}
      onKeyDown={onKeyDown}
    >
      {options.map((option) => {
        const on = pressed(option.value)

        return (
          <button
            key={option.value}
            type="button"
            className="toggle-buttons__option"
            aria-pressed={on}
            aria-label={option.ariaLabel}
            aria-disabled={busy || undefined}
            title={option.title}
            disabled={disabled || option.disabled === true}
            onClick={() => press(option.value)}
          >
            <span className="toggle-buttons__mark" aria-hidden="true">
              {on && <Check size={12} strokeWidth={3} />}
            </span>
            <span className="toggle-buttons__label">{option.label}</span>
          </button>
        )
      })}
    </div>
  )
}
