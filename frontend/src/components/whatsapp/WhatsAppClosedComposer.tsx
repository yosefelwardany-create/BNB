/**
 * The composer's text box while a WhatsApp thread's 24-hour window is closed.
 *
 * WhatsApp refuses free text then, so the box is switched off, with whatever
 * was written kept in it for when the guest writes again. A template goes
 * from the notice above; an internal note from the switch below, which brings
 * the ordinary box back.
 */
export function WhatsAppClosedComposer({ draft }: { draft: string }) {
  return (
    <>
      <textarea
        rows={2}
        value={draft}
        readOnly
        disabled
        aria-label="Reply to the guest"
        placeholder="Free text is off until the guest writes again."
        className="wa-closed__text"
      />
      <div className="row row--between wrap mt-2">
        <span className="small faint">Send an approved template above, or write an internal note for your team.</span>
        <button type="submit" className="btn" disabled>
          Send
        </button>
      </div>
    </>
  )
}
