import { useId, useState, type ReactNode } from 'react'
import { Copy, RefreshCw, Unplug } from 'lucide-react'
import { ApiError } from '@/api/client'
import type { WhatsAppConnection } from '@/api/types'
import {
  useCheckWhatsAppConnection,
  useDisconnectWhatsApp,
  useSaveWhatsAppConnection,
  type WhatsAppConnectionForm,
} from '@/api/whatsapp'
import { Chip } from '@/components/Chip'
import { ConfirmAction } from '@/components/cleaners/ConfirmAction'
import { copyText } from '@/lib/clipboard'
import { formatMoment } from '@/lib/datetime'
import { usePropertyOptions } from '@/lib/options'
import { toast } from '@/lib/toast'

const STATUS: Record<WhatsAppConnection['status'], { label: string; colour: string }> = {
  connected: { label: 'Connected', colour: 'emerald' },
  error: { label: 'Needs attention', colour: 'rose' },
  not_connected: { label: 'Not connected', colour: 'slate' },
}

const FIELDS = [
  'phone_number_id',
  'business_account_id',
  'access_token',
  'app_secret',
  'verify_token',
  'default_property_id',
] as const

type Field = (typeof FIELDS)[number]

const PROPERTY_HINT = 'Optional. Used when the sender matches no booking.'

/** The hint and the error, read out with the field they are about. */
function describedBy(id: string, hint: string | undefined, error: string | undefined): string | undefined {
  const parts = [hint !== undefined && hint !== '' ? `${id}-hint` : null, error !== undefined ? `${id}-error` : null]
  const ids = parts.filter((part) => part !== null)

  return ids.length > 0 ? ids.join(' ') : undefined
}

function blankForm(connection: WhatsAppConnection): WhatsAppConnectionForm {
  return {
    phone_number_id: connection.phone_number_id ?? '',
    business_account_id: connection.business_account_id ?? '',
    access_token: '',
    app_secret: '',
    verify_token: '',
    default_property_id: connection.default_property_id ?? '',
  }
}

/**
 * The WhatsApp connection: whether it works, the callback URL for Meta, the
 * credentials (for whoever manages channels) and the steps on Meta's side.
 *
 * Secrets are write-only. The server only says whether each is saved, so a
 * saved one shows as "Saved" with an empty box; typing replaces it, leaving
 * it blank keeps it. Nothing typed is kept on screen after a save.
 */
export function WhatsAppConnectionPanel({ connection }: { connection: WhatsAppConnection }) {
  const manage = connection.can_manage

  return (
    <div className="wa-connection__grid">
      <div className="stack">
        <StatusCard connection={connection} />
        {manage ? (
          <CredentialsForm connection={connection} />
        ) : (
          <p className="notice notice--info">Only people who manage channels can change this connection.</p>
        )}
      </div>
      <div className="stack">
        <WebhookCard connection={connection} />
        {manage && <SetupSteps />}
      </div>
    </div>
  )
}

function StatusCard({ connection }: { connection: WhatsAppConnection }) {
  const check = useCheckWhatsAppConnection()
  const disconnect = useDisconnectWhatsApp()
  const [confirming, setConfirming] = useState(false)
  const status = STATUS[connection.status] ?? STATUS.not_connected
  const saved = connection.status !== 'not_connected'

  return (
    <section className="card card__body wa-card" aria-labelledby="wa-status-title">
      <div className="row row--between wrap">
        <h2 id="wa-status-title">Status</h2>
        <Chip label={status.label} colour={status.colour} />
      </div>

      <dl className="wa-facts">
        <Fact label="Number">{connection.display_phone_number ?? 'None yet'}</Fact>
        <Fact label="Business name">{connection.verified_name ?? 'None yet'}</Fact>
        {connection.quality_rating !== null && <Fact label="Quality">{connection.quality_rating}</Fact>}
        <Fact label="Last check">
          {connection.last_checked_at !== null ? formatMoment(connection.last_checked_at) : 'Not checked yet'}
        </Fact>
      </dl>

      {connection.last_error !== null && connection.last_error !== '' && (
        <div className="notice notice--error wa-card__notice" role="alert">
          {connection.last_error}
        </div>
      )}

      {check.error !== null && (
        <div className="notice notice--error wa-card__notice" role="alert">
          {check.error instanceof ApiError ? check.error.message : 'The check did not go through. Try again.'}
        </div>
      )}

      {connection.can_manage && saved && (
        <div className="row wrap wa-card__actions">
          <button
            type="button"
            className="btn btn--sm"
            disabled={check.isPending}
            onClick={() =>
              check.mutate(undefined, {
                onSuccess: (answer) =>
                  toast(answer.data.status === 'connected' ? 'Checked: WhatsApp is connected.' : 'Checked: there is a problem.', {
                    tone: answer.data.status === 'connected' ? 'success' : 'error',
                  }),
              })
            }
          >
            <RefreshCw size={14} aria-hidden /> {check.isPending ? 'Checking...' : 'Check again'}
          </button>
          <button type="button" className="btn btn--sm btn--danger" onClick={() => setConfirming(true)}>
            <Unplug size={14} aria-hidden /> Disconnect
          </button>
        </div>
      )}

      {confirming && (
        <ConfirmAction
          title="Disconnect WhatsApp?"
          confirmLabel="Disconnect"
          danger
          busy={disconnect.isPending}
          error={disconnect.error}
          onConfirm={() =>
            disconnect.mutate(undefined, {
              onSuccess: () => {
                setConfirming(false)
                toast('WhatsApp disconnected.')
              },
            })
          }
          onClose={() => setConfirming(false)}
        >
          <p>
            Habitat stops sending and receiving WhatsApp messages and forgets the saved credentials. The conversations and
            their messages stay.
          </p>
        </ConfirmAction>
      )}
    </section>
  )
}

function WebhookCard({ connection }: { connection: WhatsAppConnection }) {
  const [copied, setCopied] = useState(false)
  const url = connection.webhook_url

  return (
    <section className="card card__body wa-card" aria-labelledby="wa-webhook-title">
      <h2 id="wa-webhook-title">Webhook</h2>

      {url === null || url === '' ? (
        <p className="small muted">The callback URL shows here once the connection is saved.</p>
      ) : (
        <>
          <div className="field wa-webhook">
            <span className="field__label" id="wa-webhook-label">
              Callback URL
            </span>
            <div className="wa-webhook__row">
              <code className="wa-webhook__url" aria-labelledby="wa-webhook-label">
                {url}
              </code>
              <button
                type="button"
                className="btn btn--sm"
                onClick={() => {
                  // Read inside the click: Safari only lets a page copy during the gesture.
                  void copyText(url).then((done) => {
                    setCopied(done)
                    if (!done) toast('Copying is blocked here. Select the address and copy it.', { tone: 'error' })
                  })
                }}
              >
                <Copy size={14} aria-hidden /> {copied ? 'Copied' : 'Copy'}
              </button>
            </div>
            <span className="field__hint">
              Paste it in Meta under WhatsApp &gt; Configuration, with your verify token.
            </span>
          </div>

          <dl className="wa-facts">
            <Fact label="Verified by Meta">
              {connection.webhook_verified_at !== null ? formatMoment(connection.webhook_verified_at) : 'Not yet'}
            </Fact>
            <Fact label="Last webhook">
              {connection.last_webhook_at !== null ? formatMoment(connection.last_webhook_at) : 'None received yet'}
            </Fact>
          </dl>
        </>
      )}
    </section>
  )
}

function CredentialsForm({ connection }: { connection: WhatsAppConnection }) {
  const uid = useId()
  const save = useSaveWhatsAppConnection()
  const { options: properties } = usePropertyOptions()
  const [form, setForm] = useState<WhatsAppConnectionForm>(() => blankForm(connection))

  const apiError = save.error instanceof ApiError ? save.error : null
  const fieldError = (field: Field) => apiError?.fieldError(field)
  // The server's sentence, unless it already sits beside the field it is about.
  const general = save.error !== null && !FIELDS.some((field) => fieldError(field) !== undefined)

  const set = (field: Field, value: string) => setForm((current) => ({ ...current, [field]: value }))
  const id = (field: Field) => `${uid}-${field}`

  function text(field: 'phone_number_id' | 'business_account_id', label: string, hint: string) {
    return (
      <FormField id={id(field)} label={label} hint={hint} error={fieldError(field)}>
        <input
          id={id(field)}
          type="text"
          inputMode="numeric"
          autoComplete="off"
          spellCheck={false}
          value={form[field]}
          aria-invalid={fieldError(field) !== undefined ? true : undefined}
          aria-describedby={describedBy(id(field), hint, fieldError(field))}
          onChange={(event) => set(field, event.target.value)}
        />
      </FormField>
    )
  }

  function secret(field: 'access_token' | 'app_secret' | 'verify_token', label: string, hint?: string) {
    const saved = connection.secrets[field]
    const fullHint = [hint, saved ? 'Saved. Leave blank to keep it.' : null].filter((part) => part != null).join(' ')

    return (
      <FormField id={id(field)} label={label} hint={fullHint} error={fieldError(field)}>
        <input
          id={id(field)}
          type="password"
          // Not a sign-in: the browser should neither fill it nor offer to keep it.
          autoComplete="new-password"
          spellCheck={false}
          value={form[field]}
          placeholder={saved ? 'Saved' : undefined}
          aria-invalid={fieldError(field) !== undefined ? true : undefined}
          aria-describedby={describedBy(id(field), fullHint, fieldError(field))}
          onChange={(event) => set(field, event.target.value)}
        />
      </FormField>
    )
  }

  return (
    <section className="card card__body wa-card" aria-labelledby="wa-credentials-title">
      <h2 id="wa-credentials-title">Credentials</h2>
      <p className="small muted">From your Meta app. Habitat checks them with Meta before saving anything.</p>

      <form
        className="wa-form"
        autoComplete="off"
        onSubmit={(event) => {
          event.preventDefault()
          save.mutate(form, {
            onSuccess: (answer) => {
              // Never left on screen once saved.
              setForm(blankForm(answer.data))
              toast(answer.data.status === 'connected' ? 'WhatsApp connected.' : 'Saved.')
            },
          })
        }}
      >
        {general && (
          <div className="notice notice--error" role="alert">
            {apiError !== null ? apiError.message : 'That did not save. Try again.'}
          </div>
        )}

        {text('phone_number_id', 'Phone number ID', 'In your Meta app under WhatsApp > API Setup. Not the phone number itself.')}
        {text('business_account_id', 'WhatsApp Business Account ID', 'Shown beside the phone number ID.')}
        {secret('access_token', 'Access token', 'A permanent System User token.')}
        {secret('app_secret', 'App secret', 'App settings > Basic in your Meta app.')}
        {secret('verify_token', 'Verify token', 'Any phrase you choose. Type the same phrase in Meta when you add the webhook.')}

        <FormField
          id={id('default_property_id')}
          label="Default property"
          hint={PROPERTY_HINT}
          error={fieldError('default_property_id')}
        >
          <select
            id={id('default_property_id')}
            value={form.default_property_id}
            aria-describedby={describedBy(id('default_property_id'), PROPERTY_HINT, fieldError('default_property_id'))}
            onChange={(event) => set('default_property_id', event.target.value)}
          >
            <option value="">None</option>
            {properties.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
        </FormField>

        <div className="row">
          <button type="submit" className="btn btn--primary" disabled={save.isPending}>
            {save.isPending ? 'Checking with Meta...' : 'Save and check'}
          </button>
        </div>
      </form>
    </section>
  )
}

function SetupSteps() {
  return (
    <section className="card card__body wa-card" aria-labelledby="wa-steps-title">
      <h2 id="wa-steps-title">Setting it up in Meta</h2>
      <ol className="wa-steps">
        <li>Create a Meta app with the WhatsApp product.</li>
        <li>Add and verify your business phone number.</li>
        <li>
          Create a permanent System User access token with the <code>whatsapp_business_messaging</code> and{' '}
          <code>whatsapp_business_management</code> permissions.
        </li>
        <li>Copy the App secret from App settings &gt; Basic.</li>
        <li>
          Save the connection here, then paste the Callback URL and your verify token under WhatsApp &gt; Configuration,
          and subscribe to the messages field.
        </li>
        <li>Get your message templates approved in WhatsApp Manager.</li>
      </ol>
    </section>
  )
}

function FormField({
  id,
  label,
  hint,
  error,
  children,
}: {
  id: string
  label: string
  hint?: string
  error?: string
  children: ReactNode
}) {
  return (
    <div className="field">
      <label className="field__label" htmlFor={id}>
        {label}
      </label>
      {children}
      {hint !== undefined && hint !== '' && (
        <span className="field__hint" id={`${id}-hint`}>
          {hint}
        </span>
      )}
      {error !== undefined && (
        <span className="field__error" id={`${id}-error`}>
          {error}
        </span>
      )}
    </div>
  )
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <>
      <dt>{label}</dt>
      <dd>{children}</dd>
    </>
  )
}
