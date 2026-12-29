import type { DeviceMotionMeasurement } from 'expo-sensors'

/** How the phone is held, in degrees. */
export interface Pose {
  /** The camera above (+) or below (-) level. */
  pitch: number
  /** Turned clockwise (+) from upright. Unknown when the camera points nearly straight up or down. */
  roll: number | null
  /** Compass direction of the camera, clockwise from magnetic north. */
  heading: number | null
}

const DEGREES = 180 / Math.PI
/** Closer to straight up or down than this, "upright" and "facing" mean nothing. */
const STEEP = 70
/** Lined up within LOCK; once lined up, a shaking hand has until LOSE. */
const LOCK = 7
const LOSE = 10
/** Steel and wiring turn a compass indoors, so it only says when somebody faces the wrong way. */
const WRONG_WAY = 40

const clamp = (value: number, most: number) => Math.max(-most, Math.min(most, value))

/** The shortest way round from one direction to another, -180 to 180. */
export const turn = (from: number, to: number) => ((((to - from) % 360) + 540) % 360) - 180

/** The camera's angle from the phone's motion sensors; null until they have an answer. */
export function poseOf(motion: Pick<DeviceMotionMeasurement, 'acceleration' | 'accelerationIncludingGravity' | 'rotation'>, os: string): Pose | null {
  const total = motion.accelerationIncludingGravity
  if (total == null) return null

  // What is left without the hand's own movement points at the floor.
  const moved = motion.acceleration ?? { x: 0, y: 0, z: 0 }
  const [x, y, z] = [total.x - moved.x, total.y - moved.y, total.z - moved.z]
  const length = Math.hypot(x, y, z)
  if (!(length > 1)) return null

  const pitch = Math.asin(clamp(z / length, 1)) * DEGREES
  if (Math.abs(pitch) > STEEP) return { pitch, roll: null, heading: null }

  return { pitch, roll: Math.atan2(x, -y) * DEGREES, heading: headingOf(motion.rotation, os) }
}

/** Where the back camera faces, from the phone's rotation (about z, then x, then y). */
function headingOf(rotation: DeviceMotionMeasurement['rotation'] | null | undefined, os: string): number | null {
  if (rotation == null) return null
  const { alpha, beta, gamma } = rotation
  const side = -Math.sin(gamma)
  const front = Math.cos(gamma) * Math.sin(beta)
  const x = side * Math.cos(alpha) - front * Math.sin(alpha)
  const y = side * Math.sin(alpha) + front * Math.cos(alpha)
  // An iPhone measures from an x axis that points north, Android from a y axis that does.
  const heading = (os === 'ios' ? Math.atan2(-y, x) : Math.atan2(x, y)) * DEGREES

  return Number.isFinite(heading) ? (heading + 360) % 360 : null
}

export interface Aim {
  /** Tilt and level match the reference photo, so the photo may be taken. */
  lined: boolean
  /** What to do next; null when there is nothing left to do. */
  hint: string | null
  /** How far to move: right and up in degrees, and clockwise. */
  right: number
  up: number
  roll: number
}

/** How to move the phone from where it is to where the reference photo was taken from. */
export function aimAt(target: Pose, now: Pose, wasLined: boolean): Aim {
  const within = wasLined ? LOSE : LOCK
  const up = target.pitch - now.pitch
  const roll = target.roll === null || now.roll === null ? 0 : turn(now.roll, target.roll)
  const facing = target.heading === null || now.heading === null ? 0 : turn(now.heading, target.heading)
  const right = Math.abs(facing) > WRONG_WAY ? facing : 0

  const hint =
    Math.abs(up) > within ? (up > 0 ? 'Tilt the camera up' : 'Tilt the camera down')
    : Math.abs(roll) > within ? 'Straighten the phone'
    : right !== 0 ? (right > 0 ? 'Turn to your right' : 'Turn to your left')
    : null

  return { lined: Math.abs(up) <= within && Math.abs(roll) <= within, hint, right, up, roll }
}
