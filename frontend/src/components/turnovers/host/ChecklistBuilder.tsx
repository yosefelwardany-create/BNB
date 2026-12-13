import { useId, useState } from 'react'
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react'
import { PROOF_OPTIONS, type StarterRoom } from '@/api/checklists'
import { nextKey, starterRoom, type DraftRoom, type DraftStep } from '@/components/turnovers/host/checklistDraft'

/**
 * The checklist as it is being edited: rooms in order, each with its steps
 * in order, and what proof each step asks for. Everything moves with the
 * keyboard: up and down buttons, never only a drag.
 */

function move<T>(list: T[], index: number, by: -1 | 1): T[] {
  const target = index + by
  if (target < 0 || target >= list.length) return list
  const next = [...list]
  const [taken] = next.splice(index, 1)
  if (taken !== undefined) next.splice(target, 0, taken)

  return next
}

/** Keep the focus on the control that moved, wherever it went. */
function refocus(selector: string) {
  requestAnimationFrame(() => document.querySelector<HTMLElement>(selector)?.focus())
}

export function ChecklistBuilder({
  rooms,
  starters,
  onChange,
}: {
  rooms: DraftRoom[]
  starters: StarterRoom[]
  onChange: (rooms: DraftRoom[]) => void
}) {
  const id = useId()
  const [custom, setCustom] = useState('')
  const unused = starters.filter((starter) => !rooms.some((room) => room.name === starter.section))

  function updateRoom(key: string, change: (room: DraftRoom) => DraftRoom) {
    onChange(rooms.map((room) => (room.key === key ? change(room) : room)))
  }

  function addRoom(choice: string) {
    if (choice === '') return
    const starter = starters.find((each) => each.section === choice)
    if (starter === undefined) return
    const room = starterRoom(starter)
    onChange([...rooms, room])
    refocus(`[data-room-name="${room.key}"]`)
  }

  function addCustom() {
    const name = custom.trim()
    if (name === '') return
    const room: DraftRoom = { key: nextKey(), name, steps: [{ key: nextKey(), label: '', proof: 'none' }] }
    onChange([...rooms, room])
    setCustom('')
    refocus(`[data-step-label="${room.steps[0]?.key}"]`)
  }

  return (
    <div className="th-builder">
      {rooms.length === 0 && (
        <div className="empty">
          <div className="empty__title">No rooms yet</div>
          <p>Add a room below. Each comes with a few starter steps you can change.</p>
        </div>
      )}

      <ol className="th-builder__rooms">
        {rooms.map((room, roomIndex) => (
          <li key={room.key} className="th-room-edit">
            <div className="th-room-edit__head">
              <label className="sr-only" htmlFor={`${id}-${room.key}`}>
                Room name
              </label>
              <input
                id={`${id}-${room.key}`}
                data-room-name={room.key}
                className="th-room-edit__name"
                value={room.name}
                maxLength={120}
                onChange={(event) => updateRoom(room.key, (current) => ({ ...current, name: event.target.value }))}
              />
              <span className="th-room-edit__count small muted">
                {room.steps.length} {room.steps.length === 1 ? 'step' : 'steps'}
              </span>
              <div className="th-room-edit__tools">
                <button
                  type="button"
                  className="btn btn--ghost btn--sm"
                  data-move={`${room.key}-up`}
                  aria-label={`Move ${room.name || 'room'} up`}
                  disabled={roomIndex === 0}
                  onClick={() => {
                    onChange(move(rooms, roomIndex, -1))
                    refocus(`[data-move="${room.key}-up"]`)
                  }}
                >
                  <ArrowUp size={14} aria-hidden />
                </button>
                <button
                  type="button"
                  className="btn btn--ghost btn--sm"
                  data-move={`${room.key}-down`}
                  aria-label={`Move ${room.name || 'room'} down`}
                  disabled={roomIndex === rooms.length - 1}
                  onClick={() => {
                    onChange(move(rooms, roomIndex, 1))
                    refocus(`[data-move="${room.key}-down"]`)
                  }}
                >
                  <ArrowDown size={14} aria-hidden />
                </button>
                <button
                  type="button"
                  className="btn btn--ghost btn--sm"
                  aria-label={`Remove ${room.name || 'room'} and its steps`}
                  onClick={() => onChange(rooms.filter((each) => each.key !== room.key))}
                >
                  <Trash2 size={14} aria-hidden />
                </button>
              </div>
            </div>

            <ol className="th-room-edit__steps">
              {room.steps.map((step, stepIndex) => (
                <li key={step.key} className="th-step-edit">
                  <label className="sr-only" htmlFor={`${id}-${step.key}`}>
                    Step {stepIndex + 1} in {room.name}
                  </label>
                  <input
                    id={`${id}-${step.key}`}
                    data-step-label={step.key}
                    className="th-step-edit__label"
                    value={step.label}
                    maxLength={255}
                    placeholder="What to do"
                    onChange={(event) =>
                      updateRoom(room.key, (current) => ({
                        ...current,
                        steps: current.steps.map((each) => (each.key === step.key ? { ...each, label: event.target.value } : each)),
                      }))
                    }
                  />
                  <div className="th-proof" role="radiogroup" aria-label={`Proof for ${step.label || 'this step'}`}>
                    {PROOF_OPTIONS.map((option) => (
                      <label key={option.value} className={`th-proof__chip${step.proof === option.value ? ' th-proof__chip--on' : ''}`}>
                        <input
                          type="radio"
                          name={`${id}-${step.key}-proof`}
                          value={option.value}
                          checked={step.proof === option.value}
                          onChange={() =>
                            updateRoom(room.key, (current) => ({
                              ...current,
                              steps: current.steps.map((each) => (each.key === step.key ? { ...each, proof: option.value } : each)),
                            }))
                          }
                        />
                        {option.label}
                      </label>
                    ))}
                  </div>
                  <div className="th-step-edit__tools">
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      data-move={`${step.key}-up`}
                      aria-label={`Move ${step.label || 'step'} up`}
                      disabled={stepIndex === 0}
                      onClick={() => {
                        updateRoom(room.key, (current) => ({ ...current, steps: move(current.steps, stepIndex, -1) }))
                        refocus(`[data-move="${step.key}-up"]`)
                      }}
                    >
                      <ArrowUp size={14} aria-hidden />
                    </button>
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      data-move={`${step.key}-down`}
                      aria-label={`Move ${step.label || 'step'} down`}
                      disabled={stepIndex === room.steps.length - 1}
                      onClick={() => {
                        updateRoom(room.key, (current) => ({ ...current, steps: move(current.steps, stepIndex, 1) }))
                        refocus(`[data-move="${step.key}-down"]`)
                      }}
                    >
                      <ArrowDown size={14} aria-hidden />
                    </button>
                    <button
                      type="button"
                      className="btn btn--ghost btn--sm"
                      aria-label={`Delete ${step.label || 'step'}`}
                      onClick={() => updateRoom(room.key, (current) => ({ ...current, steps: current.steps.filter((each) => each.key !== step.key) }))}
                    >
                      <Trash2 size={14} aria-hidden />
                    </button>
                  </div>
                </li>
              ))}
            </ol>

            <button
              type="button"
              className="btn btn--ghost btn--sm th-room-edit__add"
              onClick={() => {
                const step: DraftStep = { key: nextKey(), label: '', proof: 'none' }
                updateRoom(room.key, (current) => ({ ...current, steps: [...current.steps, step] }))
                refocus(`[data-step-label="${step.key}"]`)
              }}
            >
              <Plus size={14} aria-hidden /> Add a step to {room.name || 'this room'}
            </button>
          </li>
        ))}
      </ol>

      <div className="th-builder__add">
        <label className="field__label" htmlFor={`${id}-preset`}>
          Add a room
        </label>
        <div className="th-builder__add-row">
          <select id={`${id}-preset`} value="" onChange={(event) => addRoom(event.target.value)} disabled={unused.length === 0}>
            <option value="">{unused.length === 0 ? 'Every starter room is in' : 'Choose a starter room…'}</option>
            {unused.map((starter) => (
              <option key={starter.section} value={starter.section}>
                {starter.section} ({starter.items.length} steps)
              </option>
            ))}
          </select>
          <span className="small muted">or</span>
          <label className="sr-only" htmlFor={`${id}-custom`}>
            Name of a new room
          </label>
          <input
            id={`${id}-custom`}
            value={custom}
            maxLength={120}
            placeholder="Your own room, e.g. Terrace"
            onChange={(event) => setCustom(event.target.value)}
            onKeyDown={(event) => {
              if (event.key === 'Enter') {
                event.preventDefault()
                addCustom()
              }
            }}
          />
          <button type="button" className="btn btn--sm" onClick={addCustom} disabled={custom.trim() === ''}>
            <Plus size={14} aria-hidden /> Add room
          </button>
        </div>
      </div>
    </div>
  )
}
