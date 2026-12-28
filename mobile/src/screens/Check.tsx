import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect, useLayoutEffect } from 'react'
import { ScrollView, Share, Text, View } from 'react-native'
import type { CheckAngle, CheckKind, Shot } from '../lib/api'
import { fixNotes, isOpen, isWaiting, needsFix, nextStep } from '../lib/checks'
import { useSigned } from '../lib/session'
import { Button, Card, Chip, Loading, Notice, Photo, styles } from '../ui/parts'
import type { Tone } from '../ui/theme'
import type { ScreenProps } from './routes'

const NOT_TAKEN: { label: string; tone: Tone } = { label: 'Not taken yet', tone: 'plain' }

export function shotStatus(shot: Shot | null, kind: CheckKind): { label: string; tone: Tone } {
  switch (shot?.status) {
    case 'checking':
      return { label: 'Checking…', tone: 'wait' }
    case 'pass':
      return { label: kind === 'checkout' ? 'Recorded' : 'Passed', tone: 'good' }
    case 'fail':
      return { label: 'Fix this', tone: 'bad' }
    case 'retake':
      return { label: 'Take it again', tone: 'wait' }
    case 'unchecked':
      return { label: 'A manager will look', tone: 'wait' }
    default:
      return NOT_TAKEN
  }
}

/** One check: what to photograph, what to fix, and whether it passed. */
export function Check({ navigation, route }: ScreenProps<'Check'>) {
  const { api } = useSigned()
  const { checkId } = route.params
  const queries = useQueryClient()
  const query = useQuery({
    queryKey: ['check', checkId],
    queryFn: () => api.check(checkId),
    refetchInterval: ({ state }) => (state.data === undefined || !isOpen(state.data) ? false : isWaiting(state.data) ? 2_500 : 15_000),
  })
  const check = query.data
  const status = check?.status

  useLayoutEffect(() => {
    if (check !== undefined) navigation.setOptions({ title: check.unit === null ? check.property.name : `${check.property.name}, ${check.unit.name}` })
  }, [navigation, check])

  // The list behind this screen says the same thing this one does.
  useEffect(() => {
    if (status !== undefined) void queries.invalidateQueries({ queryKey: ['places'] })
  }, [queries, status])

  if (check === undefined) return <Loading error={query.error} onRetry={() => void query.refetch()} />

  const step = nextStep(check)
  const first = step.queue[0]
  const shoot = (angleId: string, queue: string[]) => navigation.navigate('Capture', { mode: 'check', checkId, angleId, queue })

  return (
    <ScrollView style={styles.screen} contentContainerStyle={styles.content}>
      {query.error !== null && <Notice>{query.error.message}</Notice>}
      <Notice tone={step.tone}>
        <Text style={styles.heading}>{step.title}</Text>
        {'\n'}
        {step.body}
      </Notice>
      {check.angles.some(needsFix) && check.kind === 'cleaning' && (
        <Button label="Send the notes to the cleaner" kind="secondary" onPress={() => void Share.share({ message: fixNotes(check) }).catch(() => undefined)} />
      )}
      {first !== undefined && step.action !== null && <Button label={step.action} onPress={() => shoot(first, step.queue)} />}
      {check.angles.map((angle) => (
        <AngleCard key={angle.id} angle={angle} kind={check.kind} open={isOpen(check)} onShoot={() => shoot(angle.id, [angle.id])} onChanged={() => void query.refetch()} />
      ))}
    </ScrollView>
  )
}

function AngleCard({ angle, kind, open, onShoot, onChanged }: { angle: CheckAngle; kind: CheckKind; open: boolean; onShoot: () => void; onChanged: () => void }) {
  const { api } = useSigned()
  const { shot } = angle
  const status = shotStatus(shot, kind)
  const recheck = useMutation({ mutationFn: api.recheck, onSuccess: onChanged })
  const taken = shot?.photo != null
  const label = `${angle.room}: ${angle.name}`

  return (
    <Card>
      <View style={[styles.between, { flexWrap: 'wrap' }]}>
        <Text style={styles.heading}>{label}</Text>
        <Chip label={status.label} tone={status.tone} />
      </View>
      <View style={styles.row}>
        <View style={{ flex: 1, gap: 4 }}>
          <Photo picture={shot?.compared_with ?? angle.reference} label={`${label}, before`} />
          <Text style={styles.small}>Should look like</Text>
        </View>
        <View style={{ flex: 1, gap: 4 }}>
          <Photo picture={shot?.photo ?? null} label={`${label}, now`} />
          <Text style={styles.small}>Now</Text>
        </View>
      </View>
      {shot?.reason != null && <Text style={styles.body}>{shot.reason}</Text>}
      {(shot?.findings ?? [])
        .filter((finding) => finding.status === 'open')
        .map((finding) => (
          <View key={finding.id} style={{ gap: 2 }}>
            <Text style={[styles.body, { fontWeight: '600' }]}>
              {finding.kind === 'damage' ? 'Possible damage: ' : ''}
              {finding.note}
              {finding.location === null ? '' : ` (${finding.location})`}
            </Text>
            {finding.kind === 'damage' ? (
              <Text style={styles.small}>Reported to operations.</Text>
            ) : (
              finding.fix !== null && <Text style={styles.body}>To do: {finding.fix}</Text>
            )}
          </View>
        ))}
      {recheck.error !== null && <Notice>{recheck.error.message}</Notice>}
      {open && shot?.can_recheck === true && <Button label="Check this photo again" kind="secondary" busy={recheck.isPending} onPress={() => recheck.mutate(shot.id)} />}
      {open && shot?.status !== 'checking' && <Button label={taken ? 'Take it again' : 'Take this photo'} kind="secondary" onPress={onShoot} />}
    </Card>
  )
}
