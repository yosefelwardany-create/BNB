import type { ExpoConfig } from 'expo/config'

/**
 * Habitat Supervisor. The bundle identifiers are permanent once an app is in a
 * store: set your own before the first release (see README.md).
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
    bundleIdentifier: process.env.APP_IDENTIFIER ?? 'com.habitat.supervisor',
    supportsTablet: false,
    config: { usesNonExemptEncryption: false },
  },
  android: {
    package: process.env.APP_IDENTIFIER ?? 'com.habitat.supervisor',
    allowBackup: false,
    adaptiveIcon: {
      backgroundColor: '#1e271b',
      foregroundImage: './assets/android-icon-foreground.png',
      monochromeImage: './assets/android-icon-monochrome.png',
    },
    // The camera is the only thing it asks for: no gallery, no microphone.
    blockedPermissions: [
      'android.permission.RECORD_AUDIO',
      'android.permission.READ_EXTERNAL_STORAGE',
      'android.permission.WRITE_EXTERNAL_STORAGE',
      'android.permission.READ_MEDIA_IMAGES',
      'android.permission.SYSTEM_ALERT_WINDOW',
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
    ['expo-secure-store', { faceIDPermission: false }],
    ['expo-splash-screen', { image: './assets/splash-icon.png', imageWidth: 160, backgroundColor: '#1e271b' }],
  ],
  extra: { apiUrl: process.env.EXPO_PUBLIC_API_URL ?? '' },
}

export default config
