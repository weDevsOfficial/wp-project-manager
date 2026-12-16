import { __ } from '@wordpress/i18n';
import React, { useState, useCallback, useEffect, useRef } from 'react'
import { useNavigate, useSearchParams } from 'react-router-dom'
import { useAppDispatch, useAppSelector } from '@store/index'
import { toggleExpand, addTaskToList, reorderTasksLocal, updateTaskList, deleteTaskList, updateTaskPrivacy, updateListPrivacy } from '@store/taskListsSlice'
import { sortTasks } from '@store/tasksSlice'
import { createTask } from '@store/tasksSlice'
import { useApi } from '@hooks/useApi'
import { cn } from '@lib/utils'
import { isPrivate, sortTaskList, TASK_SORTS } from '@lib/pm-utils'
import { useToast } from '@hooks/useToast'
import { useConfirm } from '@hooks/useConfirm'
import { Milestone as MilestoneIcon, Loader2 } from 'lucide-react'
import { Button } from '@components/ui/button'
import { Input } from '@components/ui/input'
import { Checkbox } from '@components/ui/checkbox'
import { DatePicker } from '@components/ui/date-picker'
import RichTextEditor from '@components/common/RichTextEditor'
import { Progress } from '@components/ui/progress'
import { UserAvatar } from '@components/common/UserAvatar'
import ProBadge from '@components/common/ProBadge'
import { EmptyState } from '@components/common/EmptyState'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@components/ui/dropdown-menu'
import {
  ChevronDown,
  Plus,
  MoreHorizontal,
  Trash2,
  Pencil,
  Check,
  X,
  Lock,
  Unlock,
  ArrowUpRight,
  Archive,
  Copy,
  Crown,
  ListChecks,
  AlignLeft,
  Users,
  Calendar,
  Flag,
  BarChart3,
  Tag,
  CheckCircle2,
  Clock,
} from 'lucide-react'
import { Slot } from '@hooks/useSlot'
import { usePermissions } from '@hooks/usePermissions'
import { useCurrentProject } from '@hooks/useCurrentProject'
import { useProModal } from '@components/common/ProUpgradeModal'
import TaskStatusCircle from '@components/common/TaskStatusCircle'
import TaskRow, { TASK_GRID } from './TaskRow'
import { sanitizeHtml } from '@lib/sanitize'

export default function TaskListSection({ list, projectId, showLabels, isInbox = false }) {
  const dispatch = useAppDispatch()
  const navigate = useNavigate()
  const toast = useToast()
  const expanded = useAppSelector(s => s.taskLists.expandedIds.includes(list.id))
  const project = useCurrentProject(projectId)
  const { isPro, userCan, isManager, canEditTask } = usePermissions(project)
  const { setOpen: openProModal } = useProModal()
  const canCreateTask = isManager || userCan('create_task')
  // Server pm_edit_list (rename, privacy, delete): the project's manager or the
  // list's creator, the same rule as tasks.
  const canEditTaskList = canEditTask(list)
  const canDeleteTaskList = canEditTaskList

  const api = useApi()
  const [ConfirmDialog, confirm] = useConfirm()

  const [showNewTask, setShowNewTask] = useState(false)
  const [expandedForm, setExpandedForm] = useState(false)
  const [newTitle, setNewTitle] = useState('')
  const [newDesc, setNewDesc] = useState('')
  const [newDueDate, setNewDueDate] = useState('')
  const [newTaskPrivate, setNewTaskPrivate] = useState(false)
  const [assigneeSearch, setAssigneeSearch] = useState('')
  const [assigneeOpen, setAssigneeOpen] = useState(false)
  const assigneeBoxRef = useRef(null)
  const projectMembers = project?.assignees?.data ?? []
  const assigneeResults = assigneeSearch.trim().length === 0
    ? projectMembers
    : projectMembers.filter(u => (u.display_name || '').toLowerCase().includes(assigneeSearch.toLowerCase()))
  const [selectedAssignees, setSelectedAssignees] = useState([])
  const [creating, setCreating] = useState(false)
  const [milestones, setMilestones] = useState([])
  const [selectedMilestone, setSelectedMilestone] = useState('')
  const [showCompleted, setShowCompleted] = useState(false)

  // List rename
  const [renaming, setRenaming] = useState(false)
  const [renameTitle, setRenameTitle] = useState('')
  const [savingRename, setSavingRename] = useState(false)
  const [listActing, setListActing] = useState(false)
  const [loadingMore, setLoadingMore] = useState(false)
  const [loadingMoreComplete, setLoadingMoreComplete] = useState(false)
  const [allIncompleteLoaded, setAllIncompleteLoaded] = useState(false)
  const [allCompleteLoaded, setAllCompleteLoaded] = useState(false)

  const handleSearchUsers = useCallback((q) => {
    setAssigneeSearch(q)
    setAssigneeOpen(true)
  }, [])

  const addAssignee = useCallback((user) => {
    if (!selectedAssignees.find(u => parseInt(u.id) === parseInt(user.id))) {
      setSelectedAssignees(prev => [...prev, user])
    }
    setAssigneeSearch('')
  }, [selectedAssignees])

  const removeAssignee = useCallback((userId) => {
    setSelectedAssignees(prev => prev.filter(u => u.id !== userId))
  }, [])

  useEffect(() => {
    if (!assigneeOpen) return
    const onDown = (e) => {
      if (assigneeBoxRef.current && !assigneeBoxRef.current.contains(e.target)) setAssigneeOpen(false)
    }
    document.addEventListener('mousedown', onDown)
    return () => document.removeEventListener('mousedown', onDown)
  }, [assigneeOpen])

  useEffect(() => {
    if (!showNewTask || !projectId || milestones.length > 0) return;
    api.get(`projects/${projectId}/milestones`, { per_page: 50 })
      .then(res => setMilestones(res?.data ?? []))
      .catch(() => {});
  }, [showNewTask, projectId, api, milestones.length])

  const resetForm = useCallback(() => {
    setShowNewTask(false)
    setExpandedForm(false)
    setNewTitle('')
    setNewDesc('')
    setNewDueDate('')
    setNewTaskPrivate(false)
    setAssigneeSearch('')
    setAssigneeOpen(false)
    setSelectedAssignees([])
    setSelectedMilestone('')
  }, [])

  const [searchParams] = useSearchParams()
  const sortKey = TASK_SORTS.includes(searchParams.get('sort')) ? searchParams.get('sort') : ''
  const incompleteTasks = list.incomplete_tasks?.data ?? []
  const completeTasks = list.complete_tasks?.data ?? []
  // Display order only; the store keeps the custom order drag-and-drop saves.
  const shownIncomplete = sortKey ? sortTaskList(incompleteTasks, sortKey) : incompleteTasks
  const shownComplete = sortKey ? sortTaskList(completeTasks, sortKey) : completeTasks
  const totalIncomplete = list.meta?.total_incomplete_tasks ?? incompleteTasks.length
  const totalComplete = list.meta?.total_complete_tasks ?? completeTasks.length
  const total = totalIncomplete + totalComplete
  const progress = total > 0 ? Math.round((totalComplete / total) * 100) : 0

  const handleToggle = useCallback(() => {
    dispatch(toggleExpand(list.id))
  }, [dispatch, list.id])

  // Toggle an existing list private<->public via the dedicated endpoint (Pro).
  // Optimistic, reverts on error — mirrors TaskPrivacyField.
  const handleToggleListPrivacy = useCallback(async () => {
    if (listActing) return
    setListActing(true)
    const next = isPrivate(list.meta?.privacy) ? 0 : 1
    dispatch(updateListPrivacy({ listId: list.id, privacy: next }))
    try {
      await api.post(`projects/${projectId}/task-lists/privacy/${list.id}`, { is_private: next })
      toast.success(next ? __('List set to private', 'wedevs-project-manager') : __('List set to public', 'wedevs-project-manager'))
    } catch {
      dispatch(updateListPrivacy({ listId: list.id, privacy: next ? 0 : 1 }))
      toast.error(__('Failed to update list privacy', 'wedevs-project-manager'))
    } finally {
      setListActing(false)
    }
  }, [dispatch, api, projectId, list.id, list.meta, toast, __, listActing])

  const handleCreateTask = useCallback(async (e) => {
    e.preventDefault()
    if (!newTitle.trim() || creating) return
    setCreating(true)
    try {
      const payload = {
        title: newTitle.trim(),
        board_id: list.id,
      }
      if (newDesc.trim()) payload.description = newDesc.trim()
      if (newDueDate) payload.due_date = newDueDate
      if (selectedAssignees.length > 0) payload.assignees = selectedAssignees.map(u => u.id)

      const result = await dispatch(createTask({
        projectId,
        payload,
      })).unwrap()
      if (result) {
        dispatch(addTaskToList({ listId: list.id, task: result }))
        if (selectedMilestone && result.id) {
          api.post(`projects/${projectId}/milestones/${selectedMilestone}/attach-tasks`, {
            task_ids: [result.id],
          }).catch(() => {});
        }
        // Privacy (Pro) persists through the dedicated endpoint, then reflect it
        // locally so the Lock icon shows without a reload.
        if (isPro && newTaskPrivate && result.id) {
          api.post(`projects/${projectId}/tasks/privacy/${result.id}`, {
            is_private: 1,
          }).then(() => {
            dispatch(updateTaskPrivacy({ taskId: result.id, privacy: 1 }));
          }).catch(() => {});
        }
      }
      resetForm()
      setShowNewTask(true) // keep form open for rapid entry
      toast.success(__('Task created', 'wedevs-project-manager'))
    } catch {
      toast.error(__('Failed to create task', 'wedevs-project-manager'))
    }
    setCreating(false)
  }, [dispatch, projectId, list.id, newTitle, newDesc, newDueDate, selectedAssignees, creating, isPro, newTaskPrivate, api, toast, __, resetForm])

  // ── Task drag-drop within list ──────────────────
  const dragTaskIdx = useRef(null)
  const [dragOverTaskIdx, setDragOverTaskIdx] = useState(null)

  const handleTaskDragStart = useCallback((idx) => {
    dragTaskIdx.current = idx
  }, [])

  const handleTaskDragOver = useCallback((e, idx) => {
    e.preventDefault()
    if (dragTaskIdx.current !== null && dragTaskIdx.current !== idx) {
      setDragOverTaskIdx(idx)
    }
  }, [])

  const handleTaskDrop = useCallback(async (e, toIdx) => {
    e.preventDefault()
    e.stopPropagation()
    const fromIdx = dragTaskIdx.current
    if (fromIdx === null || fromIdx === toIdx) {
      dragTaskIdx.current = null
      setDragOverTaskIdx(null)
      return
    }
    // Optimistic visible reorder
    dispatch(reorderTasksLocal({ listId: list.id, fromIndex: fromIdx, toIndex: toIdx }))
    dragTaskIdx.current = null
    setDragOverTaskIdx(null)

    // Build reordered visible list
    const visibleTasks = [...incompleteTasks]
    const [moved] = visibleTasks.splice(fromIdx, 1)
    visibleTasks.splice(toIdx, 0, moved)

    // Preload remaining tasks so the backend renumbers every order in one shot;
    // unsent IDs would keep stale orders and scramble the list on refresh.
    const unloadedTasks = []
    if (incompleteTasks.length < totalIncomplete) {
      try {
        let loadedIds = visibleTasks.map(t => t.id)
        while (loadedIds.length < totalIncomplete) {
          const res = await api.get(`projects/${projectId}/task-lists/${list.id}/more/tasks`, {
            task_ids: loadedIds,
            status: 0,
          })
          const newTasks = res?.data?.tasks?.data ?? res?.data ?? []
          if (newTasks.length === 0) break
          unloadedTasks.push(...newTasks)
          loadedIds = [...loadedIds, ...newTasks.map(t => t.id)]
        }
      } catch {
        // Fall back to visible-only ordering on preload failure.
      }
    }

    // Backend stores `index` verbatim; load is ORDER BY order DESC — top needs
    // highest index.
    const allTasks = [...visibleTasks, ...unloadedTasks]
    const lastIdx = allTasks.length - 1
    const orders = allTasks.map((t, i) => ({ id: t.id, index: lastIdx - i }))

    try {
      await dispatch(sortTasks({ projectId, listId: list.id, taskId: moved.id, orders, receive: 0 })).unwrap()
      toast.success(__('Tasks reordered', 'wedevs-project-manager'))
    } catch {
      // Undo the optimistic move by reversing the splice
      dispatch(reorderTasksLocal({ listId: list.id, fromIndex: toIdx, toIndex: fromIdx }))
      toast.error(__('Failed to reorder tasks', 'wedevs-project-manager'))
    }
  }, [dispatch, projectId, list.id, incompleteTasks, totalIncomplete, api, toast, __])

  const handleTaskDragEnd = useCallback(() => {
    dragTaskIdx.current = null
    setDragOverTaskIdx(null)
  }, [])

  // ── List rename ──────────────────────────────────
  const startRename = useCallback(() => {
    setRenameTitle(list.title)
    setRenaming(true)
  }, [list.title])

  const handleRename = useCallback(async () => {
    if (savingRename || !renameTitle.trim()) return
    setSavingRename(true)
    try {
      await dispatch(updateTaskList({ projectId, listId: list.id, title: renameTitle.trim() })).unwrap()
      toast.success(__('List renamed', 'wedevs-project-manager'))
      setRenaming(false)
    } catch { toast.error(__('Failed to rename', 'wedevs-project-manager')) } finally { setSavingRename(false) }
  }, [dispatch, projectId, list.id, renameTitle, toast, __, savingRename])

  const handleDeleteList = useCallback(async () => {
    if (listActing) return
    const ok = await confirm(__('Delete this list and all its tasks?', 'wedevs-project-manager'), __('Delete List', 'wedevs-project-manager'))
    if (!ok) return
    setListActing(true)
    try {
      await dispatch(deleteTaskList({ projectId, listId: list.id })).unwrap()
      toast.success(__('List deleted', 'wedevs-project-manager'))
    } catch { toast.error(__('Failed to delete list', 'wedevs-project-manager')) } finally { setListActing(false) }
  }, [dispatch, projectId, list.id, toast, __, confirm, listActing])

  // ── Load more tasks ──────────────────────────────
  const hasMoreIncomplete = !allIncompleteLoaded && incompleteTasks.length < totalIncomplete
  const hasMoreComplete = !allCompleteLoaded && completeTasks.length < totalComplete

  const handleLoadMore = useCallback(async (status) => {
    const isComplete = status === 1
    if (isComplete ? loadingMoreComplete : loadingMore) return
    if (isComplete) setLoadingMoreComplete(true)
    else setLoadingMore(true)
    try {
      const existingIds = (isComplete ? completeTasks : incompleteTasks).map(t => t.id)
      const res = await api.get(`projects/${projectId}/task-lists/${list.id}/more/tasks`, {
        task_ids: existingIds,
        status,
      })
      const newTasks = res?.data?.tasks?.data ?? res?.data ?? []
      if (newTasks.length > 0) {
        newTasks.forEach(t => dispatch(addTaskToList({ listId: list.id, task: t, incrementTotal: false })))
      } else {
        // No more tasks to load
        if (isComplete) setAllCompleteLoaded(true)
        else setAllIncompleteLoaded(true)
      }
    } catch { toast.error(__('Failed to load more tasks', 'wedevs-project-manager')) }
    if (isComplete) setLoadingMoreComplete(false)
    else setLoadingMore(false)
  }, [api, projectId, list.id, incompleteTasks, completeTasks, dispatch, toast, __, loadingMore, loadingMoreComplete])

  return (
    <div className="rounded-xl border bg-card" data-testid="pm-tasklist">
      <ConfirmDialog />
      {/* Section header */}
      <div className="flex items-center gap-2 px-4 py-2.5 bg-muted/30 border-b" data-testid="pm-tasklist-header">
        <button
          type="button"
          onClick={handleToggle}
          className="p-0.5 hover:bg-muted rounded"
          aria-expanded={expanded}
          aria-label={expanded
            ? __('Collapse section', 'wedevs-project-manager')
            : __('Expand section', 'wedevs-project-manager')}
        >
          <ChevronDown
            className="h-5 w-5 text-pm-text-muted"
            style={{ transform: expanded ? 'rotate(0deg)' : 'rotate(-90deg)' }}
          />
        </button>

        {renaming ? (
          <div className="flex items-center gap-1.5 flex-1">
            <input
              data-testid="pm-tasklist-rename-input"
              autoFocus
              value={renameTitle}
              onChange={(e) => setRenameTitle(e.target.value)}
              maxLength={255}
              onKeyDown={(e) => { if (e.key === 'Enter') handleRename(); if (e.key === 'Escape') setRenaming(false); }}
              className="text-sm font-medium text-pm-text-primary flex-1 bg-transparent border-b border-pm-accent outline-hidden px-0 py-0"
            />
            <button type="button"data-testid="pm-tasklist-rename-save"onClick={handleRename} disabled={savingRename} aria-busy={savingRename || undefined} className="text-pm-accent hover:text-pm-accent/80 p-1 rounded hover:bg-muted disabled:opacity-50"title={__('Save','wedevs-project-manager')} aria-label={__('Save','wedevs-project-manager')}>{savingRename ? <Loader2 className="h-4 w-4 animate-spin"/> : <Check className="h-4 w-4"/>}</button>
            <button type="button"onClick={() => setRenaming(false)} className="text-pm-text-muted hover:text-pm-text p-1 rounded hover:bg-muted"title={__('Cancel','wedevs-project-manager')} aria-label={__('Cancel','wedevs-project-manager')}><X className="h-4 w-4"/></button>
          </div>
        ) : (
          <h3 data-testid="pm-tasklist-title" className="text-sm font-medium text-pm-text-primary flex-1 truncate" dangerouslySetInnerHTML={{ __html: sanitizeHtml(list.title) }} />
        )}

        {!renaming && isPrivate(list.meta?.privacy) && (
          <Lock data-testid="pm-tasklist-private-icon" className="h-3.5 w-3.5 text-pm-text-muted shrink-0" title={__('Private', 'wedevs-project-manager')} />
        )}

        {/* Counts */}
        <span className="text-[15px] text-pm-text-muted tabular-nums">
          {totalComplete}/{total}
        </span>

        {/* Mini progress */}
        <Progress value={progress} className="h-1 w-16" />

        <span className="text-[14px] font-medium text-pm-text-muted tabular-nums w-8 text-right">
          {progress}%
        </span>

        {/* View single list */}
        <Button
          variant="ghost"
          size="icon"
          className="h-6 w-6"
          title={__('View List', 'wedevs-project-manager')}
          aria-label={__('View List', 'wedevs-project-manager')}
          onClick={() => navigate(`/projects/${projectId}/task-lists/${list.id}`)}
        >
          <ArrowUpRight className="h-4 w-4" />
        </Button>

        {/* Add task */}
        {canCreateTask && (
          <Button
            data-testid="pm-tasklist-add-task"
            variant="ghost"
            size="icon"
            className="h-6 w-6"
            title={__('Add task', 'wedevs-project-manager')}
            aria-label={__('Add task', 'wedevs-project-manager')}
            onClick={() => { setShowNewTask(v => !v); if (!expanded) dispatch(toggleExpand(list.id)) }}
          >
            <Plus className="h-4 w-4" />
          </Button>
        )}

        {/* Menu */}
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <Button data-testid="pm-tasklist-options" variant="ghost" size="icon" className="h-6 w-6" title={__('List options', 'wedevs-project-manager')} aria-label={__('List options', 'wedevs-project-manager')}>
              <MoreHorizontal className="h-4 w-4" />
            </Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end" className="w-48" data-testid="pm-tasklist-menu">
            {canEditTaskList && (
              <DropdownMenuItem data-testid="pm-tasklist-menu-rename" onClick={startRename}>
                <Pencil className="h-4 w-4 mr-2" />
                {__('Rename', 'wedevs-project-manager')}
              </DropdownMenuItem>
            )}

            {/* Privacy toggle (Pro, capability-gated) */}
            {isPro && userCan('view_private_list') && canEditTaskList && (
              <DropdownMenuItem data-testid="pm-tasklist-menu-privacy" onClick={handleToggleListPrivacy} disabled={listActing}>
                {isPrivate(list.meta?.privacy) ? (
                  <><Unlock className="h-4 w-4 mr-2" />{__('Make Public', 'wedevs-project-manager')}</>
                ) : (
                  <><Lock className="h-4 w-4 mr-2" />{__('Make Private', 'wedevs-project-manager')}</>
                )}
              </DropdownMenuItem>
            )}

            {/* Pro slot: archive, duplicate, etc. */}
            <Slot name="tasklist.section.menu" listId={list.id} projectId={projectId} list={list} isInbox={isInbox} />

            {/* Free-tier pro preview rows (shown only when pro is not installed) */}
            {!isPro && (
              <>
                <DropdownMenuItem
                  onSelect={(e) => { e.preventDefault(); openProModal(true) }}
                  className="text-pm-text-muted focus:text-pm-text"
                >
                  <Copy className="h-4 w-4 mr-2" />
                  <span className="flex-1">{__('Duplicate', 'wedevs-project-manager')}</span>
                  <Crown className="h-3.5 w-3.5 text-pm-accent" />
                </DropdownMenuItem>
                <DropdownMenuItem
                  onSelect={(e) => { e.preventDefault(); openProModal(true) }}
                  className="text-pm-text-muted focus:text-pm-text"
                >
                  <Archive className="h-4 w-4 mr-2" />
                  <span className="flex-1">{__('Archive', 'wedevs-project-manager')}</span>
                  <Crown className="h-3.5 w-3.5 text-pm-accent" />
                </DropdownMenuItem>
                <DropdownMenuItem
                  onSelect={(e) => { e.preventDefault(); openProModal(true) }}
                  className="text-pm-text-muted focus:text-pm-text"
                >
                  <Lock className="h-4 w-4 mr-2" />
                  <span className="flex-1">{__('Private', 'wedevs-project-manager')}</span>
                  <Crown className="h-3.5 w-3.5 text-pm-accent" />
                </DropdownMenuItem>
              </>
            )}

            {!isInbox && canDeleteTaskList && (
              <DropdownMenuItem data-testid="pm-tasklist-menu-delete" className="text-destructive focus:text-destructive" onClick={handleDeleteList} disabled={listActing}>
                <Trash2 className="h-4 w-4 mr-2" />
                {__('Delete', 'wedevs-project-manager')}
              </DropdownMenuItem>
            )}
          </DropdownMenuContent>
        </DropdownMenu>
      </div>

      {/* Expanded content */}
      {expanded && (
        <div className="overflow-x-auto">
          <div className="min-w-[1180px]">
          {totalIncomplete > 0 && (
            <div className="px-4 pt-3 pb-1.5">
              <span className="inline-flex items-center gap-1.5 rounded-md bg-amber-100 text-amber-700 px-2.5 py-0.5 text-[12px] font-medium uppercase tracking-wide">
                <Clock className="h-3.5 w-3.5" />{__('Pending', 'wedevs-project-manager')} ({totalIncomplete})
              </span>
            </div>
          )}
          {(incompleteTasks.length > 0 || completeTasks.length > 0) && (
            <div className={cn('grid items-center gap-2 px-4 py-2 border-b bg-muted/20 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70', TASK_GRID)}>
              <div className="flex items-center gap-1.5"><ListChecks className="h-3.5 w-3.5" />{__('Task', 'wedevs-project-manager')}</div>
              <div className="flex items-center gap-1.5"><Tag className="h-3.5 w-3.5" />{__('Type', 'wedevs-project-manager')}</div>
              <div className="flex items-center gap-1.5"><Tag className="h-3.5 w-3.5" />{__('Labels', 'wedevs-project-manager')}</div>
              <div className="flex items-center gap-1.5"><AlignLeft className="h-3.5 w-3.5" />{__('Description', 'wedevs-project-manager')}</div>
              <div className="flex items-center gap-1.5"><Users className="h-3.5 w-3.5" />{__('Assignee', 'wedevs-project-manager')}</div>
              <div className="flex items-center gap-1.5"><Calendar className="h-3.5 w-3.5" />{__('Due Date', 'wedevs-project-manager')}</div>
              <div className="flex items-center gap-1.5"><Flag className="h-3.5 w-3.5" />{__('Priority', 'wedevs-project-manager')}</div>
              <div className="flex items-center gap-1.5"><BarChart3 className="h-3.5 w-3.5" />{__('Progress', 'wedevs-project-manager')}</div>
              <div></div>
            </div>
          )}
          {/* Incomplete tasks */}
          {incompleteTasks.length > 0 ? (
            shownIncomplete.map((task, idx) => (
              <TaskRow
                key={task.id}
                task={task}
                projectId={projectId}
                listId={list.id}
                showLabels={showLabels}
                draggable={!sortKey && canCreateTask}
                onDragStart={() => handleTaskDragStart(idx)}
                onDragOver={(e) => handleTaskDragOver(e, idx)}
                onDrop={(e) => handleTaskDrop(e, idx)}
                onDragEnd={handleTaskDragEnd}
                isDragOver={dragOverTaskIdx === idx}
              />
            ))
          ) : null}

          {/* Load more incomplete */}
          {hasMoreIncomplete && incompleteTasks.length > 0 && (
            <div className="px-4 py-1.5 border-b border-border/40">
              <button
                type="button"
                className="text-sm text-pm-accent hover:underline disabled:opacity-50"
                disabled={loadingMore}
                aria-busy={loadingMore || undefined}
                onClick={() => handleLoadMore(0)}
              >
                {loadingMore ? <><Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />{__('Loading...', 'wedevs-project-manager')}</> : __('Load more tasks', 'wedevs-project-manager')}
              </button>
            </div>
          )}

          {incompleteTasks.length === 0 && !showNewTask ? (
            <EmptyState
              compact
              icon={ListChecks}
              title={__('No tasks yet', 'wedevs-project-manager')}
              description={canCreateTask ? __('Add a task to start tracking work in this list.', 'wedevs-project-manager') : undefined}
              action={canCreateTask ? (
                <Button
                  data-testid="pm-task-add-reveal"
                  size="sm"
                  className="gap-1.5 h-11 px-5"
                  onClick={() => setShowNewTask(true)}
                >
                  <Plus className="h-5 w-5" />
                  {__('Add a task', 'wedevs-project-manager')}
                </Button>
              ) : undefined}
            />
          ) : null}

          {/* Inline add task */}
          {showNewTask && canCreateTask && (
            <form
              data-testid="pm-task-quick-add"
              onSubmit={handleCreateTask}
              className="px-3 py-3 border-b border-border/40 bg-muted/5 space-y-2"
            >
              {/* Title row */}
              <div className="flex items-center gap-2">
                <TaskStatusCircle className="shrink-0" />
                <Input
                  data-testid="pm-task-quick-add-input"
                  autoFocus
                  value={newTitle}
                  onChange={e => setNewTitle(e.target.value)}
                  maxLength={255}
                  placeholder={__('Task name...', 'wedevs-project-manager')}
                  className="h-8 text-sm flex-1"
                  onKeyDown={e => { if (e.key === 'Escape') resetForm() }}
                />
                <Button
                  data-testid="pm-task-quick-add-more"
                  type="button"
                  variant="ghost"
                  size="sm"
                  className="h-8 px-1.5 text-[13px] text-pm-text-muted"
                  onClick={() => setExpandedForm(v => !v)}
                  title={__('More options', 'wedevs-project-manager')}
                >
                  {expandedForm ? __('Less', 'wedevs-project-manager') : __('More', 'wedevs-project-manager')}
                </Button>
              </div>

              {/* Expanded fields */}
              {expandedForm && (
                <div className="pl-[26px] space-y-2">
                  {/* Description */}
                  <RichTextEditor
                    content={newDesc}
                    onChange={setNewDesc}
                    placeholder={__('Description...', 'wedevs-project-manager')}
                    minHeight="60px"
                    users={project?.assignees?.data ?? []}
                  />

                  {/* Due date */}
                  <div className="flex items-center gap-2">
                    <label className="text-sm text-pm-text-muted w-16 shrink-0">{__('Due date', 'wedevs-project-manager')}</label>
                    <DatePicker
                      value={newDueDate}
                      onChange={v => setNewDueDate(v)}
                      className="h-8 text-sm w-40"
                    />
                  </div>

                  {/* Milestone */}
                  {milestones.length > 0 && (
                    <div className="flex items-center gap-2">
                      <label className="text-sm text-pm-text-muted w-16 shrink-0 flex items-center gap-1">
                        <MilestoneIcon className="h-3.5 w-3.5" />{__('Milestone', 'wedevs-project-manager')}
                      </label>
                      <select
                        value={selectedMilestone}
                        onChange={e => setSelectedMilestone(e.target.value)}
                        className="h-8 text-sm text-foreground rounded-md border border-input bg-background px-2 focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-ring w-48"
                      >
                        <option value="">{__('None', 'wedevs-project-manager')}</option>
                        {milestones.map(m => (
                          <option key={m.id} value={String(m.id)}>{m.title}</option>
                        ))}
                      </select>
                    </div>
                  )}

                  {/* Assignees */}
                  <div className="space-y-1.5">
                    <div className="flex items-center gap-2">
                      <label className="text-sm text-pm-text-muted w-16 shrink-0">{__('Assign', 'wedevs-project-manager')}</label>
                      <div className="relative flex-1" ref={assigneeBoxRef}>
                        <Input
                          value={assigneeSearch}
                          onChange={e => handleSearchUsers(e.target.value)}
                          onFocus={() => setAssigneeOpen(true)}
                          onKeyDown={e => { if (e.key === 'Escape') setAssigneeOpen(false) }}
                          placeholder={__('Search users...', 'wedevs-project-manager')}
                          className="h-8 text-sm"
                        />
                        {/* In the page flow, not absolute: the list sits in a horizontal
                            scroller (overflow-x-auto), which clips anything that overflows it. */}
                        {assigneeOpen && assigneeResults.length > 0 && (
                          <div className="mt-1 bg-background border rounded-lg shadow-xs max-h-72 overflow-y-auto p-1">
                            {assigneeResults.map(user => {
                              const isSelected = selectedAssignees.some(u => parseInt(u.id) === parseInt(user.id))
                              return (
                                <button
                                  key={user.id}
                                  type="button"
                                  className={cn("w-full flex items-center gap-2.5 rounded-md px-2 py-1.5 text-left", isSelected ?"bg-pm-accent/5":"hover:bg-muted/60")}
                                  onClick={() => isSelected ? removeAssignee(user.id) : addAssignee(user)}
                                >
                                  <UserAvatar user={user} size="md" className="shrink-0" />
                                  <div className="min-w-0 flex-1">
                                    <p className="text-sm font-medium text-pm-text-primary truncate">{user.display_name}</p>
                                    {user.email && <p className="text-[12px] text-pm-text-muted truncate">{user.email}</p>}
                                  </div>
                                  {isSelected && <Check className="h-4 w-4 text-pm-accent shrink-0" />}
                                </button>
                              )
                            })}
                          </div>
                        )}
                      </div>
                    </div>
                    {/* Selected assignees */}
                    {selectedAssignees.length > 0 && (
                      <div className="flex items-center gap-1.5 pl-[68px] flex-wrap">
                        {selectedAssignees.map(user => (
                          <span
                            key={user.id}
                            className="inline-flex items-center gap-1 text-sm bg-muted rounded-md pl-1 pr-2 py-0.5"
                          >
                            <UserAvatar user={user} size="sm" />
                            {user.display_name}
                            <button
                              type="button"
                              className="ml-0.5 text-pm-text-muted hover:text-destructive"
                              onClick={() => removeAssignee(user.id)}
                              aria-label={__('Remove', 'wedevs-project-manager')}
                            >
                              <X className="h-3.5 w-3.5" />
                            </button>
                          </span>
                        ))}
                      </div>
                    )}
                  </div>
                  {/* Privacy (Pro, capability-gated) — advanced option, under "More" */}
                  {userCan('view_private_task') && (
                    <div className="flex items-center gap-2">
                      <Checkbox
                        data-testid="pm-task-quick-add-private"
                        id={`new-task-private-${list.id}`}
                        checked={newTaskPrivate}
                        onCheckedChange={(v) => setNewTaskPrivate(!!v)}
                        disabled={!isPro}
                      />
                      <label
                        htmlFor={`new-task-private-${list.id}`}
                        className={cn('text-sm cursor-pointer', isPro ? 'text-pm-text-primary' : 'text-pm-text-muted')}
                      >
                        {__('Private', 'wedevs-project-manager')}
                      </label>
                      {!isPro && <ProBadge />}
                    </div>
                  )}
                </div>
              )}

              {/* Actions */}
              <div className="flex items-center gap-2">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  className="h-8 px-3 text-[13px]"
                  onClick={resetForm}
                >
                  {__('Cancel', 'wedevs-project-manager')}
                </Button>
                <Button
                  data-testid="pm-task-quick-add-submit"
                  type="submit"
                  size="sm"
                  className="h-8 px-3 text-[13px]"
                  disabled={!newTitle.trim()}
                  busy={creating}
                >
                  {__('Add Task', 'wedevs-project-manager')}
                </Button>
              </div>
            </form>
          )}

          {/* Completed tasks toggle */}
          {totalComplete > 0 && (
            <div className="border-t border-border/40">
              <button
                type="button"
                onClick={() => setShowCompleted(v => !v)}
                className="w-full flex items-center gap-2 px-4 py-2.5 text-[13px] font-medium text-pm-text-muted hover:bg-muted/20 bg-muted/10"
              >
                <ChevronDown
                  className="h-4 w-4"
                  style={{ transform: showCompleted ? 'rotate(0deg)' : 'rotate(-90deg)' }}
                />
                <span className="inline-flex items-center gap-1.5 rounded-md bg-emerald-100 text-emerald-700 px-2.5 py-0.5 text-[12px] font-medium uppercase tracking-wide">
                  <CheckCircle2 className="h-3.5 w-3.5" />
                  {totalComplete} {__('Completed', 'wedevs-project-manager')}
                </span>
              </button>
              {showCompleted && (
                <>
                  {shownComplete.map(task => (
                    <TaskRow key={task.id} task={task} projectId={projectId} listId={list.id} showLabels={showLabels} />
                  ))}
                  {hasMoreComplete && (
                    <div className="px-4 py-1.5">
                      <button
                        type="button"
                        className="text-sm text-pm-accent hover:underline disabled:opacity-50"
                        disabled={loadingMoreComplete}
                        aria-busy={loadingMoreComplete || undefined}
                        onClick={() => handleLoadMore(1)}
                      >
                        {loadingMoreComplete ? <><Loader2 className="mr-1.5 h-3.5 w-3.5 animate-spin" />{__('Loading...', 'wedevs-project-manager')}</> : __('Load more completed', 'wedevs-project-manager')}
                      </button>
                    </div>
                  )}
                </>
              )}
            </div>
          )}
          </div>
        </div>
      )}
    </div>
  )
}
