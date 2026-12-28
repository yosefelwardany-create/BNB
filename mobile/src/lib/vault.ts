import * as SecureStore from 'expo-secure-store'

/** The sign-in, in the phone's keychain and never in a backup. */
const KEY = 'habitat.session'
const OPTIONS = { keychainAccessible: SecureStore.WHEN_UNLOCKED_THIS_DEVICE_ONLY }

export const vault = {
  read: () => SecureStore.getItemAsync(KEY, OPTIONS),
  write: (value: string) => SecureStore.setItemAsync(KEY, value, OPTIONS),
  clear: () => SecureStore.deleteItemAsync(KEY, OPTIONS),
}
