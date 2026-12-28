/** A browser, used only to test the screens, has no keychain. */
const KEY = 'habitat.session'

export const vault = {
  read: async () => sessionStorage.getItem(KEY),
  write: async (value: string) => sessionStorage.setItem(KEY, value),
  clear: async () => sessionStorage.removeItem(KEY),
}
