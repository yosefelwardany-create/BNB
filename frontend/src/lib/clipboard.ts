/**
 * Copying text for a person to paste somewhere else.
 *
 * The Clipboard API where the browser offers it (a secure page, and a
 * click to answer). Where it does not — an older browser, a page served
 * over plain http, a refusal — a hidden text box is selected and copied the
 * old way, inside the same click. Says whether it worked, so the screen
 * never claims "Copied" when nothing was.
 *
 * Call it from the click itself, with text already at hand: Safari only
 * lets a page write to the clipboard during the gesture, not after a
 * request comes back.
 */
export async function copyText(text: string): Promise<boolean> {
  if (text === '') return false

  try {
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText !== undefined && window.isSecureContext !== false) {
      await navigator.clipboard.writeText(text)
      return true
    }
  } catch {
    // Refused or unavailable: try the old way below.
  }

  return copyWithSelection(text)
}

function copyWithSelection(text: string): boolean {
  if (typeof document === 'undefined' || typeof document.execCommand !== 'function') return false

  const box = document.createElement('textarea')
  box.value = text
  box.setAttribute('readonly', '')
  // Off-screen, not hidden: a hidden box cannot be selected.
  box.style.position = 'fixed'
  box.style.top = '0'
  box.style.left = '-9999px'
  box.style.opacity = '0'

  const focused = document.activeElement instanceof HTMLElement ? document.activeElement : null
  document.body.appendChild(box)
  box.select()
  box.setSelectionRange(0, text.length)

  let copied = false
  try {
    copied = document.execCommand('copy')
  } catch {
    copied = false
  } finally {
    box.remove()
    focused?.focus()
  }

  return copied
}
