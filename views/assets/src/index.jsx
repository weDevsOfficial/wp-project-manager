import React, { useEffect } from 'react'
import { __, setLocaleData } from '@wordpress/i18n'

// Mirrors the Vue 3.x JED pipeline: PHP injects locale data into PM_Vars and we
// feed it to wp.i18n so __()/_n()/sprintf() resolve against the existing .mo
// files without depending on wp i18n make-json output.
if (typeof window.PM_Vars !== 'undefined' && window.PM_Vars.language?.pm?.locale_data) {
  const data = window.PM_Vars.language.pm.locale_data['wedevs-project-manager']
  if (data) setLocaleData(data, 'wedevs-project-manager')
}

import { createRoot } from 'react-dom/client'
import { createPortal } from 'react-dom'
import { Provider } from 'react-redux'
import * as ReactRedux from 'react-redux'
import * as ReactRouterDom from 'react-router-dom'
import * as ReduxToolkit from '@reduxjs/toolkit'
import { HashRouter, Routes, Route, Navigate, useParams, useLocation } from 'react-router-dom'
import * as SonnerLib from 'sonner'
const { Toaster } = SonnerLib
import { store, injectReducer, resetProjectState } from '@store/index'
import { fetchTask, openTaskSheet, focusTaskSheet, closeTaskSheet, markTaskModified } from '@store/tasksSlice'
import { fetchTaskLists } from '@store/taskListsSlice'
import { fetchProjectAssignees } from '@store/projectsSlice'
import { useProjectAssignees } from '@hooks/useProjectAssignees'
import TaskDetailSheet from '@components/tasks/TaskDetailSheet'
import TaskLabelBadges from '@components/tasks/TaskLabelBadges'
import { AppLayout } from '@components/layout/AppLayout'
import { FrontendLayout } from '@components/layout/FrontendLayout'
import { ProModalProvider } from '@components/common/ProUpgradeModal'
import { UserAvatar } from '@components/common/UserAvatar'
import { registerSlot, registerFilter, applyFilters, doAction, addAction, Slot, useFilter, useSlotFills } from '@hooks/useSlot'
import { registerRoute, useRegisteredRoutes } from '@/router/routeRegistry'
import { registerNavItem, useRegisteredNavItems } from '@hooks/useNavRegistry'
import { sanitizeHtml } from '@lib/sanitize'
import * as downloadLib from '@lib/download'
import './tailwind.css'

// ── Free pages (always loaded) ──────────────────────────
const DashboardPage   = React.lazy(() => import('@components/dashboard/DashboardPage'))
const ProjectsPage    = React.lazy(() => import('@components/projects/ProjectsPage'))
const SettingsPage    = React.lazy(() => import('@components/admin-settings/SettingsPage'))
const TaskListsPage   = React.lazy(() => import('@components/tasks/TaskListsPage'))
const SingleTaskListPage = React.lazy(() => import('@components/tasks/SingleTaskListPage'))
const ProjectOverview = React.lazy(() => import('@components/projects/ProjectOverview'))
const DiscussionsPage = React.lazy(() => import('@components/projects/DiscussionsPage'))
const MilestonesPage  = React.lazy(() => import('@components/projects/MilestonesPage'))
const FilesPage       = React.lazy(() => import('@components/projects/FilesPage'))
const ActivitiesPage  = React.lazy(() => import('@components/projects/ActivitiesPage'))
const KanbanBoard     = React.lazy(() => import('@components/KanbanBoard'))
const CategoriesPage  = React.lazy(() => import('@components/projects/CategoriesPage'))
const PremiumPage     = React.lazy(() => import('@components/projects/PremiumPage'))
const ModulesPage     = React.lazy(() => import('@components/projects/ModulesPage'))
const MyTasksPage     = React.lazy(() => import('@components/my-tasks/MyTasksPage'))
const ToolsPage       = React.lazy(() => import('@components/projects/ToolsPage'))
const WelcomePage     = React.lazy(() => import('@components/welcome/WelcomePage'))
const LicensePage     = React.lazy(() => import('@components/projects/LicensePage'))
const GoogleWorkspacePage    = React.lazy(() => import('@components/google-workspace/GoogleWorkspacePage'))
const GoogleDriveTaskSection = React.lazy(() => import('@components/google-workspace/GoogleDriveTaskSection'))

// Google Drive attachments render in the task detail sheet (free feature),
// only when an admin has enabled Drive in Settings → Google Workspace.
if (typeof PM_Vars !== 'undefined' && PM_Vars.google_workspace?.drive_enabled) {
  registerSlot('task.detail.subtasks', GoogleDriveTaskSection)
}

// ── Free placeholder pages (shown when Pro does NOT replace them) ──
const CalendarPlaceholder = React.lazy(() => import('@components/projects/CalendarPage'))
const ReportsPlaceholder  = React.lazy(() => import('@components/projects/ReportsPage'))
const ProgressPlaceholder = React.lazy(() => import('@components/projects/ProgressPage'))
import ProFeaturePlaceholder from '@components/common/ProFeaturePlaceholder'
import { AdminRoute, ProjectRoute, LicenseRoute, ManagerRoute } from '@components/common/ProtectedRoute'
import { ErrorBoundary } from '@components/common/ErrorBoundary'
import { Columns3, GitBranch, Receipt, Settings as SettingsIcon, Zap, ShoppingCart, LayoutTemplate, Calendar as CalendarIcon } from 'lucide-react'
import { CommentCountButton } from '@components/common/CommentCountButton'

// ── Replaceable page wrapper — pro can override via filters ──
function FilteredPage({ filterName, fallback: Fallback }) {
  const Override = useFilter(filterName, null)
  if (Override) {
    return <React.Suspense fallback={null}>{Override}</React.Suspense>
  }
  // Pro installed but not yet signaled ready — render nothing to avoid flash of free placeholder
  if (typeof PM_Pro_Vars !== 'undefined' && !window.PM?._proReady) {
    return null
  }
  return <Fallback />
}

// Per-route error boundary: a crashing page shows the error inside the layout
// instead of blanking the app, and recovers when the user navigates away.
function RouteBoundary({ children }) {
  const { pathname } = useLocation()
  return <ErrorBoundary resetKey={pathname}>{children}</ErrorBoundary>
}

function TaskDeepLinkOpener() {
  const { projectId, taskId } = useParams()
  useEffect(() => {
    const state = store.getState()
    if (state.tasks?.taskSheetOpen && String(state.tasks?.currentTask?.id) === String(taskId)) return
    // Open on the ids first so the sheet shows its skeleton straight away; the
    // sheet itself fetches the task and fills in.
    store.dispatch(openTaskSheet({ id: Number(taskId), project_id: Number(projectId) }))
  }, [projectId, taskId])
  return null
}

function AppRoutes() {
  const dynamicRoutes = useRegisteredRoutes()
  const isFrontend = typeof PM_Vars !== 'undefined' && PM_Vars.is_frontend && !PM_Vars.is_admin
  const isProInstalled = typeof PM_Pro_Vars !== 'undefined'
  const Layout = isFrontend ? FrontendLayout : AppLayout

  return (
    <Routes>
      <Route element={<Layout />}>
        {/* ── Free routes ── */}
        <Route index element={<Navigate to="/dashboard" replace />} />
        <Route path="dashboard" element={<RouteBoundary><DashboardPage /></RouteBoundary>} />
        <Route path="projects" element={<RouteBoundary><ProjectsPage /></RouteBoundary>} />
        <Route path="projects/archived" element={<RouteBoundary><ManagerRoute><ProjectsPage key="archived" archived /></ManagerRoute></RouteBoundary>} />
        <Route path="projects/:projectId/task-lists" element={<RouteBoundary><ProjectRoute><TaskListsPage /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/task-lists/tasks/:taskId" element={<RouteBoundary><ProjectRoute><TaskListsPage /><TaskDeepLinkOpener /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/task-lists/:listId" element={<RouteBoundary><ProjectRoute><SingleTaskListPage /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/task-lists/:listId/tasks/:taskId" element={<RouteBoundary><ProjectRoute><SingleTaskListPage /><TaskDeepLinkOpener /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/overview" element={<RouteBoundary><ProjectRoute><ProjectOverview /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/discussions" element={<RouteBoundary><ProjectRoute><DiscussionsPage /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/discussions/:discussionId" element={<RouteBoundary><ProjectRoute><DiscussionsPage /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/milestones" element={<RouteBoundary><ProjectRoute><MilestonesPage /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/milestones/tasks/:taskId" element={<RouteBoundary><ProjectRoute><MilestonesPage /><TaskDeepLinkOpener /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/files" element={<RouteBoundary><ProjectRoute><FilteredPage filterName="route.files.element" fallback={FilesPage} /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/activities" element={<RouteBoundary><ProjectRoute><ActivitiesPage /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/kanban" element={<RouteBoundary><ProjectRoute><KanbanBoard /></ProjectRoute></RouteBoundary>} />
        <Route path="projects/:projectId/kanban/tasks/:taskId" element={<RouteBoundary><ProjectRoute><KanbanBoard /><TaskDeepLinkOpener /></ProjectRoute></RouteBoundary>} />
        <Route path="my-tasks/*" element={<RouteBoundary><MyTasksPage /></RouteBoundary>} />

        {/* ── Admin-only routes — gated by AdminRoute. Categories also available on frontend for admins. ── */}
        <Route path="categories" element={<RouteBoundary><AdminRoute><CategoriesPage /></AdminRoute></RouteBoundary>} />
        {/* settings/tools/welcome/modules stay wp-admin-only */}
        {!isFrontend && <Route path="settings/*" element={<RouteBoundary><AdminRoute><SettingsPage /></AdminRoute></RouteBoundary>} />}
        {!isFrontend && <Route path="importtools" element={<RouteBoundary><AdminRoute><ToolsPage /></AdminRoute></RouteBoundary>} />}
        {!isFrontend && <Route path="welcome" element={<RouteBoundary><AdminRoute><WelcomePage /></AdminRoute></RouteBoundary>} />}
        {!isFrontend && <Route path="modules" element={<RouteBoundary><AdminRoute><FilteredPage filterName="route.modules.element" fallback={ModulesPage} /></AdminRoute></RouteBoundary>} />}
        <Route path="premium" element={<RouteBoundary><AdminRoute><PremiumPage /></AdminRoute></RouteBoundary>} />
        <Route path="google-workspace" element={<RouteBoundary><GoogleWorkspacePage /></RouteBoundary>} />
        {!isFrontend && isProInstalled && <Route path="license" element={<RouteBoundary><LicenseRoute><LicensePage /></LicenseRoute></RouteBoundary>} />}

        {/* ── Replaceable pages — Pro overrides via registerFilter() ── */}
        <Route path="calendar" element={<RouteBoundary><FilteredPage filterName="route.calendar.element" fallback={CalendarPlaceholder} /></RouteBoundary>} />
        <Route path="reports/*" element={<RouteBoundary><FilteredPage filterName="route.reports.element" fallback={ReportsPlaceholder} /></RouteBoundary>} />
        <Route path="progress" element={<RouteBoundary><FilteredPage filterName="route.progress.element" fallback={ProgressPlaceholder} /></RouteBoundary>} />
        {!isFrontend && <Route path="templates" element={<RouteBoundary><AdminRoute><FilteredPage filterName="route.templates.element" fallback={() => <ProFeaturePlaceholder title={__("Templates", 'wedevs-project-manager')} description={__("Create reusable project templates to streamline project setup.", 'wedevs-project-manager')} icon={LayoutTemplate} mockKey="templates" />} /></AdminRoute></RouteBoundary>} />}

        {/* ── Dynamic routes registered by Pro plugin ── */}
        {dynamicRoutes.map(({ path, element }, i) => (
          <Route key={`pro-${i}`} path={path} element={
            <RouteBoundary>
              <React.Suspense fallback={null}>{element}</React.Suspense>
            </RouteBoundary>
          } />
        ))}

        {/* ── Pro feature placeholders — only shown when Pro hasn't registered the route ── */}
        {!dynamicRoutes.some(r => r.path === 'projects/:projectId/calendar') && (
          <Route path="projects/:projectId/calendar" element={<RouteBoundary><ProjectRoute><ProFeaturePlaceholder title={__("Calendar", 'wedevs-project-manager')} description={__("See this project's tasks and milestones on a month, week or day calendar.", 'wedevs-project-manager')} icon={CalendarIcon} mockKey="calendar" /></ProjectRoute></RouteBoundary>} />
        )}
        {!dynamicRoutes.some(r => r.path === 'projects/:projectId/gantt') && (
          <Route path="projects/:projectId/gantt" element={<RouteBoundary><ProjectRoute><ProFeaturePlaceholder title={__("Gantt Chart", 'wedevs-project-manager')} description={__("Plan and track project timelines with interactive Gantt charts.", 'wedevs-project-manager')} icon={GitBranch} mockKey="gantt" /></ProjectRoute></RouteBoundary>} />
        )}
        {!dynamicRoutes.some(r => r.path === 'projects/:projectId/invoices') && (
          <Route path="projects/:projectId/invoices" element={<RouteBoundary><ProjectRoute managerOnly><ProFeaturePlaceholder title={__("Invoices", 'wedevs-project-manager')} description={__("Create and manage project invoices with payment tracking.", 'wedevs-project-manager')} icon={Receipt} mockKey="invoices" /></ProjectRoute></RouteBoundary>} />
        )}
        {!dynamicRoutes.some(r => r.path === 'projects/:projectId/settings') && (
          <Route path="projects/:projectId/settings" element={<RouteBoundary><ProjectRoute managerOnly><ProFeaturePlaceholder title={__("Project Settings", 'wedevs-project-manager')} description={__("Configure project capabilities, integrations, and more.", 'wedevs-project-manager')} icon={SettingsIcon} mockKey="settings" /></ProjectRoute></RouteBoundary>} />
        )}
        {!dynamicRoutes.some(r => r.path === 'sprints') && (
          <Route path="sprints" element={<RouteBoundary><ProFeaturePlaceholder title={__("Sprints", 'wedevs-project-manager')} description={__("Plan and manage agile sprints to organize your team's work into focused iterations.", 'wedevs-project-manager')} icon={Zap} mockKey="sprints" /></RouteBoundary>} />
        )}
        {!dynamicRoutes.some(r => r.path === 'woo-project') && (
          <Route path="woo-project" element={<RouteBoundary><ProFeaturePlaceholder title={__("WooCommerce Project", 'wedevs-project-manager')} description={__("Automatically create projects from WooCommerce orders with product-based templates.", 'wedevs-project-manager')} icon={ShoppingCart} mockKey="woo-project" /></RouteBoundary>} />
        )}

        <Route path="*" element={
          isProInstalled && dynamicRoutes.length === 0
            ? null
            : <Navigate to="/dashboard" replace />
        } />
      </Route>
    </Routes>
  )
}

// Toasts sit bottom-center everywhere, task detail sheet open or not.
function RoutedToaster({ position = 'bottom-center' }) {
  return createPortal(
    <Toaster
      position={position}
      richColors
      // Expanded: Sonner's collapsed stack fades the back toasts' text with
      // transitions, which the app turns off, so stacked toasts showed blank.
      expand
      toastOptions={{ style: { zIndex: 99999 } }}
      style={{ zIndex: 99999 }}
    />,
    document.body
  )
}

function App() {
  useEffect(() => {
    const stripInlineColor = (html) => String(html).replace(/style="[^"]*"/gi, '')
    const handler = (e) => {
      const { title, message } = e.detail || {}
      if (!title && !message) return
      const titleNode = title
        ? <span className="pm-pusher-toast" dangerouslySetInnerHTML={{ __html: sanitizeHtml(stripInlineColor(title)) }} />
        : null
      const descNode = message
        ? <span className="pm-pusher-toast" dangerouslySetInnerHTML={{ __html: sanitizeHtml(stripInlineColor(message)) }} />
        : null
      SonnerLib.toast.message(titleNode || descNode, {
        description: titleNode && descNode ? descNode : undefined,
      })
    }
    window.addEventListener('pm:pusher-notification', handler)
    return () => window.removeEventListener('pm:pusher-notification', handler)
  }, [])

  return (
    <Provider store={store}>
      <HashRouter>
        <ProModalProvider>
        <div id="wedevs-project-manager">
          <React.Suspense
            fallback={
              <div className="flex items-center justify-center h-screen">
                <span className="w-5 h-5 rounded-full border-2 border-pm-accent border-t-transparent animate-spin" />
              </div>
            }
          >
            <AppRoutes />
          </React.Suspense>
        </div>
        </ProModalProvider>
        <RoutedToaster position="bottom-center" />
      </HashRouter>
    </Provider>
  )
}

// ── Dark mode toggle API (exposed before mount so Pro can call it) ──
function setDarkMode(force) {
  const isDark = typeof force === 'boolean' ? force : document.documentElement.getAttribute('data-pm-theme') !== 'dark'
  document.documentElement.setAttribute('data-pm-theme', isDark ? 'dark' : 'light')
  const mountEl = document.getElementById(mountId)
  if (mountEl) mountEl.classList.toggle('dark', isDark)
  localStorage.setItem('pm-dark-mode', String(isDark))
}

// ── Expose PM extension APIs for Pro plugin ──────────────
window.PM = {
  // Extension system (React-reactive + WP hooks bridge)
  registerSlot,
  registerFilter,
  applyFilters,
  doAction,
  addAction,
  Slot,
  useFilter,
  useSlotFills,
  injectReducer,
  registerRoute,
  useRegisteredRoutes,
  registerNavItem,
  useRegisteredNavItems,
  store,
  setDarkMode,

  // Free store actions/thunks that pro may need to dispatch
  thunks: { fetchTask, fetchTaskLists, fetchProjectAssignees },

  // Google Workspace: free owns OAuth/token; pro (Calendar/Meet) dispatches these.
  googleWorkspace: {
    fetchStatus: require('@store/googleWorkspaceSlice').fetchStatus,
    getAuthUrl:  require('@store/googleWorkspaceSlice').getAuthUrl,
    disconnect:  require('@store/googleWorkspaceSlice').disconnect,
  },
  actions: { resetProjectState, openTaskSheet, closeTaskSheet, markTaskModified, focusTaskSheet },

  // Free hooks that pro may use (same Redux store context).
  // useApi … useConfirm are whole modules: Pro's webpack externals map its
  // `@hooks/<name>` imports onto them, so both plugins share one client/cache.
  hooks: {
    useProjectAssignees,
    useApi:            require('@hooks/useApi'),
    useProApi:         require('@hooks/useProApi'),
    usePermissions:    require('@hooks/usePermissions'),
    useCurrentProject: require('@hooks/useCurrentProject'),
    useConfirm:        require('@hooks/useConfirm'),
  },

  // Components that pro needs to use (exposed for cross-plugin integration)
  components: {
    UserAvatar,
    CommentCountButton,
    TaskLabelBadges,
    ErrorBoundary,
    AdminRoute,
    ProjectRoute,
    LicenseRoute,
    ManagerRoute,
    BackButton:       require('@components/common/BackButton'),
    FileUploadArea:  require('@components/common/FileUploadArea'),
    CommentAttachment: require('@components/common/CommentAttachment'),
    GoogleDriveAttach: require('@components/google-workspace/GoogleDriveAttach'),
    GoogleDriveCommentButton: require('@components/google-workspace/GoogleDriveCommentButton'),
    CommentLinkActions: require('@components/google-workspace/CommentLinkActions'),
    GoogleDriveStage:  require('@components/google-workspace/GoogleDriveStage'),
    DrivePickerModal:  require('@components/google-workspace/DrivePickerModal'),
    TaskStatusCircle: require('@components/common/TaskStatusCircle'),
    ProBadge:        require('@components/common/ProBadge'),
    ProUpgradeModal: require('@components/common/ProUpgradeModal'),
    LicenseGuard:    require('@components/common/LicenseGuard'),
    NewTaskSheet:    require('@components/my-tasks/MyTasksPage/parts/NewTaskSheet'),
    AttributePicker: require('@components/common/AttributePicker'),
    LoadFailed: require('@components/common/LoadFailed'),
    EmptyState: require('@components/common/EmptyState'),
    TaskDetailSheet: (() => {
      // Wrap component to ensure proper error handling across plugin boundaries
      const WrappedTaskDetailSheet = (props) => {
        try {
          return <TaskDetailSheet {...props} />
        } catch (error) {
          console.error('[PM] TaskDetailSheet error:', error)
          return null
        }
      }
      WrappedTaskDetailSheet.displayName = 'TaskDetailSheet'
      return WrappedTaskDetailSheet
    })()
  },

  // Re-export libraries so Pro uses the SAME instances (no duplicate bundling)
  libs: {
    React,
    ReactDOM: require('react-dom'),
    ReactJsxRuntime: require('react/jsx-runtime'),
    ReactRedux,
    ReactRouterDom,
    ReduxToolkit,
    Sonner: SonnerLib,
  },

  // Re-export shadcn/ui components so pro doesn't need its own copies
  ui: {
    Avatar:       require('@components/ui/avatar'),
    Badge:        require('@components/ui/badge'),
    Button:       require('@components/ui/button'),
    Card:         require('@components/ui/card'),
    Checkbox:     require('@components/ui/checkbox'),
    Calendar:     require('@components/ui/calendar'),
    Command:      require('@components/ui/command'),
    ContextMenu:  require('@components/ui/context-menu'),
    DatePicker:   require('@components/ui/date-picker'),
    Dialog:       require('@components/ui/dialog'),
    DropdownMenu: require('@components/ui/dropdown-menu'),
    Input:        require('@components/ui/input'),
    Label:        require('@components/ui/label'),
    Pagination:   require('@components/ui/pagination'),
    Popover:      require('@components/ui/popover'),
    Progress:     require('@components/ui/progress'),
    RadioGroup:   require('@components/ui/radio-group'),
    ScrollArea:   require('@components/ui/scroll-area'),
    Select:       require('@components/ui/select'),
    Separator:    require('@components/ui/separator'),
    Sheet:        require('@components/ui/sheet'),
    Skeleton:     require('@components/ui/skeleton'),
    Switch:       require('@components/ui/switch'),
    Table:        require('@components/ui/table'),
    Tabs:         require('@components/ui/tabs'),
    Textarea:     require('@components/ui/textarea'),
    Tooltip:      require('@components/ui/tooltip'),
    AlertDialog:  require('@components/ui/alert-dialog'),
    ColorPicker:  require('@components/ui/color-picker'),
    RichTextEditor:         require('@components/common/RichTextEditor'),
    GitHubPreviewContainer: require('@components/common/GitHubPreviewContainer'),
    NotionPreviewContainer: require('@components/common/NotionPreviewContainer'),
    LoomPreviewContainer:   require('@components/common/LoomPreviewContainer'),
  },

  // Shared download-with-progress API (renders the progress popup). Pro routes
  // its CSV/PDF exports through this so users get 0–100% feedback.
  download: {
    file: downloadLib.downloadFile,
    blob: downloadLib.downloadBlob,
    saveBlob: downloadLib.saveBlob,
  },

  // Shared utilities for pro plugin
  utils: {
    urlStrippers: require('@/lib/url-strippers'),
    sanitize: require('@lib/sanitize'),
    pmUtils: require('@lib/pm-utils'),
    googleLinks: require('@lib/google-links'),
    download: downloadLib,
  },

  // Re-export Radix UI primitives so pro uses the SAME context instances.
  // Without this, pro bundles its own Radix and DismissableLayer/FocusScope
  // contexts conflict with free's Sheet — clicks inside pro popovers get eaten.
  radix: {
    Dialog:      require('@radix-ui/react-dialog'),
    Popover:     require('@radix-ui/react-popover'),
    DropdownMenu: require('@radix-ui/react-dropdown-menu'),
    Select:      require('@radix-ui/react-select'),
    Checkbox:    require('@radix-ui/react-checkbox'),
    Switch:      require('@radix-ui/react-switch'),
    RadioGroup:  require('@radix-ui/react-radio-group'),
    Tabs:        require('@radix-ui/react-tabs'),
    Tooltip:     require('@radix-ui/react-tooltip'),
    Avatar:      require('@radix-ui/react-avatar'),
    Label:       require('@radix-ui/react-label'),
    Separator:   require('@radix-ui/react-separator'),
    ScrollArea:  require('@radix-ui/react-scroll-area'),
    Progress:    require('@radix-ui/react-progress'),
    Slot:        require('@radix-ui/react-slot'),
    ContextMenu: require('@radix-ui/react-context-menu'),
  },
}

// Mount immediately — no deferred mount needed.
const mountId = (typeof PM_Vars !== 'undefined' && PM_Vars.id) ? PM_Vars.id : 'wedevs-pm'
const el = document.getElementById(mountId)

if (el) {
  // ── Dark mode detection ──────────────────────────────────────────────────
  // Priority: WP admin color scheme → system prefers-color-scheme.
  // WP sets data-js="color-scheme-dark" on <html> when user picks a dark scheme.
  // data-pm-theme set on <html> so :root vars apply globally (covers Radix portals).
  // .dark class set on mount el so Tailwind dark: utilities work inside the app.
  function applyDarkMode() {
    const stored = localStorage.getItem('pm-dark-mode')
    const isDark = stored === 'true'
    document.documentElement.setAttribute('data-pm-theme', isDark ? 'dark' : 'light')
    el.classList.toggle('dark', isDark)
  }

  applyDarkMode()

  const root = createRoot(el)
  root.render(
    <React.StrictMode>
      <ErrorBoundary>
        <App />
      </ErrorBoundary>
    </React.StrictMode>
  )
}
