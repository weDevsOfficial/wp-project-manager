import { __ } from '@wordpress/i18n';
import { useEffect, useMemo, useRef } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { usePermissions } from '@hooks/usePermissions'
import { useCurrentProject, useProjectLoadFailed, projectLoadStatus } from '@hooks/useCurrentProject'
import { useActiveProModules, isProModuleActive } from '@hooks/useActiveProModules'
import { LayoutList, Layout, MessageSquare, Milestone, FileText, Activity, Columns3, GitBranch, Receipt, Settings, Calendar } from 'lucide-react'
import { cn } from '@lib/utils'
import ProBadge from '@components/common/ProBadge'

// ── Sub-nav item definitions (mirrors AppSidebar) ────

const getSubNavFree = () => [
  { key: 'task-lists',  label: __('Task Lists',  'wedevs-project-manager'), icon: LayoutList,    path: (pid) => `/projects/${pid}/task-lists` },
  { key: 'overview',    label: __('Overview',    'wedevs-project-manager'), icon: Layout,        path: (pid) => `/projects/${pid}/overview` },
  { key: 'discussions', label: __('Discussions', 'wedevs-project-manager'), icon: MessageSquare, path: (pid) => `/projects/${pid}/discussions` },
  { key: 'milestones',  label: __('Milestones',  'wedevs-project-manager'), icon: Milestone,     path: (pid) => `/projects/${pid}/milestones` },
  { key: 'kanban',      label: __('Kanban Board','wedevs-project-manager'), icon: Columns3,      path: (pid) => `/projects/${pid}/kanban` },
  { key: 'files',       label: __('Files',       'wedevs-project-manager'), icon: FileText,      path: (pid) => `/projects/${pid}/files` },
]

function buildProSubNav(modulePaths, canSeeManagerItems) {
  const isActive = (dir) => isProModuleActive(modulePaths, dir)
  const items = []
  // Activities is not a module — always show when pro is active (mirrors AppSidebar).
  items.push({ key: 'activities', label: __('Activities', 'wedevs-project-manager'), icon: Activity, path: (pid) => `/projects/${pid}/activities` })
  // Calendar is part of Pro core, not a module.
  items.push({ key: 'calendar', label: __('Calendar', 'wedevs-project-manager'), icon: Calendar, path: (pid) => `/projects/${pid}/calendar` })
  if (isActive('Gantt'))    items.push({ key: 'gantt',    label: __('Gantt Chart',  'wedevs-project-manager'), icon: GitBranch, path: (pid) => `/projects/${pid}/gantt` })
  // Same rule as AppSidebar: co-workers and clients only got "Access denied" behind these.
  if (isActive('Invoice') && canSeeManagerItems) items.push({ key: 'invoices', label: __('Invoices', 'wedevs-project-manager'), icon: Receipt, path: (pid) => `/projects/${pid}/invoices` })
  if (canSeeManagerItems) items.push({ key: 'settings', label: __('Settings', 'wedevs-project-manager'), icon: Settings, path: (pid) => `/projects/${pid}/settings` })
  return items
}

// ── Component ────────────────────────────────────────

export function ProjectSubNavBar() {
  const activeModulePaths = useActiveProModules()
  const location = useLocation()
  const navigate = useNavigate()
  const navRef = useRef(null)

  const activeProjectId = useMemo(() => {
    const m = location.pathname.match(/^\/projects\/(\d+)/)
    return m ? parseInt(m[1], 10) : null
  }, [location.pathname])

  // Invoices and Settings follow this project's manager role (or a PM manager).
  const project = useCurrentProject(activeProjectId)
  const loadFailed = useProjectLoadFailed(activeProjectId)
  const { isPro, isManager: canSeeManagerItems } = usePermissions(project)

  const subNav = useMemo(() => {
    const SUB_NAV_FREE = getSubNavFree()
    if (isPro) return [...SUB_NAV_FREE, ...buildProSubNav(activeModulePaths, canSeeManagerItems)]
    return [
      ...SUB_NAV_FREE,
      { key: 'activities', label: __('Activities',  'wedevs-project-manager'), icon: Activity,  path: (pid) => `/projects/${pid}/activities`, proPreview: true },
      { key: 'calendar', label: __('Calendar',     'wedevs-project-manager'),  icon: Calendar,  path: (pid) => `/projects/${pid}/calendar`, proPreview: true },
      { key: 'gantt',    label: __('Gantt Chart',  'wedevs-project-manager'),  icon: GitBranch, path: (pid) => `/projects/${pid}/gantt`,    proPreview: true },
      ...(canSeeManagerItems ? [
        { key: 'invoices', label: __('Invoices',     'wedevs-project-manager'),  icon: Receipt,   path: (pid) => `/projects/${pid}/invoices`, proPreview: true },
        { key: 'settings', label: __('Settings',     'wedevs-project-manager'),  icon: Settings,  path: (pid) => `/projects/${pid}/settings`, proPreview: true },
      ] : []),
    ]
  }, [isPro, activeModulePaths, canSeeManagerItems])

  const activeSubKey = useMemo(() => {
    if (!activeProjectId) return null
    // Exact segment after the project id; a substring match could pick the wrong tab.
    const segment = location.pathname.split('/')[3] || ''
    return subNav.some(item => item.key === segment) ? segment : 'task-lists'
  }, [location.pathname, activeProjectId, subNav])

  // The strip scrolls sideways on narrow screens; keep the current tab in view.
  useEffect(() => {
    const nav = navRef.current
    const tab = nav?.querySelector('[aria-current="page"]')
    if (!tab) return
    const left = tab.offsetLeft - nav.offsetLeft
    const right = left + tab.offsetWidth
    if (left < nav.scrollLeft) nav.scrollLeft = left
    else if (right > nav.scrollLeft + nav.clientWidth) nav.scrollLeft = right - nav.clientWidth
  }, [activeSubKey, subNav])

  // Render whenever inside a project (both plugin + WP sidebar modes)
  if (!activeProjectId) return null
  // No tabs above "Access denied": the project is not ours to see, or it is gone.
  if (!project && loadFailed && [403, 404].includes(projectLoadStatus(activeProjectId))) return null

  return (
    <div className="shrink-0 bg-pm-surface border-b border-pm-border px-6 py-3">
      <nav ref={navRef} className="inline-flex max-w-full items-center gap-1 overflow-x-auto rounded-xl border border-pm-border bg-muted/60 p-1.5 scrollbar-none">
        {subNav.map(item => {
          const Icon = item.icon
          const isActive = activeSubKey === item.key

          return (
            <button
              key={item.key}
              data-testid={`pm-project-nav-${item.key}`}
              onClick={() => navigate(item.path(activeProjectId))}
              aria-current={isActive ? 'page' : undefined}
              className={cn(
                'group/tab flex items-center gap-2 rounded-lg px-4 py-2.5 text-sm font-medium whitespace-nowrap shrink-0',
                isActive
                  ? 'bg-background text-pm-accent shadow-xs'
                  : 'text-pm-text-muted hover:text-pm-text-primary',
              )}
            >
              <Icon className={cn(
                'w-[18px] h-[18px] shrink-0',
                isActive ? 'text-pm-accent' : 'text-pm-text-muted group-hover/tab:text-pm-text',
              )} />
              {item.label}
              {item.proPreview && (
                <span className="max-w-0 overflow-hidden whitespace-nowrap group-hover/tab:max-w-fit group-hover/tab:ml-1">
                  <ProBadge />
                </span>
              )}
            </button>
          )
        })}
      </nav>
    </div>
  )
}
