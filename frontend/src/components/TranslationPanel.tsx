import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api, ApiError } from '@/api/client'
import type { TranslationSettings } from '@/api/types'
import { QueryState } from '@/components/QueryState'
import { useAuth } from '@/lib/auth'

const OFF = 'off'

/**
 * Which language the inbox reads guests in.
 *
 * A guest message in any other language is translated into it, with the
 * original a click away, and a reply can be written in it and sent in the
 * guest's. It starts as the account's own language, so nothing changes until
 * somebody picks another; "Don't translate" shows every message as written.
 *
 * An account setting: anybody who reads the inbox sees it, those who change
 * the account change it. Where no model is configured it says so, and the
 * inbox shows "Translation unavailable" rather than anything made up.
 */
export function TranslationPanel() {
  const { can } = useAuth()
  const editable = can('organization.update')
  const queryClient = useQueryClient()

  const settings = useQuery({
    queryKey: ['translation-settings'],
    queryFn: () => api.get<{ data: TranslationSettings }>('translation'),
  })
  const current = settings.data?.data
  const [chosen, setChosen] = useState<string | null>(null)
  const value = chosen ?? current?.translate_into ?? ''

  const save = useMutation({
    mutationFn: (translateInto: string) =>
      api.patch<{ data: TranslationSettings; message: string }>('translation', { translate_into: translateInto }),
    onSuccess: (result) => {
      queryClient.setQueryData(['translation-settings'], { data: result.data })
      setChosen(null)
      // Threads say which language they read in; the open one asks again.
      void queryClient.invalidateQueries({ queryKey: ['conversation'] })
    },
  })

  const error = save.error instanceof ApiError ? save.error : null

  return (
    <section className="card mb-3 translation-settings">
      <header className="card__header">
        <h2>Translation</h2>
      </header>
      <QueryState isLoading={settings.isLoading} error={settings.error}>
        {current !== undefined && (
          <form
            className="card__body"
            onSubmit={(event) => {
              event.preventDefault()
              save.mutate(value)
            }}
          >
            {error !== null && (
              <div className="notice notice--error" role="alert">
                {error.message}
              </div>
            )}
            {save.data !== undefined && !save.isPending && chosen === null && (
              <div className="notice notice--info" role="status">
                {save.data.message}
              </div>
            )}
            {!current.available && (
              <div className="notice notice--warning" role="status">
                <strong>Translation unavailable.</strong> {current.reason}
              </div>
            )}

            <div className="field">
              <label className="field__label" htmlFor="translate-into">
                Translate guest messages into
              </label>
              <select
                id="translate-into"
                aria-describedby="translate-into-hint"
                value={value}
                disabled={!editable || save.isPending}
                onChange={(event) => setChosen(event.target.value)}
              >
                {current.languages.map((language) => (
                  <option key={language.code} value={language.code}>
                    {language.name}
                    {language.code === current.account_language ? ' (the account’s language)' : ''}
                  </option>
                ))}
                <option value={OFF}>Don’t translate</option>
              </select>
              <span className="field__hint" id="translate-into-hint">
                A guest message in any other language shows its translation, with the original one click away.
                When the guest writes in another language, the reply box offers to send your reply in theirs,
                after you have read it.
              </span>
            </div>

            {editable ? (
              <button type="submit" className="btn" disabled={save.isPending || chosen === null}>
                {save.isPending ? 'Saving…' : 'Save'}
              </button>
            ) : (
              <p className="field__hint">Only somebody who can change the account’s settings can change this.</p>
            )}
          </form>
        )}
      </QueryState>
    </section>
  )
}
