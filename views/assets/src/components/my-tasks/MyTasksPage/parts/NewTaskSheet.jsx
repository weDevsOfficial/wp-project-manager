import { __, sprintf } from '@wordpress/i18n';
import React, { useEffect, useState, useCallback } from "react";
import { useApi } from "@hooks/useApi";
import { useToast } from "@hooks/useToast";
import { pmUserCan } from "@hooks/usePermissions";
import { Button } from "@components/ui/button";
import { Input } from "@components/ui/input";
import { DatePicker } from "@components/ui/date-picker";
import { Label } from "@components/ui/label";
import RichTextEditor from "@components/common/RichTextEditor";
import { Skeleton } from "@components/ui/skeleton";
import { UserAvatar } from "@components/common/UserAvatar";
import {
  Sheet,
  SheetContent,
  SheetHeader,
  SheetTitle,
  SheetFooter,
} from "@components/ui/sheet";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@components/ui/select";
import { X, UserPlus, Calendar } from "lucide-react";
import { cn } from "@lib/utils";

const getCurrentUser = () => {
  if (typeof PM_Vars === 'undefined') return null
  const u = PM_Vars.current_user
  return {
    id: u?.ID ?? u?.data?.ID ?? u?.id,
    display_name: u?.data?.display_name || u?.display_name || u?.data?.user_login || '',
    avatar_url: u?.data?.avatar_url || u?.avatar_url || PM_Vars.avatar_url || '',
  }
}

export default function NewTaskSheet({ open, onOpenChange, userId, onCreated, defaultDueDate = '', defaultProjectId = '' }) {
  const api = useApi();
  const toast = useToast();

  const [projects, setProjects] = useState([]);
  const [lists, setLists] = useState([]);
  const [selectedProject, setSelectedProject] = useState("");
  const [selectedList, setSelectedList] = useState("");
  const [title, setTitle] = useState("");
  const [description, setDescription] = useState("");
  const [startDate, setStartDate] = useState("");
  const [dueDate, setDueDate] = useState("");
  const [selectedAssignees, setSelectedAssignees] = useState(() => {
    const u = getCurrentUser()
    return u?.id ? [u] : []
  });
  const [assigneeSearch, setAssigneeSearch] = useState("");
  const selectedProjectMembers = (projects.find(p => String(p.id) === String(selectedProject))?.assignees?.data) ?? []
  const assigneeResults = assigneeSearch.trim().length === 0
    ? selectedProjectMembers
    : selectedProjectMembers.filter(u => (u.display_name || '').toLowerCase().includes(assigneeSearch.toLowerCase()))
  const [showAssigneeSearch, setShowAssigneeSearch] = useState(false);
  const [saving, setSaving] = useState(false);
  const [loadingProjects, setLoadingProjects] = useState(false);
  const [loadingLists, setLoadingLists] = useState(false);

  useEffect(() => {
    if (!open || !userId) return;
    setLoadingProjects(true);
    api
      .get("projects", {
        select: "id, title",
        with: "assignees",
        status: "incomplete",
        per_page: 100,
      })
      .then((res) => {
        // Only projects where this user may create tasks (server pm_create_task).
        const p = (res.data ?? []).filter((x) => pmUserCan("create_task", x));
        setProjects(p);
        // A project calendar opens the sheet on its own project.
        const preferred = defaultProjectId && p.find(x => String(x.id) === String(defaultProjectId));
        if (preferred) setSelectedProject(String(preferred.id));
        else if (p.length > 0) setSelectedProject(String(p[0].id));
      })
      .catch(() => {})
      .finally(() => setLoadingProjects(false));
  }, [open, userId, defaultProjectId]);

  useEffect(() => {
    if (!selectedProject) {
      setLists([]);
      setSelectedList("");
      return;
    }
    setLoadingLists(true);
    api
      .get(`projects/${selectedProject}/task-lists`, {
        select: "id, title",
        per_page: 300,
      })
      .then((res) => {
        const l = res.data ?? [];
        setLists(l);
        if (l.length > 0) setSelectedList(String(l[0].id));
        else setSelectedList("");
      })
      .catch(() => {})
      .finally(() => setLoadingLists(false));
  }, [selectedProject]);

  useEffect(() => {
    if (!open) {
      setTitle("");
      setDescription("");
      setSelectedProject("");
      setSelectedList("");
      setProjects([]);
      setLists([]);
      setStartDate("");
      setDueDate("");
      const u = getCurrentUser()
      setSelectedAssignees(u?.id ? [u] : []);
      setAssigneeSearch("");
      setShowAssigneeSearch(false);
    } else if (defaultDueDate) {
      setDueDate(defaultDueDate);
    }
  }, [open, defaultDueDate]);

  const handleSearchUsers = useCallback((q) => {
    setAssigneeSearch(q);
  }, []);

  const addAssignee = useCallback((user) => {
    if (!selectedAssignees.find(u => parseInt(u.id) === parseInt(user.id))) {
      setSelectedAssignees(prev => [...prev, user]);
    }
    setAssigneeSearch("");
    setShowAssigneeSearch(false);
  }, [selectedAssignees]);

  const removeAssignee = useCallback((userId) => {
    setSelectedAssignees(prev => prev.filter(u => u.id !== userId));
  }, []);

  const handleSubmit = async () => {
    if (saving || !title.trim() || !selectedProject || !selectedList) return;
    setSaving(true);
    try {
      const payload = {
        title: title.trim(),
        board_id: selectedList,
        assignees: selectedAssignees.length > 0 ? selectedAssignees.map(u => u.id) : [userId],
      };
      if (description.trim()) payload.description = description.trim();
      if (startDate) payload.start_at = startDate;
      if (dueDate) payload.due_date = dueDate;

      await api.post(`projects/${selectedProject}/tasks`, payload);
      toast.success(__("Task created", 'wedevs-project-manager'));
      onOpenChange(false);
      onCreated?.();
    } catch (e) {
      toast.error(e?.status === 403
        ? __("You can't create tasks in this project", 'wedevs-project-manager')
        : __("Failed to create task", 'wedevs-project-manager'));
    }
    setSaving(false);
  };

  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent
        side="right"
        className="w-full sm:max-w-[520px] flex flex-col p-0 gap-0"
      >
        <SheetHeader className="px-6 py-4 border-b">
          <SheetTitle>{__("New Task", 'wedevs-project-manager')}</SheetTitle>
        </SheetHeader>

        <div className="flex-1 overflow-y-auto px-6 py-5 space-y-5">
          {/* Project */}
          <div className="space-y-2">
            <Label>
              {__("Project", 'wedevs-project-manager')} <span className="text-destructive">*</span>
            </Label>
            {loadingProjects ? (
              <Skeleton className="h-10 rounded-md" />
            ) : (
              <Select value={selectedProject} onValueChange={setSelectedProject}>
                <SelectTrigger>
                  <SelectValue placeholder={__("Select a project", 'wedevs-project-manager')} />
                </SelectTrigger>
                <SelectContent>
                  {projects.map((p) => (
                    <SelectItem key={p.id} value={String(p.id)}>
                      {p.title}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            )}
          </div>

          {/* Task List */}
          <div className="space-y-2">
            <Label>
              {__("Task List", 'wedevs-project-manager')} <span className="text-destructive">*</span>
            </Label>
            {loadingLists ? (
              <Skeleton className="h-10 rounded-md" />
            ) : (
              <Select
                value={selectedList}
                onValueChange={setSelectedList}
                disabled={!selectedProject}
              >
                <SelectTrigger>
                  <SelectValue placeholder={__("Select a list", 'wedevs-project-manager')} />
                </SelectTrigger>
                <SelectContent>
                  {lists.map((l) => (
                    <SelectItem key={l.id} value={String(l.id)}>
                      {l.title}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            )}
          </div>

          {/* Task Title */}
          <div className="space-y-2">
            <Label>
              {__("Task Title", 'wedevs-project-manager')} <span className="text-destructive">*</span>
            </Label>
            <Input
              value={title}
              onChange={(e) => setTitle(e.target.value)}
              maxLength={255}
              placeholder={__("Enter task title", 'wedevs-project-manager')}
              onKeyDown={(e) => {
                if (e.key === "Enter" && !e.shiftKey) {
                  e.preventDefault();
                  handleSubmit();
                }
              }}
              autoFocus
            />
          </div>

          {/* Description */}
          <div className="space-y-2">
            <Label>{__("Description", 'wedevs-project-manager')}</Label>
            <RichTextEditor
              content={description}
              onChange={setDescription}
              placeholder={__("Add a description (optional)", 'wedevs-project-manager')}
            />
          </div>

          {/* Assignees */}
          <div className="space-y-2">
            <Label className="flex items-center gap-1.5">
              <UserPlus className="h-4 w-4" />
              {__("Assignees", 'wedevs-project-manager')}
            </Label>
            <div className="space-y-2">
              {selectedAssignees.length > 0 && (
                <div className="flex flex-wrap gap-1.5">
                  {selectedAssignees.map(user => (
                    <div
                      key={user.id}
                      className="flex items-center gap-1 bg-muted rounded-md pl-0.5 pr-2 py-0.5"
                    >
                      <UserAvatar user={user} size="xs" />
                      <span className="text-sm">{user.display_name}</span>
                      <button
                        type="button"
                        onClick={() => removeAssignee(user.id)}
                        aria-label={sprintf(/* translators: %s is the user's name. */ __("Remove %s", 'wedevs-project-manager'), user.display_name)}
                        className="text-pm-text-muted hover:text-destructive"
                      >
                        <X className="h-3 w-3" />
                      </button>
                    </div>
                  ))}
                </div>
              )}
              <div className="relative">
                <Input
                  value={assigneeSearch}
                  onChange={(e) => handleSearchUsers(e.target.value)}
                  onFocus={() => setShowAssigneeSearch(true)}
                  onBlur={() => setTimeout(() => setShowAssigneeSearch(false), 150)}
                  placeholder={__("Search users...", 'wedevs-project-manager')}
                  className="h-11"
                />
                {showAssigneeSearch && assigneeResults.length > 0 && (
                  <div className="absolute z-50 top-full mt-1 left-0 right-0 bg-background border rounded-md shadow-lg max-h-40 overflow-y-auto">
                    {assigneeResults.map(user => (
                      <button
                        key={user.id}
                        type="button"
                        onMouseDown={() => addAssignee(user)}
                        className={cn(
                          "flex items-center gap-2 w-full px-3 py-2 text-sm hover:bg-muted text-left text-foreground",
                          selectedAssignees.find(u => u.id === user.id) && "opacity-50"
                        )}
                      >
                        <UserAvatar user={user} size="xs" />
                        <span>{user.display_name}</span>
                      </button>
                    ))}
                  </div>
                )}
              </div>
            </div>
          </div>

          {/* Dates */}
          <div className="space-y-2">
            <Label className="flex items-center gap-1.5">
              <Calendar className="h-4 w-4" />
              {__("Dates", 'wedevs-project-manager')}
            </Label>
            <div className="grid grid-cols-2 gap-3">
              <div className="space-y-1">
                <span className="text-xs text-pm-text-muted">{__("Start Date", 'wedevs-project-manager')}</span>
                <DatePicker
                  value={startDate}
                  onChange={(v) => setStartDate(v)}
                  placeholder={__("Start Date", 'wedevs-project-manager')}
                />
              </div>
              <div className="space-y-1">
                <span className="text-xs text-pm-text-muted">{__("Due Date", 'wedevs-project-manager')}</span>
                <DatePicker
                  value={dueDate}
                  onChange={(v) => setDueDate(v)}
                  placeholder={__("Due Date", 'wedevs-project-manager')}
                  min={startDate}
                />
              </div>
            </div>
          </div>
        </div>

        <SheetFooter className="px-6 py-4 border-t">
          <Button variant="outline" className="h-11 px-5" onClick={() => onOpenChange(false)}>
            {__("Cancel", 'wedevs-project-manager')}
          </Button>
          <Button
            className="h-11 px-5"
            onClick={handleSubmit}
            disabled={!title.trim() || !selectedProject || !selectedList}
            busy={saving}
          >
            {__("Create Task", 'wedevs-project-manager')}
          </Button>
        </SheetFooter>
      </SheetContent>
    </Sheet>
  );
}
