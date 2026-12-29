import { useQuery } from '@tanstack/react-query'
import { CameraView, useCameraPermissions } from 'expo-camera'
import * as Haptics from 'expo-haptics'
import { Image } from 'expo-image'
import { ImageManipulator, SaveFormat } from 'expo-image-manipulator'
import { useKeepAwake } from 'expo-keep-awake'
import { useEffect, useRef, useState } from 'react'
import { ActivityIndicator, Linking, Platform, Pressable, StyleSheet, Text, View } from 'react-native'
import { SafeAreaView } from 'react-native-safe-area-context'
import { ApiError, type Reference } from '../lib/api'
import { queueAfter } from '../lib/checks'
import type { Pose } from '../lib/pose'
import { useSigned } from '../lib/session'
import { usePhoto, type Taken } from '../lib/usePhoto'
import { AimGuide } from '../ui/AimGuide'
import { Button, Loading, Notice, styles as shared } from '../ui/parts'
import { colour } from '../ui/theme'
import type { ScreenProps } from './routes'

const LONGEST_SIDE = 2048
/** How long somebody tries to line up before the photo may be taken anyway. */
const PATIENCE_MS = 12_000

/** Which angle the camera is open for, whichever way it was opened. */
function useAngle(params: ScreenProps<'Capture'>['route']['params']) {
  const { api } = useSigned()
  const check = useQuery({ queryKey: ['check', params.mode === 'check' ? params.checkId : null], queryFn: () => api.check(params.mode === 'check' ? params.checkId : ''), enabled: params.mode === 'check' })
  const standard = useQuery({ queryKey: ['standard', params.mode === 'reference' ? params.standardId : null], queryFn: () => api.standard(params.mode === 'reference' ? params.standardId : ''), enabled: params.mode === 'reference' })
  const query = params.mode === 'check' ? check : standard
  const angles: { id: string; room: string; name: string; guidance: string | null; reference: Reference | null }[] | undefined = query.data?.angles

  return { angle: angles?.find((each) => each.id === params.angleId), query }
}

/**
 * The live camera, the only way a photo gets into a check: this app has no
 * gallery picker. The reference photo is laid over the picture so that both
 * are taken from the same place, and the preview shows exactly the 3:4 frame
 * that is sent.
 */
export function Capture({ navigation, route }: ScreenProps<'Capture'>) {
  useKeepAwake()
  const { params } = route
  const [permission, requestPermission] = useCameraPermissions()
  const camera = useRef<CameraView>(null)
  const { angle, query } = useAngle(params)
  const { ask, send } = usePhoto(params)
  const [ready, setReady] = useState(false)
  const [ghost, setGhost] = useState(true)
  const [torch, setTorch] = useState(false)
  const [taking, setTaking] = useState(false)
  const [taken, setTaken] = useState<Taken | null>(null)
  const pose = useRef<Pose | null>(null)
  // Until the sensors say otherwise: a phone without them is not held up.
  const [lined, setLined] = useState(true)
  const [patience, setPatience] = useState(true)
  const [problem, setProblem] = useState<string | null>(null)

  useEffect(() => {
    // Ask now, so that the shutter does not wait for the network. Whatever
    // is wrong is said when the photo is sent.
    ask()?.catch(() => undefined)
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  // Wrong sensors, or a room that has changed, must not stop a check. The
  // comparison still refuses a photo taken from somewhere else.
  const looking = taken === null
  useEffect(() => {
    if (lined || !looking) return
    const timer = setTimeout(() => setPatience(false), PATIENCE_MS)

    return () => clearTimeout(timer)
  }, [lined, looking])

  function finish() {
    if (params.mode === 'reference') {
      navigation.goBack()

      return
    }
    const rest = queueAfter(params.queue, params.angleId)
    const next = rest[0]
    if (next === undefined) navigation.goBack()
    else navigation.replace('Capture', { mode: 'check', checkId: params.checkId, angleId: next, queue: rest })
  }

  function submit(photo: Taken) {
    send.mutate(photo, {
      onSuccess: (refused) => {
        if (Platform.OS !== 'web') {
          void Haptics.notificationAsync(refused === null ? Haptics.NotificationFeedbackType.Success : Haptics.NotificationFeedbackType.Warning)
        }
        if (refused === null) finish()
        else {
          setProblem(refused)
          setTaken(null)
        }
      },
      onError: (error) => {
        // Refused, not lost: the same photo would be refused again.
        if (error instanceof ApiError && error.status >= 400 && error.status < 500) {
          setProblem(error.message)
          setTaken(null)
        }
      },
    })
  }

  async function shoot() {
    if (camera.current === null || taking) return
    setTaking(true)
    setProblem(null)
    send.reset()
    const held = pose.current
    try {
      const photo = await camera.current.takePictureAsync({ quality: 0.9, exif: false })
      const longest = Math.max(photo.width, photo.height)
      const context = ImageManipulator.manipulate(photo.uri)
      if (longest > LONGEST_SIDE) context.resize(photo.width >= photo.height ? { width: LONGEST_SIDE } : { height: LONGEST_SIDE })
      const image = await (await context.renderAsync()).saveAsync({ compress: 0.85, format: SaveFormat.JPEG })
      const next = { uri: image.uri, pose: held }
      setTaken(next)
      submit(next)
    } catch {
      setProblem('The camera did not take a photo. Try again.')
    } finally {
      setTaking(false)
    }
  }

  if (angle === undefined) return <Loading error={query.error ?? (query.isSuccess ? new Error('This angle has been removed.') : null)} onRetry={() => void query.refetch()} />
  if (permission === null) return <Loading error={null} onRetry={() => undefined} />

  if (!permission.granted) {
    return (
      <View style={shared.loading}>
        <Text style={shared.title}>Camera access is needed</Text>
        <Text style={shared.body}>Photos for a check are always taken live, so this app cannot use pictures from your gallery.</Text>
        <Button label={permission.canAskAgain ? 'Allow the camera' : 'Open settings'} onPress={() => void (permission.canAskAgain ? requestPermission() : Linking.openSettings())} />
        <Button label="Go back" kind="secondary" onPress={() => navigation.goBack()} />
      </View>
    )
  }

  const sending = send.isPending
  const failed = send.error
  // A new reference photo may be taken from anywhere; a check matches the old one.
  const target = params.mode === 'check' ? (angle.reference?.pose ?? null) : null
  const held = !lined && target !== null
  const blocked = !ready || taking || sending || (held && patience)
  const overlay = ghost && taken === null && angle.reference?.url != null

  return (
    <SafeAreaView style={styles.screen} edges={['top', 'bottom']}>
      <View style={styles.top}>
        <Pressable accessibilityRole="button" onPress={() => navigation.goBack()} hitSlop={12} disabled={sending}>
          <Text style={styles.link}>Close</Text>
        </Pressable>
        <View style={{ flex: 1 }}>
          <Text style={styles.title}>
            {angle.room}: {angle.name}
          </Text>
          <Text style={styles.hint}>{angle.guidance ?? (angle.reference === null ? 'Hold the phone upright and get the whole view in.' : 'Line the picture up with the reference photo.')}</Text>
        </View>
      </View>

      <View style={styles.frame}>
        <CameraView
          ref={camera}
          style={StyleSheet.absoluteFill}
          facing="back"
          ratio="4:3"
          enableTorch={torch}
          active={taken === null}
          onCameraReady={() => setReady(true)}
          onMountError={() => setProblem('The camera could not be opened. Close other apps that use it.')}
        />
        {overlay && (
          <Image
            accessibilityLabel="The reference photo, laid over the camera"
            source={{ uri: angle.reference?.url ?? '', cacheKey: angle.reference?.id }}
            contentFit="cover"
            pointerEvents="none"
            style={[StyleSheet.absoluteFill, { opacity: 0.35 }]}
          />
        )}
        {looking && <AimGuide target={target} pose={pose} onLined={setLined} />}
        {taken !== null && <Image accessibilityLabel="The photo you took" source={{ uri: taken.uri }} contentFit="cover" style={StyleSheet.absoluteFill} />}
        {sending && (
          <View style={styles.sending}>
            <ActivityIndicator size="large" color={colour.lime} />
            <Text style={styles.title}>Sending…</Text>
          </View>
        )}
      </View>

      <View style={styles.bottom}>
        {problem !== null && <Notice tone="wait">{problem}</Notice>}
        {held && looking && !patience && <Text style={styles.hint}>Cannot line it up? Take the photo as close as you can.</Text>}
        {failed !== null && taken !== null ? (
          <>
            <Notice>{failed.message}</Notice>
            <Button label="Send again" onPress={() => submit(taken)} />
            <Button label="Take a new photo" kind="secondary" onPress={() => { send.reset(); setTaken(null) }} />
          </>
        ) : (
          <View style={styles.controls}>
            <Toggle label="Guide" on={ghost} disabled={angle.reference === null} onPress={() => setGhost(!ghost)} />
            <Pressable
              accessibilityRole="button"
              accessibilityLabel="Take the photo"
              accessibilityState={{ disabled: blocked }}
              disabled={blocked}
              onPress={() => void shoot()}
              style={({ pressed }) => [styles.shutter, (pressed || blocked) && { opacity: 0.5 }]}
            />
            <Toggle label="Light" on={torch} disabled={false} onPress={() => setTorch(!torch)} />
          </View>
        )}
      </View>
    </SafeAreaView>
  )
}

function Toggle({ label, on, disabled, onPress }: { label: string; on: boolean; disabled: boolean; onPress: () => void }) {
  return (
    <Pressable
      accessibilityRole="switch"
      accessibilityLabel={label}
      accessibilityState={{ checked: on, disabled }}
      disabled={disabled}
      onPress={onPress}
      style={[styles.toggle, on && !disabled && { backgroundColor: colour.lime }, disabled && { opacity: 0.4 }]}
    >
      <Text style={{ fontSize: 15, fontWeight: '600', color: on && !disabled ? colour.forest : colour.onForest }}>{label}</Text>
    </Pressable>
  )
}

const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colour.forest },
  top: { flexDirection: 'row', gap: 16, alignItems: 'flex-start', padding: 16 },
  link: { fontSize: 16, color: colour.lime, lineHeight: 24 },
  title: { fontSize: 17, fontWeight: '600', color: colour.onForest, lineHeight: 24 },
  hint: { fontSize: 15, color: colour.onForestMuted, lineHeight: 20 },
  frame: { flexShrink: 1, aspectRatio: 3 / 4, maxWidth: '100%', alignSelf: 'center', width: '100%', overflow: 'hidden', backgroundColor: '#000' },
  sending: { ...StyleSheet.absoluteFill, alignItems: 'center', justifyContent: 'center', gap: 12, backgroundColor: 'rgba(30,39,27,0.6)' },
  bottom: { flexGrow: 1, justifyContent: 'center', padding: 16, gap: 10 },
  controls: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-around' },
  shutter: { width: 76, height: 76, borderRadius: 38, backgroundColor: colour.card, borderWidth: 6, borderColor: colour.lime },
  toggle: { minWidth: 76, minHeight: 44, borderRadius: 999, borderWidth: 1, borderColor: colour.forestLine, alignItems: 'center', justifyContent: 'center' },
})
