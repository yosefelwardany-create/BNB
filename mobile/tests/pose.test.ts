import { aimAt, poseOf, turn, type Pose } from '../src/lib/pose'

type Vector = [number, number, number]
const G = 9.80665
const dot = (a: Vector, b: Vector) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2]
const cross = (a: Vector, b: Vector): Vector => [a[1] * b[2] - a[2] * b[1], a[2] * b[0] - a[0] * b[2], a[0] * b[1] - a[1] * b[0]]
const mix = (a: Vector, p: number, b: Vector, q: number): Vector => [a[0] * p + b[0] * q, a[1] * p + b[1] * q, a[2] * p + b[2] * q]
const rad = (degrees: number) => (degrees * Math.PI) / 180

/** What each system reports for a phone held like this, from its own definition of the angles. */
function motion({ pitch, roll, heading }: { pitch: number; roll: number; heading: number }, os: 'ios' | 'android') {
  // The world is east, north, up. The camera looks along -z of the phone.
  const level: Vector = [Math.sin(rad(heading)), Math.cos(rad(heading)), 0]
  const look = mix(level, Math.cos(rad(pitch)), [0, 0, 1], Math.sin(rad(pitch)))
  const right = cross(level, [0, 0, 1])
  const top = cross(right, look)
  // Turned clockwise as seen from behind the phone.
  const x = mix(right, Math.cos(rad(roll)), top, -Math.sin(rad(roll)))
  const y = mix(top, Math.cos(rad(roll)), right, Math.sin(rad(roll)))
  const z = mix(look, -1, look, 0)
  const down: Vector = [0, 0, -G]
  // iOS puts x on north, so its world is north, west, up.
  const world: Vector[] = os === 'ios' ? [[0, 1, 0], [-1, 0, 0], [0, 0, 1]] : [[1, 0, 0], [0, 1, 0], [0, 0, 1]]
  const rows = world.map((axis): Vector => [dot(axis, x), dot(axis, y), dot(axis, z)])
  const [first, second, third] = rows as [Vector, Vector, Vector]

  return {
    acceleration: { x: 0.4, y: -0.2, z: 0.1, timestamp: 0 },
    accelerationIncludingGravity: { x: dot(down, x) + 0.4, y: dot(down, y) - 0.2, z: dot(down, z) + 0.1, timestamp: 0 },
    // SensorManager.getOrientation with Expo's signs; CMAttitude is the same z, x, y order.
    rotation: { alpha: -Math.atan2(first[1], second[1]), beta: Math.asin(third[1]), gamma: Math.atan2(-third[0], third[2]), timestamp: 0 },
  }
}

describe.each(['ios', 'android'] as const)('how the phone is held, on %s', (os) => {
  it.each([
    { pitch: 5, roll: 3, heading: 0 },
    { pitch: -20, roll: 0, heading: 90 },
    { pitch: 30, roll: -15, heading: 200 },
    { pitch: -45, roll: 40, heading: 315 },
  ])('reads $pitch up, $roll round, facing $heading', (held) => {
    const pose = poseOf(motion(held, os), os)
    expect(pose?.pitch).toBeCloseTo(held.pitch, 3)
    expect(pose?.roll).toBeCloseTo(held.roll, 3)
    expect(turn(held.heading, pose?.heading ?? 999)).toBeCloseTo(0, 3)
  })

  it('has no upright or facing looking straight down', () => {
    expect(poseOf(motion({ pitch: -85, roll: 0, heading: 0 }, os), os)).toEqual({ pitch: expect.closeTo(-85, 3), roll: null, heading: null })
  })
})

describe('lining up with the reference photo', () => {
  const target: Pose = { pitch: 0, roll: 0, heading: 350 }

  it('unlocks once tilt and level match, and allows a shaking hand', () => {
    expect(aimAt(target, { ...target, pitch: -8 }, false)).toMatchObject({ lined: false, hint: 'Tilt the camera up', up: 8 })
    expect(aimAt(target, { ...target, pitch: -8 }, true)).toMatchObject({ lined: true, hint: null })
    expect(aimAt(target, { ...target, roll: 20 }, false)).toMatchObject({ lined: false, hint: 'Straighten the phone', roll: -20 })
  })

  it('says which way to turn, but never locks on the compass alone', () => {
    expect(aimAt(target, { ...target, heading: 10 }, false)).toMatchObject({ lined: true, hint: null, right: 0 })
    expect(aimAt(target, { ...target, heading: 80 }, false)).toMatchObject({ lined: true, hint: 'Turn to your left', right: -90 })
    expect(aimAt(target, { ...target, heading: 260 }, false)).toMatchObject({ hint: 'Turn to your right', right: 90 })
  })

  it('works without a compass', () => {
    expect(aimAt({ ...target, heading: null }, { ...target, heading: 80 }, false)).toMatchObject({ lined: true, hint: null })
  })
})
