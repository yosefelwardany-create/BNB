import { useQuery } from '@tanstack/react-query'
import { useEffect, useLayoutEffect, useState } from 'react'
import { Alert, FlatList, Platform, Pressable, RefreshControl, Text, TextInput, View } from 'react-native'
import { placeOf, useTappedAlert } from '../lib/alerts'
import type { Place } from '../lib/api'
import { useSigned } from '../lib/session'
import { AlertsCard } from '../ui/AlertsCard'
import { Chip, Loading, styles } from '../ui/parts'
import { colour, type Tone } from '../ui/theme'
import type { ScreenProps } from './routes'

export const placeName = (place: Pick<Place, 'name' | 'unit_name'>) => (place.unit_name === null ? place.name : `${place.name}, ${place.unit_name}`)

export function placeStatus(place: Place): { label: string; tone: Tone } {
  const now = place.clean?.checks?.cleaning
  if (place.standard === null || place.standard.ready_angles === 0) return { label: 'No reference photos yet', tone: 'plain' }
  if (now?.status === 'needs_fix') return { label: now.status_label, tone: 'bad' }
  if (now !== undefined && (now.status === 'in_progress' || now.status === 'needs_review')) return { label: now.status_label, tone: 'wait' }
  if (place.clean !== null) return { label: 'Clean to check', tone: 'wait' }

  return place.last_cleaning === null ? { label: 'Never checked', tone: 'plain' } : { label: `Last clean: ${place.last_cleaning.status_label.toLowerCase()}`, tone: place.last_cleaning.status === 'needs_fix' ? 'bad' : 'good' }
}

export function usePlaces() {
  const { api } = useSigned()

  return useQuery({ queryKey: ['places'], queryFn: api.places })
}

export function Places({ navigation }: ScreenProps<'Places'>) {
  const { session, signOut } = useSigned()
  const places = usePlaces()
  const [search, setSearch] = useState('')
  const alert = useTappedAlert()

  // Tapping an alert opens its apartment; this screen is always underneath.
  useEffect(() => {
    if (alert === null || places.data === undefined) return
    const place = placeOf(alert.data, places.data.data)
    alert.done()
    if (place !== undefined) navigation.navigate('Place', { placeKey: place.key })
  }, [alert, places.data, navigation])

  useLayoutEffect(() => {
    const leave = () => {
      if (Platform.OS === 'web') signOut()
      else
        Alert.alert('Sign out?', `${session.name}, ${session.organization.name}`, [
          { text: 'Cancel', style: 'cancel' },
          { text: 'Sign out', style: 'destructive', onPress: signOut },
        ])
    }
    navigation.setOptions({
      headerRight: () => (
        <Pressable accessibilityRole="button" onPress={leave} hitSlop={12}>
          <Text style={{ color: colour.lime, fontSize: 16 }}>Sign out</Text>
        </Pressable>
      ),
    })
  }, [navigation, session, signOut])

  if (places.data === undefined) return <Loading error={places.error} onRetry={() => void places.refetch()} />

  const wanted = search.trim().toLowerCase()
  const rows = places.data.data.filter((place) => placeName(place).toLowerCase().includes(wanted))

  return (
    <FlatList
      style={styles.screen}
      contentContainerStyle={styles.content}
      data={rows}
      keyExtractor={(place) => place.key}
      keyboardShouldPersistTaps="handled"
      refreshControl={<RefreshControl refreshing={places.isRefetching} onRefresh={() => void places.refetch()} />}
      ListHeaderComponent={
        <View style={{ gap: 12 }}>
          <AlertsCard />
          <TextInput accessibilityLabel="Search apartments" placeholder="Search apartments" placeholderTextColor={colour.muted} value={search} onChangeText={setSearch} style={styles.input} />
        </View>
      }
      ListEmptyComponent={<Text style={styles.body}>{wanted === '' ? 'No apartments yet. Ask your manager which ones are yours.' : 'No apartment matches that.'}</Text>}
      renderItem={({ item }) => {
        const status = placeStatus(item)

        return (
          <Pressable
            accessibilityRole="button"
            accessibilityLabel={`${placeName(item)}. ${status.label}`}
            onPress={() => navigation.navigate('Place', { placeKey: item.key })}
            style={({ pressed }) => [styles.card, pressed && styles.pressed]}
          >
            <Text style={styles.heading}>{placeName(item)}</Text>
            <View style={[styles.row, { flexWrap: 'wrap' }]}>
              <Chip label={status.label} tone={status.tone} />
              {item.open_damage > 0 && <Chip label={`${item.open_damage} open damage`} tone="bad" />}
            </View>
            {item.clean?.assignee != null && <Text style={styles.small}>Cleaner: {item.clean.assignee}</Text>}
          </Pressable>
        )
      }}
    />
  )
}
