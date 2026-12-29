import { DeviceMotion } from 'expo-sensors'
import { useEffect, useRef, useState, type RefObject } from 'react'
import { Platform, StyleSheet, Text, View } from 'react-native'
import { aimAt, poseOf, type Aim, type Pose } from '../lib/pose'
import { colour } from './theme'

/** Roughly what a phone's main camera sees from top to bottom, held upright. */
const FIELD_OF_VIEW = 65
const RING = 72
const TARGET = 44
/** Keeps the marks visible against a white wall or a white bathroom. */
const EDGE = '0px 0px 4px rgba(0,0,0,0.7)'

interface Props {
  /** How the phone was held for the reference photo; null only follows the phone. */
  target: Pose | null
  /** Kept up to date with how the phone is held now. */
  pose: RefObject<Pose | null>
  onLined: (lined: boolean) => void
}

/**
 * The target over the live picture. It stays where the reference photo's
 * camera pointed while the phone moves, so bringing it into the ring brings
 * the phone to the same angle. How far away to stand is the reference photo's
 * job. A phone without the sensors shows nothing and holds nobody up.
 */
export function AimGuide({ target, pose, onLined }: Props) {
  const [aim, setAim] = useState<Aim | null>(null)
  const [frame, setFrame] = useState({ width: 0, height: 0 })
  const lined = useRef(false)

  useEffect(() => {
    lined.current = false
    let watch: { remove: () => void } | null = null
    let gone = false

    void DeviceMotion.isAvailableAsync()
      .then((available) => {
        if (!available || gone) return
        DeviceMotion.setUpdateInterval(100)
        watch = DeviceMotion.addListener((motion) => {
          pose.current = poseOf(motion, Platform.OS)
          if (target === null || pose.current === null) return
          const next = aimAt(target, pose.current, lined.current)
          lined.current = next.lined
          setAim(next)
          onLined(next.lined)
        })
      })
      .catch(() => undefined)

    return () => {
      gone = true
      watch?.remove()
      pose.current = null
    }
  }, [target, pose, onLined])

  if (target === null || aim === null) return null

  const perDegree = frame.height / FIELD_OF_VIEW
  const reach = (degrees: number, side: number) => {
    const most = Math.max(0, side / 2 - TARGET)

    return Math.max(-most, Math.min(most, degrees * perDegree))
  }
  const tint = aim.hint === null ? colour.lime : '#fff'

  return (
    <View pointerEvents="none" style={StyleSheet.absoluteFill} onLayout={({ nativeEvent }) => setFrame(nativeEvent.layout)}>
      <View style={styles.centre}>
        <View style={[styles.ring, { borderColor: tint }]} />
      </View>
      <View style={styles.centre}>
        <View
          testID="aim-target"
          style={[
            styles.target,
            { backgroundColor: tint, transform: [{ translateX: reach(aim.right, frame.width) }, { translateY: -reach(aim.up, frame.height) }, { rotate: `${aim.roll}deg` }] },
          ]}
        />
      </View>
      <View style={styles.hint}>
        <Text accessibilityLiveRegion="polite" style={[styles.words, aim.hint === null && { backgroundColor: colour.lime, color: colour.forest }]}>
          {aim.hint ?? 'Lined up'}
        </Text>
      </View>
    </View>
  )
}

const styles = StyleSheet.create({
  centre: { ...StyleSheet.absoluteFill, alignItems: 'center', justifyContent: 'center' },
  ring: { width: RING, height: RING, borderRadius: RING / 2, borderWidth: 3, boxShadow: EDGE },
  // A bar, not a dot: it shows a crooked phone as well.
  target: { width: TARGET, height: 8, borderRadius: 4, boxShadow: EDGE },
  hint: { position: 'absolute', left: 0, right: 0, bottom: 16, alignItems: 'center' },
  words: { overflow: 'hidden', borderRadius: 18, paddingHorizontal: 16, paddingVertical: 8, fontSize: 16, fontWeight: '600', color: '#fff', backgroundColor: 'rgba(30,39,27,0.8)' },
})
