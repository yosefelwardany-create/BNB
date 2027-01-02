import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { fireEvent, render, screen, waitFor } from '@testing-library/react-native'
import { placeOf } from '../src/lib/alerts'
import type { Place } from '../src/lib/api'
import { AlertsCard } from '../src/ui/AlertsCard'

let mockPermission = { granted: false, canAskAgain: true }
const mockAsk = jest.fn()
jest.mock('expo-notifications', () => ({
  AndroidImportance: { HIGH: 6 },
  setNotificationHandler: () => undefined,
  setNotificationChannelAsync: async () => null,
  getPermissionsAsync: async () => mockPermission,
  requestPermissionsAsync: () => mockAsk(),
  getExpoPushTokenAsync: async () => ({ type: 'expo', data: 'ExponentPushToken[one]' }),
}))
const mockAddPhone = jest.fn()
const mockApi = { addPhone: mockAddPhone }
jest.mock('../src/lib/session', () => ({ useSigned: () => ({ api: mockApi }) }))

let queries: QueryClient
const show = () =>
  render(
    <QueryClientProvider client={queries}>
      <AlertsCard />
    </QueryClientProvider>,
  )

beforeEach(() => {
  queries = new QueryClient({ defaultOptions: { queries: { gcTime: Infinity } } })
  mockPermission = { granted: false, canAskAgain: true }
  mockAsk.mockReset()
  mockAddPhone.mockReset().mockResolvedValue({})
})
afterEach(() => queries.clear())

it('asks only when the supervisor turns alerts on, then adds the phone', async () => {
  mockAsk.mockResolvedValue({ granted: true, canAskAgain: true })
  await show()
  const button = await screen.findByText('Turn on alerts')
  expect(mockAsk).not.toHaveBeenCalled()

  await fireEvent.press(button)
  await waitFor(() => expect(mockAddPhone).toHaveBeenCalledWith('ExponentPushToken[one]'))
  await waitFor(() => expect(screen.queryByText('Turn on alerts')).toBeNull())
})

it('sends somebody who refused to the phone’s settings', async () => {
  mockPermission = { granted: false, canAskAgain: false }
  await show()
  expect(await screen.findByText('Open settings')).toBeTruthy()
  expect(mockAddPhone).not.toHaveBeenCalled()
})

it('says so when the phone could not be added', async () => {
  mockPermission = { granted: true, canAskAgain: true }
  mockAddPhone.mockRejectedValueOnce(new Error('offline'))
  await show()
  await fireEvent.press(await screen.findByText('Try again'))
  await waitFor(() => expect(screen.queryByText('Try again')).toBeNull())
  expect(mockAddPhone).toHaveBeenCalledTimes(2)
})

it('finds the apartment an alert is about', () => {
  const place = (property_id: string, unit_id: string | null) => ({ property_id, unit_id }) as Place
  const places = [place('loft', null), place('tower', 'a'), place('tower', 'b')]

  expect(placeOf({ property_id: 'tower', unit_id: 'b' }, places)).toBe(places[2])
  // A home with one unit is one apartment, whether or not the booking names it.
  expect(placeOf({ property_id: 'loft', unit_id: 'only' }, places)).toBe(places[0])
  expect(placeOf({ property_id: 'tower', unit_id: null }, places)).toBeUndefined()
  expect(placeOf({ property_id: 'gone', unit_id: null }, places)).toBeUndefined()
  expect(placeOf(undefined, places)).toBeUndefined()
})
