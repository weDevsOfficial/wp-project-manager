import { __, _n, sprintf } from '@wordpress/i18n';
import React, { useEffect, useCallback, useState, useRef } from 'react'
import { useNavigate, useLocation, useSearchParams } from 'react-router-dom'
import { useAppDispatch, useAppSelector } from '@store/index'
import { openTaskSheet, closeTaskSheet, fetchTask, updateTask, changeTaskStatus, addTaskComment, updateTaskComment, deleteTaskComment, deleteTask, markTaskModified, setCommentReplies, focusTaskSheet } from '@store/tasksSlice'
import { toggleTaskInList, removeTaskFromList } from '@store/taskListsSlice'
import { useApi } from '@hooks/useApi'
import { cn } from '@lib/utils'
import { useToast } from '@hooks/useToast'
import { usePermissions } from '@hooks/usePermissions'
import { useCurrentProject, useProjectLoadFailed } from '@hooks/useCurrentProject'
import { attributeChipClass, attributePillClass } from '@components/common/AttributePicker'
import { EmptyState } from '@components/common/EmptyState'
import { useConfirm } from '@hooks/useConfirm'
import {
  Dialog,
  DialogContent,
  DialogTitle,
} from '@components/ui/dialog'
import { Button } from '@components/ui/button'
import { Input } from '@components/ui/input'
import RichTextEditor from '@components/common/RichTextEditor'
import GitHubPreviewContainer from '@components/common/GitHubPreviewContainer'
import NotionPreviewContainer from '@components/common/NotionPreviewContainer'
import LoomPreviewContainer from '@components/common/LoomPreviewContainer'
import { decorateIntegrationLinks } from '@/lib/url-strippers'
import { decorateGoogleLinks } from '@lib/google-links'
import { renderRichText } from '@lib/markdown'
import FileUploadArea from '@components/common/FileUploadArea'
import CommentAttachment from '@components/common/CommentAttachment'
import { CommentReplies } from '@components/common/CommentReplies'
import CommentLinkActions from '@components/google-workspace/CommentLinkActions'
import TaskStatusCircle from '@components/common/TaskStatusCircle'
import NotifyUsers from '@components/common/NotifyUsers'
import { CopyMarkdownButton } from '@components/common/CopyMarkdownButton'
import { UserAvatar } from '@components/common/UserAvatar'
import { Separator } from '@components/ui/separator'
import { Skeleton } from '@components/ui/skeleton'
import { DatePicker } from '@components/ui/date-picker'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@components/ui/dropdown-menu'
import { Settings2, Calendar, CalendarRange, CalendarClock, User, UserPlus, Users, Check, Maximize2, Minimize2, MoreHorizontal, Trash2, Link2, X, Plus, FolderKanban, Pencil, FileText, Loader2, Video, ListChecks, MessageSquare, Activity, AlertCircle, RefreshCw } from 'lucide-react'
import { DriveMonoGlyph } from '@components/google-workspace/GoogleIcons'
import {
  isTaskComplete,
  formatPmDate,
  formatPmDateTime,
  extractDateStr,
} from '@lib/pm-utils'
import { parseActivityMessage } from './utils'
import { resolveActivityUrl } from '@lib/activity-links'
import TaskPrivacyField from './parts/fields/TaskPrivacyField'
import TaskEstimationField from './parts/fields/TaskEstimationField'
import TaskTypeField from './parts/fields/TaskTypeField'
import TaskPriorityField from './parts/fields/TaskPriorityField'
import MilestoneField from './parts/fields/MilestoneField'
import ProInlineProperties from './parts/ProInlineProperties'
import ProSubtasksSection from './parts/ProSubtasksSection'
import ProBadge from '@components/common/ProBadge'

function extractMentionedUsers(html) {
  const parser = new DOMParser()
  const doc = parser.parseFromString(html, 'text/html')
  const ids = []
  doc.querySelectorAll('span[data-type="mention"][data-id]').forEach(el => {
    const id = el.getAttribute('data-id')
    if (id && !ids.includes(id)) ids.push(id)
  })
  return ids.join(',')
}

// The Google Drive Picker renders its own overlay outside this sheet's DOM.
// Treat clicks/focus on it as "inside" so the task sheet stays open while
// the user picks a file (only the X / Esc should close the sheet).
function isGooglePickerInteraction(e) {
  // While the Picker session is active, never let an outside interaction close
  // the sheet (the Picker overlay lives outside this DOM and its focus/pointer
  // events would otherwise dismiss the task).
  if (typeof window !== 'undefined' && window.__pmGooglePickerOpen) return true
  const t = e?.detail?.originalEvent?.target || e?.target
  if (!t || typeof t.closest !== 'function') return false
  return !!t.closest('.picker-dialog, .picker-dialog-bg, .picker, .picker-dialog-content')
}

// Same two columns, same row heights as the loaded sheet, so the content
// replaces the placeholder in place instead of popping in.
function TaskSheetSkeleton() {
  return (
    <div className="flex flex-1 min-h-0 flex-col" aria-busy="true">
      <div className="flex items-center gap-2 px-4 py-2.5 pr-14 shrink-0">
        <Skeleton className="h-5 w-40" />
      </div>
      <div className="flex flex-1 min-h-0 max-md:flex-col">
        <aside className="w-80 shrink-0 border-r border-border/60 px-4 py-5 space-y-3 max-md:w-full max-md:border-r-0">
          <Skeleton className="h-6 w-3/4" />
          <Skeleton className="h-4 w-1/3" />
          <div className="pt-3 space-y-2.5">
            {Array.from({ length: 8 }).map((_, i) => (
              <div key={i} className="flex items-center gap-3">
                <Skeleton className="h-4 w-24 shrink-0" />
                <Skeleton className="h-6 w-28" />
              </div>
            ))}
          </div>
        </aside>
        <div className="flex-1 min-w-0 px-6 py-5 space-y-5">
          <div className="space-y-2">
            <Skeleton className="h-3.5 w-28" />
            <Skeleton className="h-4 w-full" />
            <Skeleton className="h-4 w-11/12" />
            <Skeleton className="h-4 w-2/3" />
          </div>
          <Skeleton className="h-9 w-64" />
          <div className="space-y-4">
            {Array.from({ length: 3 }).map((_, i) => (
              <div key={i} className="flex gap-2.5">
                <Skeleton className="h-7 w-7 rounded-full shrink-0" />
                <div className="flex-1 space-y-2">
                  <Skeleton className="h-3.5 w-40" />
                  <Skeleton className="h-4 w-full" />
                  <Skeleton className="h-4 w-4/5" />
                </div>
              </div>
            ))}
          </div>
        </div>
      </div>
    </div>
  )
}

export default function TaskDetailSheet() {
  const dispatch = useAppDispatch()
  const navigate = useNavigate()
  const location = useLocation()
  const api = useApi()
  const prePathRef = useRef(null)
  const toast = useToast()
  const [ConfirmDialog, confirm] = useConfirm()
  const { currentTask, taskSheetOpen, loading, saving, sheetFocus } = useAppSelector(s => s.tasks)
  const tabsRef = useRef(null)
  const storeProjectId = useAppSelector(s => s.taskLists.projectId)

  const projectId = storeProjectId || currentTask?.project_id || currentTask?.project?.id
  const isProContext = !storeProjectId && (currentTask?.project_id || currentTask?.project?.id)
  const project = useCurrentProject(projectId)
  const projectLoadFailed = useProjectLoadFailed(projectId)
  const { canEditTask, canEditComment, userCan, isPro, isAdmin, canManage } = usePermissions(project)
  const canEditCurrentTask = currentTask ? canEditTask(currentTask) : false

  const [editingTitle, setEditingTitle] = useState(false)
  const [title, setTitle] = useState('')
  const [fullscreen, setFullscreen] = useState(false)
  const [editingDesc, setEditingDesc] = useState(false)
  const [description, setDescription] = useState('')
  const [savingDesc, setSavingDesc] = useState(false)
  const [togglingStatus, setTogglingStatus] = useState(false)
  const [savingDates, setSavingDates] = useState(false)
  const [deletingCommentId, setDeletingCommentId] = useState(null)
  const [deletingTask, setDeletingTask] = useState(false)

  const [editingDates, setEditingDates] = useState(false)
  const [startDate, setStartDate] = useState('')
  const [dueDate, setDueDate] = useState('')

  const [showAssigneeSearch, setShowAssigneeSearch] = useState(false)
  const assigneeBoxRef = useRef(null)
  const [assigneeQuery, setAssigneeQuery] = useState('')

  const [newComment, setNewComment] = useState('')
  const [submittingComment, setSubmittingComment] = useState(false)
  const [commentFiles, setCommentFiles] = useState([])
  const [commentNotifyUsers, setCommentNotifyUsers] = useState([])
  const [editingCommentId, setEditingCommentId] = useState(null)
  const [editCommentText, setEditCommentText] = useState('')
  const [editCommentNewFiles, setEditCommentNewFiles] = useState([])
  const [editCommentDeletedFileIds, setEditCommentDeletedFileIds] = useState([])
  const [savingEditComment, setSavingEditComment] = useState(false)

  const [activities, setActivities] = useState([])
  const [showActivities, setShowActivities] = useState(false)
  const [loadingActivities, setLoadingActivities] = useState(false)
  const [activityTotal, setActivityTotal] = useState(0)
  // Tab kept in the URL as ?tab= so a task can be linked straight to its
  // comments or activities. A query param rather than a path segment: the
  // sheet opens from several different task routes.
  const [searchParams, setSearchParams] = useSearchParams()
  const tabParam = searchParams.get('tab')
  const detailTab = ['subtasks', 'comments', 'activities'].includes(tabParam) ? tabParam : 'comments'
  const setDetailTab = (key) => {
    const next = new URLSearchParams(searchParams)
    if (key === 'comments') { next.delete('tab') } else { next.set('tab', key) }
    setSearchParams(next, { replace: true })
  }

  useEffect(() => {
    if (currentTask) {
      setTitle(currentTask.title)
      setDescription(currentTask.description?.content ?? '')
      setStartDate(extractDateStr(currentTask.start_at) || '')
      setDueDate(extractDateStr(currentTask.due_date) || '')
    }
  }, [currentTask])

  const [loadFailed, setLoadFailed] = useState(false)
  const [retryCount, setRetryCount] = useState(0)
  const retryLoad = useCallback(() => setRetryCount(c => c + 1), [])

  useEffect(() => {
    if (taskSheetOpen && currentTask && projectId) {
      setLoadFailed(false)
      dispatch(fetchTask({ projectId, taskId: currentTask.id })).then((action) => {
        if (action?.type?.endsWith('/rejected')) setLoadFailed(true)
      })
    }
  }, [taskSheetOpen, currentTask?.id, projectId, isProContext, dispatch, retryCount])

  const lastPushedPathRef = useRef(null)

  useEffect(() => {
    const taskId = currentTask?.id
    const taskListId = currentTask?.task_list_id || currentTask?.task_list?.data?.id
    const pid = projectId

    if (!taskSheetOpen) {
      const isOnTaskUrl = /\/tasks\/\d+$/.test(location.pathname)
      if (prePathRef.current !== null && isOnTaskUrl) {
        const restore = prePathRef.current
        prePathRef.current = null
        lastPushedPathRef.current = null
        navigate(restore, { replace: true })
      } else if (lastPushedPathRef.current && isOnTaskUrl) {
        let fallback = location.pathname.replace(/\/tasks\/\d+$/, '')
        const sprintProjectMatch = fallback.match(/^\/sprints\/projects\/\d+$/)
        if (sprintProjectMatch) fallback = '/sprints'
        lastPushedPathRef.current = null
        navigate(fallback, { replace: true })
      } else {
        prePathRef.current = null
        lastPushedPathRef.current = null
      }
      return
    }

    if (!taskId || !pid) return

    // Navigating to another project while a sheet is open: close it instead of
    // rewriting the URL back to the open task's project, which used to bounce
    // the user into the previously visited project.
    const onOtherProjectMatch = location.pathname.match(/^\/projects\/(\d+)(?:\/|$)/)
    if (onOtherProjectMatch && String(onOtherProjectMatch[1]) !== String(pid)) {
      dispatch(closeTaskSheet())
      return
    }

    const onSingleListMatch = location.pathname.match(/^\/projects\/(\d+)\/task-lists\/(\d+)(?:\/|$)/)
    const onTaskListsOverview = /^\/projects\/(\d+)\/task-lists(?:\/|$)/.test(location.pathname) && !onSingleListMatch
    const onKanbanMatch = location.pathname.match(/^\/projects\/(\d+)\/kanban(?:\/|$)/)
    const onGanttMatch = location.pathname.match(/^\/projects\/(\d+)\/gantt(?:\/|$)/)
    const onMilestonesMatch = location.pathname.match(/^\/projects\/(\d+)\/milestones(?:\/|$)/)
    const onSprintMatch = /^\/sprints(?:\/|$)/.test(location.pathname)

    let target = null
    if (onSingleListMatch && String(onSingleListMatch[1]) === String(pid)) {
      const urlListId = onSingleListMatch[2]
      const useListId = (taskListId && String(taskListId) !== String(urlListId)) ? taskListId : urlListId
      target = `/projects/${pid}/task-lists/${useListId}/tasks/${taskId}`
    } else if (onTaskListsOverview) {
      target = `/projects/${pid}/task-lists/tasks/${taskId}`
    } else if (onKanbanMatch && String(onKanbanMatch[1]) === String(pid)) {
      target = `/projects/${pid}/kanban/tasks/${taskId}`
    } else if (onGanttMatch && String(onGanttMatch[1]) === String(pid)) {
      target = `/projects/${pid}/gantt/tasks/${taskId}`
    } else if (onMilestonesMatch && String(onMilestonesMatch[1]) === String(pid)) {
      target = `/projects/${pid}/milestones/tasks/${taskId}`
    } else if (onSprintMatch) {
      target = `/sprints/projects/${pid}/tasks/${taskId}`
    }

    if (!target) return

    if (location.pathname === target) {
      lastPushedPathRef.current = target
      return
    }

    if (lastPushedPathRef.current && location.pathname !== lastPushedPathRef.current) {
      dispatch(closeTaskSheet())
      return
    }

    if (prePathRef.current === null) {
      prePathRef.current = location.pathname + location.search
    }
    lastPushedPathRef.current = target
    navigate(target, { replace: true })
  }, [taskSheetOpen, currentTask?.id, currentTask?.task_list_id, projectId, location.pathname, location.search, navigate, dispatch])


  const assignees = currentTask
    ? (Array.isArray(currentTask.assignees) ? currentTask.assignees : (currentTask.assignees?.data) ?? [])
    : []
  const comments = useAppSelector(s => s.tasks.taskComments)
  // Subtasks live in a Pro slice that only loads once its tab is opened, so take
  // the count off the task itself. Every subtask mutation refetches the task.
  const subtaskCount = parseInt(currentTask?.meta?.total_sub_task) || 0
  const complete = currentTask ? isTaskComplete(currentTask.status) : false

  const handleClose = useCallback((open) => {
    if (!open) {
      dispatch(closeTaskSheet())
      setFullscreen(false)
      setEditingDates(false)
      setShowAssigneeSearch(false)
      setShowActivities(false)
      setActivityTotal(0)
      setNewComment('')
      // Drop ?tab= with the sheet so the next task opens on comments.
      setSearchParams((prev) => {
        const next = new URLSearchParams(prev)
        next.delete('tab')
        return next
      }, { replace: true })
    }
  }, [dispatch, setSearchParams])

  const handleTitleSave = useCallback(async () => {
    if (!currentTask || !projectId || title === currentTask.title) {
      setEditingTitle(false)
      return
    }
    try {
      await dispatch(updateTask({ projectId, taskId: currentTask.id, data: { title } })).unwrap()
    } catch {
      toast.error(__('Failed to update title', 'wedevs-project-manager'))
      setTitle(currentTask.title)
    }
    setEditingTitle(false)
  }, [dispatch, projectId, currentTask, title, toast, __])

  const handleDescSave = useCallback(async () => {
    if (savingDesc || !currentTask || !projectId) return
    setSavingDesc(true)
    try {
      await dispatch(updateTask({ projectId, taskId: currentTask.id, data: { description } })).unwrap()
      toast.success(__('Description updated', 'wedevs-project-manager'))
      setEditingDesc(false)
    } catch {
      toast.error(__('Failed to update description', 'wedevs-project-manager'))
    }
    setSavingDesc(false)
  }, [dispatch, projectId, currentTask, description, toast, __, savingDesc])

  const handleDescCancel = useCallback(() => {
    setDescription(currentTask?.description?.html || currentTask?.description?.content || '')
    setEditingDesc(false)
  }, [currentTask])

  const handleToggleStatus = useCallback(async () => {
    if (togglingStatus || !currentTask || !projectId) return
    setTogglingStatus(true)
    const newStatus = isTaskComplete(currentTask.status) ? 0 : 1
    dispatch(toggleTaskInList({ listId: currentTask.task_list_id, taskId: currentTask.id, newStatus }))
    try {
      await dispatch(changeTaskStatus({ projectId, taskId: currentTask.id, status: newStatus })).unwrap()
      toast.success(newStatus === 1 ? __('Task completed', 'wedevs-project-manager') : __('Task reopened', 'wedevs-project-manager'))
    } catch {
      toast.error(__('Failed to update status', 'wedevs-project-manager'))
    } finally {
      setTogglingStatus(false)
    }
  }, [dispatch, projectId, currentTask, toast, __, togglingStatus])

  const handleDateSave = useCallback(async () => {
    if (savingDates || !currentTask || !projectId || !canEditCurrentTask) return
    // Local validation: due date can't be before start date.
    if (startDate && dueDate && dueDate < startDate) {
      toast.warning(__('Due date cannot be earlier than the start date', 'wedevs-project-manager'))
      return
    }
    setSavingDates(true)
    try {
      await dispatch(updateTask({
        projectId, taskId: currentTask.id,
        // An empty string clears the date; a missing key keeps the stored one.
        data: { start_at: startDate || '', due_date: dueDate || '' },
      })).unwrap()
      toast.success(__('Dates updated', 'wedevs-project-manager'))
      setEditingDates(false)
    } catch {
      toast.error(__('Failed to update dates', 'wedevs-project-manager'))
    } finally {
      setSavingDates(false)
    }
  }, [dispatch, projectId, currentTask, startDate, dueDate, toast, __, canEditCurrentTask, savingDates])

  useEffect(() => {
    if (!canEditCurrentTask) setEditingDates(false)
  }, [canEditCurrentTask, currentTask?.id])

  useEffect(() => {
    setShowAssigneeSearch(false)
    setAssigneeQuery('')
  }, [currentTask?.id])

  useEffect(() => {
    if (!showAssigneeSearch) return
    const close = () => { setShowAssigneeSearch(false); setAssigneeQuery('') }
    const onDown = (e) => { if (assigneeBoxRef.current && !assigneeBoxRef.current.contains(e.target)) close() }
    // Removing a chip unmounts its button and drops focus to <body>, so Escape is caught here, not on the input.
    const onKey = (e) => { if (e.key === 'Escape') close() }
    document.addEventListener('mousedown', onDown)
    document.addEventListener('keydown', onKey)
    return () => {
      document.removeEventListener('mousedown', onDown)
      document.removeEventListener('keydown', onKey)
    }
  }, [showAssigneeSearch])

  const projectMembers = project?.assignees?.data ?? []
  const membersLoading = Boolean(projectId) && !project && !projectLoadFailed
  const filteredMembers = assigneeQuery.trim().length === 0
    ? projectMembers
    : projectMembers.filter(u => (u.display_name || '').toLowerCase().includes(assigneeQuery.toLowerCase()))

  // The update endpoint replaces the whole assignee list, so two quick clicks
  // each built from the same stale list dropped the first change. Changes are
  // queued, and every request sends the latest intended list.
  const pendingAssigneesRef = useRef(null)
  const assigneeQueueRef = useRef(Promise.resolve())
  useEffect(() => { pendingAssigneesRef.current = null }, [currentTask?.id])

  const saveAssignees = useCallback((nextIds) => {
    pendingAssigneesRef.current = nextIds
    const taskId = currentTask.id
    const run = assigneeQueueRef.current.then(async () => {
      const ids = pendingAssigneesRef.current ?? nextIds
      await dispatch(updateTask({
        projectId, taskId,
        data: { assignees: ids.length > 0 ? ids : [-1] },
      })).unwrap()
    })
    assigneeQueueRef.current = run.catch(() => {})
    return run.then(
      () => {
        if (pendingAssigneesRef.current === nextIds) pendingAssigneesRef.current = null
        dispatch(fetchTask({ projectId, taskId }))
      },
      (e) => {
        pendingAssigneesRef.current = null
        dispatch(fetchTask({ projectId, taskId }))
        throw e
      }
    )
  }, [dispatch, projectId, currentTask])

  const currentAssigneeIds = useCallback(
    () => pendingAssigneesRef.current ?? assignees.map(a => a.assigned_to ?? a.id),
    [assignees]
  )

  const handleAddAssignee = useCallback(async (user) => {
    if (!currentTask || !projectId) return
    const existingIds = currentAssigneeIds()
    if (existingIds.includes(user.id)) return
    try {
      await saveAssignees([...existingIds, user.id])
      toast.success(
        __('Assignee added', 'wedevs-project-manager'),
        sprintf(/* translators: %s is the name of the user assigned to the task. */ __('%s was assigned to this task.', 'wedevs-project-manager'), user.display_name),
        { user }
      )
    } catch {
      toast.error(__('Failed to add assignee', 'wedevs-project-manager'))
    }
    setAssigneeQuery('')
    setShowAssigneeSearch(false)
  }, [projectId, currentTask, currentAssigneeIds, saveAssignees, toast, __])

  const handleRemoveAssignee = useCallback(async (userId) => {
    if (!currentTask || !projectId) return
    const removedUser = projectMembers.find(u => parseInt(u.id) === parseInt(userId))
    const removedName = removedUser?.display_name
    const remainingIds = currentAssigneeIds().filter(id => parseInt(id) !== parseInt(userId))
    try {
      await saveAssignees(remainingIds)
      toast.success(
        __('Assignee removed', 'wedevs-project-manager'),
        removedName
          ? sprintf(/* translators: %s is the name of the user removed from the task. */ __('%s was removed from this task.', 'wedevs-project-manager'), removedName)
          : undefined,
        removedUser ? { user: removedUser } : undefined
      )
    } catch {
      toast.error(__('Failed to remove assignee', 'wedevs-project-manager'))
    }
  }, [projectId, currentTask, currentAssigneeIds, saveAssignees, projectMembers, toast, __])

  // Comment writes add activity rows server-side; the feed loader is defined
  // further down, so the handlers reach it through this ref.
  const reloadActivities = useRef(() => {})

  const handleSubmitComment = useCallback(async () => {
    if (submittingComment || !currentTask || !projectId || !newComment.trim()) return
    setSubmittingComment(true)
    const mentionedUsers = extractMentionedUsers(newComment)
    try {
      if (commentFiles.length > 0) {
        const formData = new FormData()
        formData.append('content', newComment)
        formData.append('commentable_id', currentTask.id)
        formData.append('commentable_type', 'task')
        formData.append('mentioned_users', mentionedUsers)
        commentNotifyUsers.forEach(id => formData.append('notify_users[]', String(id)))
        formData.append('project_id', projectId)
        commentFiles.forEach(f => formData.append('files[]', f))
        await api.upload(`projects/${projectId}/comments`, formData)
        dispatch(fetchTask({ projectId, taskId: currentTask.id }))
      } else {
        await dispatch(addTaskComment({ projectId, taskId: currentTask.id, content: newComment, mentionedUsers, notifyUsers: commentNotifyUsers })).unwrap()
      }
      setNewComment('')
      setCommentFiles([])
      setCommentNotifyUsers([])
      toast.success(__('Comment added', 'wedevs-project-manager'))
      reloadActivities.current()
    } catch (err) {
      // Show the server's reason (for example the file size limit).
      toast.error(__('Failed to add comment', 'wedevs-project-manager'), typeof err === 'string' ? err : err?.message)
    }
    setSubmittingComment(false)
  }, [dispatch, projectId, currentTask, newComment, commentFiles, commentNotifyUsers, api, toast, __, submittingComment])

  const startEditComment = useCallback((c) => {
    setEditingCommentId(c.id)
    setEditCommentText(c.content || '')
    setEditCommentNewFiles([])
    setEditCommentDeletedFileIds([])
  }, [])

  const cancelEditComment = useCallback(() => {
    setEditingCommentId(null)
    setEditCommentText('')
    setEditCommentNewFiles([])
    setEditCommentDeletedFileIds([])
  }, [])

  const markDeleteExistingFile = useCallback((fileId) => {
    setEditCommentDeletedFileIds(prev =>
      prev.includes(fileId) ? prev : [...prev, fileId]
    )
  }, [])

  const handleUpdateComment = useCallback(async () => {
    if (savingEditComment || !editCommentText.trim() || !editingCommentId || !projectId) return
    setSavingEditComment(true)
    try {
      const mentionedUsers = extractMentionedUsers(editCommentText)
      await dispatch(updateTaskComment({
        projectId,
        commentId: editingCommentId,
        content: editCommentText.trim(),
        mentionedUsers,
        files: editCommentNewFiles,
        filesToDelete: editCommentDeletedFileIds,
      })).unwrap()
      if (currentTask?.id) {
        dispatch(fetchTask({ projectId, taskId: currentTask.id }))
      }
      cancelEditComment()
      toast.success(__('Comment updated', 'wedevs-project-manager'))
      reloadActivities.current()
    } catch (err) {
      // Show the server's reason (for example the file size limit).
      toast.error(__('Failed to update comment', 'wedevs-project-manager'), typeof err === 'string' ? err : err?.message)
    }
    setSavingEditComment(false)
  }, [dispatch, projectId, editingCommentId, editCommentText, editCommentNewFiles, editCommentDeletedFileIds, currentTask?.id, toast, __, cancelEditComment, savingEditComment])

  const handleDeleteComment = useCallback(async (commentId) => {
    if (deletingCommentId || !projectId) return
    const replyCount = comments.find(c => c.id === commentId)?.replies?.data?.length ?? 0
    if (replyCount > 0) {
      const ok = await confirm(
        sprintf(_n('This comment has %d reply. Deleting the comment deletes the reply too.', 'This comment has %d replies. Deleting the comment deletes the replies too.', replyCount, 'wedevs-project-manager'), replyCount),
        __('Delete comment?', 'wedevs-project-manager')
      )
      if (!ok) return
    }
    setDeletingCommentId(commentId)
    try {
      await dispatch(deleteTaskComment({ projectId, commentId, taskId: currentTask?.id })).unwrap()
      toast.success(__('Comment deleted', 'wedevs-project-manager'))
      reloadActivities.current()
    } catch {
      toast.error(__('Failed to delete comment', 'wedevs-project-manager'))
    } finally {
      setDeletingCommentId(null)
    }
  }, [dispatch, projectId, comments, confirm, toast, __, deletingCommentId])

  const handleRepliesChange = useCallback((commentId, replies) => {
    dispatch(setCommentReplies({ commentId, replies }))
    reloadActivities.current()
  }, [dispatch])

  const handleLoadActivities = useCallback(async () => {
    if (!currentTask || !projectId) return
    setShowActivities(true)
    setLoadingActivities(true)
    try {
      const res = await api.post(`projects/${projectId}/tasks/${currentTask.id}/activity`, { per_page: 20 })
      setActivities(res.data ?? [])
      // The badge must show how many activities exist, not how many this page
      // returned, so take the count from pagination rather than the array.
      setActivityTotal(res.meta?.pagination?.total ?? 0)
    } catch { setActivities([]); setActivityTotal(0) }
    setLoadingActivities(false)
  }, [api, projectId, currentTask])
  reloadActivities.current = handleLoadActivities

  // A comment count or "Comments" menu item opened the sheet: show the
  // Comments tab and bring it into view, once the sheet content is there.
  useEffect(() => {
    if (!taskSheetOpen || sheetFocus !== 'comments' || !currentTask || loading) return
    if (detailTab !== 'comments') setDetailTab('comments')
    const timer = setTimeout(() => {
      if (!tabsRef.current) return // still rendering: the effect runs again
      tabsRef.current.scrollIntoView({ block: 'start' })
      dispatch(focusTaskSheet(null))
    }, 50)
    return () => clearTimeout(timer)
  }, [taskSheetOpen, sheetFocus, currentTask?.id, loading]) // eslint-disable-line react-hooks/exhaustive-deps

  // A task edit writes a new activity server-side, so refresh the feed when a
  // save completes. `saving` going true then false is the edge every mutation
  // passes through, which the sticky taskModifiedInSheet flag is not.
  const prevSaving = useRef(false)
  useEffect(() => {
    if (prevSaving.current && !saving && taskSheetOpen && currentTask && projectId) {
      handleLoadActivities()
    }
    prevSaving.current = saving
  }, [saving, taskSheetOpen, currentTask?.id, projectId]) // eslint-disable-line react-hooks/exhaustive-deps

  // The Activities tab badge read activities.length, which is empty until the
  // tab is clicked, so the count only appeared after the first click. Load once
  // when the sheet opens so the badge is right straight away, which also means
  // the tab opens populated instead of spinning.
  useEffect(() => {
    if (taskSheetOpen && currentTask && projectId && !showActivities) {
      handleLoadActivities()
    }
  }, [taskSheetOpen, currentTask?.id, projectId]) // eslint-disable-line react-hooks/exhaustive-deps

  // Opening the sheet straight on ?tab=activities has no click to hang the
  // fetch off, so the feed stayed empty until the tab was clicked again.
  useEffect(() => {
    if (detailTab === 'activities' && !showActivities && currentTask && projectId) {
      handleLoadActivities()
    }
  }, [detailTab, showActivities, currentTask, projectId, handleLoadActivities])

  const handleDelete = useCallback(async () => {
    if (deletingTask || !currentTask || !projectId) return
    const ok = await confirm(__('Are you sure you want to delete this task?', 'wedevs-project-manager'), __('Delete Task', 'wedevs-project-manager'))
    if (!ok) return
    setDeletingTask(true)
    // Delete before closing: every page behind the sheet refetches the moment
    // it closes with a change, and that request used to reach the server
    // before the delete did, so the task came straight back into the list.
    try {
      await dispatch(deleteTask({ projectId, taskId: currentTask.id })).unwrap()
    } catch {
      toast.error(__('Failed to delete task', 'wedevs-project-manager'))
      return
    } finally {
      setDeletingTask(false)
    }
    dispatch(removeTaskFromList({ listId: currentTask.task_list_id, taskId: currentTask.id }))
    dispatch(markTaskModified())
    dispatch(closeTaskSheet())
    toast.success(__('Task deleted', 'wedevs-project-manager'))
  }, [dispatch, projectId, currentTask, toast, __, confirm, deletingTask])

  const handleCopyLink = useCallback(async () => {
    const listId = currentTask?.task_list_id || currentTask?.task_list?.data?.id
    const taskId = currentTask?.id
    const hashPath = listId
      ? `#/projects/${projectId}/task-lists/${listId}/tasks/${taskId}`
      : `#/projects/${projectId}/task-lists/tasks/${taskId}`
    const url = `${window.location.origin}${window.location.pathname}${window.location.search}${hashPath}`
    try {
      await navigator.clipboard.writeText(url)
      toast.success(__('Link copied', 'wedevs-project-manager'))
    } catch {
      try {
        const el = document.createElement('textarea')
        el.value = url
        el.style.position = 'fixed'
        el.style.opacity = '0'
        document.body.appendChild(el)
        el.select()
        document.execCommand('copy')
        document.body.removeChild(el)
        toast.success(__('Link copied', 'wedevs-project-manager'))
      } catch {
        toast.error(__('Could not copy link', 'wedevs-project-manager'))
      }
    }
  }, [projectId, currentTask, toast, __])

  return (
    <>
    <ConfirmDialog />
    <Dialog open={taskSheetOpen} onOpenChange={handleClose}>
      <DialogContent
        data-pm-dialog
        data-testid="pm-task-sheet"
        className={cn(
          'flex flex-col gap-0 overflow-hidden p-0 border-pm-border ',
          fullscreen ? 'w-[98vw] max-w-[98vw] h-[96vh]' : 'w-[95vw] max-w-6xl h-[88vh]',
        )}
        onPointerDownOutside={(e) => { if (isGooglePickerInteraction(e)) e.preventDefault() }}
        onInteractOutside={(e) => { if (isGooglePickerInteraction(e)) e.preventDefault() }}
        onFocusOutside={(e) => { if (isGooglePickerInteraction(e)) e.preventDefault() }}
        onEscapeKeyDown={(e) => {
          // Escape inside a text field belongs to that field (cancel the title
          // rename, clear the assignee search); it used to also close the whole
          // sheet, which threw away whatever was being typed.
          // Same for a hand-made dropdown that is open: Escape closes the menu, not the sheet.
          const el = e.target
          if (el && typeof el.closest === 'function' && el.closest('input, textarea, [contenteditable="true"]')) e.preventDefault()
          // Checked on the document too: Safari leaves focus on <body> after clicking a button.
          else if (document.querySelector('[data-pm-inline-menu="open"]')) e.preventDefault()
        }}
      >
        <DialogTitle className="sr-only">{currentTask?.title || __('Task details', 'wedevs-project-manager')}</DialogTitle>
        {!currentTask?.title ? (
          loadFailed ? (
            <div className="flex flex-1 flex-col items-center justify-center gap-3 py-20 px-6 text-center">
              <span className="flex h-11 w-11 items-center justify-center rounded-full bg-destructive/10">
                <AlertCircle className="h-6 w-6 text-destructive" />
              </span>
              <p className="text-sm text-pm-text-primary font-medium">{__('This task could not be loaded.', 'wedevs-project-manager')}</p>
              <p className="text-[13px] text-pm-text-muted">{__('It may have been deleted, or you may not have access to it.', 'wedevs-project-manager')}</p>
              <Button size="sm" variant="outline" className="h-11 text-sm gap-1.5" onClick={retryLoad}>
                <RefreshCw className="h-4 w-4" />{__('Try again', 'wedevs-project-manager')}
              </Button>
            </div>
          ) : (
            <TaskSheetSkeleton />
          )
        ) : currentTask ? (
          <>
            {/* Toolbar (built-in close button sits top-right) */}
            <div className="flex items-center gap-1 px-4 py-2.5 pr-14 shrink-0">
              <button
                type="button"
                onClick={() => setFullscreen(v => !v)}
                className="p-1.5 rounded-md hover:bg-muted text-pm-text-muted hover:text-pm-text-primary"
                title={fullscreen ? __('Exit full screen', 'wedevs-project-manager') : __('Full screen', 'wedevs-project-manager')}
              >
                {fullscreen ? <Minimize2 className="h-4 w-4" /> : <Maximize2 className="h-4 w-4" />}
              </button>
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <button data-testid="pm-task-sheet-actions"aria-label={__('Task actions','wedevs-project-manager')} className="p-1.5 rounded-md hover:bg-muted text-pm-text-muted hover:text-pm-text-primary">
                    <MoreHorizontal className="h-4 w-4" />
                  </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start">
                  <DropdownMenuItem onClick={handleCopyLink}>
                    <Link2 className="h-4 w-4 mr-2" />{__('Copy Link', 'wedevs-project-manager')}
                  </DropdownMenuItem>
                  {canEditTask(currentTask) && (
                    <DropdownMenuItem className="text-destructive focus:text-destructive" onClick={handleDelete} disabled={deletingTask}>
                      <Trash2 className="h-4 w-4 mr-2" />{__('Delete', 'wedevs-project-manager')}
                    </DropdownMenuItem>
                  )}
                </DropdownMenuContent>
              </DropdownMenu>
            </div>

            <Separator />

            {/* Two-column body */}
            <div className="flex flex-1 min-h-0 max-md:flex-col max-md:overflow-y-auto">

            {/* LEFT — task header + properties */}
            <aside className="w-[400px] shrink-0 overflow-y-auto border-r border-pm-border px-5 py-4 space-y-2.5 max-md:w-full max-md:overflow-visible max-md:border-r-0 max-md:border-b">
              <div className="space-y-1.5 px-2">
                <div className="flex items-center gap-2 text-[13px] text-muted-foreground min-w-0">
                  {(currentTask.project?.data?.title || currentTask.project?.title) && (
                    <button
                      type="button"
                      onClick={() => {
                        const pid = currentTask.project?.data?.id || currentTask.project?.id || projectId
                        dispatch(closeTaskSheet())
                        navigate(`/projects/${pid}/task-lists`)
                      }}
                      className="inline-flex items-center gap-1.5 text-sm font-semibold text-pm-accent hover:text-pm-accent/80 truncate min-w-0"
                      title={currentTask.project?.data?.title || currentTask.project?.title}
                    >
                      <FolderKanban className="h-4 w-4 shrink-0" />
                      {currentTask.project?.data?.title || currentTask.project?.title}
                    </button>
                  )}
                  <span className="font-mono text-[12px] text-muted-foreground/60">#{currentTask.id}</span>
                </div>
                <div className="flex items-center gap-3">
                  <button type="button" onClick={handleToggleStatus} disabled={togglingStatus} aria-busy={togglingStatus || undefined} className="shrink-0 group/status disabled:opacity-50">
                    <TaskStatusCircle complete={complete} size="lg" groupHover />
                  </button>
                  {editingTitle && canEditTask(currentTask) ? (
                    <Input maxLength={255} autoFocus value={title} onChange={e => setTitle(e.target.value)} onBlur={handleTitleSave}
                      onKeyDown={e => { if (e.key === 'Enter') handleTitleSave(); if (e.key === 'Escape') { setTitle(currentTask.title); setEditingTitle(false) } }}
                      className="text-lg font-semibold h-auto py-0.5 border-none shadow-none focus-visible:ring-1 flex-1"
                    />
                  ) : (
                    <h2 className={cn('text-lg font-bold leading-snug break-words', canEditTask(currentTask) &&'cursor-pointer hover:text-pm-accent', complete &&'line-through text-pm-text-muted')}
                      title={currentTask.title}
                      {...(canEditTask(currentTask) ? {
                        role: 'button',
                        tabIndex: 0,
                        onKeyDown: e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setEditingTitle(true) } },
                      } : {})}
                      onClick={() => canEditTask(currentTask) && setEditingTitle(true)}>
                      {currentTask.title}
                    </h2>
                  )}
                </div>
              </div>

              <h4 className="flex items-center gap-1.5 px-2 pt-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70"><Settings2 className="h-4 w-4" />{__('Attributes', 'wedevs-project-manager')}</h4>
              <div className="flex flex-col divide-y divide-pm-border/40 -mt-2">
                <div className="group flex items-center min-h-11 px-2 rounded-md hover:bg-muted/40 cursor-pointer"onClick={handleToggleStatus}>
                  <div className="flex items-center gap-2 text-pm-text-muted w-28 shrink-0">
                    <Check className="h-4 w-4" /><span className="text-sm">{__('Status', 'wedevs-project-manager')}</span>
                  </div>
                  <span className={cn(attributePillClass(complete ? 'green' : 'amber'), 'group-hover:border-pm-accent/30')}>
                    <span className={cn('h-1.5 w-1.5 rounded-full', complete ? 'bg-emerald-500' : 'bg-amber-500')} />
                    {complete ? __('Done', 'wedevs-project-manager') : __('Active', 'wedevs-project-manager')}
                  </span>
                </div>

                <div data-testid="pm-task-sheet-dates"className={cn('flex min-h-11 px-2 rounded-md hover:bg-muted/40', editingDates ?'items-start py-2':'items-center')}>
                  {/* While editing, the label lines up with the Start row instead of the middle of the block. */}
                  <div className={cn('flex items-center gap-2 text-pm-text-muted w-28 shrink-0', editingDates && 'h-7')}>
                    <CalendarRange className="h-4 w-4" /><span className="text-sm">{__('Dates', 'wedevs-project-manager')}</span>
                  </div>
                  {editingDates ? (
                    <div className="flex flex-col gap-2 min-w-0">
                      <div className="flex items-center gap-2">
                        <span className="w-9 shrink-0 text-[12px] text-pm-text-muted">{__('Start', 'wedevs-project-manager')}</span>
                        <DatePicker
                          data-testid="pm-task-sheet-start-date"
                          value={startDate}
                          onChange={(v) => setStartDate(v)}
                          max={dueDate || undefined}
                          placeholder={__('Start', 'wedevs-project-manager')}
                          className="h-7 w-auto min-w-[140px]"
                        />
                        {startDate && (
                          <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="h-7 w-7 shrink-0 text-pm-text-muted hover:text-pm-text-primary"
                            onClick={() => setStartDate('')}
                            aria-label={__('Clear start date', 'wedevs-project-manager')}
                            title={__('Clear start date', 'wedevs-project-manager')}
                          >
                            <X className="h-3.5 w-3.5" />
                          </Button>
                        )}
                      </div>
                      <div className="flex items-center gap-2">
                        <span className="w-9 shrink-0 text-[12px] text-pm-text-muted">{__('Due', 'wedevs-project-manager')}</span>
                        <DatePicker
                          data-testid="pm-task-sheet-due-date"
                          value={dueDate}
                          onChange={(v) => setDueDate(v)}
                          min={startDate || undefined}
                          placeholder={__('Due', 'wedevs-project-manager')}
                          className="h-7 w-auto min-w-[140px]"
                        />
                        {dueDate && (
                          <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            className="h-7 w-7 shrink-0 text-pm-text-muted hover:text-pm-text-primary"
                            onClick={() => setDueDate('')}
                            aria-label={__('Clear due date', 'wedevs-project-manager')}
                            title={__('Clear due date', 'wedevs-project-manager')}
                          >
                            <X className="h-3.5 w-3.5" />
                          </Button>
                        )}
                      </div>
                      <div className="flex items-center gap-2 pl-11">
                        <Button variant="outline" size="sm" className="h-8 text-[14px] px-3" onClick={() => setEditingDates(false)}>{__('Cancel', 'wedevs-project-manager')}</Button>
                        <Button data-testid="pm-task-sheet-dates-save" size="sm" className="h-8 text-[14px] px-3" onClick={handleDateSave} busy={savingDates}>{__('Save', 'wedevs-project-manager')}</Button>
                      </div>
                    </div>
                  ) : (
                    (() => {
                      const hasDates = Boolean(extractDateStr(currentTask.due_date))
                      const text = extractDateStr(currentTask.start_at) && hasDates
                        ? `${formatPmDate(currentTask.start_at)} → ${formatPmDate(currentTask.due_date)}`
                        : hasDates
                          ? formatPmDate(currentTask.due_date)
                          : __('Add dates', 'wedevs-project-manager')
                      return canEditCurrentTask ? (
                        <button type="button" data-testid="pm-task-sheet-dates-edit" onClick={() => setEditingDates(true)} className={attributeChipClass(hasDates)}>
                          <CalendarRange className="h-3.5 w-3.5 shrink-0" />
                          <span className="truncate">{text}</span>
                        </button>
                      ) : (
                        <span className="text-sm text-pm-text-primary">{hasDates ? text : '—'}</span>
                      )
                    })()
                  )}
                </div>

                <div className="flex items-center min-h-11 px-2 rounded-md hover:bg-muted/40">
                  <div className="flex items-center gap-2 text-pm-text-muted w-28 shrink-0">
                    <Users className="h-4 w-4" /><span className="text-sm">{__('Assignees', 'wedevs-project-manager')}</span>
                  </div>
                  <div className="flex-1" data-testid="pm-task-sheet-assignees" ref={assigneeBoxRef} data-pm-inline-menu={showAssigneeSearch ? 'open' : undefined}>
                    {canEditTask(currentTask) && showAssigneeSearch ? (
                      <div className="flex items-center gap-1.5 flex-wrap">
                        {assignees.map(user => (
                          <span key={user.id || user.assigned_to} className="inline-flex items-center gap-1 text-sm bg-muted/50 rounded-md pl-0.5 pr-2 py-0.5">
                            <UserAvatar user={user} size="sm" />
                            {user.display_name}
                            <button type="button" className="ml-0.5 text-pm-text-muted hover:text-destructive" onClick={() => handleRemoveAssignee(user.assigned_to ?? user.id)}>
                              <X className="h-4 w-4" />
                            </button>
                          </span>
                        ))}
                      </div>
                    ) : (
                      <div className="flex items-center gap-3 flex-wrap">
                        {assignees.length > 0 && (() => {
                          const stack = (
                            <>
                              <span className="flex items-center -space-x-1">
                                {assignees.slice(0, 5).map(user => (
                                  <UserAvatar key={user.id || user.assigned_to} user={user} size="sm" className="border-2 border-background" title={user.display_name} />
                                ))}
                                {assignees.length > 5 && (
                                  <span className="inline-flex items-center justify-center h-7 w-7 rounded-md border-2 border-background bg-muted text-[11px] font-medium text-pm-text-muted">
                                    +{assignees.length - 5}
                                  </span>
                                )}
                              </span>
                              {assignees.length === 1 && <span className="text-pm-text-primary">{assignees[0].display_name}</span>}
                            </>
                          )
                          return canEditTask(currentTask) ? (
                            <button
                              type="button"
                              onClick={() => setShowAssigneeSearch(true)}
                              title={__('Edit assignees', 'wedevs-project-manager')}
                              aria-label={sprintf(/* translators: %d is the number of users assigned to the task. */ _n('%d assignee, edit', '%d assignees, edit', assignees.length, 'wedevs-project-manager'), assignees.length)}
                              className="inline-flex items-center gap-2 text-sm rounded-md hover:text-pm-accent"
                            >
                              {stack}
                            </button>
                          ) : (
                            <span className="inline-flex items-center gap-2 text-sm">{stack}</span>
                          )
                        })()}
                        {canEditTask(currentTask) && (
                          <button type="button" data-testid="pm-task-sheet-assignee-add" onClick={() => setShowAssigneeSearch(true)} className={attributeChipClass(false)}>
                            <UserPlus className="h-3.5 w-3.5 shrink-0" />{assignees.length ? __('Add', 'wedevs-project-manager') : __('Add assignee', 'wedevs-project-manager')}
                          </button>
                        )}
                      </div>
                    )}
                    {canEditTask(currentTask) && showAssigneeSearch && (
                      <div className="relative mt-1.5">
                        <Input data-testid="pm-task-sheet-member-search" autoFocus value={assigneeQuery} onChange={e => setAssigneeQuery(e.target.value)}
                          placeholder={__('Search members...', 'wedevs-project-manager')} className="h-7 text-sm pr-7"
                        />
                        <button
                          type="button"
                          onClick={() => { setShowAssigneeSearch(false); setAssigneeQuery('') }}
                          className="absolute right-1 inset-y-0 flex items-center px-0.5 text-pm-text-muted hover:text-destructive"
                          title={__('Close', 'wedevs-project-manager')}
                        >
                          <X className="h-4 w-4" />
                        </button>
                        <div className="absolute top-full left-0 right-0 mt-1 bg-background border rounded-lg shadow-lg z-50 max-h-72 overflow-y-auto p-1">
                          {membersLoading && (
                            <div data-testid="pm-loading" className="flex items-center justify-center py-4">
                              <Loader2 className="h-4 w-4 animate-spin text-muted-foreground" />
                            </div>
                          )}
                          {!membersLoading && filteredMembers.length === 0 && (
                            <div className="px-3 py-3 text-sm text-pm-text-muted">{__('No project members', 'wedevs-project-manager')}</div>
                          )}
                          {filteredMembers.map(u => {
                            const isAssigned = assignees.some(a => parseInt(a.id || a.assigned_to) === parseInt(u.id))
                            return (
                              <button key={u.id} type="button" data-testid="pm-task-sheet-member-option"
                                className={cn("w-full flex items-center gap-2.5 rounded-md px-2 py-1.5 text-left", isAssigned ?"bg-pm-accent/5":"hover:bg-muted/60")}
                                onClick={() => isAssigned ? handleRemoveAssignee(u.id) : handleAddAssignee(u)}
                              >
                                <UserAvatar user={u} size="md" className="shrink-0" />
                                <div className="min-w-0 flex-1">
                                  <p className="text-sm font-medium text-pm-text-primary truncate">{u.display_name}</p>
                                  {u.email && <p className="text-[12px] text-pm-text-muted truncate">{u.email}</p>}
                                </div>
                                {isAssigned && <Check className="h-4 w-4 text-pm-accent shrink-0" />}
                              </button>
                            )
                          })}
                        </div>
                      </div>
                    )}
                  </div>
                </div>

                {currentTask.creator?.data && (
                  <div className="flex items-center min-h-11 px-2 rounded-md hover:bg-muted/40">
                    <div className="flex items-center gap-2 text-pm-text-muted w-28 shrink-0">
                      <User className="h-4 w-4" /><span className="text-sm">{__('Created by', 'wedevs-project-manager')}</span>
                    </div>
                    {/* Opened My Tasks for the viewer, not the creator. Managers can view
                        someone else's tasks through ?user=; everyone else sees the name. */}
                    {canManage ? (
                      <button
                        type="button"
                        onClick={() => { dispatch(closeTaskSheet()); navigate(`/my-tasks?user=${currentTask.creator.data.id}`); }}
                        className="inline-flex items-center gap-1.5 text-sm text-pm-text-primary hover:text-pm-accent"
                      >
                        <UserAvatar user={currentTask.creator.data} size="sm" />
                        {currentTask.creator.data.display_name}
                      </button>
                    ) : (
                      <span className="inline-flex items-center gap-1.5 text-sm text-pm-text-primary">
                        <UserAvatar user={currentTask.creator.data} size="sm" />
                        {currentTask.creator.data.display_name}
                      </span>
                    )}
                  </div>
                )}

                {currentTask.created_at && (
                  <div className="flex items-center min-h-11 px-2 rounded-md hover:bg-muted/40">
                    <div className="flex items-center gap-2 text-pm-text-muted w-28 shrink-0">
                      <CalendarClock className="h-4 w-4" /><span className="text-sm">{__('Created', 'wedevs-project-manager')}</span>
                    </div>
                    <span className="text-sm text-pm-text-primary">{formatPmDateTime(currentTask.created_at)}</span>
                  </div>
                )}

                <TaskEstimationField task={currentTask} projectId={currentTask?.project_id} dispatch={dispatch} api={api} />

                <TaskTypeField task={currentTask} projectId={currentTask?.project_id} dispatch={dispatch} api={api} canEdit={canEditTask(currentTask)} canCreate={canEditTask(currentTask) && (isAdmin || canManage)} />

                <TaskPriorityField task={currentTask} projectId={currentTask?.project_id} dispatch={dispatch} canEdit={canEditTask(currentTask)} />

                <MilestoneField task={currentTask} projectId={currentTask?.project_id} api={api} canEdit={canEditTask(currentTask)} canCreate={canEditTask(currentTask) && userCan('create_milestone')} />

                {canEditTask(currentTask) && userCan('view_private_task') && (
                  <TaskPrivacyField task={currentTask} projectId={currentTask?.project_id} dispatch={dispatch} api={api} />
                )}

                <ProInlineProperties
                  taskId={currentTask?.id}
                  projectId={currentTask?.project_id}
                  currentTask={currentTask}
                  dispatch={dispatch}
                  api={api}
                />
              </div>
            </aside>

            {/* RIGHT — description + tabs */}
            <div className="flex-1 min-w-0 overflow-y-auto max-md:w-full">
            <div className="px-6 py-5">
              <div className="flex items-center justify-between mb-3">
                <h4 className="flex items-center gap-1.5 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70"><FileText className="h-4 w-4" />{__('Description', 'wedevs-project-manager')}</h4>
                <div className="flex items-center gap-2">
                {!editingDesc && (
                  <CopyMarkdownButton html={currentTask.description?.content || currentTask.description?.html || ''} className="h-9 w-9 justify-center" />
                )}
                {!editingDesc && canEditTask(currentTask) && (
                  <Button
                    data-testid="pm-task-sheet-description-edit"
                    size="sm"
                    className="h-8 px-3 text-[13px] gap-1.5"
                    onClick={() => { setDescription(currentTask.description?.html || currentTask.description?.content || ''); setEditingDesc(true) }}
                  >
                    {currentTask.description?.content ? (<>
                      <Pencil className="h-4 w-4" />{__('Edit', 'wedevs-project-manager')}
                    </>) : (<>
                      <Plus className="h-4 w-4" />{__('Add', 'wedevs-project-manager')}
                    </>)}
                  </Button>
                )}
                </div>
              </div>
              {editingDesc ? (
                <div className="space-y-3">
                  <RichTextEditor data-testid="pm-task-sheet-description-editor" content={description} placeholder={__('Write a description...', 'wedevs-project-manager')} onChange={html => setDescription(html)} autofocus minHeight="100px" users={project?.assignees?.data ?? []} />
                  <div className="flex items-center gap-2">
                    <Button variant="outline" size="sm" className="h-8 px-3 text-[13px]" onClick={handleDescCancel}>{__('Cancel', 'wedevs-project-manager')}</Button>
                    <Button data-testid="pm-task-sheet-description-save" size="sm" className="h-8 px-3 text-[13px]" onClick={handleDescSave} busy={savingDesc}>{__('Save', 'wedevs-project-manager')}</Button>
                  </div>
                </div>
              ) : (
                <div
                  className={cn('rounded-lg p-3 min-h-[48px]', currentTask.description?.html ?'bg-muted/20':'bg-muted/10 border border-dashed border-border/60', canEditTask(currentTask) && !currentTask.description?.html &&'cursor-text hover:bg-muted/40')}
                  {...(canEditTask(currentTask) && !currentTask.description?.html ? {
                    role: 'button',
                    tabIndex: 0,
                    onClick: () => { setDescription(currentTask.description?.content || ''); setEditingDesc(true) },
                    onKeyDown: (e) => { if (e.key === 'Enter') { e.preventDefault(); setDescription(currentTask.description?.content || ''); setEditingDesc(true) } },
                  } : {})}
                >
                  {currentTask.description?.html ? (
                    <>
                      <div className="prose prose-sm max-w-none text-foreground text-sm [&>*:first-child]:mt-0 [&>*:last-child]:mb-0" dangerouslySetInnerHTML={{ __html: decorateIntegrationLinks(renderRichText(currentTask.description.html)) }} />
                      <GitHubPreviewContainer content={currentTask.description.html} />
                      <NotionPreviewContainer content={currentTask.description.html} />
                      <LoomPreviewContainer content={currentTask.description.html} />
                    </>
                  ) : (
                    <EmptyState
                      compact
                      bordered={false}
                      className="py-4"
                      icon={FileText}
                      title={__('No description yet', 'wedevs-project-manager')}
                      description={canEditTask(currentTask)
                        ? __('Click here to add the goal, the steps or the links someone needs to do this task.', 'wedevs-project-manager')
                        : null}
                    />
                  )}
                </div>
              )}
            </div>

            <Separator />

            <div className="px-6 pt-4" ref={tabsRef}>
              <div className="inline-flex max-w-full items-center rounded-lg border border-pm-border bg-muted/60 p-1 gap-0.5 overflow-x-auto scrollbar-none max-md:flex-wrap max-md:overflow-visible">
                {[
                  { key: 'subtasks', label: __('Subtasks', 'wedevs-project-manager'), count: subtaskCount, pro: !isPro, icon: ListChecks },
                  { key: 'comments', label: __('Comments', 'wedevs-project-manager'), count: comments.length, icon: MessageSquare },
                  { key: 'activities', label: __('Activities', 'wedevs-project-manager'), count: activityTotal, icon: Activity },
                ].map(t => (
                  <button
                    key={t.key}
                    data-testid={`pm-task-sheet-tab-${t.key}`}
                    type="button"
                    onClick={() => { setDetailTab(t.key); if (t.key === 'activities' && !showActivities) handleLoadActivities() }}
                    className={cn('relative inline-flex shrink-0 whitespace-nowrap items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium', detailTab === t.key ?'bg-background text-pm-accent shadow-xs':'text-pm-text-muted hover:text-pm-text-primary')}
                  >
                    {t.icon && <t.icon className="h-4 w-4" />}
                    {t.label}
                    {t.count > 0 && <span className={cn('inline-flex items-center justify-center rounded-md px-1.5 min-w-[18px] h-[18px] text-[12px] font-medium tabular-nums', detailTab === t.key ? 'bg-pm-accent/10 text-pm-accent' : 'text-pm-text-muted/70')}>{t.count}</span>}
                    {t.pro && <ProBadge interactive={false} />}
                  </button>
                ))}
              </div>
            </div>

            {detailTab === 'subtasks' && (
              <ProSubtasksSection
                taskId={currentTask?.id}
                projectId={currentTask?.project_id}
                currentTask={currentTask}
              />
            )}

            {detailTab === 'comments' && (
              <div className="px-6 py-4">
              {comments.length === 0 && (
                <EmptyState
                  compact
                  icon={MessageSquare}
                  title={__('No comments yet', 'wedevs-project-manager')}
                  description={__('Start the conversation below. Type @ to mention a teammate.', 'wedevs-project-manager')}
                />
              )}
              {comments.length > 0 && (
                <div className="space-y-3 mb-4">
                  {comments.map(comment => {
                    const canEdit = canEditComment(comment)
                    const isEditing = editingCommentId === comment.id
                    return (
                      <div key={comment.id} className="flex gap-2.5 group/comment" data-testid="pm-comment">
                        <UserAvatar user={comment.creator?.data} size="md" />
                        <div className="flex-1 min-w-0">
                          <div className="flex items-center gap-2 mb-0.5">
                            <button
                              type="button"
                              onClick={() => { if (comment.creator?.data?.id) { dispatch(closeTaskSheet()); navigate('/my-tasks'); } }}
                              className="text-sm font-medium text-pm-text-primary hover:text-pm-accent cursor-pointer"
                            >
                              {comment.creator?.data?.display_name}
                            </button>
                            <span className="text-[13px] text-pm-text-muted">{formatPmDateTime(comment.created_at)}</span>
                            {!isEditing && (
                              <span className="opacity-0 group-hover/comment:opacity-100 focus-within:opacity-100 flex items-center gap-1 ml-auto">
                                <CopyMarkdownButton html={comment.content} className="p-0.5" />
                                {canEdit && (<>
                                <button type="button" data-testid="pm-comment-edit" onClick={() => startEditComment(comment)} className="p-0.5 rounded hover:bg-muted text-pm-text-muted hover:text-pm-accent" title={__('Edit', 'wedevs-project-manager')}>
                                  <Pencil className="h-4 w-4" />
                                </button>
                                <button type="button" data-testid="pm-comment-delete" onClick={() => handleDeleteComment(comment.id)} disabled={deletingCommentId === comment.id} aria-busy={deletingCommentId === comment.id || undefined} className="p-0.5 rounded hover:bg-muted text-pm-text-muted hover:text-destructive disabled:opacity-50" title={__('Delete', 'wedevs-project-manager')}>
                                  {deletingCommentId === comment.id ? <Loader2 className="h-4 w-4 animate-spin" /> : <Trash2 className="h-4 w-4" />}
                                </button>
                                </>)}
                              </span>
                            )}
                          </div>
                          {isEditing ? (
                            <div className="space-y-2">
                              <RichTextEditor data-testid="pm-comment-edit-editor" content={editCommentText} onChange={setEditCommentText} minHeight="60px" autofocus users={project?.assignees?.data ?? []} />
                              {comment.files?.data?.filter(f => !editCommentDeletedFileIds.includes(f.id)).length > 0 && (
                                <div className="flex gap-2 flex-wrap">
                                  {comment.files.data.filter(f => !editCommentDeletedFileIds.includes(f.id)).map(f => (
                                    <CommentAttachment key={f.id} file={f} onRemove={markDeleteExistingFile} />
                                  ))}
                                </div>
                              )}
                              <FileUploadArea files={editCommentNewFiles} onFilesChange={setEditCommentNewFiles} compact />
                              <div className="flex items-center gap-2">
                                <Button size="sm" variant="outline" className="h-8 px-3 text-[13px]" onClick={cancelEditComment} disabled={savingEditComment}>{__('Cancel', 'wedevs-project-manager')}</Button>
                                <Button data-testid="pm-comment-save" size="sm" className="h-8 px-3 text-[13px]" onClick={handleUpdateComment} disabled={!editCommentText.trim()} busy={savingEditComment}>
                                  {__('Save', 'wedevs-project-manager')}
                                </Button>
                                <CommentLinkActions projectId={projectId} onInsert={(html) => setEditCommentText(prev => (prev || '') + html)} />
                              </div>
                            </div>
                          ) : (
                            <>
                              <div className="pm-rich-comment-content text-sm leading-relaxed prose prose-sm max-w-none text-foreground" dangerouslySetInnerHTML={{ __html: decorateGoogleLinks(decorateIntegrationLinks(renderRichText(comment.content))) }} />
                              <GitHubPreviewContainer content={comment.content || ''} />
                              <NotionPreviewContainer content={comment.content || ''} />
                              <LoomPreviewContainer content={comment.content || ''} />
                            </>
                          )}
                          {!isEditing && comment.files?.data?.length > 0 && (
                            <div className="mt-2 flex gap-2 flex-wrap">
                              {comment.files.data.map(f => (
                                <CommentAttachment key={f.id} file={f} />
                              ))}
                            </div>
                          )}
                          {!isEditing && (
                            <CommentReplies
                              comment={comment}
                              projectId={projectId}
                              users={project?.assignees?.data ?? []}
                              canEditComment={canEditComment}
                              onRepliesChange={handleRepliesChange}
                            />
                          )}
                        </div>
                      </div>
                    )
                  })}
                </div>
              )}

              <div className="space-y-2">
                <RichTextEditor
                  data-testid="pm-comment-composer"
                  content={newComment}
                  placeholder={__('Write a comment...', 'wedevs-project-manager')}
                  onChange={(html) => setNewComment(html)}
                  minHeight="60px"
                  users={project?.assignees?.data ?? []}
                />
                <FileUploadArea files={commentFiles} onFilesChange={setCommentFiles} compact />
                <div className="flex items-center gap-2 flex-wrap">
                  <NotifyUsers
                    users={project?.assignees?.data ?? []}
                    value={commentNotifyUsers}
                    onChange={setCommentNotifyUsers}
                  />
                  <Button data-testid="pm-comment-submit" size="sm" className="h-11 text-sm gap-1" onClick={handleSubmitComment} disabled={!newComment.trim()} busy={submittingComment}>
                    <Plus className="h-4 w-4" />{__('Add Comment', 'wedevs-project-manager')}
                  </Button>
                  <CommentLinkActions projectId={projectId} onInsert={(html) => setNewComment(prev => (prev || '') + html)} />
                </div>
              </div>
              </div>
              )}

              {detailTab === 'activities' && (
                <div className="px-6 py-4">
                  {loadingActivities ? (
                    <div className="space-y-4">
                      {[0, 1, 2].map((i) => (
                        <div key={i} className="flex gap-3">
                          <Skeleton className="h-7 w-7 rounded-md shrink-0" />
                          <div className="flex-1 space-y-1.5 pt-0.5">
                            <Skeleton className="h-3.5 w-3/4" />
                            <Skeleton className="h-3 w-1/4" />
                          </div>
                        </div>
                      ))}
                    </div>
                  ) : activities.length > 0 ? (
                    <div>
                      {activities.map((act, i) => {
                        const actActor = act.actor?.data;
                        const isLast = i === activities.length - 1;
                        const actUrl = resolveActivityUrl(act);
                        const handleActClick = () => {
                          if (!actUrl) return;
                          if (actUrl.openTaskSheet) {
                            dispatch(openTaskSheet({ id: actUrl.taskId, project_id: actUrl.projectId, task_list_id: actUrl.listId }));
                          } else {
                            dispatch(closeTaskSheet());
                            navigate(actUrl.path);
                          }
                        };
                        return (
                          <div key={act.id || i} className="flex gap-3">
                            {/* Avatar rail with connector */}
                            <div className="flex flex-col items-center shrink-0">
                              {actActor ? (
                                <UserAvatar user={actActor} size="sm" className="-mt-1" />
                              ) : (
                                <span className="-mt-1 flex h-7 w-7 items-center justify-center rounded-md bg-muted">
                                  <Activity className="h-3.5 w-3.5 text-pm-text-muted" />
                                </span>
                              )}
                              {!isLast && <div className="my-1 w-px flex-1 bg-pm-border" />}
                            </div>

                            {/* Content */}
                            <div className={cn('min-w-0 flex-1', isLast ? 'pb-0' : 'pb-4')}>
                              <div className="text-sm leading-snug text-pm-text">
                                {actActor?.id && (
                                  <button
                                    type="button"
                                    onClick={() => { dispatch(closeTaskSheet()); navigate('/my-tasks'); }}
                                    className="border-0 bg-transparent p-0 align-baseline font-medium text-pm-text-primary hover:text-pm-accent cursor-pointer mr-1"
                                  >
                                    {actActor.display_name}
                                  </button>
                                )}
                                {actUrl ? (
                                  <button
                                    type="button"
                                    onClick={handleActClick}
                                    className="border-0 bg-transparent p-0 align-baseline text-left text-pm-text-muted hover:text-pm-accent cursor-pointer"
                                  >
                                    {parseActivityMessage(act) || act.action}
                                  </button>
                                ) : (
                                  <span className="text-pm-text-muted">{parseActivityMessage(act) || act.action}</span>
                                )}
                                {(act.action === 'attach_drive_file' || act.meta?.has_drive) && (
                                  act.action === 'attach_drive_file' && act.meta?.file_url ? (
                                    <a href={act.meta.file_url} target="_blank" rel="noopener noreferrer" title={act.meta.file_name || __('Google Drive file', 'wedevs-project-manager')} className="ml-1.5 inline-flex align-middle text-pm-text-muted/35 hover:text-pm-accent">
                                      <DriveMonoGlyph className="h-4 w-4" />
                                    </a>
                                  ) : (
                                    <DriveMonoGlyph className="ml-1.5 inline-flex align-middle h-4 w-4 text-pm-text-muted/30" title={__('Google Drive', 'wedevs-project-manager')} />
                                  )
                                )}
                                {act.meta?.has_meet && (
                                  <Video className="ml-1.5 inline-flex align-middle h-4 w-4 text-pm-text-muted/30" title={__('Google Meet', 'wedevs-project-manager')} />
                                )}
                              </div>
                              {act.committed_at && (
                                <div className="mt-0.5 text-[12px] text-pm-text-muted/70 tabular-nums">
                                  {formatPmDateTime(act.committed_at)}
                                </div>
                              )}
                            </div>
                          </div>
                        );
                      })}
                    </div>
                  ) : (
                    <EmptyState
                      compact
                      icon={Activity}
                      title={__('No activity yet', 'wedevs-project-manager')}
                      description={__('Changes to this task, its comments and its files will show up here.', 'wedevs-project-manager')}
                    />
                  )}
                </div>
              )}

            </div>
            </div>
          </>
        ) : null}
      </DialogContent>
    </Dialog>
    </>
  )
}
