import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useLayoutEffect } from 'react'
import { ScrollView, Text } from 'react-native'
import type { CheckKind } from '../lib/api'
import { useSigned } from '../lib/session'
import { Button, Card, Loading, Notice, styles } from '../ui/parts'
import { placeName, usePlaces } from './Places'
import type { ScreenProps } from './routes'

/** One apartment: what can be done there now. */
export function Place({ navigation, route }: ScreenProps<'Place'>) {
  const { api } = useSigned()
  const queries = useQueryClient()
  const places = usePlaces()
  const place = places.data?.data.find((each) => each.key === route.params.placeKey)

  useLayoutEffect(() => {
    if (place !== undefined) navigation.setOptions({ title: placeName(place) })
  }, [navigation, place])

  const start = useMutation({
    mutationFn: (kind: CheckKind) => {
      if (place === undefined) throw new Error('No apartment')

      return api.startCheck(kind, place)
    },
    onSuccess: (check) => {
      queries.setQueryData(['check', check.id], check)
      void queries.invalidateQueries({ queryKey: ['places'] })
      navigation.navigate('Check', { checkId: check.id })
    },
  })
  const setUp = useMutation({
    mutationFn: async () => {
      if (place === undefined) throw new Error('No apartment')

      return place.standard?.id ?? (await api.openStandard(place)).id
    },
    onSuccess: (standardId) => navigation.navigate('Standard', { standardId }),
  })

  if (place === undefined) return <Loading error={places.error ?? (places.isSuccess ? new Error('This apartment is no longer on your list.') : null)} onRetry={() => void places.refetch()} />

  const ready = (place.standard?.ready_angles ?? 0) > 0
  const clean = place.clean
  const running = clean?.checks?.cleaning != null
  const recorded = clean?.checks?.checkout
  const error = start.error ?? setUp.error

  return (
    <ScrollView style={styles.screen} contentContainerStyle={styles.content}>
      {error !== null && <Notice>{error.message}</Notice>}
      {!ready && (
        <Notice tone="wait">Take the reference photos first, when the apartment looks exactly as it should. Every later check is compared with them.</Notice>
      )}
      {ready && (
        <Card>
          <Text style={styles.heading}>After cleaning</Text>
          <Text style={styles.body}>
            {clean === null
              ? 'No clean is waiting here. You can still check the apartment.'
              : `${clean.reference} · ${clean.assignee ?? 'nobody assigned'} · ${clean.checks?.cleaning?.status_label ?? clean.status_label}`}
          </Text>
          <Button
            label={running ? 'Open the check' : clean === null ? 'Check the apartment' : 'Check this clean'}
            busy={start.isPending && start.variables === 'cleaning'}
            disabled={start.isPending}
            onPress={() => start.mutate('cleaning')}
          />
        </Card>
      )}
      {ready && (
        <Card>
          <Text style={styles.heading}>After checkout</Text>
          <Text style={styles.body}>Photograph how the guest left it, before anybody cleans. New damage is reported to operations.</Text>
          <Button
            label={recorded == null ? 'Record how it was left' : `Open: ${recorded.status_label}`}
            kind="secondary"
            busy={start.isPending && start.variables === 'checkout'}
            disabled={start.isPending}
            onPress={() => start.mutate('checkout')}
          />
        </Card>
      )}
      <Card>
        <Text style={styles.heading}>Reference photos</Text>
        <Text style={styles.body}>
          {place.standard === null
            ? 'Not set up yet.'
            : `${place.standard.ready_angles} of ${place.standard.angles} taken. The check is ${place.standard.is_active ? 'on: a clean closes only once it passes' : 'off'}.`}
        </Text>
        <Button label={ready ? 'See the standard' : 'Set up this apartment'} kind={ready ? 'secondary' : 'primary'} busy={setUp.isPending} onPress={() => setUp.mutate()} />
      </Card>
    </ScrollView>
  )
}
