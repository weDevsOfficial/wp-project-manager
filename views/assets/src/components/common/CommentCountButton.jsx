import { __, _n, sprintf } from '@wordpress/i18n'
import React, { useCallback } from 'react'
import { useAppDispatch } from '@store/index'
import { openTaskSheet, focusTaskSheet } from '@store/tasksSlice'
import { cn } from '@lib/utils'
import { MessageSquare } from 'lucide-react'

/**
 * A task's comment count that opens the task sheet on its Comments tab.
 *
 * @param {object} props.task      Task as the listing has it (opens the sheet).
 * @param {number} props.count     Comments to show; nothing renders for 0.
 * @param {string} props.className Extra classes (text size per listing).
 */
export function CommentCountButton({ task, count, className }) {
  const dispatch = useAppDispatch()

  const open = useCallback((e) => {
    // Rows and kanban cards open the sheet or start a drag on click/pointer down.
    e.preventDefault()
    e.stopPropagation()
    dispatch(openTaskSheet(task))
    dispatch(focusTaskSheet('comments'))
  }, [dispatch, task])

  if (!count) return null

  return (
    <button
      type="button"
      data-testid="pm-task-comment-count"
      onClick={open}
      onPointerDown={(e) => e.stopPropagation()}
      aria-label={sprintf(/* translators: %d is the number of comments on the task. */ _n('%d comment, open', '%d comments, open', count, 'wedevs-project-manager'), count)}
      title={__('Open comments', 'wedevs-project-manager')}
      className={cn('inline-flex items-center gap-0.5 rounded px-0.5 text-[12px] text-pm-text-muted shrink-0 hover:text-pm-accent hover:bg-pm-accent/10 focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-ring', className)}
    >
      <MessageSquare className="h-4 w-4" />
      {count}
    </button>
  )
}

export default CommentCountButton
