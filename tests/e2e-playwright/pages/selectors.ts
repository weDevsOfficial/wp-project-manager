// Every PM element the harness touches is located by a `data-testid` from the
// app (Free JSX). The ids live in TestIds; Selectors maps them to CSS so the
// Base helpers (validateAndClick etc.) can keep taking string locators.
// Rows that repeat (tasks, lists, projects, ...) carry a row id; scope them by
// the row's visible text with getByTestId(row).filter({ hasText }).
// Only WordPress core screens (login form, admin menu) and the PHP mount node
// keep their own ids, since the app does not render them.

export const TestIds = {
  // Loading placeholder (shared Skeleton and hand-made loading blocks).
  loading: 'pm-loading',
  topbar: 'pm-topbar',

  // Projects list + create/edit sheet
  projectsNew: 'pm-projects-new',
  projectsAiCreate: 'pm-projects-ai-create',
  projectsSearch: 'pm-projects-search',
  projectCard: 'pm-project-card',
  projectRow: 'pm-project-row',
  projectTitle: 'pm-project-title',
  projectStar: 'pm-project-star',
  projectActions: 'pm-project-actions',
  projectMenuEdit: 'pm-project-menu-edit',
  projectMenuStatus: 'pm-project-menu-status',
  projectMenuDelete: 'pm-project-menu-delete',
  projectMenuArchive: 'pm-project-menu-archive',
  projectMenuRestore: 'pm-project-menu-restore',
  projectDeleteDialog: 'pm-project-delete-dialog',
  projectDeleteConfirm: 'pm-project-delete-confirm',
  projectSheet: 'pm-project-sheet',
  projectSheetTitle: 'pm-project-sheet-title',
  projectSheetCategory: 'pm-project-sheet-category',
  projectSheetCategoryOption: 'pm-project-sheet-category-option',
  projectSheetSubmit: 'pm-project-sheet-submit',
  projectNav: (key: string) => `pm-project-nav-${key}`,

  // Shared confirm dialog (useConfirm)
  confirmDialog: 'pm-confirm-dialog',
  confirmOk: 'pm-confirm-ok',
  confirmCancel: 'pm-confirm-cancel',

  // Task lists
  taskListNew: 'pm-tasklist-new',
  taskListForm: 'pm-tasklist-form',
  taskListFormTitle: 'pm-tasklist-form-title',
  taskListFormDescription: 'pm-tasklist-form-description',
  taskListFormPrivate: 'pm-tasklist-form-private',
  taskListFormSubmit: 'pm-tasklist-form-submit',
  taskList: 'pm-tasklist',
  taskListHeader: 'pm-tasklist-header',
  taskListTitle: 'pm-tasklist-title',
  taskListPrivateIcon: 'pm-tasklist-private-icon',
  taskListOptions: 'pm-tasklist-options',
  taskListMenu: 'pm-tasklist-menu',
  taskListMenuRename: 'pm-tasklist-menu-rename',
  taskListMenuPrivacy: 'pm-tasklist-menu-privacy',
  taskListMenuDelete: 'pm-tasklist-menu-delete',
  taskListRenameInput: 'pm-tasklist-rename-input',
  taskListRenameSave: 'pm-tasklist-rename-save',

  // Task rows + quick add
  taskAddReveal: 'pm-task-add-reveal',
  taskQuickAdd: 'pm-task-quick-add',
  taskQuickAddInput: 'pm-task-quick-add-input',
  taskQuickAddMore: 'pm-task-quick-add-more',
  taskQuickAddPrivate: 'pm-task-quick-add-private',
  taskQuickAddSubmit: 'pm-task-quick-add-submit',
  taskRow: 'pm-task-row',
  taskStatus: 'pm-task-status',
  taskTitle: 'pm-task-title',
  taskPrivateIcon: 'pm-task-private-icon',
  taskActions: 'pm-task-actions',
  taskMenuDuplicate: 'pm-task-menu-duplicate',
  taskMenuDelete: 'pm-task-menu-delete',
  taskMenuComplete: 'pm-task-menu-complete',
  taskMenuAssignMe: 'pm-task-menu-assign-me',
  taskMenuUnassign: 'pm-task-menu-unassign',
  taskMenuDue: 'pm-task-menu-due',
  taskMenuDueOption: (key: string) => `pm-task-menu-due-${key}`,
  taskMenuPriority: 'pm-task-menu-priority',
  taskMenuPriorityOption: (value: string) => `pm-task-menu-priority-${value}`,

  // Task detail sheet
  taskSheet: 'pm-task-sheet',
  taskSheetDatesEdit: 'pm-task-sheet-dates-edit',
  taskSheetDueDate: 'pm-task-sheet-due-date',
  taskSheetDatesSave: 'pm-task-sheet-dates-save',
  datePickerToday: 'pm-date-picker-today',
  taskSheetAssignees: 'pm-task-sheet-assignees',
  taskSheetAssigneeAdd: 'pm-task-sheet-assignee-add',
  taskSheetMemberSearch: 'pm-task-sheet-member-search',
  taskSheetMemberOption: 'pm-task-sheet-member-option',
  taskSheetDescriptionEdit: 'pm-task-sheet-description-edit',
  taskSheetDescriptionEditor: 'pm-task-sheet-description-editor',
  taskSheetDescriptionSave: 'pm-task-sheet-description-save',
  taskSheetMilestone: 'pm-task-sheet-milestone',
  attributePickerTrigger: 'pm-attribute-picker-trigger',
  attributePickerOption: 'pm-attribute-picker-option',
  taskSheetPrivacy: 'pm-task-sheet-privacy',

  // Comments (task sheet, single list page, discussion detail share these)
  comment: 'pm-comment',
  commentEdit: 'pm-comment-edit',
  commentDelete: 'pm-comment-delete',
  commentEditEditor: 'pm-comment-edit-editor',
  commentSave: 'pm-comment-save',
  commentComposer: 'pm-comment-composer',
  commentSubmit: 'pm-comment-submit',
  commentAttachmentImage: 'pm-comment-attachment-image',
  fileUploadInput: 'pm-file-upload-input',
  fileUploadItem: 'pm-file-upload-item',
  commentReplies: 'pm-comment-replies',
  mentionOption: 'pm-mention-option',
  commentReply: 'pm-comment-reply',
  replyLink: 'pm-reply-link',
  replyCount: 'pm-reply-count',
  replyComposer: 'pm-reply-composer',
  replySend: 'pm-reply-send',
  replyEdit: 'pm-comment-reply-edit',
  replyDelete: 'pm-comment-reply-delete',
  replyEditor: 'pm-comment-reply-editor',
  replySave: 'pm-comment-reply-save',

  // Milestones
  milestoneNew: 'pm-milestone-new',
  milestoneDialog: 'pm-milestone-dialog',
  milestoneFormTitle: 'pm-milestone-form-title',
  milestoneFormDescription: 'pm-milestone-form-description',
  milestoneFormSubmit: 'pm-milestone-form-submit',
  milestoneCard: 'pm-milestone-card',
  milestoneTitle: 'pm-milestone-title',
  milestoneActions: 'pm-milestone-actions',
  milestoneMenuEdit: 'pm-milestone-menu-edit',
  milestoneMenuStatus: 'pm-milestone-menu-status',
  milestoneMenuPrivacy: 'pm-milestone-menu-privacy',
  milestoneMenuDelete: 'pm-milestone-menu-delete',

  // Discussions
  discussionNew: 'pm-discussion-new',
  discussionFormTitle: 'pm-discussion-form-title',
  discussionFormBody: 'pm-discussion-form-body',
  discussionFormSubmit: 'pm-discussion-form-submit',
  discussionRow: 'pm-discussion-row',
  discussionTitle: 'pm-discussion-title',
  discussionDetailTitle: 'pm-discussion-detail-title',
  discussionDetailActions: 'pm-discussion-detail-actions',
  discussionMenuPrivacy: 'pm-discussion-menu-privacy',
  discussionMenuDelete: 'pm-discussion-menu-delete',

  // Categories
  categoryNew: 'pm-category-new',
  categorySheet: 'pm-category-sheet',
  categorySheetName: 'pm-category-sheet-name',
  categorySheetSubmit: 'pm-category-sheet-submit',
  categoryRow: 'pm-category-row',
  categoryName: 'pm-category-name',
  categoryActions: 'pm-category-actions',
  categoryMenuEdit: 'pm-category-menu-edit',
  categoryMenuDelete: 'pm-category-menu-delete',

  // Settings
  settingsTab: (key: string) => `pm-settings-tab-${key}`,
  settingsSave: 'pm-settings-save',
  settingsProjectPerPage: 'pm-settings-project-per-page',
  settingsTaskStartField: 'pm-settings-task-start-field',
  settingsAiKey: 'pm-settings-ai-key',
  settingsAiChangeKey: 'pm-settings-ai-change-key',
  taskTypeNew: 'pm-task-type-new',
  taskTypeFormTitle: 'pm-task-type-form-title',
  taskTypeFormSubmit: 'pm-task-type-form-submit',
  taskTypeRow: 'pm-task-type-row',
  taskTypeTitle: 'pm-task-type-title',
  taskTypeEdit: 'pm-task-type-edit',
  taskTypeEditTitle: 'pm-task-type-edit-title',
  taskTypeSave: 'pm-task-type-save',
  taskTypeDelete: 'pm-task-type-delete',

  // My Tasks
  myTasksTab: (key: string) => `pm-my-tasks-tab-${key}`,
  myTasksSearch: 'pm-my-tasks-search',
  myTaskRow: 'pm-my-task-row',
  myTaskTitle: 'pm-my-task-title',
  myTaskActions: 'pm-my-task-actions',

  // Project overview
  overview: 'pm-overview',
  overviewTitle: 'pm-overview-title',
  overviewProgress: 'pm-overview-progress',
  overviewMembers: 'pm-overview-members',
  overviewProgressChart: 'pm-overview-progress-chart',

  // Kanban
  kanbanHeading: 'pm-kanban-heading',
  kanbanAddSection: 'pm-kanban-add-section',
  kanbanColumnTitle: 'pm-kanban-column-title',

  // Activities
  activitiesHeading: 'pm-activities-heading',
  activitiesUpsell: 'pm-activities-upsell',
  activitiesUpsellHeading: 'pm-activities-upsell-heading',
  activitiesEmpty: 'pm-activities-empty',
  activitiesStat: 'pm-activities-stat',
  licenseHeading: 'pm-license-heading',

  // Global search
  searchTrigger: 'pm-search-trigger',
  searchDialog: 'pm-search-dialog',
  searchInput: 'pm-search-input',
  searchEmpty: 'pm-search-empty',
  searchResultProject: 'pm-search-result-project',
  searchResultList: 'pm-search-result-list',
  searchResultTask: 'pm-search-result-task',

  // Route guard + upsell + AI generator
  forbidden: 'pm-forbidden',
  forbiddenHeading: 'pm-forbidden-heading',
  premiumUpgrade: 'pm-premium-upgrade',
  proUpgradeModal: 'pm-pro-upgrade-modal',
  aiDialog: 'pm-ai-dialog',
  aiPrompt: 'pm-ai-prompt',
  aiSend: 'pm-ai-send',
  aiPreviewListTitle: 'pm-ai-preview-list-title',
  aiPreviewTaskTitle: 'pm-ai-preview-task-title',
};

// CSS form of a test id, for the string-based Base helpers.
export const tid = (id: string) => `[data-testid="${id}"]`;

// The editable surface inside a RichTextEditor (Tiptap renders it as a
// contenteditable element, which is the attribute users actually type into).
export const editable = (editorId: string) => `${tid(editorId)} [contenteditable="true"]`;

export const Selectors = {
  login: {
    basicLogin: {
      loginEmailField: '#user_login',
      loginPasswordField: '#user_pass',
      rememberMeField: '#rememberme',
      loginButton: '#wp-submit',
    },
    validateBasicLogin: {
      dashboardLoaded: '#wpadminbar',
    },
  },

  wpAdmin: {
    adminMenuPM: '#toplevel_page_pm_projects',
  },

  // PHP-rendered mount node of the SPA.
  pmRoot: '#wedevs-project-manager',

  pmProjectList: {
    newProjectButton: tid(TestIds.projectsNew),
  },

  project: {
    titleInput: tid(TestIds.projectSheetTitle),
    createSubmit: tid(TestIds.projectSheetSubmit),
    searchInput: tid(TestIds.projectsSearch),
    categoryTrigger: tid(TestIds.projectSheetCategory),
    confirmDelete: tid(TestIds.projectDeleteConfirm),
  },

  taskList: {
    newButton: tid(TestIds.taskListNew),
    titleInput: tid(TestIds.taskListFormTitle),
    saveButton: tid(TestIds.taskListFormSubmit),
    deleteMenuItem: tid(TestIds.taskListMenuDelete),
    renameMenuItem: tid(TestIds.taskListMenuRename),
    renameInput: tid(TestIds.taskListRenameInput),
    renameSave: tid(TestIds.taskListRenameSave),
    confirmDelete: tid(TestIds.confirmOk),
  },

  task: {
    quickAddReveal: tid(TestIds.taskAddReveal),
    quickAddInput: tid(TestIds.taskQuickAddInput),
    quickAddSubmit: tid(TestIds.taskQuickAddSubmit),
    detailSheet: tid(TestIds.taskSheet),
    attributePickerOption: tid(TestIds.attributePickerOption),
    setDatesButton: tid(TestIds.taskSheetDatesEdit),
    dueDateTrigger: tid(TestIds.taskSheetDueDate),
    calendarToday: tid(TestIds.datePickerToday),
    datesSaveButton: tid(TestIds.taskSheetDatesSave),
    addAssigneeButton: tid(TestIds.taskSheetAssigneeAdd),
    assigneeSearchInput: tid(TestIds.taskSheetMemberSearch),
    descEditButton: tid(TestIds.taskSheetDescriptionEdit),
    descEditor: editable(TestIds.taskSheetDescriptionEditor),
    descSaveButton: tid(TestIds.taskSheetDescriptionSave),
    milestoneTrigger: `${tid(TestIds.taskSheetMilestone)} ${tid(TestIds.attributePickerTrigger)}`,
    privacyToggle: tid(TestIds.taskSheetPrivacy),
    attachFileInput: `${tid(TestIds.taskSheet)} ${tid(TestIds.fileUploadInput)}`,
  },

  milestone: {
    newButton: tid(TestIds.milestoneNew),
    titleInput: tid(TestIds.milestoneFormTitle),
    descriptionEditor: editable(TestIds.milestoneFormDescription),
    saveButton: tid(TestIds.milestoneFormSubmit),
    editItem: tid(TestIds.milestoneMenuEdit),
    deleteItem: tid(TestIds.milestoneMenuDelete),
    markComplete: tid(TestIds.milestoneMenuStatus),
    confirmDelete: tid(TestIds.confirmOk),
    editSaveButton: tid(TestIds.milestoneFormSubmit),
  },

  discussionCrud: {
    menuTrigger: tid(TestIds.discussionDetailActions),
    deleteItem: tid(TestIds.discussionMenuDelete),
    confirmDelete: tid(TestIds.confirmOk),
  },

  discussion: {
    newButton: tid(TestIds.discussionNew),
    titleInput: tid(TestIds.discussionFormTitle),
    bodyEditor: editable(TestIds.discussionFormBody),
    submitButton: tid(TestIds.discussionFormSubmit),
    commentInput: editable(TestIds.commentComposer),
    commentSubmit: tid(TestIds.commentSubmit),
  },

  category: {
    newButton: tid(TestIds.categoryNew),
    newInput: tid(TestIds.categorySheetName),
    submit: tid(TestIds.categorySheetSubmit),
  },

  categoryCrud: {
    editItem: tid(TestIds.categoryMenuEdit),
    deleteItem: tid(TestIds.categoryMenuDelete),
    confirmDelete: tid(TestIds.confirmOk),
  },

  settings: {
    aiTab: tid(TestIds.settingsTab('ai-settings')),
    saveButton: tid(TestIds.settingsSave),
    generalSwitch: tid(TestIds.settingsTaskStartField),
    // Free General tab has no switch (those are Pro); a number field dirties the form.
    generalNumberField: tid(TestIds.settingsProjectPerPage),
    aiApiKeyInput: tid(TestIds.settingsAiKey),
    aiChangeKeyButton: tid(TestIds.settingsAiChangeKey),
  },

  myTasks: {
    taskRow: tid(TestIds.myTaskRow),
    searchInput: tid(TestIds.myTasksSearch),
  },

  taskTypes: {
    tab: tid(TestIds.settingsTab('task-types')),
    addButton: tid(TestIds.taskTypeNew),
    titleInput: tid(TestIds.taskTypeFormTitle),
    createButton: tid(TestIds.taskTypeFormSubmit),
    editInput: tid(TestIds.taskTypeEditTitle),
    editSave: tid(TestIds.taskTypeSave),
    confirmDelete: tid(TestIds.confirmOk),
  },

  // AdminRoute Forbidden card: shown when a non-admin/non-manager hits an
  // admin-only route (/settings, /categories, /importtools, /modules).
  permissions: {
    forbiddenHeading: tid(TestIds.forbiddenHeading),
  },

  proTeaser: {
    upgradeBanner: tid(TestIds.premiumUpgrade),
    upgradeModal: tid(TestIds.proUpgradeModal),
    // WordPress admin submenu entry registered in PHP (not app markup).
    premiumMenuLink: '#toplevel_page_pm_projects a[href*="#/premium"]',
  },

  kanban: {
    boardHeading: tid(TestIds.kanbanHeading),
    addSectionInput: tid(TestIds.kanbanAddSection),
  },

  overview: {
    root: tid(TestIds.overview),
    progressChart: tid(TestIds.overviewProgressChart),
    progress: tid(TestIds.overviewProgress),
    members: tid(TestIds.overviewMembers),
  },

  activity: {
    heading: tid(TestIds.activitiesHeading),
    upsellHeading: tid(TestIds.activitiesUpsellHeading),
    emptyState: tid(TestIds.activitiesEmpty),
    // Licensed feed renders stat cards (Total/Today/Created/Updated) + rows.
    item: tid(TestIds.activitiesStat),
    // Pro active + unlicensed gates the activity feed behind the License page.
    licenseGate: tid(TestIds.licenseHeading),
  },

  search: {
    trigger: tid(TestIds.searchTrigger),
    input: `${tid(TestIds.searchDialog)} ${tid(TestIds.searchInput)}`,
    dialog: tid(TestIds.searchDialog),
    empty: tid(TestIds.searchEmpty),
  },

  taskComment: {
    sheet: tid(TestIds.taskSheet),
    editor: `${tid(TestIds.taskSheet)} ${editable(TestIds.commentComposer)}`,
    submitButton: `${tid(TestIds.taskSheet)} ${tid(TestIds.commentSubmit)}`,
  },
};
