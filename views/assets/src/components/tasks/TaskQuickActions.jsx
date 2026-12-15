import { __ } from '@wordpress/i18n'
import React, { useCallback, useState } from 'react'
import { useAppDispatch } from '@store/index'
import { openTaskSheet, focusTaskSheet } from '@store/tasksSlice'
import { useApi } from '@hooks/useApi'
import { useToast } from '@hooks/useToast'
import { formatPmDate, taskPriority } from '@lib/pm-utils'
import {
  DropdownMenuItem,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuSub,
  DropdownMenuSubContent,
  DropdownMenuSubTrigger,
} from '@components/ui/dropdown-menu'
import { CheckCircle2, RotateCcw, Link, UserPlus, UserMinus, Calendar, MessageSquare, Flag } from 'lucide-react'

const currentUserId = () => Number((typeof PM_Vars !== 'undefined' && PM_Vars.current_user?.ID) || 0)

const dayFromToday = (days) => {
  const d = new Date()
  d.setDate(d.getDate() + days)
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

/**
 * Quick task edits shared by the task list rows and My Tasks.
 *
 * @param {object}   args.task      Task.
 * @param {number}   args.projectId Project id.
 * @param {Function} args.onSaved   (taskId, patch) => void, with the fields the server returned.
 */
export function useTaskQuickActions({ task, projectId, onSaved }) {
  const dispatch = useAppDispatch()
  const api = useApi()
  const toast = useToast()
  const [acting, setActing] = useState(false)

  // Saves only the given fields: the update endpoint keeps assignees,
  // privacy and description when they are not sent.
  const quickUpdate = useCallback(async (data, message) => {
    if (acting) return false
    setActing(true)
    try {
      const res = await api.post(`projects/${projectId}/tasks/${task.id}/update`, {
        project_id: projectId,
        title: task.title,
        ...data,
      })
      const saved = res?.data ?? {}
      onSaved?.(task.id, { due_date: saved.due_date, start_at: saved.start_at, priority: saved.priority, assignees: saved.assignees })
      toast.success(message)
      return true
    } catch (err) {
      toast.error(__('Failed to update task', 'wedevs-project-manager'), typeof err === 'string' ? err : err?.message)
      return false
    } finally {
      setActing(false)
    }
  }, [acting, api, projectId, task.id, task.title, onSaved, toast])

  const openComments = useCallback(() => {
    dispatch(openTaskSheet({ ...task, project_id: task.project_id || projectId }))
    dispatch(focusTaskSheet('comments'))
  }, [dispatch, task, projectId])

  const copyLink = useCallback(async (listId) => {
    const hashPath = listId
      ? `#/projects/${projectId}/task-lists/${listId}/tasks/${task.id}`
      : `#/projects/${projectId}/task-lists/tasks/${task.id}`
    try {
      await navigator.clipboard.writeText(`${window.location.origin}${window.location.pathname}${window.location.search}${hashPath}`)
      toast.success(__('Link copied', 'wedevs-project-manager'))
    } catch {
      toast.error(__('Could not copy the link', 'wedevs-project-manager'))
    }
  }, [projectId, task.id, toast])

  const assigneeList = Array.isArray(task.assignees) ? task.assignees : (task.assignees?.data ?? [])
  const assigneeIds = assigneeList.map((a) => Number(a.id)).filter(Boolean)

  return { acting, quickUpdate, openComments, copyLink, assigneeIds }
}

/**
 * The shared quick-action items of a task's ⋯ menu.
 *
 * @param {object}   props.task           Task.
 * @param {object}   props.actions        useTaskQuickActions() result.
 * @param {number}   props.listId         List id for the copied link, if known.
 * @param {boolean}  props.mayEdit        User may edit the task (creator or manager).
 * @param {boolean}  props.mayComplete    User may complete/reopen it.
 * @param {boolean}  props.isComplete     Task is complete.
 * @param {boolean}  props.toggling       A status change is running.
 * @param {Function} props.onToggleComplete Complete/reopen handler.
 * @param {object}   props.removeUser     { id, name } to offer "Remove ..." for (My Tasks), or null.
 */
export function TaskQuickActionItems({ task, actions, listId, mayEdit, mayComplete, isComplete, toggling, onToggleComplete, removeUser = null }) {
  const { acting, quickUpdate, openComments, copyLink, assigneeIds } = actions
  const me = currentUserId()
  const priority = taskPriority(task.priority)
  const hasDue = !!formatPmDate(task.due_date)

  return (
    <>
      <DropdownMenuItem data-testid="pm-task-menu-comments" onClick={openComments}>
        <MessageSquare className="h-4 w-4 mr-2" />
        {__('Comments', 'wedevs-project-manager')}
      </DropdownMenuItem>
      {mayComplete && (
        <DropdownMenuItem data-testid="pm-task-menu-complete" onClick={onToggleComplete} disabled={toggling}>
          {isComplete
            ? <><RotateCcw className="h-4 w-4 mr-2" />{__('Reopen', 'wedevs-project-manager')}</>
            : <><CheckCircle2 className="h-4 w-4 mr-2" />{__('Mark complete', 'wedevs-project-manager')}</>}
        </DropdownMenuItem>
      )}
      <DropdownMenuItem data-testid="pm-task-menu-copy-link" onClick={() => copyLink(listId)}>
        <Link className="h-4 w-4 mr-2" />
        {__('Copy link', 'wedevs-project-manager')}
      </DropdownMenuItem>
      {mayEdit && (
        <>
          <DropdownMenuSeparator />
          {me > 0 && !assigneeIds.includes(me) && (
            <DropdownMenuItem
              data-testid="pm-task-menu-assign-me"
              disabled={acting}
              onClick={() => quickUpdate({ assignees: [...assigneeIds, me] }, __('Assigned to you', 'wedevs-project-manager'))}
            >
              <UserPlus className="h-4 w-4 mr-2" />
              {__('Assign to me', 'wedevs-project-manager')}
            </DropdownMenuItem>
          )}
          {removeUser && assigneeIds.includes(Number(removeUser.id)) && (
            <DropdownMenuItem
              data-testid="pm-task-menu-unassign"
              disabled={acting}
              onClick={() => {
                const rest = assigneeIds.filter((id) => id !== Number(removeUser.id))
                // [-1] tells the endpoint "no assignees", as the task sheet does.
                quickUpdate({ assignees: rest.length ? rest : [-1] }, removeUser.message)
              }}
            >
              <UserMinus className="h-4 w-4 mr-2" />
              {removeUser.label}
            </DropdownMenuItem>
          )}
          <DropdownMenuSub>
            <DropdownMenuSubTrigger data-testid="pm-task-menu-due" disabled={acting}>
              <Calendar className="h-4 w-4 mr-2" />
              {__('Due date', 'wedevs-project-manager')}
            </DropdownMenuSubTrigger>
            <DropdownMenuSubContent>
              {[
                { key: 'today', label: __('Today', 'wedevs-project-manager'), value: dayFromToday(0) },
                { key: 'tomorrow', label: __('Tomorrow', 'wedevs-project-manager'), value: dayFromToday(1) },
                { key: 'next-week', label: __('Next week', 'wedevs-project-manager'), value: dayFromToday(7) },
              ].map((opt) => (
                <DropdownMenuItem
                  key={opt.key}
                  data-testid={`pm-task-menu-due-${opt.key}`}
                  onClick={() => quickUpdate({ due_date: opt.value }, __('Due date updated', 'wedevs-project-manager'))}
                >
                  {opt.label}
                </DropdownMenuItem>
              ))}
              {hasDue && (
                <DropdownMenuItem
                  data-testid="pm-task-menu-due-clear"
                  onClick={() => quickUpdate({ due_date: '' }, __('Due date cleared', 'wedevs-project-manager'))}
                >
                  {__('Clear', 'wedevs-project-manager')}
                </DropdownMenuItem>
              )}
            </DropdownMenuSubContent>
          </DropdownMenuSub>
          <DropdownMenuSub>
            <DropdownMenuSubTrigger data-testid="pm-task-menu-priority" disabled={acting}>
              <Flag className="h-4 w-4 mr-2" />
              {__('Priority', 'wedevs-project-manager')}
            </DropdownMenuSubTrigger>
            <DropdownMenuSubContent className="min-w-[140px]">
              <DropdownMenuRadioGroup
                value={priority ?? ''}
                onValueChange={(value) => value !== priority && quickUpdate({ priority: value }, __('Priority updated', 'wedevs-project-manager'))}
              >
                {[
                  { value: 'low', label: __('Low', 'wedevs-project-manager') },
                  { value: 'medium', label: __('Medium', 'wedevs-project-manager') },
                  { value: 'high', label: __('High', 'wedevs-project-manager') },
                ].map((opt) => (
                  <DropdownMenuRadioItem key={opt.value} value={opt.value} data-testid={`pm-task-menu-priority-${opt.value}`}>
                    {opt.label}
                  </DropdownMenuRadioItem>
                ))}
              </DropdownMenuRadioGroup>
            </DropdownMenuSubContent>
          </DropdownMenuSub>
        </>
      )}
    </>
  )
}
