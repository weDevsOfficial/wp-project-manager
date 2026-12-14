import { __, sprintf } from '@wordpress/i18n';
import React, { useState, useEffect, useRef, useCallback } from 'react'
import { useAppDispatch, useAppSelector } from '@store/index'
import {
  createProject,
  updateProject,
  searchUsers,
  setCreateSheetOpen,
  closeEditSheet,
} from '@store/projectsSlice'
import { cn } from '@lib/utils'
import { ColorPicker } from '@components/ui/color-picker'
import { DEFAULT_LABEL_COLOR } from '@lib/colorPresets'
import { useToast } from '@hooks/useToast'
import { applyFilters } from '@hooks/useSlot'
import ProTemplateField from '@components/projects/ProTemplateField'

import { Button } from '@components/ui/button'
import { Label } from '@components/ui/label'
import RichTextEditor from '@components/common/RichTextEditor'
import { Checkbox } from '@components/ui/checkbox'
import { Separator } from '@components/ui/separator'
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetFooter,
  SheetHeader,
  SheetTitle,
} from '@components/ui/sheet'
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@components/ui/select'
import { UserAvatar } from '@components/common/UserAvatar'
import {
  Popover,
  PopoverContent,
  PopoverTrigger,
} from '@components/ui/popover'
import {
  Command,
  CommandGroup,
  CommandInput,
  CommandItem,
  CommandList,
} from '@components/ui/command'
import CreateUserDialog from '@components/common/CreateUserDialog'
import { defaultMemberRoleId } from '@lib/pm-utils'

import { Plus, X, Loader2, UserPlus } from 'lucide-react'

// ── Component ────────────────────────────────────────────

export function ProjectCreateSheet() {
  const dispatch = useAppDispatch()
  const toast = useToast()

  const {
    createSheetOpen,
    creating,
    updating,
    editSheetOpen,
    editProject,
    categories,
    roles,
    searchingUsers,
  } = useAppSelector((s) => s.projects)

  const isEditMode = editSheetOpen && editProject
  const isOpen = createSheetOpen || editSheetOpen
  const isSaving = creating || updating

  // ── Form state ──────────────────────────────────────────

  const [title, setTitle] = useState('')
  const [description, setDescription] = useState('')
  const [categoryId, setCategoryId] = useState('')
  const [color, setColor] = useState(DEFAULT_LABEL_COLOR)
  const [notifyUsers, setNotifyUsers] = useState(false)
  const [titleError, setTitleError] = useState('')

  // ── User search state ───────────────────────────────────

  const [searchQuery, setSearchQuery] = useState('')
  const [searchResults, setSearchResults] = useState([])
  const [selectedUsers, setSelectedUsers] = useState([])

  // ── Create-user dialog state ────────────────────────────
  const [createUserOpen, setCreateUserOpen] = useState(false)
  const [popoverOpen, setPopoverOpen] = useState(false)

  const searchTimerRef = useRef(null)

  // ── Reset form when sheet opens ─────────────────────────

  useEffect(() => {
    if (!isOpen) {
      // Sheet closed (X, ESC, parent dispatch): drop any open child dialog so
      // it doesn't flash open next time the sheet mounts.
      setCreateUserOpen(false)
      return
    }
    if (isOpen) {
      setTitleError('')
      setSearchQuery('')
      setSearchResults([])
      setPopoverOpen(false)

      if (isEditMode) {
        setTitle(editProject.title || '')
        // Handle description: extract from optional object or use directly - NEVER use String() on objects
        let desc = ''
        if (editProject.description) {
          if (typeof editProject.description === 'object' && editProject.description.content) {
            // Extract content property - don't use String() on objects
            desc = editProject.description.content || ''
          } else if (typeof editProject.description === 'string') {
            desc = editProject.description
          }
        }
        // Final safety: always ensure desc is a string, never [object Object]
        setDescription(typeof desc === 'string' ? desc : '')
        const catId = editProject.categories?.data?.[0]?.id
        setCategoryId(catId ? String(catId) : '')
        setColor(editProject.color_code || DEFAULT_LABEL_COLOR)
        setNotifyUsers(false)

        const assignees = editProject.assignees?.data || []
        const defaultRoleId = defaultMemberRoleId(roles)
        setSelectedUsers(
          assignees.map((a) => ({
            id: a.id || a.assigned_to,
            display_name: a.display_name || a.name || '',
            avatar_url: a.avatar_url || '',
            email: a.email || a.user_email || '',
            roleId: a.roles?.data?.[0]?.id || a.role_id || defaultRoleId,
          }))
        )
      } else {
        setTitle('')
        setDescription('')
        setCategoryId('')
        setColor(DEFAULT_LABEL_COLOR)
        setNotifyUsers(false)
        setSelectedUsers([])
      }
    }
  }, [isOpen, isEditMode]) // eslint-disable-line react-hooks/exhaustive-deps

  // Cleanup timer on unmount
  useEffect(() => {
    return () => {
      if (searchTimerRef.current) clearTimeout(searchTimerRef.current)
    }
  }, [])

  // ── Debounced search ────────────────────────────────────

  const handleSearchChange = useCallback(
    (value) => {
      setSearchQuery(value)

      if (searchTimerRef.current) clearTimeout(searchTimerRef.current)

      if (value.trim().length < 2) {
        setSearchResults([])
        return
      }

      searchTimerRef.current = setTimeout(async () => {
        try {
          const results = await dispatch(searchUsers(value.trim())).unwrap()
          const filtered = results.filter(
            (u) => !selectedUsers.some((su) => parseInt(su.id) === parseInt(u.id)),
          )
          setSearchResults(filtered)
        } catch {
          setSearchResults([])
        }
      }, 300)
    },
    [dispatch, selectedUsers],
  )

  // ── Add user ────────────────────────────────────────────

  const handleAddUser = useCallback(
    (user) => {
      const defaultRoleId = defaultMemberRoleId(roles)
      setSelectedUsers((prev) => [...prev, { ...user, roleId: defaultRoleId }])
      setSearchResults((prev) => prev.filter((u) => u.id !== user.id))
      setSearchQuery('')
      setPopoverOpen(false)
    },
    [roles],
  )

  // ── Remove user ─────────────────────────────────────────

  const handleRemoveUser = useCallback((userId) => {
    setSelectedUsers((prev) => prev.filter((u) => u.id !== userId))
  }, [])

  const openCreateUserDialog = useCallback(() => {
    setPopoverOpen(false)
    setCreateUserOpen(true)
  }, [])

  const handleUserCreated = useCallback(
    (created) => {
      const defaultRoleId = defaultMemberRoleId(roles)
      setSelectedUsers((prev) => [...prev, { ...created, roleId: defaultRoleId }])
      setSearchQuery('')
      setSearchResults([])
    },
    [roles],
  )

  // ── Change user role ────────────────────────────────────

  const handleRoleChange = useCallback((userId, roleId) => {
    setSelectedUsers((prev) =>
      prev.map((u) => (u.id === userId ? { ...u, roleId } : u)),
    )
  }, [])

  // ── User display helpers ────────────────────────────────

  const getUserName = (user) => user.display_name || user.email || ''


  // ── Submit ──────────────────────────────────────────────

  const handleSubmit = useCallback(async () => {
    // Ensure title is a string before calling .trim()
    const titleStr = String(title || '').trim()
    if (!titleStr) {
      setTitleError(__('Project name is required', 'wedevs-project-manager'))
      return
    }
    setTitleError('')

    const payload = {
      title: titleStr,
    }

    // Ensure description is a string before calling .trim()
    const descStr = String(description || '').trim()
    if (descStr) payload.description = descStr

    if (categoryId && categoryId !== '__none__') {
      payload.categories = [Number(categoryId)]
    }

    if (selectedUsers.length > 0) {
      payload.assignees = selectedUsers.map((u) => ({
        user_id: u.id,
        role_id: u.roleId,
      }))
    }

    if (notifyUsers) payload.notify_users = true

    if (color) payload.color_code = color

    try {
      if (isEditMode) {
        await dispatch(updateProject({ ...payload, projectId: editProject.id })).unwrap()
        toast.success(__('Project updated successfully', 'wedevs-project-manager'))
      } else {
        // Allow pro modules (e.g. Templates) to inject extra fields (e.g. template_id)
        const createPayload = applyFilters('project.create.payload', payload)
        await dispatch(createProject(createPayload)).unwrap()
        toast.success(__('Project created successfully', 'wedevs-project-manager'))
      }
    } catch {
      toast.error(isEditMode ? __('Failed to update project', 'wedevs-project-manager') : __('Failed to create project', 'wedevs-project-manager'))
    }
  }, [dispatch, title, description, categoryId, color, selectedUsers, notifyUsers, toast, __, isEditMode, editProject])

  // ── Render ──────────────────────────────────────────────

  return (
    <Sheet
      open={isOpen}
      onOpenChange={(open) => {
        if (!open) {
          if (isEditMode) dispatch(closeEditSheet())
          else dispatch(setCreateSheetOpen(false))
        }
      }}
    >
      <SheetContent
        data-testid="pm-project-sheet"
        side="right"
        className="w-full sm:max-w-[520px] flex flex-col p-0 gap-0"
      >
        {/* Header */}
        <SheetHeader className="px-6 py-4 border-b">
          <SheetTitle>{isEditMode ? __('Edit Project', 'wedevs-project-manager') : __('Create New Project', 'wedevs-project-manager')}</SheetTitle>
          <SheetDescription>
            {isEditMode
              ? __('Update the project details below.', 'wedevs-project-manager')
              : __('Fill in the details below to create a new project.', 'wedevs-project-manager')}
          </SheetDescription>
        </SheetHeader>

        {/* Scrollable form body */}
        <div className="flex-1 overflow-y-auto px-6 py-5 space-y-5">
          {/* Project Name */}
          <div className="space-y-2">
            <Label htmlFor="project-title">
              {__('Project Name', 'wedevs-project-manager')} <span className="text-destructive">*</span>
            </Label>
            <input
              data-testid="pm-project-sheet-title"
              id="project-title"
              placeholder={__('Enter project name', 'wedevs-project-manager')}
              value={String(title || '')}
              onChange={(e) => {
                setTitle(e.target.value)
                if ((e.target.value || '').trim()) setTitleError('')
              }}
              className={cn(
                'flex h-11 w-full rounded-md border border-input bg-background text-foreground px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2',
                titleError && 'border-destructive'
              )}
            />
            {titleError && (
              <p className="text-sm text-destructive">{titleError}</p>
            )}
          </div>

          {/* Category */}
          <div className="space-y-2">
            <Label>{__('Category', 'wedevs-project-manager')}</Label>
            <Select value={categoryId} onValueChange={setCategoryId}>
              <SelectTrigger data-testid="pm-project-sheet-category">
                <SelectValue placeholder={__('Select a category', 'wedevs-project-manager')} />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="__none__">{__('None', 'wedevs-project-manager')}</SelectItem>
                {categories.map((cat) => (
                  <SelectItem data-testid="pm-project-sheet-category-option" key={cat.id} value={String(cat.id)}>
                    {cat.title}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>

          {/* Color */}
          <div className="space-y-2">
            <Label>{__('Project Color', 'wedevs-project-manager')}</Label>
            <ColorPicker
              value={color}
              onChange={(c) => setColor(c || DEFAULT_LABEL_COLOR)}
              className="w-full justify-start"
            />
          </div>

          {/* Description */}
          <div className="space-y-2">
            <Label htmlFor="project-description">{__('Description', 'wedevs-project-manager')}</Label>
            <RichTextEditor
              content={description}
              onChange={(val) => {
                // Ensure onChange always receives a string
                const strVal = typeof val === 'string' ? val : String(val || '')
                setDescription(strVal)
              }}
              placeholder={__('Describe your project...', 'wedevs-project-manager')}
              minHeight="100px"
            />
          </div>

          <Separator />

          {/* Template picker — shows upgrade teaser on free, real picker when pro active */}
          {!isEditMode && <ProTemplateField />}

          {/* Team Members */}
          <div className="space-y-3">
            <Label>{__('Team Members', 'wedevs-project-manager')}</Label>

            {/* User search — Popover + Command */}
            <Popover open={popoverOpen} onOpenChange={setPopoverOpen}>
              <PopoverTrigger asChild>
                <Button
                  variant="outline"
                  className="w-full justify-start text-muted-foreground font-normal h-11 px-5"
                  onClick={() => setPopoverOpen(true)}
                >
                  <UserPlus className="mr-2 h-5 w-5" />
                  {__('Search and add members...', 'wedevs-project-manager')}
                </Button>
              </PopoverTrigger>
              <PopoverContent className="w-[--radix-popover-trigger-width] p-0" align="start">
                <Command shouldFilter={false}>
                  <CommandInput
                    placeholder={__('Search users...', 'wedevs-project-manager')}
                    value={searchQuery}
                    onValueChange={handleSearchChange}
                  />
                  <CommandList>
                    {searchingUsers && (
                      <div className="flex items-center justify-center py-6 text-sm text-muted-foreground">
                        <Loader2 className="mr-2 h-5 w-5 animate-spin" />
                        {__('Searching...', 'wedevs-project-manager')}
                      </div>
                    )}

                    {!searchingUsers && searchQuery.trim().length >= 2 && searchResults.length === 0 && (
                      <div className="px-3 py-4 text-center space-y-2">
                        <p className="text-sm text-muted-foreground">
                          {__('No user found named', 'wedevs-project-manager')}{' '}
                          <span className="font-medium text-pm-text-primary">&quot;{searchQuery}&quot;</span>
                        </p>
                        <Button className="h-11 px-5" type="button" size="sm" onClick={openCreateUserDialog}>
                          <UserPlus className="h-4 w-4 mr-1" />{__('Create User', 'wedevs-project-manager')}
                        </Button>
                      </div>
                    )}

                    {searchResults.length > 0 && (
                      <CommandGroup>
                        {searchResults.map((user) => (
                          <CommandItem
                            key={user.id}
                            value={String(user.id)}
                            onSelect={() => handleAddUser(user)}
                            className="cursor-pointer"
                          >
                            <UserAvatar user={{ ...user, display_name: getUserName(user) }} size="md" className="mr-2" />
                            <div className="flex-1 min-w-0">
                              <p className="text-sm font-medium truncate">{getUserName(user)}</p>
                              {user.display_name && <p className="text-sm text-muted-foreground truncate">{user.email}</p>}
                            </div>
                            <Plus className="h-5 w-5 text-muted-foreground shrink-0" />
                          </CommandItem>
                        ))}
                      </CommandGroup>
                    )}
                  </CommandList>
                </Command>
              </PopoverContent>
            </Popover>

            {/* Selected users table */}
            {selectedUsers.length > 0 && (
              <div className="rounded-lg border border-pm-border/60 overflow-hidden">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="h-10 border-b bg-muted/20">
                      <th className="text-left px-3 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">
                        {__('User', 'wedevs-project-manager')}
                      </th>
                      <th className="text-left px-3 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70 w-36">
                        {__('Role', 'wedevs-project-manager')}
                      </th>
                      <th className="px-3 py-2 w-10" />
                    </tr>
                  </thead>
                  <tbody>
                    {selectedUsers.map((user) => (
                      <tr key={user.id} className="group border-b border-pm-border/40 last:border-b-0 hover:bg-muted/40 transition-colors">
                        <td className="px-3 py-2">
                          <div className="flex items-center gap-2">
                            <UserAvatar user={{ ...user, display_name: getUserName(user) }} size="md" />
                            <span className="font-medium truncate">{getUserName(user)}</span>
                          </div>
                        </td>
                        <td className="px-3 py-2">
                          <Select
                            value={String(user.roleId)}
                            onValueChange={(val) => handleRoleChange(user.id, Number(val))}
                          >
                            <SelectTrigger className="h-11 text-sm">
                              <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                              {roles.map((role) => (
                                <SelectItem key={role.id} value={String(role.id)}>
                                  {role.title}
                                </SelectItem>
                              ))}
                            </SelectContent>
                          </Select>
                        </td>
                        <td className="px-3 py-2 text-center">
                          <Button
                            variant="ghost"
                            size="icon"
                            className="h-7 w-7 opacity-0 group-hover:opacity-100 focus-visible:opacity-100 transition-opacity text-pm-text-muted hover:text-destructive hover:bg-destructive/10"
                            onClick={() => handleRemoveUser(user.id)}
                            aria-label={sprintf(/* translators: %s is the user's name. */ __('Remove %s', 'wedevs-project-manager'), getUserName(user))}
                          >
                            <X className="h-4 w-4" />
                          </Button>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>

          <Separator />

          {/* Notify Co-Workers */}
          <div className="flex items-center gap-2">
            <Checkbox
              id="notify-users"
              checked={notifyUsers}
              onCheckedChange={(checked) => setNotifyUsers(checked === true)}
            />
            <Label htmlFor="notify-users" className="text-sm cursor-pointer">
              {__('Notify co-workers via email', 'wedevs-project-manager')}
            </Label>
          </div>
        </div>

        {/* Footer */}
        <SheetFooter className="px-6 py-4 border-t">
          <Button
            variant="outline"
            className="h-11 px-5"
            onClick={() => isEditMode ? dispatch(closeEditSheet()) : dispatch(setCreateSheetOpen(false))}
            disabled={isSaving}
          >
            {__('Cancel', 'wedevs-project-manager')}
          </Button>
          <Button data-testid="pm-project-sheet-submit" className="h-11 px-5" onClick={handleSubmit} disabled={isSaving}>
            {isSaving && <Loader2 className="h-5 w-5 mr-2 animate-spin" />}
            {isSaving
              ? (isEditMode ? __('Updating...', 'wedevs-project-manager') : __('Creating...', 'wedevs-project-manager'))
              : (isEditMode ? __('Update Project', 'wedevs-project-manager') : __('Create Project', 'wedevs-project-manager'))}
          </Button>
        </SheetFooter>
      </SheetContent>

      <CreateUserDialog
        open={createUserOpen}
        onOpenChange={setCreateUserOpen}
        defaultSeed={searchQuery}
        onCreated={handleUserCreated}
      />
    </Sheet>
  )
}
