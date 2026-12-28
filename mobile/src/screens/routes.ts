import type { NativeStackScreenProps } from '@react-navigation/native-stack'

export type Routes = {
  Places: undefined
  Place: { placeKey: string }
  Standard: { standardId: string }
  Check: { checkId: string }
  /** The live camera: one photo for a check, then the next in the queue. */
  Capture:
    | { mode: 'check'; checkId: string; angleId: string; queue: string[] }
    | { mode: 'reference'; standardId: string; angleId: string }
}

export type ScreenProps<Name extends keyof Routes> = NativeStackScreenProps<Routes, Name>
