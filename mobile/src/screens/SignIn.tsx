import Constants from 'expo-constants'
import { useState } from 'react'
import { KeyboardAvoidingView, Platform, ScrollView, Text, View } from 'react-native'
import { SafeAreaView } from 'react-native-safe-area-context'
import { ApiError, createApi, serverAddress, type LoginAnswer, type Organization, type SignedIn } from '../lib/api'
import { useSession } from '../lib/session'
import { Button, Card, Field, Notice, styles } from '../ui/parts'
import { colour } from '../ui/theme'

const BUILT_FOR = (Constants.expoConfig?.extra?.apiUrl as string | undefined) ?? ''

/** Address, email and password, then a code or an account to choose if needed. */
export function SignIn() {
  const { signIn } = useSession()
  const [server, setServer] = useState(BUILT_FOR)
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [challenge, setChallenge] = useState<string | null>(null)
  const [choosing, setChoosing] = useState<SignedIn | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function attempt(work: () => Promise<void>) {
    setBusy(true)
    setError(null)
    try {
      await work()
    } catch (failure) {
      setError(failure instanceof ApiError ? failure.message : 'Signing in did not work. Try again.')
    } finally {
      setBusy(false)
    }
  }

  const enter = (answer: SignedIn, organization: Organization) =>
    signIn({ server: serverAddress(server) ?? '', token: answer.token, name: answer.user.name, organization })

  async function follow(answer: LoginAnswer) {
    if ('mfa_required' in answer) {
      setChallenge(answer.challenge)

      return
    }
    const [only, another] = answer.organizations
    if (only === undefined) throw new ApiError(403, 'This account does not belong to an active organization.')
    if (another === undefined) await enter(answer, only)
    else setChoosing(answer)
  }

  const submit = () =>
    attempt(async () => {
      const address = serverAddress(server)
      if (address === null) throw new ApiError(422, 'Enter the address you open Habitat at, such as app.example.com.')
      const api = createApi({ server: address })
      await follow(challenge === null ? await api.login(email.trim(), password) : await api.answerMfa(challenge, code.trim()))
    })

  return (
    <SafeAreaView style={{ flex: 1, backgroundColor: colour.forest }}>
      <KeyboardAvoidingView style={{ flex: 1 }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView contentContainerStyle={{ flexGrow: 1, justifyContent: 'center', padding: 20, gap: 20 }} keyboardShouldPersistTaps="handled">
          <View>
            <Text style={[styles.title, { color: colour.onForest, fontSize: 28 }]}>Habitat Supervisor</Text>
            <Text style={[styles.body, { color: colour.onForestMuted }]}>Check every clean with live photos.</Text>
          </View>
          <Card>
            {choosing !== null ? (
              <>
                <Text style={styles.heading}>Which account?</Text>
                {choosing.organizations.map((organization) => (
                  <Button key={organization.id} label={organization.name} kind="secondary" busy={busy} onPress={() => void attempt(() => enter(choosing, organization))} />
                ))}
              </>
            ) : challenge !== null ? (
              <>
                <Field label="Code from your authenticator app" value={code} onChangeText={setCode} keyboardType="number-pad" autoComplete="one-time-code" autoFocus />
                <Button label="Sign in" busy={busy} disabled={code.trim() === ''} onPress={() => void submit()} />
                <Button label="Start again" kind="secondary" onPress={() => { setChallenge(null); setCode(''); setError(null) }} />
              </>
            ) : (
              <>
                {BUILT_FOR === '' && (
                  <Field label="Habitat address" value={server} onChangeText={setServer} placeholder="app.example.com" autoCapitalize="none" autoCorrect={false} keyboardType="url" />
                )}
                <Field label="Email" value={email} onChangeText={setEmail} autoCapitalize="none" autoCorrect={false} autoComplete="email" keyboardType="email-address" />
                <Field label="Password" value={password} onChangeText={setPassword} secureTextEntry autoComplete="current-password" onSubmitEditing={() => void submit()} />
                <Button label="Sign in" busy={busy} disabled={server.trim() === '' || email.trim() === '' || password === ''} onPress={() => void submit()} />
              </>
            )}
            {error !== null && <Notice>{error}</Notice>}
          </Card>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  )
}
