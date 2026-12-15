import { __ } from '@wordpress/i18n';
import { useState } from 'react'
import { useNavigate, useLocation } from 'react-router-dom'
import { PageOutlet } from '@components/common/PageOutlet'
import { usePermissions } from '@hooks/usePermissions'
import { cn } from '@lib/utils'
import { UserAvatar } from '@components/common/UserAvatar'
import { GlobalSearch } from '@components/common/GlobalSearch'
import { AppSidebar } from '@components/layout/AppSidebar'
import { useHideSidebar } from '@/router/routeRegistry'
import { FolderKanban, CheckSquare, Calendar, BarChart3, Menu, X, LogOut, Crown, Tag } from 'lucide-react'

const currentUser = typeof PM_Vars !== 'undefined' ? PM_Vars.current_user : {}

// Navigation items for frontend. Admins additionally get Categories.
// Settings/Tools/Modules stay wp-admin-only.
function getNavItems(isPro, isAdmin, canManage) {
  const items = [
    { path: '/projects', label: __('Projects', 'wedevs-project-manager'), icon: FolderKanban },
    { path: '/my-tasks', label: __('My Tasks', 'wedevs-project-manager'), icon: CheckSquare },
  ]
  if (isPro) {
    items.push(
      { path: '/calendar', label: __('Calendar', 'wedevs-project-manager'), icon: Calendar },
    )
  }
  // Server Reports_Page_Access: site-level PM managers only.
  if (isPro && canManage) {
    items.push({ path: '/reports',  label: __('Reports',  'wedevs-project-manager'), icon: BarChart3 })
  }
  if (isAdmin) {
    items.push({ path: '/categories', label: __('Categories', 'wedevs-project-manager'), icon: Tag })
  }
  items.push({ path: '/premium', label: __('Upgrade', 'wedevs-project-manager'), icon: Crown, hideWhenPro: true })
  return items
}

export function FrontendLayout() {
  const navigate = useNavigate()
  const location = useLocation()
  const { isPro, isAdmin, canManage } = usePermissions()
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false)

  const navItems = getNavItems(isPro, isAdmin || canManage, canManage).filter(item => !(item.hideWhenPro && isPro))
  const userName = currentUser?.data?.display_name || currentUser?.display_name || 'User'
  const userAvatar = currentUser?.data?.avatar_url || currentUser?.avatar_url || ''

  const hideSidebar = useHideSidebar()

  const isActive = (path) => location.pathname.startsWith(path) || location.hash?.includes(path)

  return (
    <div className="min-h-screen bg-pm-surface-muted">
      {/* Header */}
      <header className="sticky top-0 z-50 bg-pm-surface border-b border-pm-border shadow-xs">
        <div className="px-4">
          <div className="flex items-center justify-between h-14">
            {/* Logo + Nav */}
            <div className="flex items-center gap-6">
              <button
                type="button"
                className="flex items-center gap-2 font-bold text-pm-text-primary"
                onClick={() => navigate('/projects')}
              >
                <FolderKanban className="h-5 w-5 text-pm-accent" />
                <span className="text-sm">{__('Project Manager', 'wedevs-project-manager')}</span>
              </button>

              {/* Desktop nav */}
              <nav className="hidden md:flex items-center gap-1">
                {navItems.map(item => {
                  const Icon = item.icon
                  const active = isActive(item.path)
                  return (
                    <button
                      key={item.path}
                      type="button"
                      onClick={() => navigate(item.path)}
                      className={cn(
                        'flex items-center gap-1.5 px-3 py-1.5 rounded-md text-sm font-medium ',
                        active
                          ? 'bg-pm-accent/10 text-pm-accent'
                          : 'text-pm-text-muted hover:text-pm-text-primary hover:bg-muted/50'
                      )}
                    >
                      <Icon className="h-4 w-4" />
                      {item.label}
                    </button>
                  )
                })}
              </nav>
            </div>

            {/* Right side — search + user menu */}
            <div className="flex items-center gap-3">
              <GlobalSearch variant="frontend" />
              <div className="hidden sm:flex items-center gap-2">
                <UserAvatar user={{ avatar_url: userAvatar, display_name: userName }} size="md" />
                <span className="text-sm font-medium text-pm-text-primary">{userName}</span>
              </div>
              <a
                href={typeof PM_Vars !== 'undefined' ? (PM_Vars.logout_url || '/wp-login.php?action=logout') : '/wp-login.php?action=logout'}
                className="p-1.5 rounded-md text-pm-text-muted hover:text-pm-text-primary hover:bg-muted/50"
                title={__('Logout', 'wedevs-project-manager')}
              >
                <LogOut className="h-5 w-5" />
              </a>

              {/* Mobile menu toggle */}
              <button
                type="button"
                className="md:hidden p-1.5 rounded-md text-pm-text-muted hover:bg-muted/50"
                onClick={() => setMobileMenuOpen(v => !v)}
                aria-label={mobileMenuOpen ? __('Close menu', 'wedevs-project-manager') : __('Open menu', 'wedevs-project-manager')}
                aria-expanded={mobileMenuOpen}
              >
                {mobileMenuOpen ? <X className="h-5 w-5" /> : <Menu className="h-5 w-5" />}
              </button>
            </div>
          </div>

          {/* Mobile nav */}
          {mobileMenuOpen && (
            <nav className="md:hidden pb-3 border-t border-border/30 pt-2 space-y-1">
              {navItems.map(item => {
                const Icon = item.icon
                const active = isActive(item.path)
                return (
                  <button
                    key={item.path}
                    type="button"
                    onClick={() => { navigate(item.path); setMobileMenuOpen(false) }}
                    className={cn(
                      'w-full flex items-center gap-2 px-3 py-2 rounded-md text-sm font-medium text-left',
                      active ? 'bg-pm-accent/10 text-pm-accent' : 'text-pm-text-muted hover:bg-muted/50'
                    )}
                  >
                    <Icon className="h-5 w-5" />
                    {item.label}
                  </button>
                )
              })}
            </nav>
          )}
        </div>
      </header>

      {/* Sidebar + Main content — main is a rounded white card like the admin panel */}
      <div className="flex min-h-[calc(100vh-56px)]">
        {!hideSidebar && <AppSidebar />}
        <main className="flex-1 min-w-0 overflow-auto m-2 rounded-xl border border-pm-border bg-pm-surface shadow-xs">
          <PageOutlet />
        </main>
      </div>
    </div>
  )
}
