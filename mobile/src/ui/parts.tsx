import { Image } from 'expo-image'
import type { ReactNode } from 'react'
import { ActivityIndicator, Pressable, StyleSheet, Text, TextInput, View, type TextInputProps, type ViewStyle } from 'react-native'
import type { Picture } from '../lib/api'
import { colour, TONES, type Tone } from './theme'

export function Button({
  label,
  onPress,
  kind = 'primary',
  busy = false,
  disabled = false,
}: {
  label: string
  onPress: () => void
  kind?: 'primary' | 'secondary'
  busy?: boolean
  disabled?: boolean
}) {
  const off = busy || disabled

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      accessibilityState={{ disabled: off, busy }}
      disabled={off}
      onPress={onPress}
      style={({ pressed }) => [styles.button, kind === 'primary' ? styles.primary : styles.secondary, pressed && styles.pressed, off && styles.off]}
    >
      {busy && <ActivityIndicator color={colour.forest} />}
      <Text style={styles.buttonText}>{label}</Text>
    </Pressable>
  )
}

export function Card({ children, style }: { children: ReactNode; style?: ViewStyle }) {
  return <View style={[styles.card, style]}>{children}</View>
}

export function Chip({ label, tone }: { label: string; tone: Tone }) {
  return (
    <View style={[styles.chip, { backgroundColor: TONES[tone].soft }]}>
      <Text style={[styles.chipText, { color: TONES[tone].ink }]}>{label}</Text>
    </View>
  )
}

export function Notice({ children, tone = 'bad' }: { children: ReactNode; tone?: Tone }) {
  return (
    <View accessibilityRole="alert" accessibilityLiveRegion="polite" style={[styles.notice, { backgroundColor: TONES[tone].soft }]}>
      <Text style={[styles.body, { color: TONES[tone].ink }]}>{children}</Text>
    </View>
  )
}

export function Field({ label, hint, ...input }: { label: string; hint?: string } & TextInputProps) {
  return (
    <View style={styles.field}>
      <Text style={styles.label}>{label}</Text>
      <TextInput accessibilityLabel={label} placeholderTextColor={colour.muted} style={styles.input} {...input} />
      {hint !== undefined && <Text style={styles.small}>{hint}</Text>}
    </View>
  )
}

/**
 * A photo, kept on the phone under its own id: its link changes on every
 * answer, and the same photo must not be loaded again each time.
 */
export function Photo({ picture, label, style }: { picture: Picture | null; label: string; style?: ViewStyle }) {
  if (picture?.url == null) {
    return (
      <View accessibilityLabel={`${label}: no photo yet`} style={[styles.photo, styles.noPhoto, style]}>
        <Text style={styles.small}>No photo yet</Text>
      </View>
    )
  }

  return (
    <Image
      accessibilityLabel={label}
      source={{ uri: picture.url, cacheKey: picture.id }}
      recyclingKey={picture.id}
      contentFit="cover"
      style={[styles.photo as object, style as object]}
    />
  )
}

/** What a list or a screen shows until it has its answer. */
export function Loading({ error, onRetry }: { error: Error | null; onRetry: () => void }) {
  return (
    <View style={styles.loading}>
      {error === null ? (
        <ActivityIndicator size="large" color={colour.forest} accessibilityLabel="Loading" />
      ) : (
        <>
          <Notice>{error.message}</Notice>
          <Button label="Try again" kind="secondary" onPress={onRetry} />
        </>
      )}
    </View>
  )
}

export const styles = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colour.paper },
  content: { padding: 16, gap: 12, paddingBottom: 40 },
  card: { backgroundColor: colour.card, borderRadius: 14, padding: 16, gap: 10 },
  title: { fontSize: 22, fontWeight: '700', color: colour.text },
  heading: { fontSize: 17, fontWeight: '600', color: colour.text, flexShrink: 1 },
  body: { fontSize: 16, lineHeight: 22, color: colour.text },
  small: { fontSize: 14, lineHeight: 19, color: colour.muted },
  label: { fontSize: 15, fontWeight: '600', color: colour.text },
  row: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  between: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: 10 },
  field: { gap: 6 },
  input: {
    minHeight: 48,
    borderWidth: 1,
    borderColor: colour.line,
    borderRadius: 10,
    paddingHorizontal: 12,
    paddingVertical: 10,
    fontSize: 16,
    color: colour.text,
    backgroundColor: colour.card,
  },
  button: { minHeight: 50, borderRadius: 12, paddingHorizontal: 16, paddingVertical: 12, flexDirection: 'row', gap: 8, alignItems: 'center', justifyContent: 'center' },
  primary: { backgroundColor: colour.lime },
  secondary: { backgroundColor: colour.card, borderWidth: 1, borderColor: colour.line },
  pressed: { opacity: 0.75 },
  off: { opacity: 0.5 },
  buttonText: { fontSize: 16, fontWeight: '600', color: colour.forest, textAlign: 'center', flexShrink: 1 },
  chip: { borderRadius: 999, paddingHorizontal: 10, paddingVertical: 4, alignSelf: 'flex-start' },
  chipText: { fontSize: 13, fontWeight: '600' },
  notice: { borderRadius: 12, padding: 12 },
  photo: { width: '100%', aspectRatio: 3 / 4, borderRadius: 10, backgroundColor: colour.plainSoft },
  noPhoto: { alignItems: 'center', justifyContent: 'center' },
  loading: { flex: 1, justifyContent: 'center', gap: 12, padding: 24, backgroundColor: colour.paper },
})
