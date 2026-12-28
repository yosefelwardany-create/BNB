import { DefaultTheme, NavigationContainer } from '@react-navigation/native'
import { createNativeStackNavigator } from '@react-navigation/native-stack'
import { focusManager, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { StatusBar } from 'expo-status-bar'
import { useEffect } from 'react'
import { AppState, Platform } from 'react-native'
import { SafeAreaProvider } from 'react-native-safe-area-context'
import { ApiError } from './src/lib/api'
import { SessionProvider, useSession } from './src/lib/session'
import { Capture } from './src/screens/Capture'
import { Check } from './src/screens/Check'
import { Place } from './src/screens/Place'
import { Places } from './src/screens/Places'
import type { Routes } from './src/screens/routes'
import { SignIn } from './src/screens/SignIn'
import { Standard } from './src/screens/Standard'
import { Loading } from './src/ui/parts'
import { colour } from './src/ui/theme'

const queries = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 5_000,
      // Only a lost connection or a server fault is worth asking again.
      retry: (failures, error) => failures < 2 && !(error instanceof ApiError && error.status >= 400 && error.status < 500),
    },
  },
})
const Stack = createNativeStackNavigator<Routes>()
const THEME = { ...DefaultTheme, colors: { ...DefaultTheme.colors, background: colour.paper, primary: colour.forest } }

function Screens() {
  const { signed } = useSession()

  if (signed === undefined) return <Loading error={null} onRetry={() => undefined} />
  if (signed === null) return <SignIn />

  return (
    <Stack.Navigator
      screenOptions={{
        headerStyle: { backgroundColor: colour.forest },
        headerTintColor: colour.lime,
        headerTitleStyle: { color: colour.onForest },
        headerBackButtonDisplayMode: 'minimal',
      }}
    >
      <Stack.Screen name="Places" component={Places} options={{ title: 'Apartments' }} />
      <Stack.Screen name="Place" component={Place} options={{ title: '' }} />
      <Stack.Screen name="Standard" component={Standard} options={{ title: 'Reference photos' }} />
      <Stack.Screen name="Check" component={Check} options={{ title: '' }} />
      <Stack.Screen name="Capture" component={Capture} options={{ headerShown: false, gestureEnabled: false }} />
    </Stack.Navigator>
  )
}

export default function App() {
  useEffect(() => {
    if (Platform.OS === 'web') return
    const watch = AppState.addEventListener('change', (state) => focusManager.setFocused(state === 'active'))

    return () => watch.remove()
  }, [])

  return (
    <SafeAreaProvider>
      <QueryClientProvider client={queries}>
        <SessionProvider>
          <NavigationContainer theme={THEME}>
            <StatusBar style="light" />
            <Screens />
          </NavigationContainer>
        </SessionProvider>
      </QueryClientProvider>
    </SafeAreaProvider>
  )
}
