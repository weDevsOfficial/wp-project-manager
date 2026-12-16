import { __, _n, sprintf } from '@wordpress/i18n'
import React, { useCallback, useEffect, useState } from 'react'
import { useConfirm } from '@hooks/useConfirm'
import { useProApi } from '@hooks/useProApi'
import { useToast } from '@hooks/useToast'
import { Button } from '@components/ui/button'
import { Badge } from '@components/ui/badge'
import { Skeleton } from '@components/ui/skeleton'
import { cn } from '@lib/utils'
import { ShieldCheck, ShieldX, Key, Package, CalendarClock, Monitor, Repeat, RefreshCw, ExternalLink } from 'lucide-react'

const ACCOUNT_URL = 'https://wedevs.com/my-account/'
const PRICING_URL = 'https://wedevs.com/wp-project-manager-pro/pricing/?utm_source=wpdashboard&utm_medium=license-page'

// pm-pro/v2 license/check, license/refresh answer { success, data }; activation
// answers { data: { activated, error } }. The key itself never comes back.
const stateOf = (res) => res?.data ?? res

function Detail({ icon: Icon, label, value }) {
  return (
    <div className="flex items-start gap-3 rounded-lg border border-pm-border/60 bg-muted/30 p-4">
      <span className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-md border border-pm-border bg-pm-surface text-pm-accent" aria-hidden="true">
        <Icon className="h-4 w-4" />
      </span>
      <div className="min-w-0">
        <div className="text-[11px] font-medium uppercase tracking-wide text-pm-text-muted">{label}</div>
        <div className="mt-0.5 text-lg font-semibold text-pm-text-primary"><bdi>{value}</bdi></div>
      </div>
    </div>
  )
}

export default function LicensePage() {
  const proApi = useProApi()
  const toast = useToast()
  const [ConfirmDialog, confirm] = useConfirm()
  const [state, setState] = useState(null)
  const [loadError, setLoadError] = useState('')
  const [key, setKey] = useState('')
  const [busy, setBusy] = useState('')
  const [error, setError] = useState('')

  const load = useCallback(() => {
    setLoadError('')
    proApi.get('license/check')
      .then((res) => setState(stateOf(res)))
      .catch((e) => setLoadError(e?.message || __('The license could not be read.', 'wedevs-project-manager')))
  }, [])

  useEffect(load, [load])

  const active = state?.status?.activated === true || state?.status?.activated === 'true'

  // The rest of the admin reads the license once per page load (locked modules),
  // so activating or deactivating reloads the page.
  const reloadSoon = () => setTimeout(() => window.location.reload(), 600)

  const activate = async (event) => {
    event?.preventDefault?.()
    if (busy) return
    if (!key.trim()) {
      setError(__('Enter your license key.', 'wedevs-project-manager'))
      return
    }
    setBusy('activate')
    setError('')
    try {
      const res = stateOf(await proApi.post('license/activation', { key: key.trim() }))
      if (res?.data?.activated) {
        toast.success(__('License activated', 'wedevs-project-manager'))
        reloadSoon()
      } else {
        setError(res?.data?.error || res?.message || __('The license could not be activated.', 'wedevs-project-manager'))
      }
    } catch (e) {
      setError(e?.message || __('The license could not be activated.', 'wedevs-project-manager'))
    } finally {
      setBusy('')
    }
  }

  const refresh = async () => {
    if (busy) return
    setBusy('refresh')
    setError('')
    try {
      setState(stateOf(await proApi.post('license/refresh')))
      toast.success(__('License refreshed', 'wedevs-project-manager'))
    } catch (e) {
      setError(e?.message || __('The license could not be refreshed.', 'wedevs-project-manager'))
      load()
    } finally {
      setBusy('')
    }
  }

  const deactivate = async () => {
    if (busy) return
    const ok = await confirm(
      __('Pro features stop working on this site until a license is activated again.', 'wedevs-project-manager'),
      __('Deactivate License', 'wedevs-project-manager'),
    )
    if (!ok) return
    setBusy('deactivate')
    setError('')
    try {
      await proApi.post('license/delete')
      toast.success(__('License deactivated', 'wedevs-project-manager'))
      reloadSoon()
    } catch (e) {
      setError(e?.message || __('The license could not be deactivated.', 'wedevs-project-manager'))
      setBusy('')
    }
  }

  const expiry = (exp) => {
    if (exp?.is_lifetime) return __('Never (lifetime)', 'wedevs-project-manager')
    const days = exp?.days_remaining
    if (days === null || days === undefined) return '—'
    /* translators: %d: number of days */
    return sprintf(_n('%d day', '%d days', days, 'wedevs-project-manager'), days)
  }

  const activations = (a) => {
    if (!a || a.limit === null || a.limit === undefined) return __('Unlimited', 'wedevs-project-manager')
    /* translators: 1: activations left, 2: activation limit */
    return sprintf(__('%1$d of %2$d', 'wedevs-project-manager'), a.remaining ?? 0, a.limit)
  }

  return (
    <div className="w-full p-6">
      <ConfirmDialog />
      <h1 data-testid="pm-license-heading" className="text-2xl font-bold text-pm-text-primary">{__('License', 'wedevs-project-manager')}</h1>
      <p className="mt-1 mb-6 text-sm text-pm-text-muted">
        {__('Activate your WP Project Manager Pro license to get Pro modules, automatic updates and support.', 'wedevs-project-manager')}
      </p>

      <div className="overflow-hidden rounded-lg border bg-card shadow-xs">
        <div className="p-6">
          {!state && !loadError && (
            <div role="status" aria-busy="true" aria-label={__('Loading…', 'wedevs-project-manager')}>
              <div className="flex items-center justify-between gap-4">
                <div className="flex items-center gap-3">
                  <Skeleton className="h-12 w-12 rounded-lg" />
                  <div className="space-y-2"><Skeleton className="h-4 w-48" /><Skeleton className="h-5 w-24 rounded-full" /></div>
                </div>
                <Skeleton className="h-8 w-40 rounded-full" />
              </div>
              <div className="mt-6 grid gap-4 grid-cols-1 sm:grid-cols-2 xl:grid-cols-4">
                {[0, 1, 2, 3].map((i) => <Skeleton key={i} className="h-[74px] rounded-lg" />)}
              </div>
            </div>
          )}

          {loadError && (
            <div className="flex items-center justify-between gap-4">
              <p role="alert" className="text-sm text-red-600">{loadError}</p>
              <Button variant="outline" onClick={load}>{__('Try again', 'wedevs-project-manager')}</Button>
            </div>
          )}

          {state && (
            <div className="flex flex-wrap items-center justify-between gap-4">
              <div className="flex items-center gap-3">
                <span
                  className={cn('inline-flex h-12 w-12 shrink-0 items-center justify-center rounded-lg', active ? 'bg-emerald-50 text-emerald-600' : 'bg-amber-50 text-amber-600')}
                  aria-hidden="true"
                >
                  {active ? <ShieldCheck className="h-6 w-6" /> : <ShieldX className="h-6 w-6" />}
                </span>
                <div>
                  <p className="text-base font-semibold text-pm-text-primary">{__('WP Project Manager Pro', 'wedevs-project-manager')}</p>
                  <div className="mt-1 flex flex-wrap items-center gap-2 text-[13px] text-pm-text-muted">
                    <Badge
                      data-testid="pm-license-status"
                      variant="outline"
                      className={cn('gap-1.5 rounded-full', active ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-pm-border bg-muted text-pm-text-muted')}
                    >
                      <span className={cn('h-2 w-2 rounded-full', active ? 'bg-emerald-500' : 'bg-gray-400')} aria-hidden="true" />
                      {active ? __('License Active', 'wedevs-project-manager') : __('Not active', 'wedevs-project-manager')}
                    </Badge>
                    {!active && <span>{__('Activate your key to unlock Pro modules, updates and support.', 'wedevs-project-manager')}</span>}
                  </div>
                </div>
              </div>
              {state.license?.key_hint && (
                <span className="inline-flex items-center gap-2 rounded-full border border-pm-border bg-muted/40 px-3 py-1.5">
                  <Key className="h-4 w-4 text-pm-text-muted" aria-hidden="true" />
                  <span data-testid="pm-license-masked-key" dir="ltr" className="font-mono text-[13px] tracking-wider text-pm-text-primary">{state.license.key_hint}</span>
                </span>
              )}
            </div>
          )}

          {state && active && (
            <div className="mt-6 grid gap-4 grid-cols-1 sm:grid-cols-2 xl:grid-cols-4">
              <Detail icon={Package} label={__('Plan', 'wedevs-project-manager')} value={state.plan?.name || '—'} />
              <Detail icon={CalendarClock} label={__('Expires in', 'wedevs-project-manager')} value={expiry(state.expiration)} />
              <Detail icon={Monitor} label={__('Activations left', 'wedevs-project-manager')} value={activations(state.activations)} />
              <Detail
                icon={Repeat}
                label={__('Renews', 'wedevs-project-manager')}
                value={state.expiration?.is_lifetime ? __('Lifetime', 'wedevs-project-manager') : (state.expiration?.recurring ? __('Yes', 'wedevs-project-manager') : __('No', 'wedevs-project-manager'))}
              />
            </div>
          )}

          {state && !active && (
            <form onSubmit={activate} className="mt-6 border-t border-pm-border/60 pt-6">
              <label htmlFor="pm-license-key" className="text-[11px] font-medium uppercase tracking-wide text-pm-text-muted">
                {__('License key', 'wedevs-project-manager')}
              </label>
              <div className="mt-2 flex flex-wrap items-center gap-3">
                <div className="flex h-11 min-w-0 flex-[1_1_280px] items-center gap-1.5 rounded-md border border-input bg-background px-2.5 focus-within:border-pm-accent focus-within:ring-1 focus-within:ring-pm-accent/40">
                  <Key className="h-4 w-4 shrink-0 text-pm-text-muted" aria-hidden="true" />
                  <input
                    id="pm-license-key"
                    data-testid="pm-license-key"
                    value={key}
                    onChange={(e) => setKey(e.target.value)}
                    autoComplete="off"
                    spellCheck={false}
                    placeholder={__('Enter your license key', 'wedevs-project-manager')}
                    className="h-full min-w-0 flex-1 !border-0 bg-transparent !p-0 text-sm !shadow-none placeholder:text-muted-foreground/70 focus:outline-hidden"
                  />
                </div>
                <Button data-testid="pm-license-activate" type="submit" className="h-11 px-5" busy={busy === 'activate'} disabled={!!busy}>
                  {busy !== 'activate' && <Key className="mr-1.5 h-4 w-4" aria-hidden="true" />}
                  {__('Activate', 'wedevs-project-manager')}
                </Button>
              </div>
            </form>
          )}

          {error && <p role="alert" data-testid="pm-license-error" className="mt-4 text-sm text-red-600">{error}</p>}
        </div>

        {state && (
          <div className="flex flex-wrap items-center justify-between gap-3 border-t border-pm-border/60 bg-muted/30 px-6 py-4">
            {active ? (
              <a href={ACCOUNT_URL} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 text-sm font-medium text-pm-accent hover:underline">
                {__('Manage your account', 'wedevs-project-manager')}
                <ExternalLink className="h-3.5 w-3.5" aria-hidden="true" />
              </a>
            ) : (
              <span className="text-[13px] text-pm-text-muted">
                {__('Find your key in your weDevs account.', 'wedevs-project-manager')}{' '}
                <a href={PRICING_URL} target="_blank" rel="noopener noreferrer" className="font-medium text-pm-accent hover:underline">
                  {__('Get a license', 'wedevs-project-manager')}
                </a>
              </span>
            )}
            {active && (
              <div className="ml-auto flex items-center gap-3">
                <Button variant="outline" className="h-11 px-5" busy={busy === 'refresh'} disabled={!!busy} onClick={refresh}>
                  {busy !== 'refresh' && <RefreshCw className="mr-1.5 h-4 w-4" aria-hidden="true" />}
                  {__('Refresh', 'wedevs-project-manager')}
                </Button>
                <Button
                  data-testid="pm-license-deactivate"
                  variant="outline"
                  className="h-11 px-5 border-red-200 text-red-600 hover:bg-red-50 hover:text-red-700"
                  busy={busy === 'deactivate'}
                  disabled={!!busy}
                  onClick={deactivate}
                >
                  {busy !== 'deactivate' && <ShieldX className="mr-1.5 h-4 w-4" aria-hidden="true" />}
                  {__('Deactivate', 'wedevs-project-manager')}
                </Button>
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  )
}
