import { __ } from '@wordpress/i18n';
import React, { useEffect, useState } from 'react'
import { useConfirm } from '@hooks/useConfirm'
import { useProApi } from '@hooks/useProApi'
import { Button } from '@components/ui/button'
import { Card, CardContent, CardHeader, CardTitle, CardDescription } from '@components/ui/card'
import { Badge } from '@components/ui/badge'
import { Shield, ShieldCheck, ShieldX, Key, Mail, Trash2, Loader2 } from 'lucide-react'
import { toast } from 'sonner'

export default function LicensePage() {
  const proApi = useProApi()
  const [ConfirmDialog, confirm] = useConfirm()
  const [license, setLicense] = useState(null)
  const [status, setStatus] = useState(null)
  const [message, setMessage] = useState('')
  const [loading, setLoading] = useState(true)
  const [submitting, setSubmitting] = useState(false)
  const [deleting, setDeleting] = useState(false)
  const [email, setEmail] = useState('')
  const [key, setKey] = useState('')

  useEffect(() => {
    proApi.get('license/check').then(res => {
      const data = res?.data || res
      setLicense(data.license || null)
      setStatus(data.status || null)
      setMessage(data.message || '')
      if (data.license?.email) setEmail(data.license.email)
      if (data.license?.key) setKey(data.license.key)
    }).catch(() => {
      // API not available
    }).finally(() => setLoading(false))
  }, [])

  const isActive = status?.activated === true || status?.activated === 'true'

  const handleActivate = () => {
    if (submitting) return
    if (!email.trim() || !key.trim()) return
    setSubmitting(true)
    proApi.post('license/activation', { email: email.trim(), key: key.trim() }).then(res => {
      const data = res?.data || res
      if (data?.data?.activated) {
        toast.success(__('License activated', 'wedevs-project-manager'))
        location.reload()
      } else if (data?.data?.error) {
        toast.error(data.data.error)
      } else {
        toast.error(data?.message || __('License activation failed', 'wedevs-project-manager'))
      }
    }).catch(() => {
      toast.error(__('Invalid license key', 'wedevs-project-manager'))
    }).finally(() => setSubmitting(false))
  }

  const handleDelete = async () => {
    if (deleting) return
    const ok = await confirm(__('License will delete permanently', 'wedevs-project-manager'), __('Delete License', 'wedevs-project-manager'))
    if (!ok) return
    setDeleting(true)
    proApi.post('license/delete').then(() => {
      toast.success(__('License removed', 'wedevs-project-manager'))
      location.reload()
    }).finally(() => setDeleting(false))
  }

  if (loading) {
    return (
      <div className="flex items-center justify-center h-64">
        <Loader2 className="h-4 w-4 animate-spin text-muted-foreground" />
      </div>
    )
  }

  return (
    <div className="w-full p-6 space-y-6">
      <ConfirmDialog />
      <div className="flex items-center gap-3 mb-6">
        <Shield className="h-5 w-5 text-pm-accent" />
        <h2 data-testid="pm-license-heading" className="text-lg font-semibold text-pm-text-primary">{__('License', 'wedevs-project-manager')}</h2>
      </div>

      <Card>
        <CardHeader>
          <div className="flex items-center gap-3">
            {isActive ? (
              <ShieldCheck className="h-8 w-8 text-green-500" />
            ) : (
              <ShieldX className="h-8 w-8 text-pm-text-muted" />
            )}
            <div>
              <CardTitle data-testid="pm-license-status" className="text-pm-text-primary">
                {isActive ? __('License Active', 'wedevs-project-manager') : __('No Active License', 'wedevs-project-manager')}
              </CardTitle>
              <CardDescription className="text-sm">
                {isActive
                  ? (message || __('Your Pro license is active. All modules are available.', 'wedevs-project-manager'))
                  : __('Enter your license key to activate Pro features.', 'wedevs-project-manager')
                }
              </CardDescription>
            </div>
            {isActive && (
              <Badge variant="outline" className="ml-auto bg-green-50 text-green-700 border-green-200 text-sm">
                {__('Active', 'wedevs-project-manager')}
              </Badge>
            )}
          </div>
        </CardHeader>
        <CardContent>
          {isActive ? (
            <div className="space-y-3">
              {license?.email && (
                <div className="flex items-center gap-2 text-sm text-pm-text-muted">
                  <Mail className="h-4 w-4" />
                  <span>{license.email}</span>
                </div>
              )}
              <div className="flex items-center gap-2">
                <div data-testid="pm-license-masked-key" className="flex-1 text-sm text-pm-text-muted font-mono bg-muted px-3 py-2 rounded">
                  {license?.key
                    ? `${license.key.substring(0, 4)}${'*'.repeat(Math.max(license.key.length - 8, 8))}${license.key.slice(-4)}`
                    : '****-****-****-****'}
                </div>
                <Button data-testid="pm-license-deactivate" size="sm" variant="destructive" className="h-11 px-5" onClick={handleDelete} busy={deleting}>
                  <Trash2 className="h-4 w-4 mr-1" />{__('Deactivate', 'wedevs-project-manager')}
                </Button>
              </div>
            </div>
          ) : (
            <div className="space-y-2">
              <div className="flex items-center gap-1.5 h-11 rounded-md border border-input bg-background px-2.5 focus-within:ring-1 focus-within:ring-pm-accent/40 focus-within:border-pm-accent">
                <Mail className="h-4 w-4 text-pm-text-muted shrink-0" />
                <input
                  data-testid="pm-license-email"
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  placeholder={__('Enter your purchase email address...', 'wedevs-project-manager')}
                  type="email"
                  className="flex-1 min-w-0 h-full bg-transparent text-sm placeholder:text-muted-foreground/70 focus:outline-hidden !border-0 !p-0 !shadow-none"
                />
              </div>
              <div className="flex items-center gap-2">
                <div className="flex items-center gap-1.5 flex-1 h-11 rounded-md border border-input bg-background px-2.5 focus-within:ring-1 focus-within:ring-pm-accent/40 focus-within:border-pm-accent">
                  <Key className="h-4 w-4 text-pm-text-muted shrink-0" />
                  <input
                    data-testid="pm-license-key"
                    value={key}
                    onChange={(e) => setKey(e.target.value)}
                    placeholder={__('Enter license key...', 'wedevs-project-manager')}
                    className="flex-1 min-w-0 h-full bg-transparent text-sm placeholder:text-muted-foreground/70 focus:outline-hidden !border-0 !p-0 !shadow-none"
                    onKeyDown={(e) => e.key === 'Enter' && handleActivate()}
                  />
                </div>
                <Button data-testid="pm-license-activate" size="sm" className="h-11 px-5" onClick={handleActivate} busy={submitting} disabled={!email.trim() || !key.trim()}>
                  {__('Save & Activate', 'wedevs-project-manager')}
                </Button>
              </div>
            </div>
          )}
        </CardContent>
      </Card>
    </div>
  )
}
