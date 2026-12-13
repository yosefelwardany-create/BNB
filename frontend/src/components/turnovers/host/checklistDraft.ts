import type { ChecklistItem, Proof, StarterRoom } from '@/api/checklists'

/**
 * A checklist while it is being edited: rooms in order, each with its steps.
 * Keys are local, for React and for keeping the focus on what moved.
 */

export interface DraftStep {
  key: string
  label: string
  proof: Proof
}

export interface DraftRoom {
  key: string
  name: string
  steps: DraftStep[]
}

let counter = 0
export const nextKey = () => `k${++counter}`

const GENERAL = 'General'

export function toRooms(items: ChecklistItem[]): DraftRoom[] {
  const rooms: DraftRoom[] = []

  for (const item of items) {
    const name = item.section?.trim() || GENERAL
    let room = rooms.find((each) => each.name === name)
    if (room === undefined) {
      room = { key: nextKey(), name, steps: [] }
      rooms.push(room)
    }
    room.steps.push({ key: nextKey(), label: item.label, proof: item.proof ?? (item.requires_photo ? 'photo' : 'none') })
  }

  return rooms
}

export function fromRooms(rooms: DraftRoom[]): { section: string | null; label: string; proof: Proof }[] {
  return rooms.flatMap((room) =>
    room.steps
      .filter((step) => step.label.trim() !== '')
      .map((step) => ({
        section: room.name.trim() === '' || room.name.trim() === GENERAL ? null : room.name.trim(),
        label: step.label.trim(),
        proof: step.proof,
      })),
  )
}

export function starterRoom(starter: StarterRoom): DraftRoom {
  return {
    key: nextKey(),
    name: starter.section,
    steps: starter.items.map((item) => ({ key: nextKey(), label: item.label, proof: item.proof })),
  }
}
