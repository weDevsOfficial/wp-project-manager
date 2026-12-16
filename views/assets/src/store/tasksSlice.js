import { createSlice, createAsyncThunk } from '@reduxjs/toolkit'
import { useApi } from '@hooks/useApi'
import { resetProjectState } from './actions'

const api = useApi()

// ── State ─────────────────────────────────────────────

const initialState = {
  currentTask:         null,
  taskSheetOpen:       false,
  taskModifiedInSheet: false,
  taskComments:        [],
  // Bumped by every comment add/edit/delete: a task fetch started before one keeps the local comments.
  commentsRev:         0,
  fetchRevs:           {},
  loading:             false,
  saving:              false,
}

// ── Async thunks ──────────────────────────────────────

export const fetchTask = createAsyncThunk(
  'tasks/fetchTask',
  async ({ projectId, taskId }, { rejectWithValue }) => {
    try {
      // Vue uses: with: 'boards,comments,activities,project'
      // Pro transformer auto-adds: labels, time, custom_fields
      const res = await api.get(
        `projects/${projectId}/tasks/${taskId}`,
        { with: 'assignees,comments,labels,activities,project' },
      )
      return res.data
    } catch (e) {
      return rejectWithValue(e.message ?? 'Failed to load task')
    }
  },
)

export const createTask = createAsyncThunk(
  'tasks/createTask',
  async (
    { projectId, payload },
    { rejectWithValue },
  ) => {
    try {
      const res = await api.post(
        `projects/${projectId}/tasks`,
        { ...payload, project_id: projectId },
      )
      return res.data
    } catch (e) {
      return rejectWithValue(e.message ?? 'Failed to create task')
    }
  },
)

export const updateTask = createAsyncThunk(
  'tasks/updateTask',
  async (
    { projectId, taskId, data },
    { getState, rejectWithValue },
  ) => {
    try {
      // API validator requires title + project_id on every update
      const state = getState().tasks
      const current = state.currentTask
      const payload = {
        project_id: projectId,
        title: current?.title ?? '',
        ...data,
      }
      const res = await api.post(
        `projects/${projectId}/tasks/${taskId}/update`,
        payload,
      )
      return res.data
    } catch (e) {
      return rejectWithValue(e.message ?? 'Failed to update task')
    }
  },
)

export const changeTaskStatus = createAsyncThunk(
  'tasks/changeTaskStatus',
  async (
    { projectId, taskId, status },
    { rejectWithValue },
  ) => {
    try {
      await api.post(`projects/${projectId}/tasks/${taskId}/change-status`, { status })
      return { taskId, status }
    } catch (e) {
      return rejectWithValue(e.message ?? 'Failed to change task status')
    }
  },
)

export const deleteTask = createAsyncThunk(
  'tasks/deleteTask',
  async (
    { projectId, taskId },
    { rejectWithValue },
  ) => {
    try {
      await api.post(`projects/${projectId}/tasks/${taskId}/delete`)
      return taskId
    } catch (e) {
      return rejectWithValue(e.message ?? 'Failed to delete task')
    }
  },
)

export const duplicateTask = createAsyncThunk(
  'tasks/duplicateTask',
  async (taskId, { rejectWithValue }) => {
    try {
      // duplicate endpoint uses wp_send_json_success → { success: true, data: { task, list_id, project_id } }
      const res = await api.post(`tasks/${taskId}/duplicate`)
      const task = res.data?.task
      const listId = res.data?.list_id
      return { task, listId }
    } catch (e) {
      return rejectWithValue(e.message ?? 'Failed to duplicate task')
    }
  },
)

export const sortTasks = createAsyncThunk(
  'tasks/sortTasks',
  async (
    { projectId, listId, taskId, orders, receive },
    { rejectWithValue },
  ) => {
    try {
      await api.post(`projects/${projectId}/tasks/sorting`, {
        project_id: projectId,
        list_id: listId,
        task_id: taskId,
        orders,
        receive,
      })
      return { listId, taskId, orders, receive }
    } catch (e) {
      return rejectWithValue(e.message ?? 'Failed to sort tasks')
    }
  },
)

export const addTaskComment = createAsyncThunk(
  'tasks/addTaskComment',
  async (
    { projectId, taskId, content, mentionedUsers = '', notifyUsers = [] },
    { rejectWithValue },
  ) => {
    try {
      // Comment endpoint is projects/{pid}/comments (NOT tasks/{tid}/comments)
      // Requires: content, commentable_id, commentable_type, project_id
      const res = await api.post(
        `projects/${projectId}/comments`,
        {
          content,
          commentable_id: taskId,
          commentable_type: 'task',
          mentioned_users: mentionedUsers,
          notify_users: Array.isArray(notifyUsers) ? notifyUsers : [],
          project_id: projectId,
        },
      )
      return res.data
    } catch (e) {
      return rejectWithValue(e.message ?? 'Failed to add comment')
    }
  },
)

export const updateTaskComment = createAsyncThunk(
  'tasks/updateTaskComment',
  async (
    { projectId, commentId, content, mentionedUsers = '', files = [], filesToDelete = [] },
    { rejectWithValue },
  ) => {
    try {
      const hasFileChange = (files && files.length > 0) || (filesToDelete && filesToDelete.length > 0)
      let res
      if (hasFileChange) {
        const fd = new FormData()
        fd.append('content', content)
        fd.append('project_id', projectId)
        fd.append('mentioned_users', mentionedUsers)
        fd.append('notify_users', mentionedUsers)
        files.forEach(f => fd.append('files[]', f))
        filesToDelete.forEach(id => fd.append('files_to_delete[]', String(id)))
        res = await api.upload(`projects/${projectId}/comments/${commentId}`, fd)
      } else {
        res = await api.post(`projects/${projectId}/comments/${commentId}`, {
          content,
          project_id: projectId,
          mentioned_users: mentionedUsers,
          notify_users: mentionedUsers,
        })
      }
      return { commentId, content, data: res.data }
    } catch (e) {
      return rejectWithValue(e.message ?? 'Failed to update comment')
    }
  },
)

export const deleteTaskComment = createAsyncThunk(
  'tasks/deleteTaskComment',
  async ({ projectId, commentId, taskId }, { rejectWithValue }) => {
    try {
      await api.post(`projects/${projectId}/comments/${commentId}/delete`)
      return { commentId, taskId }
    } catch (e) {
      return rejectWithValue(e.message ?? 'Failed to delete comment')
    }
  },
)

// ── Slice ─────────────────────────────────────────────

const tasksSlice = createSlice({
  name: 'tasks',
  initialState,
  reducers: {
    openTaskSheet(state, action) {
      state.currentTask = action.payload
      state.taskSheetOpen = true
      state.taskModifiedInSheet = false
    },
    // Part of the open sheet to bring into view ('comments'), set right after
    // openTaskSheet by a comment count or a "Comments" menu item.
    focusTaskSheet(state, action) {
      state.sheetFocus = action.payload ?? null
    },
    closeTaskSheet(state) {
      state.sheetFocus = null
      state.taskSheetOpen = false
      state.currentTask = null
      state.taskComments = []
    },
    updateCurrentTaskMeta(state, action) {
      if (state.currentTask) {
        state.currentTask = {
          ...state.currentTask,
          meta: { ...state.currentTask.meta, ...action.payload },
        }
      }
    },
    markTaskModified(state) {
      state.taskModifiedInSheet = true
    },
    setCommentReplies(state, action) {
      const { commentId, replies } = action.payload
      const comment = state.taskComments.find(c => c.id === commentId)
      if (comment) {
        comment.replies = { ...(comment.replies || {}), data: replies }
        comment.meta = { ...(comment.meta || {}), total_replies: replies.length }
      }
    },
  },
  extraReducers: (builder) => {
    builder.addCase(fetchTask.pending, (state, action) => {
      state.loading = true
      state.fetchRevs[action.meta.requestId] = state.commentsRev
    })
    builder.addCase(fetchTask.fulfilled, (state, action) => {
      state.loading = false
      const startRev = state.fetchRevs[action.meta.requestId]
      delete state.fetchRevs[action.meta.requestId]
      const incomingId = action.payload?.id
      const currentId = state.currentTask?.id
      // Drop late responses for tasks the user has navigated away from.
      // Without this guard, slow servers can deliver task A's response after
      // the user opens task B, overwriting B and causing a re-fetch ping-pong.
      if (currentId == null || String(currentId) !== String(incomingId)) return
      // A comment changed while this fetch ran: its comments are older than ours.
      if (startRev !== state.commentsRev && state.currentTask) {
        const total = state.currentTask.meta?.total_comment
        state.currentTask = { ...action.payload, comments: state.currentTask.comments, meta: { ...(action.payload?.meta || {}), total_comment: total } }
        return
      }
      state.currentTask = action.payload
      state.taskComments = action.payload?.comments?.data ?? []
    })
    builder.addCase(fetchTask.rejected, (state, action) => {
      state.loading = false
      delete state.fetchRevs[action.meta.requestId]
    })

    builder.addCase(createTask.pending, (state) => { state.saving = true })
    builder.addCase(createTask.fulfilled, (state) => { state.saving = false })
    builder.addCase(createTask.rejected, (state) => { state.saving = false })

    builder.addCase(updateTask.pending, (state) => { state.saving = true })
    builder.addCase(updateTask.fulfilled, (state, action) => {
      state.saving = false
      state.taskModifiedInSheet = true
      if (action.payload && state.currentTask?.id === action.payload.id) {
        state.currentTask = { ...state.currentTask, ...action.payload }
      }
    })
    builder.addCase(updateTask.rejected, (state) => { state.saving = false })

    builder.addCase(changeTaskStatus.fulfilled, (state, action) => {
      state.taskModifiedInSheet = true
      if (state.currentTask?.id === action.payload.taskId) {
        state.currentTask = { ...state.currentTask, status: action.payload.status }
      }
    })

    builder.addCase(addTaskComment.fulfilled, (state, action) => {
      state.commentsRev++
      if (action.payload) {
        state.taskComments.push(action.payload)
        if (state.currentTask?.meta) {
          state.currentTask.meta.total_comment = (parseInt(state.currentTask.meta.total_comment, 10) || 0) + 1
        }
      }
    })
    builder.addCase(updateTaskComment.fulfilled, (state, action) => {
      state.commentsRev++
      const { commentId, content, data } = action.payload
      const idx = state.taskComments.findIndex(c => c.id === commentId)
      if (idx >= 0) {
        const updated = { ...state.taskComments[idx], content }
        if (data && data.files) updated.files = data.files
        state.taskComments[idx] = updated
      }
    })
    builder.addCase(deleteTaskComment.fulfilled, (state, action) => {
      state.commentsRev++
      state.taskComments = state.taskComments.filter(c => c.id !== action.payload.commentId)
      if (state.currentTask?.meta) {
        state.currentTask.meta.total_comment = Math.max(0, (parseInt(state.currentTask.meta.total_comment, 10) || 0) - 1)
      }
    })

    // Global project reset — clear task sheet and comments
    builder.addCase(resetProjectState, () => initialState)
  },
})

export const { openTaskSheet, focusTaskSheet, closeTaskSheet, updateCurrentTaskMeta, markTaskModified, setCommentReplies } = tasksSlice.actions
export default tasksSlice.reducer
