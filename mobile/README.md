# Habitat Supervisor

The iOS and Android app supervisors use on site: live photos of each apartment
from fixed angles, compared with its standard by Habitat. React Native, Expo
SDK 58.

It asks for the camera and nothing else. There is no gallery picker, on
purpose; do not add one.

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

1. Choose the app's permanent identifier and set `APP_IDENTIFIER`
   (for example `com.yourcompany.supervisor`) wherever the app is built.
2. `npx eas-cli init`, then add the project id it gives you to
   `app.config.ts` under `extra.eas.projectId`.
3. `npx eas-cli build --profile preview` for a build your team can install, or
   `--profile production` for the stores, then `npx eas-cli submit`.

## Check it

```bash
npm run typecheck
npm test
npx expo export --platform ios --platform android
```

The `*.web.ts` files exist only so that the screens can be driven in a browser
with a simulated camera. The app is not offered on the web.
