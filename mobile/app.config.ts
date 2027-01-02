import { existsSync } from 'fs'
import type { ExpoConfig } from 'expo/config'

/** The Expo project's id, printed by `npx eas-cli init`. Not a secret. */
const EAS_PROJECT_ID = process.env.EAS_PROJECT_ID ?? ''

/**
 * Habitat Supervisor. The app identifier is permanent once the app is in a
 * store: do not change it. APP_IDENTIFIER is for a separate app (README.md).
 */
const config: ExpoConfig = {
  name: 'Habitat Supervisor',
  slug: 'habitat-supervisor',
  version: '1.0.0',
  // One way up: a reference photo and the photo compared with it must match.
  orientation: 'portrait',
  icon: './assets/icon.png',
  userInterfaceStyle: 'light',
  ios: {
    bundleIdentifier: process.env.APP_IDENTIFIER ?? 'com.habitatpms.supervisor',
    supportsTablet: false,
    config: { usesNonExemptEncryption: false },
  },
  android: {
    package: process.env.APP_IDENTIFIER ?? 'com.habitatpms.supervisor',
    allowBackup: false,
    // Firebase's file, which Android alerts need (README.md). Not a secret.
    ...(existsSync('./google-services.json') ? { googleServicesFile: './google-services.json' } : {}),
    adaptiveIcon: {
      backgroundColor: '#1e271b',
      foregroundImage: './assets/android-icon-foreground.png',
      monochromeImage: './assets/android-icon-monochrome.png',
    },
    // It asks for the camera and for alerts: no gallery, no microphone.
    blockedPermissions: [
      'android.permission.RECORD_AUDIO',
      'android.permission.READ_EXTERNAL_STORAGE',
      'android.permission.WRITE_EXTERNAL_STORAGE',
      'android.permission.READ_MEDIA_IMAGES',
      'android.permission.SYSTEM_ALERT_WINDOW',
      // Only step counting needs it; the camera guide does not.
      'android.permission.ACTIVITY_RECOGNITION',
    ],
  },
  plugins: [
    [
      'expo-camera',
      {
        cameraPermission: 'Habitat takes live photos of each apartment to check that it is clean.',
        microphonePermission: false,
        recordAudioAndroid: false,
        barcodeScannerEnabled: false,
      },
    ],
    // Apple wants the reason in the app even though the guide never asks for it.
    ['expo-sensors', { motionPermission: 'Habitat uses how the phone is held to line each photo up with its reference photo.' }],
    ['expo-notifications', { icon: './assets/android-icon-monochrome.png', color: '#1e271b', defaultChannel: 'checks' }],
    ['expo-secure-store', { faceIDPermission: false }],
    ['expo-splash-screen', { image: './assets/splash-icon.png', imageWidth: 160, backgroundColor: '#1e271b' }],
  ],
  extra: {
    apiUrl: process.env.EXPO_PUBLIC_API_URL ?? '',
    ...(EAS_PROJECT_ID === '' ? {} : { eas: { projectId: EAS_PROJECT_ID } }),
  },
}

export default config
