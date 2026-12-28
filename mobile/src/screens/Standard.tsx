import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, Text, View } from 'react-native'
import type { AngleInput, Standard as StandardData } from '../lib/api'
import { useSigned } from '../lib/session'
import { Button, Card, Field, Loading, Notice, Photo, styles } from '../ui/parts'
import { colour } from '../ui/theme'
import { usePlaces } from './Places'
import type { ScreenProps } from './routes'

const ROOMS = ['Living room', 'Kitchen', 'Bedroom', 'Bathroom', 'Hall', 'Balcony']

/** The angles of one apartment and the photo each is compared with. */
export function Standard({ navigation, route }: ScreenProps<'Standard'>) {
  const { api } = useSigned()
  const { standardId } = route.params
  const queries = useQueryClient()
  const mayManage = usePlaces().data?.meta.may_manage === true
  const standard = useQuery({ queryKey: ['standard', standardId], queryFn: () => api.standard(standardId) })
  const activate = useMutation({
    mutationFn: (active: boolean) => api.setActive(standardId, active),
    onSuccess: (next) => {
      queries.setQueryData(['standard', standardId], next)
      void queries.invalidateQueries({ queryKey: ['places'] })
    },
  })

  if (standard.data === undefined) return <Loading error={standard.error} onRetry={() => void standard.refetch()} />

  const { angles, is_active: active } = standard.data
  const mayEdit = mayManage || !active
  const ready = angles.filter((angle) => angle.reference !== null).length

  return (
    <KeyboardAvoidingView style={styles.screen} behavior={Platform.OS === 'ios' ? 'padding' : undefined} keyboardVerticalOffset={90}>
      <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
        <Notice tone={active ? 'good' : 'plain'}>
          {active
            ? mayEdit
              ? 'The check is on. Photos you change here are used from the next photo on.'
              : 'The check is on. Only a manager can change these photos now.'
            : 'Add an angle for each part that matters, then photograph it when the apartment is spotless.'}
        </Notice>
        {angles.map((angle) => (
          <Card key={angle.id}>
            <Text style={styles.heading}>
              {angle.room}: {angle.name}
            </Text>
            {angle.guidance !== null && <Text style={styles.small}>Where to stand: {angle.guidance}</Text>}
            {angle.look_for !== null && <Text style={styles.small}>Look for: {angle.look_for}</Text>}
            <Photo picture={angle.reference} label={`${angle.room}: ${angle.name}, reference`} />
            {mayEdit && (
              <Button
                label={angle.reference === null ? 'Take the reference photo' : 'Take it again'}
                kind={angle.reference === null ? 'primary' : 'secondary'}
                onPress={() => navigation.navigate('Capture', { mode: 'reference', standardId, angleId: angle.id })}
              />
            )}
          </Card>
        ))}
        {mayEdit && <AddAngle standard={standard.data} startOpen={angles.length === 0} />}
        {!mayManage && !active && ready > 0 && <Notice tone="plain">When every photo is taken, a manager turns the check on.</Notice>}
        {activate.error !== null && <Notice>{activate.error.message}</Notice>}
        {mayManage && (active || ready > 0) && (
          <Button label={active ? 'Turn the check off' : 'Turn the check on'} kind={active ? 'secondary' : 'primary'} busy={activate.isPending} onPress={() => activate.mutate(!active)} />
        )}
      </ScrollView>
    </KeyboardAvoidingView>
  )
}

const BLANK = { room: '', name: '', guidance: '', look_for: '' }

function AddAngle({ standard, startOpen }: { standard: StandardData; startOpen: boolean }) {
  const { api } = useSigned()
  const queries = useQueryClient()
  const [open, setOpen] = useState(startOpen)
  const [draft, setDraft] = useState(BLANK)
  const set = (key: keyof typeof BLANK) => (value: string) => setDraft((now) => ({ ...now, [key]: value }))
  const orNull = (value: string) => (value.trim() === '' ? null : value.trim())

  const add = useMutation({
    mutationFn: (input: AngleInput) => api.addAngle(standard.id, input),
    onSuccess: async () => {
      setDraft(BLANK)
      setOpen(false)
      void queries.invalidateQueries({ queryKey: ['places'] })
      await queries.invalidateQueries({ queryKey: ['standard', standard.id] })
    },
  })

  if (!open) return <Button label="Add an angle" kind="secondary" onPress={() => setOpen(true)} />

  return (
    <Card>
      <Text style={styles.heading}>New angle</Text>
      <View style={[styles.row, { flexWrap: 'wrap' }]}>
        {ROOMS.map((room) => (
          <Pressable
            key={room}
            accessibilityRole="button"
            accessibilityState={{ selected: draft.room === room }}
            onPress={() => set('room')(room)}
            style={{ borderRadius: 999, borderWidth: 1, borderColor: colour.line, paddingHorizontal: 14, minHeight: 44, justifyContent: 'center', backgroundColor: draft.room === room ? colour.lime : colour.card }}
          >
            <Text style={styles.body}>{room}</Text>
          </Pressable>
        ))}
      </View>
      <Field label="Room" value={draft.room} onChangeText={set('room')} maxLength={80} />
      <Field label="Angle" value={draft.name} onChangeText={set('name')} maxLength={120} placeholder="From the door" />
      <Field label="Where to stand (optional)" value={draft.guidance} onChangeText={set('guidance')} maxLength={500} multiline />
      <Field label="What to look for (optional)" value={draft.look_for} onChangeText={set('look_for')} maxLength={500} multiline />
      {add.error !== null && <Notice>{add.error.message}</Notice>}
      <Button
        label="Add angle"
        busy={add.isPending}
        disabled={draft.room.trim() === '' || draft.name.trim() === ''}
        onPress={() => add.mutate({ room: draft.room.trim(), name: draft.name.trim(), guidance: orNull(draft.guidance), look_for: orNull(draft.look_for) })}
      />
    </Card>
  )
}
