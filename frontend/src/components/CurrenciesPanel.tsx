import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { RefreshCw, Trash2 } from 'lucide-react'
import { api, ApiError } from '@/api/client'
import {
  CURRENCIES_KEY,
  formatRate,
  suggestedSymbol,
  type AccountCurrency,
  type CurrenciesChanged,
  type CurrenciesResponse,
  type RateSourceKey,
} from '@/api/currencies'
import { Chip } from '@/components/Chip'
import { QueryState } from '@/components/QueryState'
import { useAuth } from '@/lib/auth'
import { formatDay, formatMoment } from '@/lib/datetime'

/** What each source is, said once where it is chosen. */
const SOURCE_HINTS: Record<RateSourceKey, string> = {
  bank_of_canada:
    'The Bank of Canada’s daily average, published each business day around 16:30 Toronto time. Every rate is against the Canadian dollar; other pairs are worked out through it.',
  ecb: 'The European Central Bank’s reference rates (about 30 currencies), published each business day around 16:00 Frankfurt time, read through Frankfurter.',
  manual: 'Nothing is fetched. The calendar converts with the rates you type below, and any already stored.',
}

/**
 * Settings > Currencies.
 *
 * The currencies this account works in, where its exchange rates come from,
 * and rates typed by hand. Everything here is about showing money in another
 * currency: a listing is still priced, saved and sent to channels in its own,
 * so a currency something uses cannot be removed, and the server's refusal
 * says what uses it.
 *
 * Seen with `organization.view`; changed with `organization.update`, like
 * every other account-wide setting.
 */
export function CurrenciesPanel() {
  const { can } = useAuth()
  const editable = can('organization.update')
  const queryClient = useQueryClient()

  const query = useQuery({
    queryKey: CURRENCIES_KEY,
    queryFn: () => api.get<CurrenciesResponse>('currencies'),
  })

  const [notice, setNotice] = useState<string | null>(null)
  const [refusal, setRefusal] = useState<string | null>(null)

  const settle = (result: CurrenciesChanged) => {
    queryClient.setQueryData<CurrenciesResponse>(CURRENCIES_KEY, { data: result.data, meta: result.meta })
    setRefusal(null)
    setNotice(result.message)
  }
  const failed = (fallback: string) => (error: Error) => {
    setNotice(null)
    setRefusal(error instanceof ApiError ? error.message : fallback)
  }

  const remove = useMutation({
    mutationFn: (currency: AccountCurrency) => api.delete<CurrenciesChanged>(`currencies/${currency.id}`),
    onSuccess: settle,
    onError: failed('That currency could not be removed.'),
  })

  const currencies = query.data?.data ?? []
  const meta = query.data?.meta

  return (
    <>
      <section className="card mb-3">
        <header className="card__header">
          <h2>Currencies</h2>
          <p className="small muted">
            The currencies this account works in. The calendar can show prices in any of them, marked ≈. Each listing is
            still priced, saved and sent to channels in its own currency.
          </p>
        </header>

        <div className="card__body stack">
          {notice !== null && <div className="notice notice--info">{notice}</div>}
          {refusal !== null && (
            <div className="notice notice--error" role="alert">
              {refusal}
            </div>
          )}

          <QueryState
            isLoading={query.isLoading}
            error={query.error}
            isEmpty={currencies.length === 0}
            emptyTitle="No currencies yet"
            emptyBody="Add the currencies your listings are priced in, and the ones you want to read prices in."
          >
            <div className="table-wrap">
              <table className="data">
                <thead>
                  <tr>
                    <th>Code</th>
                    <th>Name</th>
                    <th>Symbol</th>
                    <th>Priced in it</th>
                    {editable && <th aria-label="Actions" />}
                  </tr>
                </thead>
                <tbody>
                  {currencies.map((currency) => (
                    <tr key={currency.id}>
                      <td className="strong">
                        {currency.code} {currency.is_base && <Chip label="Base currency" colour="sky" />}
                      </td>
                      <td>{currency.name}</td>
                      <td>{currency.symbol}</td>
                      <td className="small muted">{usage(currency)}</td>
                      {editable && (
                        <td>
                          <button
                            type="button"
                            className="btn btn--sm btn--ghost"
                            aria-label={`Remove ${currency.code}`}
                            disabled={remove.isPending}
                            onClick={() => remove.mutate(currency)}
                          >
                            <Trash2 size={14} aria-hidden /> Remove
                          </button>
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </QueryState>

          {editable && meta !== undefined && <AddCurrency catalogue={meta.catalogue} onDone={settle} onFailed={failed('That currency could not be added.')} />}
        </div>
      </section>

      {query.data !== undefined && (
        <RatesSection
          editable={editable}
          response={query.data}
          onDone={settle}
          onFailed={failed('That could not be changed.')}
        />
      )}
    </>
  )
}

function usage(currency: AccountCurrency): string {
  const parts: string[] = []

  if (currency.listings > 0) parts.push(`${currency.listings} listing${currency.listings === 1 ? '' : 's'}`)
  if (currency.properties > 0) parts.push(`${currency.properties} propert${currency.properties === 1 ? 'y' : 'ies'}`)

  return parts.length === 0 ? '—' : parts.join(', ')
}

function AddCurrency({
  catalogue,
  onDone,
  onFailed,
}: {
  catalogue: { code: string; name: string }[]
  onDone: (result: CurrenciesChanged) => void
  onFailed: (error: Error) => void
}) {
  const [code, setCode] = useState('')
  const [name, setName] = useState('')
  const [symbol, setSymbol] = useState('')

  const add = useMutation({
    mutationFn: () => api.post<CurrenciesChanged>('currencies', { code, name, symbol }),
    onSuccess: (result) => {
      setCode('')
      setName('')
      setSymbol('')
      onDone(result)
    },
    onError: onFailed,
  })

  // A known code fills in its name and symbol, which can still be changed.
  const pickCode = (value: string) => {
    const next = value.toUpperCase().slice(0, 3)
    setCode(next)
    const known = catalogue.find((entry) => entry.code === next)

    if (known !== undefined) {
      setName((current) => (current === '' ? known.name : current))
      setSymbol((current) => (current === '' ? suggestedSymbol(next) : current))
    }
  }

  const fieldError = (field: string) => (add.error instanceof ApiError ? add.error.fieldError(field) : undefined)

  return (
    <form
      className="row wrap"
      onSubmit={(event) => {
        event.preventDefault()
        if (code.length === 3 && name.trim() !== '' && symbol.trim() !== '') add.mutate()
      }}
    >
      <div className="field">
        <label className="field__label" htmlFor="currency-code">
          ISO code
        </label>
        <input
          id="currency-code"
          type="text"
          list="currency-catalogue"
          value={code}
          placeholder="EUR"
          maxLength={3}
          onChange={(event) => pickCode(event.target.value)}
        />
        <datalist id="currency-catalogue">
          {catalogue.map((entry) => (
            <option key={entry.code} value={entry.code}>
              {entry.name}
            </option>
          ))}
        </datalist>
        {fieldError('code') !== undefined && <span className="field__error small">{fieldError('code')}</span>}
      </div>

      <div className="field">
        <label className="field__label" htmlFor="currency-name">
          Name
        </label>
        <input id="currency-name" type="text" value={name} maxLength={64} onChange={(event) => setName(event.target.value)} />
      </div>

      <div className="field">
        <label className="field__label" htmlFor="currency-symbol">
          Symbol
        </label>
        <input id="currency-symbol" type="text" value={symbol} maxLength={8} onChange={(event) => setSymbol(event.target.value)} />
      </div>

      <button type="submit" className="btn btn--primary btn--sm filters__end" disabled={add.isPending}>
        {add.isPending ? 'Adding…' : 'Add currency'}
      </button>
    </form>
  )
}

function RatesSection({
  editable,
  response,
  onDone,
  onFailed,
}: {
  editable: boolean
  response: CurrenciesResponse
  onDone: (result: CurrenciesChanged) => void
  onFailed: (error: Error) => void
}) {
  const { settings, rate_sources: sources, rates, overrides } = response.meta
  const listed = response.data.map((currency) => currency.code)
  const [source, setSource] = useState<RateSourceKey>(settings.rate_source)
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [rate, setRate] = useState('')

  const saveSource = useMutation({
    mutationFn: () => api.patch<CurrenciesChanged>('currencies/settings', { rate_source: source }),
    onSuccess: onDone,
    onError: onFailed,
  })

  const fetchNow = useMutation({
    mutationFn: () => api.post<CurrenciesChanged>('currencies/fetch'),
    onSuccess: onDone,
    onError: onFailed,
  })

  const setOverride = useMutation({
    mutationFn: () => api.put<CurrenciesChanged>('currencies/overrides', { base_currency: from, quote_currency: to, rate }),
    onSuccess: (result) => {
      setRate('')
      onDone(result)
    },
    onError: onFailed,
  })

  const clearOverride = useMutation({
    mutationFn: (id: string) => api.delete<CurrenciesChanged>(`currencies/overrides/${id}`),
    onSuccess: onDone,
    onError: onFailed,
  })

  // The pairs worth listing: between the account's own currencies, plus any a
  // listing is priced in.
  const shown = rates.filter((entry) => listed.includes(entry.to))
  const codes = [...new Set([...listed, ...rates.map((entry) => entry.from)])].sort()

  return (
    <section className="card mb-3">
      <header className="card__header">
        <h2>Exchange rates</h2>
        <p className="small muted">
          Fetched once a day from the source you choose, and kept with their source and date. A fetch that fails keeps
          the last good rates. A rate typed by hand wins over a fetched one until you clear it.
        </p>
      </header>

      <div className="card__body stack">
        <fieldset className="field choice-cards">
          <legend className="field__label">Rate source</legend>
          {sources.map((option) => (
            <label key={option.value} className="small">
              <input
                type="radio"
                name="rate-source"
                value={option.value}
                checked={source === option.value}
                disabled={!editable}
                onChange={() => setSource(option.value)}
              />
              <span>
                <strong>{option.label}</strong>
                <span className="muted block">{SOURCE_HINTS[option.value]}</span>
              </span>
            </label>
          ))}
        </fieldset>

        {editable && (
          <div className="row wrap">
            <button
              type="button"
              className="btn btn--sm"
              disabled={saveSource.isPending || source === settings.rate_source}
              onClick={() => saveSource.mutate()}
            >
              {saveSource.isPending ? 'Saving…' : 'Save source'}
            </button>
            <button
              type="button"
              className="btn btn--sm"
              disabled={fetchNow.isPending || !settings.is_live}
              title={settings.is_live ? undefined : 'Rates are typed by hand, so there is nothing to fetch.'}
              onClick={() => fetchNow.mutate()}
            >
              <RefreshCw size={14} aria-hidden /> {fetchNow.isPending ? 'Fetching…' : 'Fetch now'}
            </button>
          </div>
        )}

        <dl className="small">
          <div className="row">
            <dt className="muted">Last updated</dt>
            <dd data-testid="rates-last-updated">
              {settings.last_fetched_at !== null ? formatMoment(settings.last_fetched_at) : 'Not fetched yet'}
            </dd>
          </div>
          {settings.last_attempted_at !== null && (
            <div className="row">
              <dt className="muted">Last tried</dt>
              <dd>{formatMoment(settings.last_attempted_at)}</dd>
            </div>
          )}
        </dl>

        {settings.last_error !== null && (
          <div className="notice notice--error" data-testid="rates-last-error">
            <div className="strong">
              The last fetch{settings.last_error_at !== null ? ` (${formatMoment(settings.last_error_at)})` : ''} did not
              get every rate. The rates already stored were kept.
            </div>
            <div className="small">{settings.last_error}</div>
          </div>
        )}

        <div className="table-wrap">
          <table className="data">
            <thead>
              <tr>
                <th>Pair</th>
                <th className="numeric">Rate</th>
                <th>Date</th>
                <th>Source</th>
                {editable && <th aria-label="Actions" />}
              </tr>
            </thead>
            <tbody>
              {shown.map((entry) => (
                <tr key={`${entry.from}-${entry.to}`}>
                  <td className="strong nowrap">
                    {entry.from} → {entry.to}
                  </td>
                  <td className="numeric">{entry.known ? formatRate(entry.rate) : '—'}</td>
                  <td className="nowrap">{entry.rate_date !== null ? formatDay(entry.rate_date) : '—'}</td>
                  <td>
                    {!entry.known ? (
                      <span className="muted">No rate yet</span>
                    ) : entry.manual ? (
                      <Chip label="Manual" colour="amber" />
                    ) : (
                      entry.source_label
                    )}
                  </td>
                  {editable && (
                    <td>
                      {entry.override_id !== null && (
                        <button
                          type="button"
                          className="btn btn--sm btn--ghost"
                          disabled={clearOverride.isPending}
                          onClick={() => {
                            if (entry.override_id !== null) clearOverride.mutate(entry.override_id)
                          }}
                        >
                          Clear manual rate
                        </button>
                      )}
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        {overrides.length > 0 && (
          <p className="small muted">
            Typed by hand:{' '}
            {overrides
              .map((override) => `${override.base_currency}→${override.quote_currency} ${override.rate}${override.set_by !== null ? ` by ${override.set_by}` : ''}, ${formatDay(override.set_at)}`)
              .join('; ')}
            .
          </p>
        )}

        {editable && (
          <form
            className="row wrap"
            onSubmit={(event) => {
              event.preventDefault()
              if (from !== '' && to !== '' && from !== to && rate !== '') setOverride.mutate()
            }}
          >
            <div className="field">
              <label className="field__label" htmlFor="override-from">
                From
              </label>
              <select id="override-from" value={from} onChange={(event) => setFrom(event.target.value)}>
                <option value="">Choose</option>
                {codes.map((code) => (
                  <option key={code} value={code}>
                    {code}
                  </option>
                ))}
              </select>
            </div>
            <div className="field">
              <label className="field__label" htmlFor="override-to">
                To
              </label>
              <select id="override-to" value={to} onChange={(event) => setTo(event.target.value)}>
                <option value="">Choose</option>
                {codes.map((code) => (
                  <option key={code} value={code}>
                    {code}
                  </option>
                ))}
              </select>
            </div>
            <div className="field">
              <label className="field__label" htmlFor="override-rate">
                Rate
              </label>
              <input
                id="override-rate"
                type="number"
                inputMode="decimal"
                min="0"
                step="any"
                value={rate}
                placeholder="0.7312"
                onChange={(event) => setRate(event.target.value)}
              />
            </div>
            <button type="submit" className="btn btn--sm filters__end" disabled={setOverride.isPending}>
              Set manual rate
            </button>
          </form>
        )}
      </div>
    </section>
  )
}
