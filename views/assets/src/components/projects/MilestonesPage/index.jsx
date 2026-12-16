import { __ } from '@wordpress/i18n';
import React, { useCallback, useEffect, useMemo, useState } from "react";
import { useParams, useSearchParams } from "react-router-dom";
import { useAppDispatch, useAppSelector } from "@store/index";
import {
  fetchMilestones,
  createMilestone,
  updateMilestone,
  openForm,
  closeForm,
  setFilter as setStoreFilter,
  setSort as setStoreSort,
} from "@store/milestonesSlice";
import { useToast } from "@hooks/useToast";
import { usePermissions } from "@hooks/usePermissions";
import { useCurrentProject } from "@hooks/useCurrentProject";
import { extractDateStr } from "@lib/pm-utils";
import { Button } from "@components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogTitle,
} from "@components/ui/dialog";
import { Skeleton } from "@components/ui/skeleton";
import { LoadFailed } from "@components/common/LoadFailed";
import { EmptyState } from "@components/common/EmptyState";
import {
  Plus,
  Milestone as MilestoneIcon,
  Filter,
} from "lucide-react";
import BackButton from "@components/common/BackButton";
import MilestoneFilterBar from "./parts/MilestoneFilterBar";
import MilestoneForm from "./parts/MilestoneForm";
import ImportTasksDialog from "./parts/ImportTasksDialog";
import MilestoneCard from "./parts/MilestoneCard";
import GroupHeader from "./parts/GroupHeader";
import TaskDetailSheet from "@components/tasks/TaskDetailSheet";

export default function MilestonesPage() {
  const { projectId } = useParams();
  const dispatch = useAppDispatch();
  const toast = useToast();

  const { items: milestones, loading, loadFailed, filter, sort, formOpen, editingId } =
    useAppSelector((s) => s.milestones);
  const taskSheetOpen = useAppSelector((s) => s.tasks.taskSheetOpen);
  const taskModified = useAppSelector((s) => s.tasks.taskModifiedInSheet);

  const [saving, setSaving] = useState(false);
  const [importTasksTarget, setImportTasksTarget] = useState(null);
  const [expandedIds, setExpandedIds] = useState(() => new Set());

  const toggleExpanded = useCallback((id) => {
    setExpandedIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) next.delete(id);
      else next.add(id);
      return next;
    });
  }, []);

  const ensureExpanded = useCallback((id) => {
    setExpandedIds((prev) => {
      if (prev.has(id)) return prev;
      const next = new Set(prev);
      next.add(id);
      return next;
    });
  }, []);
  const project = useCurrentProject(projectId);
  const { userCan, isManager } = usePermissions(project);
  const canCreateMilestone = isManager || userCan('create_milestone');
  const [searchParams, setSearchParams] = useSearchParams();

  // ?new=1 (from the dashboard) opens the create form once.
  useEffect(() => {
    if (searchParams.get('new') !== '1' || !canCreateMilestone) return;
    dispatch(openForm());
    searchParams.delete('new');
    setSearchParams(searchParams, { replace: true });
  }, [searchParams, canCreateMilestone]);

  useEffect(() => {
    dispatch(fetchMilestones({ projectId }));
  }, [dispatch, projectId]);

  const prevSheetOpen = React.useRef(taskSheetOpen);
  useEffect(() => {
    if (prevSheetOpen.current && !taskSheetOpen && taskModified) {
      dispatch(fetchMilestones({ projectId }));
    }
    prevSheetOpen.current = taskSheetOpen;
  }, [taskSheetOpen, dispatch, projectId, taskModified]);

  const editingMilestone = editingId
    ? milestones.find((m) => m.id === editingId)
    : null;

  const handleEdit = useCallback(
    (m) => dispatch(openForm(m.id)),
    [dispatch],
  );

  const handleFormSubmit = useCallback(
    async (payload) => {
      if (saving) return;
      setSaving(true);
      try {
        if (editingMilestone) {
          await dispatch(
            updateMilestone({
              projectId,
              milestoneId: editingMilestone.id,
              data: payload,
            }),
          ).unwrap();
          toast.success(__("Milestone updated", 'wedevs-project-manager'));
        } else {
          await dispatch(
            createMilestone({ projectId, data: payload }),
          ).unwrap();
          toast.success(__("Milestone created", 'wedevs-project-manager'));
        }
        dispatch(fetchMilestones({ projectId }));
        dispatch(closeForm());
      } catch {
        toast.error(
          editingMilestone
            ? __("Failed to update milestone", 'wedevs-project-manager')
            : __("Failed to create milestone", 'wedevs-project-manager'),
        );
      }
      setSaving(false);
    },
    [dispatch, projectId, editingMilestone, saving, toast, __],
  );

  const { upcoming, atRisk, overdue, completed, noDate } = useMemo(() => {
    const groups = { upcoming: [], atRisk: [], overdue: [], completed: [], noDate: [] };

    for (const m of milestones) {
      const isComplete =
        m.status === "complete" || m.status === 1 || m.status === "1";
      const health = m.health || "no-date";

      if (isComplete) {
        groups.completed.push(m);
      } else if (health === "overdue") {
        groups.overdue.push(m);
      } else if (health === "at-risk") {
        groups.atRisk.push(m);
      } else if (health === "no-date" || !m.achieve_date) {
        groups.noDate.push(m);
      } else {
        groups.upcoming.push(m);
      }
    }

    const sortFn = (a, b) => {
      if (sort === "progress") return (b.progress ?? 0) - (a.progress ?? 0);
      if (sort === "title")
        return (a.title || "").localeCompare(b.title || "");
      const da = extractDateStr(a.achieve_date) || "9999-12-31";
      const db = extractDateStr(b.achieve_date) || "9999-12-31";
      return da.localeCompare(db);
    };

    groups.upcoming.sort(sortFn);
    groups.atRisk.sort(sortFn);
    groups.overdue.sort(sortFn);
    groups.completed.sort(sortFn);
    groups.noDate.sort(sortFn);

    return groups;
  }, [milestones, sort]);

  const visibleGroups = useMemo(() => {
    const groups = [];
    if (filter === "all" || filter === "upcoming") {
      if (upcoming.length > 0)
        groups.push({ key: "upcoming", label: __("Upcoming", 'wedevs-project-manager'), items: upcoming });
    }
    if (filter === "all" || filter === "at-risk") {
      if (atRisk.length > 0)
        groups.push({ key: "at-risk", label: __("At Risk", 'wedevs-project-manager'), items: atRisk });
    }
    if (filter === "all" || filter === "overdue") {
      if (overdue.length > 0)
        groups.push({ key: "overdue", label: __("Overdue", 'wedevs-project-manager'), items: overdue });
    }
    if (filter === "all" || filter === "completed") {
      if (completed.length > 0)
        groups.push({
          key: "completed",
          label: __("Completed", 'wedevs-project-manager'),
          items: completed,
        });
    }
    if (filter === "all" || filter === "no-date") {
      if (noDate.length > 0)
        groups.push({ key: "no-date", label: __("No Date", 'wedevs-project-manager'), items: noDate });
    }
    return groups;
  }, [filter, upcoming, atRisk, overdue, completed, noDate, __]);

  const totalVisible = visibleGroups.reduce(
    (sum, g) => sum + g.items.length,
    0,
  );

  const filterCounts = useMemo(() => ({
    all:       milestones.length,
    upcoming:  upcoming.length,
    "at-risk": atRisk.length,
    overdue:   overdue.length,
    completed: completed.length,
    "no-date": noDate.length,
  }), [milestones, upcoming, atRisk, overdue, completed, noDate]);

  return (
    <div className="w-full p-4 sm:p-6 space-y-6">
      <div className="flex items-center justify-between">
        <div className="flex items-center gap-3">
          <BackButton fallback={`/projects/${projectId}/task-lists`} />
          <h1 className="text-xl font-bold text-pm-text-primary">
            {__("Milestones", 'wedevs-project-manager')}
          </h1>
        </div>
        {canCreateMilestone && (
          <Button
            data-testid="pm-milestone-new"
            size="sm"
            className="gap-1.5 h-11 px-5"
            onClick={() => dispatch(openForm())}
          >
            <Plus className="h-4 w-4" />
            {__("New Milestone", 'wedevs-project-manager')}
          </Button>
        )}
      </div>

      {!loading && milestones.length > 0 && (
        <MilestoneFilterBar
          filter={filter}
          sort={sort}
          counts={filterCounts}
          onFilterChange={(v) => dispatch(setStoreFilter(v))}
          onSortChange={(v) => dispatch(setStoreSort(v))}
        />
      )}

      {loading ? (
        <div className="space-y-3">
          {[1, 2, 3].map((i) => (
            <Skeleton key={i} className="h-20 rounded-lg" />
          ))}
        </div>
      ) : loadFailed ? (
        <LoadFailed
          title={__('Milestones could not be loaded.', 'wedevs-project-manager')}
          onRetry={() => dispatch(fetchMilestones({ projectId }))}
        />
      ) : milestones.length === 0 ? (
        <EmptyState
          bordered
          icon={MilestoneIcon}
          title={__("No milestones yet", 'wedevs-project-manager')}
          description={__("Track your project progress with milestones.", 'wedevs-project-manager')}
          action={canCreateMilestone && (
            <Button
              data-testid="pm-milestone-empty-new"
              size="sm"
              className="gap-1.5 h-11 px-5"
              onClick={() => dispatch(openForm())}
            >
              <Plus className="h-4 w-4" />
              {__("Create your first milestone", 'wedevs-project-manager')}
            </Button>
          )}
        />
      ) : totalVisible === 0 ? (
        <EmptyState
          bordered
          icon={Filter}
          title={__("No milestones found", 'wedevs-project-manager')}
          description={__("No milestones match the selected filter.", 'wedevs-project-manager')}
        />
      ) : (
        <div className="space-y-6">
          {visibleGroups.map((group) => (
            <div key={group.key} className="space-y-2">
              <GroupHeader
                label={group.label}
                count={group.items.length}
                groupKey={group.key}
              />
              <div className="space-y-2">
                {group.items.map((m) => (
                  <MilestoneCard
                    key={m.id}
                    milestone={m}
                    projectId={projectId}
                    onEdit={handleEdit}
                    onImportTasks={setImportTasksTarget}
                    expanded={expandedIds.has(m.id)}
                    onToggleExpanded={toggleExpanded}
                    onTaskOpen={ensureExpanded}
                  />
                ))}
              </div>
            </div>
          ))}
        </div>
      )}

      <Dialog
        open={formOpen}
        onOpenChange={(open) => !open && dispatch(closeForm())}
      >
        <DialogContent className="sm:max-w-[500px]" data-pm-dialog data-testid="pm-milestone-dialog">
          <DialogHeader>
            <DialogTitle>
              {editingMilestone
                ? __("Edit Milestone", 'wedevs-project-manager')
                : __("Create Milestone", 'wedevs-project-manager')}
            </DialogTitle>
            <DialogDescription className="sr-only">
              {editingMilestone
                ? __("Edit an existing milestone", 'wedevs-project-manager')
                : __("Create a new milestone", 'wedevs-project-manager')}
            </DialogDescription>
          </DialogHeader>
          <MilestoneForm
            milestone={editingMilestone}
            onSubmit={handleFormSubmit}
            saving={saving}
            onCancel={() => dispatch(closeForm())}
          />
        </DialogContent>
      </Dialog>

      <ImportTasksDialog
        open={!!importTasksTarget}
        onOpenChange={(open) => !open && setImportTasksTarget(null)}
        milestone={importTasksTarget}
        projectId={projectId}
        onDone={() => dispatch(fetchMilestones({ projectId }))}
      />

      <TaskDetailSheet />
    </div>
  );
}
