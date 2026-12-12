/**
 * A phone photo made small enough to upload on a weak signal.
 *
 * A modern phone's camera writes 3–12 MB per picture; the proof that a flat
 * is ready needs perhaps 400 KB. The longest edge is brought down to
 * `maxEdge` and the picture re-encoded as JPEG. Anything that cannot be
 * decoded here (an older browser, a format the browser cannot read) is sent
 * as it was: shrinking is a courtesy, never a reason to lose a photo.
 */
export async function downscalePhoto(file: File, maxEdge = 1600, quality = 0.82): Promise<File> {
  if (typeof createImageBitmap !== 'function' || typeof document === 'undefined') return file
  if (!file.type.startsWith('image/') || file.type === 'image/gif') return file

  try {
    const bitmap = await createImageBitmap(file)
    const scale = Math.min(1, maxEdge / Math.max(bitmap.width, bitmap.height))

    // Already small, and already a JPEG: nothing to gain.
    if (scale === 1 && file.type === 'image/jpeg') {
      bitmap.close()
      return file
    }

    const canvas = document.createElement('canvas')
    canvas.width = Math.round(bitmap.width * scale)
    canvas.height = Math.round(bitmap.height * scale)
    const context = canvas.getContext('2d')
    if (context === null) {
      bitmap.close()
      return file
    }

    context.drawImage(bitmap, 0, 0, canvas.width, canvas.height)
    bitmap.close()

    const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality))
    if (blob === null || blob.size >= file.size) return file

    const name = file.name.replace(/\.[^.]+$/, '') || 'photo'

    return new File([blob], `${name}.jpg`, { type: 'image/jpeg', lastModified: file.lastModified })
  } catch {
    return file
  }
}
