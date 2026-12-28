import { File } from 'expo-file-system'

/**
 * The photo as a form part. Expo's fetch sends a File; it does not accept
 * React Native's older `{ uri, name, type }` object.
 */
export async function photoPart(form: FormData, uri: string): Promise<void> {
  form.append('photo', new File(uri) as unknown as Blob, 'photo.jpg')
}
