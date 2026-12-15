import { __ } from '@wordpress/i18n'
import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Plus, ListPlus, Flag } from 'lucide-react'
import { useAppDispatch } from '@store/index'
import { setCreateSheetOpen, fetchCategories, fetchRoles } from '@store/projectsSlice'
import { usePermissions, pmUserCan } from '@hooks/usePermissions'
import { useApi } from '@hooks/useApi'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuTrigger,
} from '@components/ui/dropdown-menu'
import { Button } from '@components/ui/button'
import { Badge } from '@components/ui/badge'
import { cn } from '@lib/utils'
import { UserAvatar } from '@components/common/UserAvatar'
import NewTaskSheet from '@components/my-tasks/MyTasksPage/parts/NewTaskSheet'
import { ProjectCreateSheet } from '@components/projects/ProjectCreateSheet'

const RANGES = [
  { v: 7,  label: __('7d', 'wedevs-project-manager') },
  { v: 30, label: __('30d', 'wedevs-project-manager') },
  { v: 90, label: __('90d', 'wedevs-project-manager') },
]

function greeting() {
  const h = new Date().getHours()
  if (h < 12) return __('Good morning', 'wedevs-project-manager')
  if (h < 18) return __('Good afternoon', 'wedevs-project-manager')
  return __('Good evening', 'wedevs-project-manager')
}

export default function DashboardHeader({ user, onTaskCreated, range, onRangeChange, loading }) {
  const navigate = useNavigate()
  const dispatch = useAppDispatch()
  const { canCreate } = usePermissions()
  const [newTaskOpen, setNewTaskOpen] = useState(false)
  const api = useApi()
  // The user's open projects with their role settings, to show only the create
  // buttons the server would accept (it still checks every request).
  const [projects, setProjects] = useState(null)

  useEffect(() => {
    let alive = true
    api.get('projects', { select: 'id, title', with: 'assignees', status: 'incomplete', per_page: 100 })
      .then((res) => { if (alive) setProjects(res?.data ?? []) })
      .catch(() => { if (alive) setProjects([]) })
    return () => { alive = false }
  }, [])

  const taskProjects = (projects ?? []).filter((p) => pmUserCan('create_task', p))
  const milestoneProjects = (projects ?? []).filter((p) => pmUserCan('create_milestone', p))

  const openNewProject = () => {
    // ProjectsPage normally loads these on mount; fetch here so the
    // create sheet's category/role dropdowns aren't empty when opened cold.
    dispatch(fetchCategories())
    dispatch(fetchRoles())
    dispatch(setCreateSheetOpen(true))
  }
  const name = user?.name || ''
  const firstName = name.split(' ')[0]

  const today = new Date().toLocaleDateString(undefined, {
    weekday: 'long', month: 'short', day: 'numeric', year: 'numeric',
  })

  return (
    <div className="flex flex-wrap items-center justify-between gap-4">
      <div className="flex items-center gap-3 min-w-0">
        {user && (
          <UserAvatar
            user={{ id: user.id, display_name: user.name, avatar_url: user.avatar_url }}
            size="xl"
            className="w-12 h-12 shrink-0"
          />
        )}
        <div className="min-w-0">
          <h1 className="text-xl font-bold text-pm-text-primary truncate">
            {greeting()}{firstName ? `, ${firstName}` : ''} 👋
          </h1>
          <div className="flex items-center gap-2 mt-0.5">
            {user?.role_label && (
              <Badge variant="outline" className="text-[11px] font-medium border-pm-accent/25 bg-pm-accent-light text-pm-accent">
                {user.role_label}
              </Badge>
            )}
            <span className="text-[13px] text-pm-text-muted truncate">{today}</span>
          </div>
        </div>
      </div>

      <div className="flex items-center gap-2">
        {/* Window for every time-based figure on the page. */}
        {onRangeChange && (
          <div className="flex items-center gap-0.5 rounded-lg bg-pm-surface-muted p-0.5 mr-1">
            {RANGES.map(r => (
              <button
                key={r.v}
                type="button"
                onClick={() => onRangeChange(r.v)}
                disabled={loading}
                aria-pressed={range === r.v}
                className={cn(
                  'px-2.5 py-1 rounded-md text-[12px] font-medium focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-pm-accent/40',
                  range === r.v ? 'bg-card text-pm-text-primary shadow-xs' : 'text-pm-text-muted hover:text-pm-text-primary',
                )}
              >
                {r.label}
              </button>
            ))}
          </div>
        )}
        {taskProjects.length > 0 && (
          <Button variant="outline" size="sm" onClick={() => setNewTaskOpen(true)} className="gap-1.5 h-11 px-5">
            <ListPlus className="w-4 h-4" />
            {__('New Task', 'wedevs-project-manager')}
          </Button>
        )}
        {/* Milestones belong to a project: pick one the user may add milestones to. */}
        {milestoneProjects.length > 0 && (
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button data-testid="pm-dashboard-new-milestone" variant="outline" size="sm" className="gap-1.5 h-11 px-5 hidden sm:inline-flex">
                <Flag className="w-4 h-4" />
                {__('Milestone', 'wedevs-project-manager')}
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-64 max-h-72 overflow-y-auto">
              <DropdownMenuLabel>{__('Add a milestone to', 'wedevs-project-manager')}</DropdownMenuLabel>
              {milestoneProjects.map((p) => (
                <DropdownMenuItem
                  key={p.id}
                  data-testid="pm-dashboard-new-milestone-project"
                  onClick={() => navigate(`/projects/${p.id}/milestones?new=1`)}
                >
                  <span className="truncate">{p.title}</span>
                </DropdownMenuItem>
              ))}
            </DropdownMenuContent>
          </DropdownMenu>
        )}
        {/* New Project — admin/manager only, opens the shared ProjectCreateSheet */}
        {canCreate && (
          <Button size="sm" onClick={openNewProject} className="gap-1.5 h-11 px-5">
            <Plus className="w-4 h-4" />
            {__('New Project', 'wedevs-project-manager')}
          </Button>
        )}
      </div>

      <NewTaskSheet
        open={newTaskOpen}
        onOpenChange={setNewTaskOpen}
        userId={user?.id}
        onCreated={() => { setNewTaskOpen(false); onTaskCreated?.() }}
      />
      {canCreate && <ProjectCreateSheet />}
    </div>
  )
}
