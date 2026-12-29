import { act, render, screen } from '@testing-library/react-native'
import { createRef, type RefObject } from 'react'
import type { Pose } from '../src/lib/pose'
import { AimGuide } from '../src/ui/AimGuide'

let mockHold: ((motion: unknown) => void) | null = null
let mockAvailable = true
jest.mock('expo-sensors', () => ({
  DeviceMotion: {
    isAvailableAsync: async () => mockAvailable,
    setUpdateInterval: () => undefined,
    addListener: (listener: (motion: unknown) => void) => {
      mockHold = listener

      return { remove: () => { mockHold = null } }
    },
  },
}))

const upright = { acceleration: null, accelerationIncludingGravity: { x: 0, y: -9.8, z: 0 }, rotation: null }
const down = { ...upright, accelerationIncludingGravity: { x: 0, y: -6.9, z: -6.9 } }
const target: Pose = { pitch: 0, roll: 0, heading: null }

beforeEach(() => {
  mockHold = null
  mockAvailable = true
})

it('holds the shutter until the phone matches the reference photo', async () => {
  const pose = createRef<Pose>() as RefObject<Pose | null>
  const onLined = jest.fn()
  const guide = await render(<AimGuide target={target} pose={pose} onLined={onLined} />)

  await act(async () => mockHold?.(down))
  expect(screen.getByText('Tilt the camera up')).toBeTruthy()
  expect(onLined).toHaveBeenLastCalledWith(false)

  await act(async () => mockHold?.(upright))
  expect(screen.getByText('Lined up')).toBeTruthy()
  expect(onLined).toHaveBeenLastCalledWith(true)
  expect(pose.current?.pitch).toBeCloseTo(0)

  await guide.unmount()
  expect(mockHold).toBeNull()
})

it('holds nobody up on a phone without the sensors', async () => {
  mockAvailable = false
  const onLined = jest.fn()
  await render(<AimGuide target={target} pose={createRef<Pose>() as RefObject<Pose | null>} onLined={onLined} />)
  expect(mockHold).toBeNull()
  expect(onLined).not.toHaveBeenCalled()
})
