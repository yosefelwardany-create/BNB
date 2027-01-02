import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Linking, Text } from 'react-native'
import { connectAlerts } from '../lib/alerts'
import { useSigned } from '../lib/session'
import { Button, Card, Notice, styles } from './parts'

/** Offers alerts on this phone, and gets out of the way once they are on. */
export function AlertsCard() {
  const { api } = useSigned()
  const queries = useQueryClient()
  const alerts = useQuery({
    queryKey: ['alerts'],
    queryFn: () => connectAlerts(api, false),
    retry: false,
    // Asked again on coming back from the phone's settings, or once in a while.
    staleTime: (query) => (query.state.data === 'on' ? 3_600_000 : 0),
  })
  const turnOn = useMutation({
    mutationFn: () => connectAlerts(api, true),
    onSuccess: (state) => queries.setQueryData(['alerts'], state),
  })

  if (turnOn.isError || (alerts.isError && alerts.data === undefined)) {
    return (
      <Card>
        <Notice tone="wait">Alerts could not be turned on for this phone. Check your connection and try again. If it keeps happening, tell your manager.</Notice>
        <Button label="Try again" kind="secondary" busy={turnOn.isPending} onPress={() => turnOn.mutate()} />
      </Card>
    )
  }
  if (alerts.data === undefined || alerts.data === 'on') return null

  return (
    <Card>
      <Text style={styles.heading}>Get alerts on this phone</Text>
      <Text style={styles.body}>
        {alerts.data === 'ask'
          ? 'When an apartment is ready to check, or a guest is about to arrive and it has not passed.'
          : 'Alerts are off in this phone’s settings. Allow notifications for Habitat Supervisor there.'}
      </Text>
      {alerts.data === 'ask' ? (
        <Button label="Turn on alerts" busy={turnOn.isPending} onPress={() => turnOn.mutate()} />
      ) : (
        <Button label="Open settings" kind="secondary" onPress={() => void Linking.openSettings()} />
      )}
    </Card>
  )
}
