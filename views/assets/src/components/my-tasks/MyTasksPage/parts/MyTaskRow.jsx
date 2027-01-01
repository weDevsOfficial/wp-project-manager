import { __ } from '@wordpress/i18n';
import React, { useState } from "react";
import { Button } from "@components/ui/button";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from "@components/ui/dropdown-menu";
import { useTaskQuickActions, TaskQuickActionItems } from "@components/tasks/TaskQuickActions";
import { pmCanEditTask, pmCanCompleteTask } from "@hooks/usePermissions";
import { Badge } from "@components/ui/badge";
import { UserAvatar } from '@components/common/UserAvatar';
import TaskLabelBadges from "@components/tasks/TaskLabelBadges";
import TaskStatusCircle from "@components/common/TaskStatusCircle";
import { isPrivate } from "@lib/pm-utils";
import { cn } from "@lib/utils";
import { Lock, Layers, Calendar, CheckCircle2, Clock, MoreHorizontal, Pencil } from "lucide-react";
import {
  isTaskComplete,
  formatPmDate,
  isOverdue,
  taskPriority,
} from "@lib/pm-utils";
import { CommentCountButton } from '@components/common/CommentCountButton'

// Shared column grid — header (MyTasksPage) + rows must match.
// Task | Status | Priority | Type | Labels | Project | Assignee | Due | Actions
export const MYTASK_GRID =
  "grid-cols-[minmax(200px,2.2fr)_104px_96px_84px_minmax(90px,1fr)_minmax(110px,1.1fr)_100px_minmax(120px,1.1fr)_44px]";

export default function MyTaskRow({ task, projectTitle, onToggle, onOpen, onPatched, viewUser = null }) {
  const complete = isTaskComplete(task.status);
  const [toggling, setToggling] = useState(false);
  const projectId = task.project_id || task.project?.data?.id;
  // No project object here: edits for the creator or a PM manager, completion
  // by the server's per-task answer. The server checks every request anyway.
  const mayEdit = pmCanEditTask(task, null);
  const mayComplete = task.meta?.can_complete_task ?? pmCanCompleteTask(task, null);
  const quickActions = useTaskQuickActions({ task, projectId, onSaved: onPatched });
  const isMe = viewUser && String(viewUser.id) === String((typeof PM_Vars !== 'undefined' && PM_Vars.current_user?.ID) || '');
  const removeUser = viewUser
    ? {
        id: viewUser.id,
        label: isMe ? __('Remove me from task', 'wedevs-project-manager') : __('Unassign this user', 'wedevs-project-manager'),
        message: isMe ? __('Removed from your tasks', 'wedevs-project-manager') : __('User unassigned', 'wedevs-project-manager'),
      }
    : null;

  const handleToggle = async () => {
    if (toggling) return;
    setToggling(true);
    await onToggle(task);
    setToggling(false);
  };

  const assignees = Array.isArray(task.assignees)
    ? task.assignees
    : task.assignees?.data ?? [];

  const overdue = isOverdue(task.due_date, task.status);
  const project = projectTitle || task.project?.data?.title || "";

  const priority = taskPriority(task.priority);
  const priorityPill = priority === "urgent"
    ? "bg-red-600 text-white"
    : priority === "high"
    ? "bg-red-100 text-red-700"
    : priority === "medium"
      ? "bg-amber-100 text-amber-700"
      : "bg-emerald-100 text-emerald-700";
  const priorityLabel = priority === "urgent"
    ? __("Urgent", 'wedevs-project-manager')
    : priority === "high"
    ? __("High", 'wedevs-project-manager')
    : priority === "medium"
      ? __("Medium", 'wedevs-project-manager')
      : __("Low", 'wedevs-project-manager');

  return (
    <div data-testid="pm-my-task-row"className={cn("grid items-center gap-2 px-4 py-3 border-b border-pm-border/40 last:border-b-0 hover:bg-muted/40 group", MYTASK_GRID)}>
      {/* Task */}
      <div className="flex items-center gap-2 min-w-0">
        <button
          type="button"
          onClick={handleToggle}
          disabled={toggling}
          aria-busy={toggling || undefined}
          aria-pressed={complete}
          aria-label={(complete
            ? /* translators: %s is the task title. */ __('Mark "%s" incomplete', 'wedevs-project-manager')
            : /* translators: %s is the task title. */ __('Mark "%s" complete', 'wedevs-project-manager')).replace('%s', task.title)}
          className="shrink-0 disabled:opacity-50"
        >
          <TaskStatusCircle complete={complete} />
        </button>
        <button
          type="button"
          className={cn(
            "min-w-0 text-left text-sm truncate hover:text-pm-accent ",
            complete ? "line-through text-pm-text-muted" : "text-pm-text-primary",
          )}
          data-testid="pm-my-task-title"
          onClick={() => onOpen && onOpen(task)}
          title={task.title}
        >
          {task.title}
        </button>
        {(task.meta?.total_sub_task ?? 0) > 0 && (
          <span className="flex items-center gap-0.5 text-[11px] text-pm-text-muted shrink-0">
            <Layers className="h-4 w-4" />{task.meta.total_sub_task}
          </span>
        )}
        <CommentCountButton task={task} count={Number(task.meta?.total_comment ?? 0)} className="text-[11px]" />
        {isPrivate(task.meta?.privacy) && (
          <Lock className="h-4 w-4 text-amber-500 shrink-0" />
        )}
      </div>

      {/* Status */}
      <div className="min-w-0">
        <span
          className={cn(
            "inline-flex items-center gap-1 rounded-md px-2.5 py-0.5 text-[12px] font-medium",
            complete ? "bg-emerald-100 text-emerald-700" : "bg-amber-100 text-amber-700",
          )}
        >
          {complete ? <CheckCircle2 className="h-3.5 w-3.5" /> : <Clock className="h-3.5 w-3.5" />}
          {complete ? __("Completed", 'wedevs-project-manager') : __("Pending", 'wedevs-project-manager')}
        </span>
      </div>

      {/* Priority */}
      <div className="min-w-0">
        {priority ? (
          <span className={cn("inline-flex items-center rounded-md px-2.5 py-0.5 text-[12px] font-medium", priorityPill)}>
            {priorityLabel}
          </span>
        ) : (
          <span className="text-[13px] text-pm-text-muted">—</span>
        )}
      </div>

      {/* Type */}
      <div className="min-w-0">
        {task.type?.title ? (
          <Badge variant="outline" className="max-w-full truncate text-[11px] px-2 py-0.5 h-auto font-normal text-muted-foreground">
            {task.type.title}
          </Badge>
        ) : (
          <span className="text-[13px] text-pm-text-muted">—</span>
        )}
      </div>

      {/* Labels */}
      <div className="flex items-center gap-1 flex-wrap min-w-0 overflow-hidden">
        <TaskLabelBadges task={task} variant="full" />
      </div>

      {/* Project */}
      <div className="min-w-0 text-[13px] text-pm-text-muted truncate">
        {project || "—"}
      </div>

      {/* Assignee */}
      <div className="flex items-center -space-x-1.5 min-w-0">
        {assignees.length > 0 ? (
          assignees.slice(0, 3).map((u) => (
            <UserAvatar key={u.id || u.ID} user={u} size="md" className="border-2 border-background" />
          ))
        ) : (
          <span className="text-[13px] text-pm-text-muted">—</span>
        )}
      </div>

      {/* Due */}
      <div className={cn("flex items-center gap-1 text-[13px] min-w-0", overdue ? "text-red-500" : "text-pm-text-muted")}>
        {formatPmDate(task.due_date) ? (
          <>
            <Calendar className="h-4 w-4 shrink-0" />
            <span className="truncate">{formatPmDate(task.due_date)}</span>
            {overdue && (
              <Badge variant="destructive" className="text-[10px] px-1 py-0 h-4 shrink-0">
                {__('Overdue', 'wedevs-project-manager')}
              </Badge>
            )}
          </>
        ) : (
          <span>—</span>
        )}
      </div>

      {/* Actions */}
      <div className="opacity-0 group-hover:opacity-100 focus-within:opacity-100 justify-self-end">
        {projectId && (
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button data-testid="pm-my-task-actions" aria-label={__('Task actions', 'wedevs-project-manager')} variant="ghost" size="icon" className="h-6 w-6">
                <MoreHorizontal className="h-4 w-4" />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end">
              <DropdownMenuItem data-testid="pm-task-menu-edit" onClick={onOpen}>
                <Pencil className="h-4 w-4 mr-2" />
                {__('Edit', 'wedevs-project-manager')}
              </DropdownMenuItem>
              <TaskQuickActionItems
                task={task}
                actions={quickActions}
                listId={task.task_list_id || task.task_list?.data?.id}
                mayEdit={mayEdit}
                mayComplete={mayComplete}
                isComplete={complete}
                toggling={toggling}
                onToggleComplete={handleToggle}
                removeUser={removeUser}
              />
            </DropdownMenuContent>
          </DropdownMenu>
        )}
      </div>
    </div>
  );
}
