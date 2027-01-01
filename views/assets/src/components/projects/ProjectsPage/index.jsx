import { __ } from '@wordpress/i18n';
import React, { useEffect, useState, useMemo, useCallback } from "react";
import { useNavigate } from "react-router-dom";
import { useAppDispatch, useAppSelector } from "@store/index";
import {
  fetchProjects,
  toggleFavourite,
  deleteProject,
  toggleProjectStatus,
  setProjectArchived,
  fetchCategories,
  fetchRoles,
  setStatus,
  setPage,
  setCategory,
  setOrderBy,
  setViewMode,
  setCreateSheetOpen,
  openEditSheet,
} from "@store/projectsSlice";
import { cn } from "@lib/utils";
import { useToast } from "@hooks/useToast";
import { usePermissions, pmIsManager } from "@hooks/usePermissions";
import { useProApi } from "@hooks/useProApi";
import { useProModal } from "@components/common/ProUpgradeModal";
import { Slot } from "@hooks/useSlot";

import { Button } from "@components/ui/button";
import { Skeleton } from "@components/ui/skeleton";
import { LoadFailed } from "@components/common/LoadFailed";
import { EmptyState } from "@components/common/EmptyState";
import { Progress } from "@components/ui/progress";
import { Avatar, AvatarFallback } from "@components/ui/avatar";
import { UserAvatar } from '@components/common/UserAvatar';
import TemplatesHeaderButton from '@components/projects/TemplatesHeaderButton';
import BackButton from '@components/common/BackButton';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@components/ui/select";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@components/ui/dropdown-menu";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@components/ui/dialog";
import {
  Tooltip,
  TooltipContent,
  TooltipProvider,
  TooltipTrigger,
} from "@components/ui/tooltip";
import { PaginationNav } from "@components/ui/pagination";

import {
  Plus,
  LayoutGrid,
  List,
  ChevronDown,
  ChevronRight,
  Star,
  MoreHorizontal,
  Trash2,
  Copy,
  Crown,
  CheckCircle,
  Undo2,
  FolderKanban,
  Archive,
  RotateCcw,
  LayoutList,
  MessageSquare,
  MessagesSquare,
  Milestone,
  FileText,
  ClipboardList,
  Sparkles,
  Pencil,
  Settings,
  Search,
  ListChecks,
  Calendar,
  Users,
  Activity,
  X,
} from "lucide-react";

import AiCreateDialog from "../AiCreateDialog";
import { ProjectCreateSheet } from "../ProjectCreateSheet";
import { PromoBanner } from "@components/common/PromoBanner";

import { formatPmDate } from "@lib/pm-utils";
import {
  getMeta,
  projectProgress,
  isComplete,
  statusColor,
  statusLabel,
  statusPill,
  groupByStatus,
  getDescriptionSnippet,
  getFilterTabs,
} from "./utils";

// `archived` turns this page into the archive: same cards and list view,
// its own header and card menu, no filter tabs.
export default function ProjectsPage({ archived = false }) {
  const dispatch = useAppDispatch();
  const FILTER_TABS = useMemo(() => getFilterTabs(), []);
  const navigate = useNavigate();
  const toast = useToast();
  const { canCreate, isPro, canManage, isManagerAnywhere } = usePermissions();
  const proApi = useProApi();
  const { setOpen: setProModalOpen } = useProModal();
  const [collapsedGroups, setCollapsedGroups] = useState({});
  const toggleGroup = useCallback(
    (key) => setCollapsedGroups((prev) => ({ ...prev, [key]: !prev[key] })),
    [],
  );

  const {
    projects,
    loading,
    loadFailed,
    currentPage,
    totalPages,
    total,
    activeFilter,
    categoryId,
    orderBy,
    viewMode,
    projectsMeta,
    categories,
  } = useAppSelector((s) => s.projects);

  const [deleteDialogOpen, setDeleteDialogOpen] = useState(false);
  const [projectToDelete, setProjectToDelete] = useState(null);
  const [deleting, setDeleting] = useState(false);
  const [busyIds, setBusyIds] = useState(() => new Set());
  const [aiDialogOpen, setAiDialogOpen] = useState(false);
  const [searchQuery, setSearchQuery] = useState('');
  const searchTimerRef = React.useRef(null);

  useEffect(() => {
    // The archive and the normal page share one store, so each sets its own
    // filter on the way in instead of inheriting the other's.
    if (archived) dispatch(setStatus('archived'));
    else if (activeFilter === 'archived') dispatch(setStatus('all'));
    dispatch(fetchProjects(undefined));
    dispatch(fetchCategories());
    dispatch(fetchRoles());
    return () => clearTimeout(searchTimerRef.current);
  }, [dispatch, archived]); // eslint-disable-line react-hooks/exhaustive-deps

  const handleFilterChange = useCallback(
    (key) => {
      dispatch(setStatus(key));
      const status = key === "all" ? undefined : key;
      dispatch(fetchProjects({ page: 1, status }));
    },
    [dispatch],
  );

  const handleSearch = useCallback((value) => {
    setSearchQuery(value);
    clearTimeout(searchTimerRef.current);
    searchTimerRef.current = setTimeout(() => {
      dispatch(fetchProjects({ page: 1, title: value || undefined }));
    }, 400);
  }, [dispatch]);

  const handleCategoryChange = useCallback(
    (value) => {
      const catId = value === "__all__" ? undefined : Number(value);
      dispatch(setCategory(catId));
      dispatch(fetchProjects({ page: 1 }));
    },
    [dispatch],
  );

  const handleClearFilters = useCallback(() => {
    clearTimeout(searchTimerRef.current);
    setSearchQuery("");
    dispatch(setCategory(undefined));
    dispatch(fetchProjects({ page: 1, title: undefined }));
  }, [dispatch]);

  const handleSortChange = useCallback(
    (value) => {
      dispatch(setOrderBy(value));
      dispatch(fetchProjects({ page: 1, orderby: value }));
    },
    [dispatch],
  );

  // Per-project in-flight lock for row actions (favourite, status, archive, duplicate).
  const withProjectBusy = useCallback(async (projectId, fn) => {
    if (busyIds.has(projectId)) return;
    setBusyIds((s) => new Set(s).add(projectId));
    try {
      await fn();
    } finally {
      setBusyIds((s) => {
        const next = new Set(s);
        next.delete(projectId);
        return next;
      });
    }
  }, [busyIds]);

  const handleToggleFavourite = useCallback(
    (projectId) => withProjectBusy(projectId, () => dispatch(toggleFavourite(projectId))),
    [dispatch, withProjectBusy],
  );

  const handleToggleStatus = useCallback(
    (projectId) => withProjectBusy(projectId, async () => {
      try {
        await dispatch(toggleProjectStatus(projectId)).unwrap();
        toast.success(__("Project status updated", 'wedevs-project-manager'));
      } catch {
        toast.error(__("Failed to update project status", 'wedevs-project-manager'));
      }
    }),
    [dispatch, toast, __, withProjectBusy],
  );

  const handleArchive = useCallback(
    (project) => withProjectBusy(project.id, async () => {
      try {
        await dispatch(setProjectArchived({ project, archived: true })).unwrap();
        toast.success(__("Project archived. Find it under Archive.", 'wedevs-project-manager'));
      } catch {
        toast.error(__("Failed to archive the project", 'wedevs-project-manager'));
      }
    }),
    [dispatch, toast, __, withProjectBusy],
  );

  const handleRestore = useCallback(
    (project) => withProjectBusy(project.id, async () => {
      try {
        await dispatch(setProjectArchived({ project, archived: false })).unwrap();
        toast.success(__("Project restored to Active", 'wedevs-project-manager'));
      } catch {
        toast.error(__("Failed to restore the project", 'wedevs-project-manager'));
      }
    }),
    [dispatch, toast, __, withProjectBusy],
  );

  const confirmDelete = useCallback((project) => {
    setProjectToDelete(project);
    setDeleteDialogOpen(true);
  }, []);

  const handleDelete = useCallback(async () => {
    if (!projectToDelete || deleting) return;
    setDeleting(true);
    try {
      await dispatch(deleteProject(projectToDelete.id)).unwrap();
      toast.success(__("Project deleted", 'wedevs-project-manager'));
    } catch {
      toast.error(__("Failed to delete project", 'wedevs-project-manager'));
    } finally {
      setDeleting(false);
      setDeleteDialogOpen(false);
      setProjectToDelete(null);
    }
  }, [dispatch, projectToDelete, deleting, toast, __]);

  const handleDuplicate = useCallback(async (project) => {
    if (!isPro) {
      setProModalOpen(true);
      return;
    }
    await withProjectBusy(project.id, async () => {
      try {
        await proApi.post(`duplicate/project/${project.id}`, {}, { timeout: 0 });
        toast.success(__('Project duplicated', 'wedevs-project-manager'));
        dispatch(fetchProjects({ status: activeFilter === 'all' ? '' : activeFilter }));
      } catch {
        toast.error(__('Failed to duplicate project', 'wedevs-project-manager'));
      }
    });
  }, [dispatch, isPro, proApi, activeFilter, setProModalOpen, toast, __, withProjectBusy]);

  const handleViewModeChange = useCallback(
    (mode) => {
      dispatch(setViewMode(mode));
    },
    [dispatch],
  );

  const totalCount = useMemo(
    // Everything the All tab lists: archived projects have their own page.
    () => projectsMeta.total_incomplete + projectsMeta.total_complete + (projectsMeta.total_pending || 0),
    [projectsMeta],
  );

  const renderSkeleton = () => (
    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
      {Array.from({ length: 6 }).map((_, i) => (
        <div key={i} className="rounded-lg border bg-card p-5 space-y-4">
          <Skeleton className="h-5 w-3/4" />
          <Skeleton className="h-4 w-full" />
          <Skeleton className="h-4 w-1/2" />
          <div className="flex gap-2">
            {Array.from({ length: 4 }).map((_, j) => (
              <Skeleton key={j} className="h-8 w-8 rounded-full" />
            ))}
          </div>
        </div>
      ))}
    </div>
  );

  const renderEmpty = () => {
    const filtered = Boolean(searchQuery || categoryId !== undefined);

    if (archived && !filtered) {
      return (
        <EmptyState
          bordered
          icon={Archive}
          title={__("No archived projects", 'wedevs-project-manager')}
          description={__("Archive a project from its menu on the Projects page and it will appear here.", 'wedevs-project-manager')}
          action={<BackButton fallback="/projects" label={__("Back to Projects", 'wedevs-project-manager')} />}
        />
      );
    }

    return (
      <EmptyState
        bordered
        icon={FolderKanban}
        title={filtered
          ? __("No projects match your filters", 'wedevs-project-manager')
          : __("No projects found", 'wedevs-project-manager')}
        description={filtered
          ? __("Try a different search or category.", 'wedevs-project-manager')
          : __("Get started by creating a new project.", 'wedevs-project-manager')}
        action={filtered ? (
          <Button variant="outline" size="sm" className="h-11 text-sm gap-1" onClick={handleClearFilters}>
            <X className="h-3.5 w-3.5" />
            {__("Clear", 'wedevs-project-manager')}
          </Button>
        ) : (
          canCreate && (
            <Button data-testid="pm-projects-empty-new" className="h-11 px-5" onClick={() => dispatch(setCreateSheetOpen(true))}>
              <Plus className="h-4 w-4 mr-2" />
              {__("New Project", 'wedevs-project-manager')}
            </Button>
          )
        )}
      />
    );
  };

  const renderMetaCounters = (project) => {
    const meta = getMeta(project);
    if (!meta) return null;

    const pid = project.id;
    const items = [
      { icon: ClipboardList, label: __("Tasks", 'wedevs-project-manager'), value: meta.total_tasks, route: `/projects/${pid}/task-lists` },
      { icon: MessageSquare, label: __("Discussions", 'wedevs-project-manager'), value: meta.total_discussion_boards, route: `/projects/${pid}/discussions` },
      { icon: LayoutList, label: __("Task Lists", 'wedevs-project-manager'), value: meta.total_task_lists, route: `/projects/${pid}/task-lists` },
      { icon: FileText, label: __("Files", 'wedevs-project-manager'), value: meta.total_files, route: `/projects/${pid}/files` },
      { icon: Milestone, label: __("Milestones", 'wedevs-project-manager'), value: meta.total_milestones, route: `/projects/${pid}/milestones` },
      { icon: MessagesSquare, label: __("Comments", 'wedevs-project-manager'), value: meta.total_comments, route: `/projects/${pid}/task-lists` },
    ];

    return (
      <TooltipProvider delayDuration={200}>
        <div className="flex items-center gap-1 flex-wrap text-pm-text-muted">
          {items.map((item) => (
            <Tooltip key={item.label}>
              <TooltipTrigger asChild>
                <button
                  type="button"
                  className="inline-flex items-center gap-1.5 rounded-md px-2 py-1 text-[12px] font-medium hover:bg-muted/60 hover:text-pm-accent"
                  onClick={(e) => { e.stopPropagation(); navigate(item.route) }}
                >
                  <item.icon className="h-4 w-4 shrink-0" />
                  <span className="tabular-nums">{item.value ?? 0}</span>
                </button>
              </TooltipTrigger>
              <TooltipContent side="bottom">
                <p>{item.value ?? 0} {item.label}</p>
              </TooltipContent>
            </Tooltip>
          ))}
          {/* Pro appends module counters here (e.g. Invoices). */}
          <Slot name="projects.card.counters" project={project} />
        </div>
      </TooltipProvider>
    );
  };

  // Cards cap the stack lower than the table: six faces plus the due date
  // and a "Completed" or "Archived" chip do not fit in a card's footer.
  const renderAssignees = (project, max = 6) => {
    const users = project.assignees?.data ?? [];
    const visible = users.slice(0, max);
    const overflow = users.length - max;

    return (
      <div className="flex items-center -space-x-2">
        {visible.map((user) => (
          <UserAvatar key={user.id} user={user} size="md" className="border-2 border-background" />
        ))}
        {overflow > 0 && (
          <Avatar className="h-7 w-7 border-2 border-background">
            <AvatarFallback className="text-[14px] bg-muted">
              +{overflow}
            </AvatarFallback>
          </Avatar>
        )}
      </div>
    );
  };

  const renderProjectDropdown = (project) => {
    // Project-level actions (edit/complete/settings/duplicate/delete) are
    // manager-only — mirrors Vue `v-if="is_manager(project)"`. manage_options /
    // manager cap bypass via pmIsManager.
    if (!pmIsManager(project)) return null;

    if (archived) {
      return (
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <Button data-testid="pm-project-actions" aria-label={__('Project actions', 'wedevs-project-manager')} variant="ghost" size="icon" className="h-8 w-8 text-pm-text-primary">
              <MoreHorizontal className="h-4 w-4" />
            </Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end">
            <DropdownMenuItem data-testid="pm-project-menu-restore" onClick={() => handleRestore(project)} disabled={busyIds.has(project.id)}>
              <RotateCcw className="h-4 w-4 mr-2" />
              {__("Restore", 'wedevs-project-manager')}
            </DropdownMenuItem>
            <DropdownMenuItem
              data-testid="pm-project-menu-delete"
              className="text-destructive focus:text-destructive"
              onClick={() => confirmDelete(project)}
            >
              <Trash2 className="h-4 w-4 mr-2" />
              {__("Delete permanently", 'wedevs-project-manager')}
            </DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
      );
    }

    return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button data-testid="pm-project-actions" aria-label={__('Project actions', 'wedevs-project-manager')} variant="ghost" size="icon" className="h-8 w-8 text-pm-text-primary">
          <MoreHorizontal className="h-4 w-4" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end">
        <DropdownMenuItem data-testid="pm-project-menu-edit" onClick={() => dispatch(openEditSheet(project))}>
          <Pencil className="h-4 w-4 mr-2" />
          {__("Edit", 'wedevs-project-manager')}
        </DropdownMenuItem>
        <DropdownMenuItem data-testid="pm-project-menu-status" onClick={() => handleToggleStatus(project.id)} disabled={busyIds.has(project.id)}>
          {isComplete(project) ? (
            <>
              <Undo2 className="h-4 w-4 mr-2" />
              {__("Restore", 'wedevs-project-manager')}
            </>
          ) : (
            <>
              <CheckCircle className="h-4 w-4 mr-2" />
              {__("Complete", 'wedevs-project-manager')}
            </>
          )}
        </DropdownMenuItem>
        <DropdownMenuItem data-testid="pm-project-menu-settings" onClick={() => isPro ? navigate(`/projects/${project.id}/settings`) : setProModalOpen(true)}>
          <Settings className="h-4 w-4 mr-2" />
          {__("Settings", 'wedevs-project-manager')}
          {!isPro && <Crown className="h-4 w-4 ml-auto text-pm-accent" />}
        </DropdownMenuItem>
        <DropdownMenuItem data-testid="pm-project-menu-duplicate" onClick={() => handleDuplicate(project)} disabled={busyIds.has(project.id)}>
          <Copy className="h-4 w-4 mr-2" />
          {__("Duplicate", 'wedevs-project-manager')}
          {!isPro && <Crown className="h-4 w-4 ml-auto text-pm-accent" />}
        </DropdownMenuItem>
        <DropdownMenuItem data-testid="pm-project-menu-archive" onClick={() => handleArchive(project)} disabled={busyIds.has(project.id)}>
          <Archive className="h-4 w-4 mr-2" />
          {__("Archive", 'wedevs-project-manager')}
        </DropdownMenuItem>
        <DropdownMenuItem
          data-testid="pm-project-menu-delete"
          className="text-destructive focus:text-destructive"
          onClick={() => confirmDelete(project)}
        >
          <Trash2 className="h-4 w-4 mr-2" />
          {__("Delete", 'wedevs-project-manager')}
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
    );
  };

  const renderGridView = () => (
    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-5">
      {projects.map((project) => {
        const progress = projectProgress(project);
        const meta = getMeta(project);

        return (
          <div
            key={project.id}
            data-testid="pm-project-card"
            className="group relative flex flex-col rounded-xl border bg-card overflow-hidden hover:border-pm-border/80"
          >
            <div className="flex flex-1 flex-col gap-3 p-5">
              {/* Header: title + actions */}
              <div className="flex items-start justify-between gap-2">
                <h3
                  data-testid="pm-project-title"
                  className="flex-1 min-w-0 text-[15px] font-semibold text-pm-text-primary line-clamp-2 leading-snug cursor-pointer hover:text-pm-accent"
                  role="button"
                  tabIndex={0}
                  onClick={() => navigate(`/projects/${project.id}/task-lists`)}
                  onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                      e.preventDefault()
                      navigate(`/projects/${project.id}/task-lists`)
                    }
                  }}
                >
                  {project.title}
                </h3>
                <div className="flex items-center gap-0.5 shrink-0 -mr-1.5 -mt-1">
                  <Button
                    data-testid="pm-project-star"
                    variant="ghost"
                    size="icon"
                    className={cn(
                      "h-7 w-7 ",
                      !project.favourite && "opacity-0 group-hover:opacity-100",
                      archived && "hidden",
                    )}
                    onClick={() => handleToggleFavourite(project.id)}
                    busy={busyIds.has(project.id)}
                    aria-pressed={!!project.favourite}
                    aria-label={project.favourite
                      ? /* translators: %s is the project title. */ __('Remove "%s" from favourites', 'wedevs-project-manager').replace('%s', project.title)
                      : /* translators: %s is the project title. */ __('Add "%s" to favourites', 'wedevs-project-manager').replace('%s', project.title)}
                  >
                    <Star
                      className={cn(
                        "h-4 w-4",
                        project.favourite
                          ? "fill-yellow-400 text-yellow-400"
                          : "text-muted-foreground",
                      )}
                    />
                  </Button>
                  <div className="opacity-0 group-hover:opacity-100">
                    {renderProjectDropdown(project)}
                  </div>
                </div>
              </div>

              {getDescriptionSnippet(project) && (
                <p className="text-[13px] text-pm-text-muted line-clamp-2 leading-relaxed -mt-1">
                  {getDescriptionSnippet(project)}
                </p>
              )}

              {renderMetaCounters(project)}

              {/* Footer pinned to bottom for equal-height cards */}
              <div className="mt-auto space-y-3 pt-1">
                <div>
                  <div className="flex items-center justify-between mb-1.5">
                    <span className="inline-flex items-center gap-1.5 text-[12px] text-pm-text-muted">
                      <ListChecks className="h-4 w-4 shrink-0" />
                      {(meta?.total_complete_tasks ?? 0)}/{(meta?.total_tasks ?? 0)} {__("tasks", 'wedevs-project-manager')}
                    </span>
                    <span className="text-[12px] font-medium text-pm-text-primary tabular-nums">
                      {progress}%
                    </span>
                  </div>
                  <Progress
                    value={progress}
                    className="h-1.5"
                    indicatorStyle={project.color_code ? { backgroundColor: project.color_code } : undefined}
                  />
                </div>

                <div className="flex flex-wrap items-center justify-between gap-x-2 gap-y-2 pt-3 border-t border-pm-border/50">
                  <div className="flex items-center gap-2.5 min-w-0">
                    {renderAssignees(project, 4)}
                    {project.est_completion_date && (
                      <span className="inline-flex items-center gap-1 text-[12px] text-pm-text-muted whitespace-nowrap">
                        <Calendar className="h-4 w-4 shrink-0" />
                        {formatPmDate(project.est_completion_date)}
                      </span>
                    )}
                  </div>
                  {/* Every card in the archive is archived, and the header says so. */}
                  {!archived && (
                  <span
                    className="ml-auto inline-flex items-center gap-1.5 text-[12px] font-medium px-2.5 py-0.5 rounded-md shrink-0"
                    style={{ backgroundColor: statusPill(project).bg, color: statusPill(project).text }}
                  >
                    <span
                      className="h-1.5 w-1.5 rounded-full"
                      style={{ backgroundColor: statusColor(project) }}
                    />
                    {statusLabel(project)}
                  </span>
                  )}
                </div>
              </div>
            </div>
          </div>
        );
      })}
    </div>
  );

  const renderListView = () => {
    const groups = groupByStatus(projects);
    return (
      <div className="rounded-lg border border-pm-border/60 bg-card overflow-x-auto">
        <table className="w-full text-sm min-w-[820px]">
          <thead>
            <tr className="h-10 border-b bg-muted/20">
              <th className="text-left px-5 py-2.5 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">
                <span className="inline-flex items-center gap-1.5"><FolderKanban className="h-3.5 w-3.5" />{__("Project Name", 'wedevs-project-manager')}</span>
              </th>
              <th className="text-left px-4 py-2.5 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">
                <span className="inline-flex items-center gap-1.5"><FileText className="h-3.5 w-3.5" />{__("Description", 'wedevs-project-manager')}</span>
              </th>
              <th className="text-left px-4 py-2.5 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70 whitespace-nowrap">
                <span className="inline-flex items-center gap-1.5"><Calendar className="h-3.5 w-3.5" />{__("Deadline", 'wedevs-project-manager')}</span>
              </th>
              <th className="text-left px-4 py-2.5 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70 w-40">
                <span className="inline-flex items-center gap-1.5"><Activity className="h-3.5 w-3.5" />{__("Progress", 'wedevs-project-manager')}</span>
              </th>
              <th className="text-left px-4 py-2.5 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">
                <span className="inline-flex items-center gap-1.5"><Users className="h-3.5 w-3.5" />{__("Members", 'wedevs-project-manager')}</span>
              </th>
              <th className="px-4 py-2.5 w-10"></th>
            </tr>
          </thead>
          {groups.map((group) => {
            const isCollapsed = collapsedGroups[group.key];
            return (
              <tbody key={group.key} className="border-b last:border-b-0">
                <tr className="bg-muted/20">
                  <td colSpan={6} className="px-3 py-2">
                    <button
                      onClick={() => toggleGroup(group.key)}
                      className="inline-flex items-center gap-2"
                      aria-expanded={!isCollapsed}
                    >
                      <span
                        className="inline-flex items-center rounded-md px-2.5 py-0.5 text-[12px] font-medium uppercase tracking-wide"
                        style={{ backgroundColor: group.pill.bg, color: group.pill.text }}
                      >
                        {group.label} ({group.items.length})
                      </span>
                      {isCollapsed
                        ? <ChevronRight className="h-4 w-4 text-pm-text-muted" />
                        : <ChevronDown className="h-4 w-4 text-pm-text-muted" />}
                    </button>
                  </td>
                </tr>
                {!isCollapsed && group.items.map((project) => {
                  const progress = projectProgress(project);
                  const projectColor = project.color_code || statusColor(project);

                  return (
                    <tr
                      key={project.id}
                      data-testid="pm-project-row"
                      className="group border-b border-pm-border/40 last:border-b-0 hover:bg-muted/40"
                    >
                      <td className="px-5 py-3 max-w-[260px]">
                        <div className="flex items-center gap-2.5 min-w-0">
                          <span
                            className="h-2 w-2 rounded-full shrink-0 ring-2 ring-background"
                            style={{ backgroundColor: projectColor }}
                          />
                          <span
                            data-testid="pm-project-title"
                            className="font-medium text-pm-text-primary truncate cursor-pointer hover:text-pm-accent"
                            role="button"
                            tabIndex={0}
                            onClick={() =>
                              navigate(`/projects/${project.id}/task-lists`)
                            }
                            onKeyDown={(e) => {
                              if (e.key === 'Enter' || e.key === ' ') {
                                e.preventDefault()
                                navigate(`/projects/${project.id}/task-lists`)
                              }
                            }}
                          >
                            {project.title}
                          </span>
                          <Button
                            data-testid="pm-project-star"
                            variant="ghost"
                            size="icon"
                            className={cn(
                              "h-6 w-6 shrink-0 ",
                              !project.favourite &&
                                "opacity-0 group-hover:opacity-100",
                              archived && "hidden",
                            )}
                            onClick={() => handleToggleFavourite(project.id)}
                            busy={busyIds.has(project.id)}
                            aria-pressed={!!project.favourite}
                            aria-label={project.favourite
                              ? /* translators: %s is the project title. */ __('Remove "%s" from favourites', 'wedevs-project-manager').replace('%s', project.title)
                              : /* translators: %s is the project title. */ __('Add "%s" to favourites', 'wedevs-project-manager').replace('%s', project.title)}
                          >
                            <Star
                              className={cn(
                                "h-4 w-4",
                                project.favourite
                                  ? "fill-yellow-400 text-yellow-400"
                                  : "text-muted-foreground",
                              )}
                            />
                          </Button>
                        </div>
                      </td>
                      <td className="px-4 py-3 max-w-[240px]">
                        <span className="block truncate text-pm-text-muted">
                          {getDescriptionSnippet(project) || '—'}
                        </span>
                      </td>
                      <td className="px-4 py-3 whitespace-nowrap">
                        <span className="text-pm-text-muted">
                          {formatPmDate(project.est_completion_date) || '—'}
                        </span>
                      </td>
                      <td className="px-4 py-3">
                        <div className="flex items-center gap-2">
                          <Progress
                            value={progress}
                            className="h-1 flex-1"
                            indicatorStyle={project.color_code ? { backgroundColor: project.color_code } : undefined}
                          />
                          <span className="text-[12px] font-medium text-pm-text-muted tabular-nums w-8 text-right">
                            {progress}%
                          </span>
                        </div>
                      </td>
                      <td className="px-4 py-3">{renderAssignees(project)}</td>
                      <td className="px-3 py-3 text-right">
                        {renderProjectDropdown(project)}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            );
          })}
        </table>
      </div>
    );
  };

  const goToPage = useCallback(
    (page) => {
      dispatch(setPage(page));
      dispatch(fetchProjects({ page }));
    },
    [dispatch],
  );

  const renderPagination = () => (
    <PaginationNav
      page={currentPage}
      totalPages={totalPages}
      onPageChange={goToPage}
      className="mt-6"
    />
  );

  return (
    <div className="w-full p-4 sm:p-6 space-y-6">
      <PromoBanner placement="projects" />

      <div className="flex items-center justify-between flex-wrap gap-2">
        {archived ? (
          <div className="flex items-center gap-3">
            <BackButton fallback="/projects" />
            <Archive className="h-5 w-5 text-pm-text-muted" />
            <h1 className="text-xl font-bold text-pm-text-primary">
              {__("Archived Projects", 'wedevs-project-manager')}
            </h1>
            {!loading && total > 0 && (
              <span className="text-sm text-pm-text-muted bg-muted/60 px-2 py-0.5 rounded-md tabular-nums">
                {total}
              </span>
            )}
          </div>
        ) : (
        <h1 className="text-xl font-bold text-pm-text-primary">
          {__("Projects", 'wedevs-project-manager')}
        </h1>
        )}
        {!archived && (canCreate || canManage || isManagerAnywhere) && (
          <div className="flex items-center gap-2 flex-wrap">
            {(canManage || isManagerAnywhere) && (
              <Button
                size="sm"
                variant="outline"
                className="gap-1.5 h-11 px-5"
                onClick={() => navigate('/projects/archived')}
              >
                <Archive className="h-4 w-4" />
                {__("Archive", 'wedevs-project-manager')}
              </Button>
            )}
            {canCreate && (<>
            {/* Templates button — real picker when pro, upgrade teaser when free */}
            <TemplatesHeaderButton />
            <Button
              data-testid="pm-projects-ai-create"
              size="sm"
              variant="outline"
              className="gap-1.5 h-11 px-5"
              onClick={() => setAiDialogOpen(true)}
            >
              <Sparkles className="h-4 w-4" />
              {__("AI Create", 'wedevs-project-manager')}
            </Button>
            <Button
              data-testid="pm-projects-new"
              size="sm"
              className="gap-1.5 h-11 px-5"
              onClick={() => dispatch(setCreateSheetOpen(true))}
            >
              <Plus className="h-4 w-4" />
              {__("New Project", 'wedevs-project-manager')}
            </Button>
            </>)}
          </div>
        )}
      </div>

      <div className="flex items-center justify-between flex-wrap gap-3">
        {archived ? (
          <p className="text-sm text-pm-text-muted">
            {__("Archived projects are hidden from the other tabs. Restore one to bring it back to Active.", 'wedevs-project-manager')}
          </p>
        ) : (
        <div className="inline-flex max-w-full items-center rounded-lg border border-pm-border bg-muted/60 p-1 gap-0.5 overflow-x-auto scrollbar-none">
          {FILTER_TABS.map((tab) => {
            const count = tab.countKey
              ? projectsMeta[tab.countKey]
              : totalCount;
            const isActive = activeFilter === tab.key;
            const TabIcon = tab.icon;

            return (
              <button
                key={tab.key}
                type="button"
                onClick={() => handleFilterChange(tab.key)}
                className={cn(
                  "relative inline-flex shrink-0 items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium ",
                  isActive
                    ? "bg-background text-pm-accent shadow-xs"
                    : "text-pm-text-muted hover:text-pm-text-primary",
                )}
              >
                {TabIcon && (
                  <TabIcon
                    className="h-4 w-4 shrink-0"
                    style={isActive ? { color: tab.color } : undefined}
                  />
                )}
                {tab.label}
                <span
                  className="inline-flex items-center justify-center rounded-md px-1.5 min-w-[18px] h-[18px] text-[14px] font-medium tabular-nums"
                  style={isActive ? { backgroundColor: tab.color + '15', color: tab.color } : { color: 'var(--pm-text-muted)' }}
                >
                  {count}
                </span>
              </button>
            );
          })}
        </div>
        )}

        <div className="flex items-center gap-2 flex-wrap">
          <div className="flex items-center gap-1.5 h-11 flex-1 min-w-[160px] max-w-[240px] rounded-md border border-input bg-background px-2.5 focus-within:ring-1 focus-within:ring-pm-accent/40 focus-within:border-pm-accent">
            <Search className="h-4 w-4 text-pm-text-muted shrink-0" />
            <input
              data-testid="pm-projects-search"
              type="text"
              value={searchQuery}
              onChange={(e) => handleSearch(e.target.value)}
              placeholder={__('Search projects...', 'wedevs-project-manager')}
              className="flex-1 min-w-0 h-full bg-transparent text-sm placeholder:text-muted-foreground/70 focus:outline-hidden !border-0 !p-0 !shadow-none"
            />
          </div>
          <Select
            value={categoryId !== undefined ? String(categoryId) : "__all__"}
            onValueChange={handleCategoryChange}
          >
            <SelectTrigger className="h-11 w-auto sm:w-[160px] text-sm">
              <SelectValue placeholder={__("All Categories", 'wedevs-project-manager')} />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="__all__">{__("All Categories", 'wedevs-project-manager')}</SelectItem>
              {categories.map((cat) => (
                <SelectItem key={cat.id} value={String(cat.id)}>
                  {cat.title}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>

          <Select value={orderBy} onValueChange={handleSortChange}>
            <SelectTrigger className="h-11 w-auto sm:w-[160px] text-sm">
              <SelectValue placeholder={__("Sort By", 'wedevs-project-manager')} />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="id:desc">{__("Newest First", 'wedevs-project-manager')}</SelectItem>
              <SelectItem value="id:asc">{__("Oldest First", 'wedevs-project-manager')}</SelectItem>
              <SelectItem value="title:asc">{__("Title A-Z", 'wedevs-project-manager')}</SelectItem>
              <SelectItem value="title:desc">{__("Title Z-A", 'wedevs-project-manager')}</SelectItem>
            </SelectContent>
          </Select>

          {(searchQuery || categoryId !== undefined) && (
            <Button variant="outline" size="sm" className="h-11 text-sm gap-1" onClick={handleClearFilters}>
              <X className="h-3.5 w-3.5" />
              {__("Clear", 'wedevs-project-manager')}
            </Button>
          )}

          <div className="inline-flex h-11 items-center gap-0.5 rounded-lg border border-pm-border bg-muted/60 p-1">
            <button
              type="button"
              onClick={() => handleViewModeChange("grid")}
              aria-label={__("Grid view", 'wedevs-project-manager')}
              className={cn(
                'inline-flex h-9 w-9 items-center justify-center rounded-md ',
                viewMode === "grid" ? 'bg-background text-pm-accent shadow-xs' : 'text-pm-text-muted hover:text-pm-text-primary',
              )}
            >
              <LayoutGrid className="h-4 w-4" />
            </button>
            <button
              type="button"
              onClick={() => handleViewModeChange("list")}
              aria-label={__("List view", 'wedevs-project-manager')}
              className={cn(
                'inline-flex h-9 w-9 items-center justify-center rounded-md ',
                viewMode === "list" ? 'bg-background text-pm-accent shadow-xs' : 'text-pm-text-muted hover:text-pm-text-primary',
              )}
            >
              <List className="h-4 w-4" />
            </button>
          </div>
        </div>
      </div>

      {loading
        ? renderSkeleton()
        : loadFailed
        ? <LoadFailed
            title={__('Projects could not be loaded.', 'wedevs-project-manager')}
            onRetry={() => dispatch(fetchProjects({ status: activeFilter === 'all' ? '' : activeFilter }))}
          />
        : projects.length === 0
        ? renderEmpty()
        : viewMode === "grid"
        ? renderGridView()
        : renderListView()}

      {projects.length > 0 && renderPagination()}

      <Dialog open={deleteDialogOpen} onOpenChange={setDeleteDialogOpen}>
        <DialogContent data-pm-dialog data-testid="pm-project-delete-dialog">
          <DialogHeader>
            <DialogTitle>{__("Delete Project", 'wedevs-project-manager')}</DialogTitle>
            <DialogDescription>
              {__("Are you sure you want to delete", 'wedevs-project-manager')}{" "}
              <strong>{projectToDelete?.title}</strong>?{" "}
              {__("This action cannot be undone.", 'wedevs-project-manager')}
            </DialogDescription>
          </DialogHeader>
          <DialogFooter>
            <Button
              variant="outline"
              className="h-11 px-5"
              onClick={() => setDeleteDialogOpen(false)}
            >
              {__("Cancel", 'wedevs-project-manager')}
            </Button>
            <Button data-testid="pm-project-delete-confirm" variant="destructive" className="h-11 px-5" onClick={handleDelete} busy={deleting}>
              <Trash2 className="h-4 w-4 mr-2" />
              {__("Delete", 'wedevs-project-manager')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <ProjectCreateSheet />
      <AiCreateDialog open={aiDialogOpen} onOpenChange={setAiDialogOpen} />
    </div>
  );
}
