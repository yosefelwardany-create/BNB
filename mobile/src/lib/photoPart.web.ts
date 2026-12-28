/** A browser (used only to test the screens) has the photo as a blob. */
export async function photoPart(form: FormData, uri: string): Promise<void> {
  form.append('photo', await (await fetch(uri)).blob(), 'photo.jpg')
}
