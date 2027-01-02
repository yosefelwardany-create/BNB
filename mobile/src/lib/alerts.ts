import * as Notifications from 'expo-notifications'
import { Platform } from 'react-native'
import type { Api, Place } from './api'

/**
 * Alerts on this phone: an apartment ready for its check, or a guest about to
 * arrive at one that has not passed. Habitat decides who gets which.
 */

/** Habitat sends to this Android channel (PhoneAlerts.php). */
const CHANNEL = 'checks'

/** `ask`: nobody has been asked yet. `blocked`: only the phone's settings can allow it. */
export type AlertState = 'on' | 'ask' | 'blocked'

/** Show them with the app open too: the supervisor may be busy in another apartment. */
Notifications.setNotificationHandler({
  handleNotification: async () => ({ shouldShowBanner: true, shouldShowList: true, shouldPlaySound: true, shouldSetBadge: false }),
})

/** Tell Habitat about this phone if it may show alerts; `ask` for that first. */
export async function connectAlerts(api: Api, ask: boolean): Promise<AlertState> {
  // Android asks for permission only once there is a channel.
  if (Platform.OS === 'android') await Notifications.setNotificationChannelAsync(CHANNEL, { name: 'Apartments to check', importance: Notifications.AndroidImportance.HIGH })

  let permission = await Notifications.getPermissionsAsync()
  if (!permission.granted && ask) permission = await Notifications.requestPermissionsAsync()
  if (!permission.granted) return permission.canAskAgain ? 'ask' : 'blocked'

  const { data } = await Notifications.getExpoPushTokenAsync()
  await api.addPhone(data)

  return 'on'
}

/** Signed out, perhaps with no connection to tell Habitat: this phone must stay quiet. */
export function disconnectAlerts() {
  try {
    Notifications.clearLastNotificationResponse()
  } catch {
    // Nothing was opened from an alert.
  }
  void Notifications.dismissAllNotificationsAsync().catch(() => undefined)
  void Notifications.unregisterForNotificationsAsync().catch(() => undefined)
}

/** The alert somebody tapped, until `done`. */
export function useTappedAlert(): { data: unknown; done: () => void } | null {
  const response = Notifications.useLastNotificationResponse()

  return response == null ? null : { data: response.notification.request.content.data, done: Notifications.clearLastNotificationResponse }
}

/** The apartment an alert is about, if this person has it. */
export function placeOf(data: unknown, places: Place[]): Place | undefined {
  const about = (data ?? {}) as { property_id?: unknown; unit_id?: unknown }
  const here = places.filter((place) => place.property_id === about.property_id)

  return here.find((place) => place.unit_id === (about.unit_id ?? null)) ?? (here.length === 1 ? here[0] : undefined)
}
