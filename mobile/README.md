# Habitat Supervisor

The iOS and Android app supervisors use on site: live photos of each apartment
from fixed angles, compared with its standard by Habitat. React Native, Expo
SDK 58.

It asks for the camera, and for alerts if the supervisor turns them on. There
is no gallery picker, on purpose; do not add one.

Alerts say that an apartment is ready for its check, or that a guest is about
to arrive at one that has not passed. Habitat sends them through Expo's push
service; tapping one opens the apartment. Signing out stops them.

The camera guides each photo to its reference. `src/lib/pose.ts` reads how the
phone is held; the shutter unlocks when tilt and level match, or after 12
seconds. The compass only says which way to turn: indoors it is too unreliable
to lock on. Distance is not measured, the reference photo laid over the picture
shows it. Neither sensor needs a permission prompt.

## Run it

```bash
npm ci
npx expo run:ios      # or run:android
```

Sign in with the address of your Habitat and an account that has the
Supervisor role (or a manager's). To build the address in and hide the field,
set `EXPO_PUBLIC_API_URL=https://app.example.com`.

A phone can reach a Habitat on your own network by IP (`192.168.1.20:8000`) in
a development build; release builds need https.

## Release it

You need an Apple Developer account, a Google Play Console account and a free
Expo account.

1. `npx eas-cli login`, then `npx eas-cli init`. Put the project id it prints
   in `EAS_PROJECT_ID` in `app.config.ts`.
2. Android, a build your team installs from a link:
   `npx eas-cli build --platform android --profile preview`
3. iPhone, to TestFlight:
   `npx eas-cli build --platform ios --profile production --auto-submit`
   Answer yes when it asks to set up push notifications.

Alerts on Android also need Firebase, once, before the Android build:

1. In the Firebase console, create a project and add an Android app with the
   package `com.habitatpms.supervisor`. Save its `google-services.json` in this
   folder.
2. In Firebase, Project settings > Service accounts, generate a private key.
   Upload it with `npx eas-cli credentials` (Android > Google Service Account >
   push notifications). That file is a secret: never commit it.

Alerts work on a real phone in an installed build, not in Expo Go.

The app's identifier is `com.habitatpms.supervisor`. It is permanent: a store
treats another one as another app. Builds sign in to the address in `eas.json`
(`EXPO_PUBLIC_API_URL`).

## Check it

```bash
npm run typecheck
npm test
npx expo export --platform ios --platform android
```

The `*.web.ts` files exist only so that the screens can be driven in a browser
with a simulated camera. The app is not offered on the web.
