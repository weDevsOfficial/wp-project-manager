import { __ } from '@wordpress/i18n';
import React, { useEffect, useState, useCallback, useMemo, useRef } from "react";
import { useNavigate, useLocation, useSearchParams } from "react-router-dom";
import { useAppDispatch, useAppSelector } from "@store/index";
import { openTaskSheet } from "@store/tasksSlice";
import { setProjectId } from "@store/taskListsSlice";
import { useApi } from "@hooks/useApi";
import { useProApi } from "@hooks/useProApi";
import { useToast } from "@hooks/useToast";
import { usePermissions, pmCanSeeUpgrade } from "@hooks/usePermissions";
import { Button } from "@components/ui/button";
import { DatePicker } from "@components/ui/date-picker";
import { Skeleton } from "@components/ui/skeleton";
import { LoadFailed } from "@components/common/LoadFailed";
import { EmptyState } from "@components/common/EmptyState";
import {
  PaginationNav,
} from "@components/ui/pagination";
import { UserAvatar } from '@components/common/UserAvatar';
import { InfoTip } from '@components/common/InfoTip';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@components/ui/select";
import {
  CheckSquare,
  ListChecks,
  FolderKanban,
  Tag,
  Users,
  AlertTriangle,
  CheckCircle,
  Activity,
  Plus,
  Filter,
  X,
  BarChart3,
  Clock,
  CheckCircle2,
  Timer,
  TrendingUp,
  ChevronLeft,
  ChevronRight,
  Calendar as CalendarIcon,
  Crown,
  Search,
} from "lucide-react";
import {
  PieChart,
  Pie,
  Cell,
  ResponsiveContainer,
  Tooltip,
  LineChart,
  Line,
  XAxis,
  YAxis,
  CartesianGrid,
  BarChart,
  Bar,
  Legend,
} from "recharts";
import { extractDateStr, formatPmDate, isTaskComplete, toLocalDateStr, monthToDate, compactNumber, siteTodayStr } from "@lib/pm-utils";
import TaskDetailSheet from "@components/tasks/TaskDetailSheet";
import { useProModal } from "@components/common/ProUpgradeModal";
import { cn } from "@lib/utils";
import {
  ACTIVITY_ICON_MAP,
  ACTIVITY_COLOR_MAP,
  getActivityLabels,
  isPro,
  getTabs,
  STATUS_TONES,
} from "./constants";
import { parseActivityMessage } from "./utils";
import { resolveActivityUrl } from "@lib/activity-links";
import MyTaskRow, { MYTASK_GRID } from "./parts/MyTaskRow";
import NewTaskSheet from "./parts/NewTaskSheet";
import { CalendarWeekRow } from "@components/common/calendar/CalendarWeekRow";
import { getEventDates, getAllDatesBetween } from "@components/common/calendar/eventDates";

export default function MyTasksPage() {
  const dispatch = useAppDispatch();
  const navigate = useNavigate();
  const api = useApi();
  const proApi = useProApi();
  const toast = useToast();
  const { canManage } = usePermissions();
  const canSeeUpgrade = pmCanSeeUpgrade();
  const { setOpen: setProModalOpen } = useProModal();

  const TABS = useMemo(() => getTabs(), []);
  const ACTIVITY_LABELS = useMemo(() => getActivityLabels(), []);

  // The tab lives in the URL (/my-tasks/activities) so it can be linked and
  // survives a reload; an unknown segment falls back to Current Tasks.
  const location = useLocation();
  const urlTab = (location.pathname.split("/my-tasks/")[1] || "").replace(/\/+$/, "");
  const activeTab = TABS.some((t) => t.key === urlTab) ? urlTab : "current";
  const setActiveTab = (key) => navigate(key === "current" ? "/my-tasks" : `/my-tasks/${key}`);
  const [loading, setLoading] = useState(true);
  const [loadFailed, setLoadFailed] = useState(false);
  const [user, setUser] = useState(null);
  // The Overview tab's date-filtered numbers; kept apart so the tab badges keep the unfiltered counts.
  const [overviewUser, setOverviewUser] = useState(null);
  const [userId, setUserId] = useState(null);

  const [tasks, setTasks] = useState([]);
  const [taskPage, setTaskPage] = useState(1);
  const [taskTotalPages, setTaskTotalPages] = useState(1);
  const [searchTitle, setSearchTitle] = useState("");
  // The request waits for typing to pause instead of firing on every keystroke.
  const [debouncedSearch, setDebouncedSearch] = useState("");
  useEffect(() => {
    const timer = setTimeout(() => setDebouncedSearch(searchTitle.trim()), 300);
    return () => clearTimeout(timer);
  }, [searchTitle]);
  // Only the latest task request may write the list.
  const fetchSeqRef = useRef(0);
  const [sortBy, setSortBy] = useState("id:desc");
  const [filterProjectId, setFilterProjectId] = useState("");
  const [taskStartDate, setTaskStartDate] = useState("");
  const [taskEndDate, setTaskEndDate] = useState("");
  const [taskDateError, setTaskDateError] = useState("");
  // The filters the shown tasks were fetched with; Filter stays off until the draft differs.
  const [appliedTaskFilters, setAppliedTaskFilters] = useState(() => JSON.stringify(["", "", "", ""]));

  const [newTaskOpen, setNewTaskOpen] = useState(false);

  const [filterProjects, setFilterProjects] = useState([]);

  const [graph, setGraph] = useState([]);
  const [overviewLoading, setOverviewLoading] = useState(false);
  const [overviewStartDate, setOverviewStartDate] = useState(() => {
    const d = new Date(); d.setMonth(d.getMonth() - 1);
    return toLocalDateStr(d);
  });
  const [overviewEndDate, setOverviewEndDate] = useState(() => toLocalDateStr(new Date()));
  const [appliedFilterDates, setAppliedFilterDates] = useState(() => {
    const d = new Date(); d.setMonth(d.getMonth() - 1);
    return { start: toLocalDateStr(d), end: toLocalDateStr(new Date()) };
  });

  const [calDate, setCalDate] = useState(new Date());
  const [calEvents, setCalEvents] = useState([]);

  const [reportData, setReportData] = useState(null);
  const [reportLoading, setReportLoading] = useState(false);
  // Reports open on this month so far (the 1st to today) and run straight away.
  const [reportStart, setReportStart] = useState(() => monthToDate().start);
  const [reportEnd, setReportEnd] = useState(() => monthToDate().end);
  const [showReportDateError, setShowReportDateError] = useState(false);

  const [activities, setActivities] = useState([]);
  const [actPage, setActPage] = useState(1);
  const [actHasMore, setActHasMore] = useState(false);
  const [actLoading, setActLoading] = useState(false);

  const [allUsers, setAllUsers] = useState([]);

  const [searchParams] = useSearchParams();

  // ?user=ID (the dashboard's Team workload rows) opens that person for managers.
  useEffect(() => {
    const uid = PM_Vars.current_user?.data?.ID || PM_Vars.current_user?.ID;
    const requested = parseInt(searchParams.get("user"), 10);
    if (canManage && requested > 0) setUserId(requested);
    else if (uid) setUserId(uid);
  }, []);

  useEffect(() => {
    if (!userId) return;
    api
      .get(`users/${userId}`, { with: "meta" })
      .then((res) => setUser(res.data))
      .catch(() => {});
  }, [userId]);

  useEffect(() => {
    if (canManage) {
      api
        .get("assigned_users")
        .then((res) => setAllUsers(res.data ?? []))
        .catch(() => {});
    }
  }, [canManage]);

  useEffect(() => {
    if (!userId) return;
    api
      .get("projects", {
        select: "id, title",
        status: "incomplete",
        per_page: 100,
      })
      .then((res) => setFilterProjects(res.data ?? []))
      .catch(() => {});
  }, [userId]);

  const fetchTasks = useCallback(
    async (page = 1) => {
      if (!userId) return;
      const tab = TABS.find((t) => t.key === activeTab);
      if (!tab?.taskType) return;

      const seq = ++fetchSeqRef.current;
      setLoading(true);
      setLoadFailed(false);
      // The site's calendar day, as the server compares due dates; toISOString()
      // gave the UTC day and moved tasks between Current and Outstanding.
      const today = siteTodayStr();
      const data = {
        with: "task_list,project,labels,assignees",
        per_page: 20,
        pages: page,
        users: userId,
        orderby: sortBy,
      };

      if (tab.taskType === "current") {
        data.status = 0;
        data.due_date_operator = ["greater_than_equal|or", "null|or", "empty"];
        data.due_date = today;
      } else if (tab.taskType === "outstanding") {
        data.status = 0;
        data.due_date = taskEndDate || today;
        data.due_date_operator = ["less_than"];
        if (taskStartDate) data.due_date_start = taskStartDate;
      } else if (tab.taskType === "complete") {
        data.status = 1;
        if (taskStartDate) data.completed_at_start = taskStartDate;
        if (taskEndDate) data.completed_at = taskEndDate;
      }

      if (debouncedSearch) data.title = debouncedSearch;
      if (filterProjectId) data.project_id = [filterProjectId];

      try {
        const res = await api.get("tasks", data);
        if (seq !== fetchSeqRef.current) return;
        setTasks(res.data ?? []);
        setTaskTotalPages(res.meta?.total_page ?? 1);
        setTaskPage(page);
        setAppliedTaskFilters(JSON.stringify([debouncedSearch, filterProjectId, taskStartDate, taskEndDate]));
      } catch {
        if (seq !== fetchSeqRef.current) return;
        setLoadFailed(true);
      }
      setLoading(false);
    },
    [api, userId, activeTab, sortBy, debouncedSearch, filterProjectId, taskStartDate, taskEndDate],
  );

  useEffect(() => {
    setTaskStartDate("");
    setTaskEndDate("");
    setTaskDateError("");
  }, [activeTab]);

  // An invalid range keeps Filter on so a click can explain the error.
  const taskFiltersUnchanged =
    appliedTaskFilters === JSON.stringify([searchTitle.trim(), filterProjectId, taskStartDate, taskEndDate]) &&
    !(taskStartDate && taskEndDate && taskStartDate > taskEndDate);

  useEffect(() => {
    const tab = TABS.find((t) => t.key === activeTab);
    if (tab?.taskType) fetchTasks(1);
  }, [userId, activeTab, fetchTasks]);

  const taskSheetOpen = useAppSelector((s) => s.tasks.taskSheetOpen);
  const taskModified = useAppSelector((s) => s.tasks.taskModifiedInSheet);
  const prevSheetOpen = useRef(false);
  const fetchTasksRef = useRef(fetchTasks);
  const taskPageRef = useRef(taskPage);
  const userIdRef = useRef(userId);
  useEffect(() => { fetchTasksRef.current = fetchTasks; }, [fetchTasks]);
  useEffect(() => { taskPageRef.current = taskPage; }, [taskPage]);
  useEffect(() => { userIdRef.current = userId; }, [userId]);
  useEffect(() => {
    if (prevSheetOpen.current && !taskSheetOpen && taskModified) {
      fetchTasksRef.current(taskPageRef.current);
      if (userIdRef.current) {
        api.get(`users/${userIdRef.current}`, { with: "meta" })
          .then((res) => setUser(res.data))
          .catch(() => {});
      }
    }
    prevSheetOpen.current = taskSheetOpen;
  }, [taskSheetOpen, taskModified]);

  useEffect(() => {
    if (!userId || activeTab !== "overview") return;
    setOverviewLoading(true);
    const params = { with: "meta,graph" };
    if (appliedFilterDates.start) params.start_at = appliedFilterDates.start;
    if (appliedFilterDates.end) params.due_date = appliedFilterDates.end;
    api
      .get(`users/${userId}`, params)
      .then((res) => {
        setOverviewUser(res.data);
        setGraph(res.data?.graph?.data ?? res.data?.graph ?? []);
      })
      .catch(() => {})
      .finally(() => setOverviewLoading(false));
  }, [userId, activeTab, appliedFilterDates]);

  useEffect(() => {
    if (!userId || activeTab !== "activities") return;
    setActLoading(true);
    api
      .get(`users/${userId}/user-activities`, {
        mytask_activities_page: 1,
        mytask_activities_per_page: 15,
        with: "activities",
      })
      .then((res) => {
        setActivities(res.data ?? []);
        const meta = res.meta?.pagination;
        setActHasMore(meta ? meta.current_page < meta.total_pages : false);
        setActPage(1);
      })
      .catch(() => {})
      .finally(() => setActLoading(false));
  }, [userId, activeTab]);

  const loadMoreActivities = useCallback(async () => {
    if (!userId || actLoading) return;
    setActLoading(true);
    const nextPage = actPage + 1;
    try {
      const res = await api.get(`users/${userId}/user-activities`, {
        mytask_activities_page: nextPage,
        mytask_activities_per_page: 15,
        with: "activities",
      });
      const newActs = res.data ?? [];
      setActivities((prev) => [...prev, ...newActs]);
      const meta = res.meta?.pagination;
      setActHasMore(meta ? meta.current_page < meta.total_pages : false);
      setActPage(nextPage);
    } catch {}
    setActLoading(false);
  }, [api, userId, actPage, actLoading]);

  const calYear = calDate.getFullYear();
  const calMonth = calDate.getMonth();
  const calDaysInMonth = new Date(calYear, calMonth + 1, 0).getDate();
  const calFirstDay = new Date(calYear, calMonth, 1).getDay();
  const calMonths = useMemo(() => {
    const fmt = new Intl.DateTimeFormat(navigator.language, { month: "long" });
    return Array.from({ length: 12 }, (_, i) => fmt.format(new Date(2000, i, 1)));
  }, []);
  const calDays = useMemo(() => {
    const fmt = new Intl.DateTimeFormat(navigator.language, { weekday: "short" });
    return Array.from({ length: 7 }, (_, i) => fmt.format(new Date(2000, 0, 2 + i)));
  }, []);

  useEffect(() => {
    if (!userId || activeTab !== "overview") return;
    const start = `${calYear}-${String(calMonth + 1).padStart(2, "0")}-01`;
    const end = `${calYear}-${String(calMonth + 1).padStart(2, "0")}-${calDaysInMonth}`;
    api
      .get(`users/${userId}/tasks/calender`, { start, end })
      .then((res) => setCalEvents(Array.isArray(res?.data ?? res) ? (res?.data ?? res) : []))
      .catch(() => setCalEvents([]));
  }, [userId, activeTab, calYear, calMonth, calDaysInMonth]);

  // Multi-day tasks count on every day they span, like the Pro calendar.
  const calEventsByDate = useMemo(() => {
    const map = {};
    calEvents.forEach((evt) => {
      const { start, end } = getEventDates(evt);
      getAllDatesBetween(start, end).forEach((d) => {
        if (!map[d]) map[d] = [];
        map[d].push(evt);
      });
    });
    return map;
  }, [calEvents]);

  // Month grid as whole weeks, padded with null outside the month.
  const calWeeks = useMemo(() => {
    const cells = Array(calFirstDay).fill(null);
    for (let day = 1; day <= calDaysInMonth; day++) {
      cells.push(`${calYear}-${String(calMonth + 1).padStart(2, "0")}-${String(day).padStart(2, "0")}`);
    }
    while (cells.length % 7) cells.push(null);
    const weeks = [];
    for (let i = 0; i < cells.length; i += 7) weeks.push(cells.slice(i, i + 7));
    return weeks;
  }, [calYear, calMonth, calFirstDay, calDaysInMonth]);
  const todayStr = toLocalDateStr(new Date());

  const [reportDates, setReportDates] = useState({ start: reportStart, end: reportEnd });

  const fetchReport = useCallback(() => {
    if (!userId || !proApi || reportLoading) return;
    const pickBoth = __("Pick a start and an end date to run the report.", 'wedevs-project-manager');
    if (!reportStart || !reportEnd) {
      setShowReportDateError(true);
      if (!reportStart && !reportEnd) {
        toast.error(__("Start Date and End Date are required.", 'wedevs-project-manager'), pickBoth);
      } else if (!reportStart) {
        toast.error(__("Start Date is required.", 'wedevs-project-manager'), pickBoth);
      } else {
        toast.error(__("End Date is required.", 'wedevs-project-manager'), pickBoth);
      }
      return;
    }
    if (reportStart > reportEnd) {
      setShowReportDateError(true);
      toast.error(__("Start Date cannot be greater than End Date.", 'wedevs-project-manager'), __("Move the start date before the end date.", 'wedevs-project-manager'));
      return;
    }
    setShowReportDateError(false);
    setReportLoading(true);
    const start = reportStart;
    const end = reportEnd;
    proApi
      .get("report-summary", {
        type: "user",
        users: userId,
        startDate: start,
        endDate: end,
        estimated_time: "task_estimation",
        report_query: "yes",
      })
      .then((res) => {
        setReportData(res?.data ?? res);
        setReportDates({ start, end });
      })
      .catch(() => setReportData(null))
      .finally(() => setReportLoading(false));
  }, [userId, proApi, reportStart, reportEnd, reportLoading, toast, __]);

  // Run once on opening Reports, and again when the viewed user changes; a ref
  // keyed by user stops a failed request from retrying in a loop.
  const autoRunFor = useRef(null);
  useEffect(() => {
    if (activeTab !== "reports" || !userId || !reportStart || !reportEnd) return;
    if (autoRunFor.current === userId) return;
    autoRunFor.current = userId;
    fetchReport();
  }, [activeTab, userId, reportStart, reportEnd, fetchReport]);

  // A row's quick action saved: apply the server's fields, and drop the row
  // when the viewed user is no longer assigned (it is no longer "their" task).
  const handleTaskPatched = useCallback((taskId, patch) => {
    setTasks((prev) => prev.flatMap((t) => {
      if (t.id !== taskId) return [t];
      const next = { ...t, ...patch };
      const list = Array.isArray(next.assignees) ? next.assignees : (next.assignees?.data ?? []);
      return userId && !list.some((a) => String(a.id) === String(userId)) ? [] : [next];
    }));
  }, [userId]);

  const handleOpenTask = useCallback(
    (task) => {
      dispatch(setProjectId(task.project_id));
      dispatch(openTaskSheet(task));
    },
    [dispatch],
  );

  const handleToggleTask = useCallback(
    async (task) => {
      const newStatus = isTaskComplete(task.status) ? 0 : 1;
      try {
        await api.post(
          `projects/${task.project_id}/tasks/${task.id}/change-status`,
          { status: newStatus },
        );
        toast.success(newStatus === 1 ? __("Task completed", 'wedevs-project-manager') : __("Task reopened", 'wedevs-project-manager'));
        fetchTasks(taskPage);
        const userRes = await api.get(`users/${userId}`, { with: "meta" });
        setUser(userRes.data);
      } catch {
        toast.error(__("Failed to update task", 'wedevs-project-manager'));
      }
    },
    [api, userId, toast, __, fetchTasks, taskPage],
  );

  const meta = user?.meta?.data || user?.meta || {};
  const counts = {
    current: meta.total_current_tasks ?? 0,
    outstanding: meta.total_outstanding_tasks ?? 0,
    complete: meta.total_complete_tasks ?? 0,
  };
  const overviewMeta = overviewUser?.meta?.data || overviewUser?.meta || meta;
  const overviewCounts = {
    current: overviewMeta.total_current_tasks ?? 0,
    outstanding: overviewMeta.total_outstanding_tasks ?? 0,
    complete: overviewMeta.total_complete_tasks ?? 0,
  };

  return (
    <div className="w-full p-4 sm:p-6 space-y-6">
      <div className="flex flex-wrap items-center gap-4">
        <UserAvatar
          user={{
            avatar_url: user?.avatar_url || PM_Vars.current_user?.data?.avatar_url,
            display_name: user?.display_name || PM_Vars.current_user?.data?.display_name || '?',
          }}
          size="lg"
          className="h-11 w-11"
        />
        <div className="flex-1 min-w-0">
          <h1 className="text-xl font-bold text-pm-text-primary">
            {__("My Tasks", 'wedevs-project-manager')}
          </h1>
          <p className="text-sm text-pm-text-muted">
            {user?.display_name || PM_Vars.current_user?.data?.display_name}
          </p>
        </div>

        {canManage && allUsers.length > 1 && (
          <Select
            value={String(userId || "")}
            onValueChange={(val) => {
              setUserId(Number(val));
              setOverviewUser(null);
              setReportData(null);
              setShowReportDateError(false);
            }}
          >
            <SelectTrigger className="h-11 w-[240px] max-w-full text-sm shrink-0">
              <SelectValue placeholder={__("Select User", 'wedevs-project-manager')} />
            </SelectTrigger>
            <SelectContent>
              {allUsers.map((u) => (
                <SelectItem key={u.id || u.ID} value={String(u.id || u.ID)}>
                  <span className="flex items-center gap-2"><UserAvatar user={u} size="sm" />{u.display_name}</span>
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        )}

        <Button
          size="sm"
          onClick={() => setNewTaskOpen(true)}
          className="gap-1.5 shrink-0 h-11 px-5"
        >
          <Plus className="h-5 w-5" />
          {__("New Task", 'wedevs-project-manager')}
        </Button>
      </div>

      {/* View tabs — on top (segmented) */}
      <div className="inline-flex max-w-full items-center rounded-lg border border-pm-border bg-muted/60 p-1 gap-0.5 overflow-x-auto scrollbar-none">
        {TABS.map((tab) => {
          const isActive = activeTab === tab.key;
          const Icon = tab.icon;
          const count = counts[tab.key];
          return (
            <button
              key={tab.key}
              type="button"
              data-testid={`pm-my-tasks-tab-${tab.key}`}
              onClick={() => {
                if (tab.pro && !isPro) { if (canSeeUpgrade) setProModalOpen(true); return; }
                setActiveTab(tab.key);
              }}
              className={`relative inline-flex shrink-0 whitespace-nowrap items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium ${
                isActive
                  ? "bg-background text-pm-accent shadow-xs"
                  : "text-pm-text-muted hover:text-pm-text-primary"
              }`}
            >
              <Icon className="h-4 w-4" />
              {tab.label}
              {tab.pro && !isPro && canSeeUpgrade && (
                <span className="inline-flex items-center gap-0.5 bg-pm-accent/10 text-pm-accent text-[11px] font-medium px-1.5 py-0.5 rounded">
                  <Crown className="h-3 w-3" />PRO
                </span>
              )}
              {count !== undefined && (
                <span
                  className={`inline-flex items-center justify-center rounded-md px-1.5 min-w-[18px] h-[18px] text-[14px] font-medium tabular-nums ${
                    isActive
                      ? "bg-pm-accent/10 text-pm-accent"
                      : "text-pm-text-muted/70"
                  }`}
                >
                  {count}
                </span>
              )}
            </button>
          );
        })}
      </div>

      {activeTab === "overview" ? (
        overviewLoading ? (
          <div className="space-y-3">
            {[1, 2, 3].map((i) => (
              <Skeleton key={i} className="h-32 rounded-xl" />
            ))}
          </div>
        ) : (
          <div className="space-y-6">
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
              {(() => {
                const totalTasks = overviewCounts.current + overviewCounts.outstanding + overviewCounts.complete;
                return [
                  { label: __("Current", 'wedevs-project-manager'),     count: overviewCounts.current,     icon: CheckSquare,    color: "text-emerald-500 bg-emerald-50" },
                  { label: __("Outstanding", 'wedevs-project-manager'), count: overviewCounts.outstanding, icon: AlertTriangle,  color: "text-red-500 bg-red-50" },
                  { label: __("Completed", 'wedevs-project-manager'),   count: overviewCounts.complete,    icon: CheckCircle,    color: "text-blue-500 bg-blue-50" },
                ].map((s) => (
                  <div key={s.label} className="rounded-xl border bg-card p-5 flex items-center gap-4">
                    <div className={`p-3 rounded-xl ${s.color.split(" ")[1]}`}>
                      <s.icon className={`h-6 w-6 ${s.color.split(" ")[0]}`} />
                    </div>
                    <div className="min-w-0">
                      {!user ? (
                        <Skeleton className="h-8 w-12 mb-1" />
                      ) : (
                        <p className="text-3xl font-bold text-pm-text-primary tabular-nums leading-none mb-1">{s.count}</p>
                      )}
                      <p className="text-[13px] text-pm-text-muted font-medium">{s.label}</p>
                    </div>
                    {totalTasks > 0 && (
                      <span className="ml-auto text-[12px] font-medium text-muted-foreground/70 tabular-nums self-start">
                        {Math.round((s.count / totalTasks) * 100)}%
                      </span>
                    )}
                  </div>
                ));
              })()}
            </div>

            <div className="rounded-xl border bg-card p-4">
              <div className="flex items-center justify-between mb-3">
                <span className="text-sm font-medium text-pm-text-primary flex items-center gap-2">
                  <Filter className="h-4 w-4" />
                  {__('Activity Filter', 'wedevs-project-manager')}
                </span>
                {(overviewStartDate || overviewEndDate || appliedFilterDates.start || appliedFilterDates.end) && (
                  <Button variant="outline" size="sm" className="h-11 text-sm gap-1" onClick={() => { setOverviewStartDate(''); setOverviewEndDate(''); setAppliedFilterDates({ start: '', end: '' }) }}>
                    <X className="h-3.5 w-3.5" />{__('Clear', 'wedevs-project-manager')}
                  </Button>
                )}
              </div>
              <div className="flex items-end gap-3 flex-wrap">
                <div className="space-y-1">
                  <label className="text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__('From', 'wedevs-project-manager')}</label>
                  <DatePicker
                    value={overviewStartDate}
                    onChange={(v) => setOverviewStartDate(v)}
                    className="h-11 text-sm w-auto sm:w-40"
                  />
                </div>
                <div className="space-y-1">
                  <label className="text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__('To', 'wedevs-project-manager')}</label>
                  <DatePicker
                    value={overviewEndDate}
                    onChange={(v) => setOverviewEndDate(v)}
                    className="h-11 text-sm w-auto sm:w-40"
                  />
                </div>
                <Button size="sm" className="h-11 text-sm gap-1" disabled={(overviewStartDate || '') === (appliedFilterDates.start || '') && (overviewEndDate || '') === (appliedFilterDates.end || '')} onClick={() => setAppliedFilterDates({ start: overviewStartDate, end: overviewEndDate })}>
                  <Filter className="h-4 w-4" />{__('Filter', 'wedevs-project-manager')}
                </Button>
              </div>
            </div>

            <div className="rounded-xl border bg-card p-6">
              <h3 className="text-sm font-medium text-pm-text-primary mb-4">
                {__("Status overview", 'wedevs-project-manager')}
              </h3>
              <div className="flex flex-wrap items-center gap-8">
                <div className="w-[200px] h-[200px]">
                  <ResponsiveContainer width="100%" height="100%">
                    <PieChart>
                      <Pie
                        data={[
                          { name: __("Current", 'wedevs-project-manager'), value: overviewCounts.current },
                          { name: __("Outstanding", 'wedevs-project-manager'), value: overviewCounts.outstanding },
                          { name: __("Completed", 'wedevs-project-manager'), value: overviewCounts.complete },
                        ]}
                        cx="50%"
                        cy="50%"
                        innerRadius={50}
                        outerRadius={80}
                        paddingAngle={3}
                        dataKey="value"
                      >
                        {["current", "outstanding", "complete"].map((key) => (
                          <Cell key={key} style={{ fill: STATUS_TONES[key].fill }} />
                        ))}
                      </Pie>
                      <Tooltip />
                    </PieChart>
                  </ResponsiveContainer>
                </div>
                <div className="space-y-3">
                  {[
                    { label: __("Current", 'wedevs-project-manager'),     count: overviewCounts.current,     dot: STATUS_TONES.current.dot },
                    { label: __("Outstanding", 'wedevs-project-manager'), count: overviewCounts.outstanding, dot: STATUS_TONES.outstanding.dot },
                    { label: __("Completed", 'wedevs-project-manager'),   count: overviewCounts.complete,    dot: STATUS_TONES.complete.dot },
                  ].map((item) => (
                    <div key={item.label} className="flex items-center gap-3 min-w-[240px]">
                      <span className={cn("h-2.5 w-2.5 rounded-full shrink-0", item.dot)} />
                      <span className="text-sm text-pm-text-primary w-28">
                        {item.label}
                      </span>
                      <span className="text-sm font-medium text-pm-text-primary tabular-nums">
                        {item.count} {__("Tasks", 'wedevs-project-manager')}
                      </span>
                      <span className="ml-auto text-sm font-medium text-pm-text-muted tabular-nums">
                        {(() => { const t = overviewCounts.current + overviewCounts.outstanding + overviewCounts.complete; return t ? Math.round((item.count / t) * 100) : 0 })()}%
                      </span>
                    </div>
                  ))}
                </div>
              </div>
            </div>

            {graph.length > 0 && (
              <div className="rounded-xl border bg-card p-6">
                <h3 className="text-sm font-medium text-pm-text-primary mb-4">
                  {__("Activity Trend", 'wedevs-project-manager')}
                </h3>
                <div className="h-[220px]">
                  <ResponsiveContainer width="100%" height="100%">
                    <LineChart
                      data={graph.map((d) => ({
                        date: formatPmDate(d.date_time, { month: "short", day: "numeric" }),
                        tasks: d.tasks || 0,
                        activities: d.activities || 0,
                      }))}
                    >
                      <CartesianGrid strokeDasharray="3 3" vertical={false} />
                      <XAxis
                        dataKey="date"
                        tickLine={false}
                        axisLine={false}
                        tick={{ fontSize: 10 }}
                        interval={Math.floor(graph.length / 5)}
                        padding={{ left: 20, right: 20 }}
                      />
                      <Tooltip />
                      <Line type="monotone" dataKey="tasks" style={{ stroke: STATUS_TONES.current.fill }} strokeWidth={2} dot={false} name={__("Tasks", 'wedevs-project-manager')} />
                      <Line type="monotone" dataKey="activities" style={{ stroke: STATUS_TONES.complete.fill }} strokeWidth={2} dot={false} name={__("Activities", 'wedevs-project-manager')} />
                    </LineChart>
                  </ResponsiveContainer>
                </div>
              </div>
            )}

            <div className="rounded-xl border bg-card">
              <div className="flex items-center justify-between px-4 py-3 border-b border-pm-border">
                <h3 className="text-sm font-medium text-pm-text-primary flex items-center gap-2">
                  <CalendarIcon className="h-5 w-5 text-pm-accent" />
                  {__("Calendar", 'wedevs-project-manager')}
                </h3>
                <div className="flex items-center gap-1">
                  <Button size="sm" variant="outline" className="h-7 px-2.5 text-[13px] mr-1" onClick={() => setCalDate(new Date())}>
                    {__("Today", 'wedevs-project-manager')}
                  </Button>
                  <Button size="icon" variant="ghost" className="h-7 w-7 text-pm-text-muted hover:bg-pm-hover hover:text-pm-text-primary" aria-label={__("Previous month", 'wedevs-project-manager')} onClick={() => setCalDate(new Date(calYear, calMonth - 1, 1))}>
                    <ChevronLeft className="h-4 w-4" />
                  </Button>
                  <span className="text-[13px] font-semibold text-pm-text-primary min-w-[120px] text-center tabular-nums">{calMonths[calMonth]} {calYear}</span>
                  <Button size="icon" variant="ghost" className="h-7 w-7 text-pm-text-muted hover:bg-pm-hover hover:text-pm-text-primary" aria-label={__("Next month", 'wedevs-project-manager')} onClick={() => setCalDate(new Date(calYear, calMonth + 1, 1))}>
                    <ChevronRight className="h-4 w-4" />
                  </Button>
                </div>
              </div>
              <div className="grid grid-cols-7 border-b border-pm-border bg-pm-surface-muted/60">
                {calDays.map((d) => (
                  <div key={d} className="text-center py-2 text-[11px] font-medium uppercase tracking-wide text-pm-text-muted">{d}</div>
                ))}
              </div>
              {calWeeks.map((weekDates) => (
                <CalendarWeekRow
                  key={weekDates.find(Boolean)}
                  dates={weekDates}
                  events={calEvents}
                  eventsByDate={calEventsByDate}
                  todayStr={todayStr}
                  maxLanes={3}
                  className="min-h-[120px]"
                  onEventClick={(evt) => {
                    if (evt.project_id) dispatch(setProjectId(evt.project_id));
                    dispatch(openTaskSheet(evt));
                  }}
                />
              ))}
              <div className="flex items-center gap-4 px-4 py-3 text-[13px] text-pm-text-muted border-t border-pm-border">
                <span className="flex items-center gap-1.5"><span className={cn("w-2 h-2 rounded-full", STATUS_TONES.current.dot)} />{__("Current", 'wedevs-project-manager')}</span>
                <span className="flex items-center gap-1.5"><span className={cn("w-2 h-2 rounded-full", STATUS_TONES.outstanding.dot)} />{__("Outstanding", 'wedevs-project-manager')}</span>
                <span className="flex items-center gap-1.5"><span className={cn("w-2 h-2 rounded-full", STATUS_TONES.complete.dot)} />{__("Completed", 'wedevs-project-manager')}</span>
              </div>
            </div>
          </div>
        )
      ) : activeTab === "reports" ? (
        reportLoading ? (
          <div className="space-y-3">
            {[1, 2, 3].map((i) => <Skeleton key={i} className="h-32 rounded-lg" />)}
          </div>
        ) : !reportData ? (
          <div className="space-y-4">
            <div className="rounded-xl border border-pm-accent/20 bg-card p-4 flex flex-wrap items-end gap-4">
              <div className="space-y-1">
                <label className={cn("text-[12px] font-medium uppercase tracking-wide", showReportDateError && !reportStart ? "text-red-500" : "text-muted-foreground/70")}>
                  {__("Start Date", 'wedevs-project-manager')}<span className="text-red-500 ml-0.5">*</span>
                </label>
                <DatePicker value={reportStart} onChange={(v) => { setReportStart(v); setShowReportDateError(false) }} className={cn("h-11 text-sm w-auto sm:w-36", showReportDateError && !reportStart && "border-red-500 ring-1 ring-red-500")} />
              </div>
              <div className="space-y-1">
                <label className={cn("text-[12px] font-medium uppercase tracking-wide", showReportDateError && !reportEnd ? "text-red-500" : "text-muted-foreground/70")}>
                  {__("End Date", 'wedevs-project-manager')}<span className="text-red-500 ml-0.5">*</span>
                </label>
                <DatePicker value={reportEnd} onChange={(v) => { setReportEnd(v); setShowReportDateError(false) }} className={cn("h-11 text-sm w-auto sm:w-36", showReportDateError && !reportEnd && "border-red-500 ring-1 ring-red-500")} />
              </div>
              <Button size="sm" className="h-11" onClick={fetchReport} busy={reportLoading}>{__("Run Report", 'wedevs-project-manager')}</Button>
            </div>
            <EmptyState
              className="py-12"
              icon={BarChart3}
              title={__("No report yet", 'wedevs-project-manager')}
              description={__("Select date range and click Run Report.", 'wedevs-project-manager')}
            />
          </div>
        ) : (
          <div className="space-y-4">
            <div className="rounded-xl border border-pm-accent/20 bg-card p-4 flex flex-wrap items-end gap-4">
              <div className="space-y-1">
                <label className={cn("text-[12px] font-medium uppercase tracking-wide", showReportDateError && !reportStart ? "text-red-500" : "text-muted-foreground/70")}>
                  {__("Start Date", 'wedevs-project-manager')}<span className="text-red-500 ml-0.5">*</span>
                </label>
                <DatePicker value={reportStart} onChange={(v) => { setReportStart(v); setShowReportDateError(false) }} className={cn("h-11 text-sm w-auto sm:w-36", showReportDateError && !reportStart && "border-red-500 ring-1 ring-red-500")} />
              </div>
              <div className="space-y-1">
                <label className={cn("text-[12px] font-medium uppercase tracking-wide", showReportDateError && !reportEnd ? "text-red-500" : "text-muted-foreground/70")}>
                  {__("End Date", 'wedevs-project-manager')}<span className="text-red-500 ml-0.5">*</span>
                </label>
                <DatePicker value={reportEnd} onChange={(v) => { setReportEnd(v); setShowReportDateError(false) }} className={cn("h-11 text-sm w-auto sm:w-36", showReportDateError && !reportEnd && "border-red-500 ring-1 ring-red-500")} />
              </div>
              <Button size="sm" className="h-11" onClick={fetchReport} busy={reportLoading} disabled={reportStart === reportDates.start && reportEnd === reportDates.end}>{__("Run Report", 'wedevs-project-manager')}</Button>
            </div>

            <div className="flex items-center gap-3">
              <span className="text-sm font-medium">{__("User Name", 'wedevs-project-manager')}</span>
              <span className="text-sm bg-muted px-2.5 py-1 rounded">{user?.display_name || "—"}</span>
            </div>

            {(() => {
              const projects = reportData?.projects?.data || {};
              const allProj = Object.values(projects).flatMap((up) => (up?.data ? (Array.isArray(up.data) ? up.data : Object.values(up.data)) : []));
              const totalEst = allProj.reduce((t, p) => { const tf = p.estimated_hours_tf || "0:00"; const pts = tf.split(":"); return t + (parseInt(pts[0]) || 0) * 3600 + (parseInt(pts[1]) || 0) * 60; }, 0);
              const totalWork = allProj.reduce((t, p) => { const tf = p.working_hours_tf || "0:00"; const pts = tf.split(":"); return t + (parseInt(pts[0]) || 0) * 3600 + (parseInt(pts[1]) || 0) * 60; }, 0);
              const completedTasks = allProj.reduce((t, p) => t + (p.completed_tasks || 0), 0);
              // Per-task and per-day averages count assigned tasks only, matching the card labels.
              const totalTasks = allProj.reduce((t, p) => t + (p.assigned_tasks || 0), 0);
              const fmtTime = (s) => { const h = Math.floor(s / 3600); const m = Math.floor((s % 3600) / 60); return `${String(h).padStart(2, "0")}:${String(m).padStart(2, "0")}`; };
              const days = (() => { const s = new Date(reportDates.start); const e = new Date(reportDates.end); return Math.max(1, Math.ceil((e - s) / (1000 * 60 * 60 * 24)) + 1); })();
              const avgPerTask = totalTasks > 0 ? fmtTime(totalEst / totalTasks) : "00:00";
              const avgPerDay = fmtTime(totalWork / days);
              const avgTaskPerDay = totalTasks > 0 ? (totalTasks / days).toFixed(1) : "0";
              return (
                <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3">
                  {[
                    { Icon: Clock, tone: 'bg-teal-500/10 text-teal-600', label: __("Total Estimation Hours", 'wedevs-project-manager'), value: fmtTime(totalEst), tip: __("Sum of the estimates on tasks assigned in these dates.", 'wedevs-project-manager') },
                    { Icon: CheckCircle2, tone: 'bg-blue-500/10 text-blue-600', label: __("Completed Task Count", 'wedevs-project-manager'), value: completedTasks, tip: __("How many of those tasks were marked done in these dates.", 'wedevs-project-manager') },
                    { Icon: Timer, tone: 'bg-amber-500/10 text-amber-600', label: __("Avg. Hour Per Assigned Task", 'wedevs-project-manager'), value: avgPerTask, tip: __("Total estimate ÷ number of tasks assigned.", 'wedevs-project-manager') },
                    { Icon: Activity, tone: 'bg-cyan-500/10 text-cyan-600', label: __("Avg. Work Hour Per-day", 'wedevs-project-manager'), value: avgPerDay, tip: __("Time tracked in these dates ÷ number of days.", 'wedevs-project-manager') },
                    { Icon: TrendingUp, tone: 'bg-violet-500/10 text-violet-600', label: __("Avg. Task Per-day", 'wedevs-project-manager'), value: avgTaskPerDay, tip: __("Tasks assigned ÷ number of days.", 'wedevs-project-manager') },
                  ].map(({ Icon, tone, label, value, tip }) => (
                    <div key={label} className="rounded-xl border border-pm-border bg-card p-4">
                      <div className="flex items-center gap-2 mb-2">
                        <span className={cn("flex h-7 w-7 items-center justify-center rounded-lg shrink-0", tone)}>
                          <Icon className="h-4 w-4" />
                        </span>
                        <span className="text-[11px] font-medium uppercase tracking-wide text-muted-foreground/70 leading-tight">{label}</span>
                        <InfoTip text={tip} />
                      </div>
                      <div className="text-2xl font-bold text-pm-text-primary">{value}</div>
                    </div>
                  ))}
                </div>
              );
            })()}

            {(() => {
              const projects = reportData?.projects?.data || {};
              const allProj = Object.values(projects).flatMap((up) => (up?.data ? (Array.isArray(up.data) ? up.data : Object.values(up.data)) : []));
              const taskTypes = reportData?.task_types_detailed?.data || [];
              const subtaskTypes = reportData?.subtask_types_detailed?.data || [];

              const projChart = allProj.map((p) => ({
                name: (p.project?.title || "?").substring(0, 12),
                estHours: parseFloat(p.estimated_hours || 0),
                completed: p.completed_tasks || 0,
              }));
              const ttChart = (Array.isArray(taskTypes) ? taskTypes : []).map((t) => ({
                name: (t.type || "?").substring(0, 12),
                estHours: parseFloat(t.est_hours_decimal || 0),
                completed: t.completed || 0,
              }));
              const stChart = (Array.isArray(subtaskTypes) ? subtaskTypes : []).map((t) => ({
                name: (t.type || "?").substring(0, 12),
                estHours: parseFloat(t.est_hours_decimal || 0),
                completed: t.completed || 0,
              }));

              const renderChart = (data, title) => (
                <div className="rounded-xl border bg-card p-4 flex-1 min-w-[250px]">
                  <h4 className="text-sm font-medium text-pm-text-primary mb-2">{title}</h4>
                  {data.length > 0 ? (
                    <div className="h-[200px]">
                      <ResponsiveContainer width="100%" height="100%">
                        <BarChart data={data} margin={{ top: 5, right: 10, bottom: 5, left: 0 }}>
                          <CartesianGrid strokeDasharray="3 3" vertical={false} />
                          <XAxis dataKey="name" tick={{ fontSize: 9 }} tickLine={false} axisLine={false} />
                          <YAxis tick={{ fontSize: 9 }} tickLine={false} axisLine={false} allowDecimals={false} width={36} tickFormatter={compactNumber} />
                          <Tooltip />
                          <Legend wrapperStyle={{ fontSize: 10 }} />
                          <Bar dataKey="estHours" name={__("Est. Hours", 'wedevs-project-manager')} fill="#f77726" radius={[3, 3, 0, 0]} maxBarSize={20} />
                          <Bar dataKey="completed" name={__("Completed", 'wedevs-project-manager')} fill="#4bc0c0" radius={[3, 3, 0, 0]} maxBarSize={20} />
                        </BarChart>
                      </ResponsiveContainer>
                    </div>
                  ) : (
                    <EmptyState
                      compact
                      className="h-[200px] py-0"
                      icon={BarChart3}
                      title={__("No data", 'wedevs-project-manager')}
                      description={__("Nothing was logged for these dates.", 'wedevs-project-manager')}
                    />
                  )}
                </div>
              );

              return (
                <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                  {renderChart(projChart, __("All Projects", 'wedevs-project-manager'))}
                  {renderChart(ttChart, __("Task Types", 'wedevs-project-manager'))}
                  {renderChart(stChart, __("Subtask Types", 'wedevs-project-manager'))}
                </div>
              );
            })()}

            {(() => {
              const projects = reportData?.projects?.data || {};
              const allProj = Object.values(projects).flatMap((up) => (up?.data ? (Array.isArray(up.data) ? up.data : Object.values(up.data)) : []));
              const subtasksAll = Object.values(reportData?.sub_tasks_details?.data || {}).flatMap((ut) => (ut?.data ? (Array.isArray(ut.data) ? ut.data : Object.values(ut.data)) : []));
              const taskTypes = reportData?.task_types_detailed?.data || [];

              return (
                <>
                  {allProj.length > 0 && (
                    <div className="rounded-lg border border-pm-border/60 bg-card overflow-x-auto">
                      <h4 className="text-sm font-medium text-pm-text-primary px-4 py-3 border-b">{__("Projects", 'wedevs-project-manager')}</h4>
                      <table className="w-full text-sm">
                        <thead><tr className="h-10 border-b bg-muted/20">
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Project", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Assigned", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Completed", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Working H", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Est. H", 'wedevs-project-manager')}</th>
                        </tr></thead>
                        <tbody>
                          {allProj.map((p, i) => (
                            <tr key={i} className="border-b border-pm-border/40 last:border-b-0 hover:bg-muted/40">
                              <td className="px-4 py-2 font-medium max-w-[200px] truncate" title={p.project?.title || ""}>{p.project?.title || "—"}</td>
                              <td className="px-4 py-2 text-pm-text-muted">{p.assigned_tasks || 0}</td>
                              <td className="px-4 py-2 text-pm-text-muted">{p.completed_tasks || 0}</td>
                              <td className="px-4 py-2 text-pm-text-muted">{p.working_hours_tf || "0:00"}</td>
                              <td className="px-4 py-2 text-pm-text-muted">{p.estimated_hours_tf || "0:00"}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}

                  {Array.isArray(taskTypes) && taskTypes.length > 0 && (
                    <div className="rounded-lg border border-pm-border/60 bg-card overflow-x-auto">
                      <h4 className="text-sm font-medium text-pm-text-primary px-4 py-3 border-b">{__("Task type", 'wedevs-project-manager')}</h4>
                      <table className="w-full text-sm">
                        <thead><tr className="h-10 border-b bg-muted/20">
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Task type", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Task", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Est. Hour", 'wedevs-project-manager')}</th>
                        </tr></thead>
                        <tbody>
                          {taskTypes.map((t, i) => (
                            <tr key={i} className="border-b border-pm-border/40 last:border-b-0 hover:bg-muted/40">
                              <td className="px-4 py-2 font-medium">{t.type || "—"}</td>
                              <td className="px-4 py-2 text-pm-text-muted">{t.assigned || 0}</td>
                              <td className="px-4 py-2 text-pm-text-muted">{t.est_hours || "0:00"}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}

                  {subtasksAll.length > 0 && (
                    <div className="rounded-lg border border-pm-border/60 bg-card overflow-x-auto">
                      <h4 className="text-sm font-medium text-pm-text-primary px-4 py-3 border-b">{__("Subtasks", 'wedevs-project-manager')}</h4>
                      <table className="w-full text-sm">
                        <thead><tr className="h-10 border-b bg-muted/20">
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Completed At", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Task Title", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Subtask Title", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Project", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Type", 'wedevs-project-manager')}</th>
                          <th className="text-left px-4 py-2 text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">{__("Hour", 'wedevs-project-manager')}</th>
                        </tr></thead>
                        <tbody>
                          {subtasksAll.map((st, i) => (
                            <tr key={i} className="border-b border-pm-border/40 last:border-b-0 hover:bg-muted/40">
                              <td className="px-4 py-2 text-pm-text-muted">{st.completed_at_display || "N/A"}</td>
                              <td className="px-4 py-2 max-w-[180px] truncate" title={st.parent_task_title || ""}>{st.parent_task_title || "—"}</td>
                              <td className="px-4 py-2 font-medium max-w-[180px] truncate" title={st.title}>{st.title}</td>
                              <td className="px-4 py-2 text-pm-text-muted">{st.project_title || "—"}</td>
                              <td className="px-4 py-2 text-pm-text-muted">{st.type?.title || "—"}</td>
                              <td className="px-4 py-2 text-pm-text-muted">{st.estimation_tf || "0:00"}</td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  )}
                </>
              );
            })()}
          </div>
        )
      ) : activeTab !== "activities" ? (
        <div className="space-y-4">
          <div className="rounded-lg border bg-card px-3 py-2.5 flex items-center gap-2 flex-wrap">
            <div className="flex items-center gap-1.5 flex-1 min-w-[160px] max-w-[240px] h-11 rounded-md border border-input bg-background px-2.5 focus-within:ring-1 focus-within:ring-pm-accent/40 focus-within:border-pm-accent">
              <Search className="h-4 w-4 text-pm-text-muted shrink-0" />
              <input
                data-testid="pm-my-tasks-search"
                value={searchTitle}
                onChange={(e) => setSearchTitle(e.target.value)}
                placeholder={__("Search by Task Title", 'wedevs-project-manager')}
                className="flex-1 min-w-0 h-full bg-transparent text-sm text-pm-text-primary placeholder:text-muted-foreground focus:outline-hidden !border-0 !p-0 !shadow-none"
                onKeyDown={(e) => {
                  if (e.key === "Enter") fetchTasks(1);
                }}
              />
            </div>

            <Select
              value={filterProjectId || "all"}
              onValueChange={(val) => setFilterProjectId(val === "all" ? "" : val)}
            >
              <SelectTrigger className="h-11 text-sm w-[200px] max-w-full">
                <SelectValue placeholder={__("All Projects", 'wedevs-project-manager')} />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{__("All Projects", 'wedevs-project-manager')}</SelectItem>
                {filterProjects.map((p) => (
                  <SelectItem key={p.id} value={String(p.id)}>
                    {p.title}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>

            {(activeTab === "outstanding" || activeTab === "complete") && (
              <>
                <DatePicker
                  value={taskStartDate}
                  onChange={(v) => { setTaskStartDate(v); setTaskDateError(""); }}
                  className="h-11 text-sm w-auto sm:w-[150px]"
                  aria-label={__("Start Date", 'wedevs-project-manager')}
                />
                <span className="text-pm-text-muted text-sm">{__("to", 'wedevs-project-manager')}</span>
                <DatePicker
                  value={taskEndDate}
                  onChange={(v) => { setTaskEndDate(v); setTaskDateError(""); }}
                  className="h-11 text-sm w-auto sm:w-[150px]"
                  aria-label={__("End Date", 'wedevs-project-manager')}
                />
              </>
            )}

            <Button
              variant="outline"
              size="sm"
              busy={loading}
              disabled={taskFiltersUnchanged}
              onClick={() => {
                if (loading) return;
                if (taskStartDate && taskEndDate && taskStartDate > taskEndDate) {
                  setTaskDateError(__("Start Date cannot be greater than End Date.", 'wedevs-project-manager'));
                  toast.error(__("Start Date cannot be greater than End Date.", 'wedevs-project-manager'));
                  return;
                }
                setTaskDateError("");
                fetchTasks(1);
              }}
              className="gap-1.5 h-11 px-5 text-sm shrink-0"
            >
              <Filter className="h-4 w-4" />
              {__("Filter", 'wedevs-project-manager')}
            </Button>

            {(searchTitle || filterProjectId || taskStartDate || taskEndDate) && (
              <Button
                variant="outline"
                size="sm"
                onClick={() => {
                  setSearchTitle("");
                  setFilterProjectId("");
                  setTaskStartDate("");
                  setTaskEndDate("");
                  setTaskDateError("");
                }}
                className="h-11 text-sm gap-1"
              >
                <X className="h-3.5 w-3.5" />
                {__("Clear", 'wedevs-project-manager')}
              </Button>
            )}

            <div className="ml-auto flex items-center gap-1 text-sm text-pm-text-muted">
              <span>{__("Sort:", 'wedevs-project-manager')}</span>
              <Select value={sortBy} onValueChange={(val) => setSortBy(val)}>
                <SelectTrigger className="h-11 text-sm w-auto sm:w-[140px]">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="id:desc">{__("Newest", 'wedevs-project-manager')}</SelectItem>
                  <SelectItem value="id:asc">{__("Oldest", 'wedevs-project-manager')}</SelectItem>
                  <SelectItem value="title:asc">{__("Title A-Z", 'wedevs-project-manager')}</SelectItem>
                  <SelectItem value="title:desc">{__("Title Z-A", 'wedevs-project-manager')}</SelectItem>
                  <SelectItem value="due_date:asc">{__("Due Date ↑", 'wedevs-project-manager')}</SelectItem>
                  <SelectItem value="due_date:desc">{__("Due Date ↓", 'wedevs-project-manager')}</SelectItem>
                </SelectContent>
              </Select>
            </div>
          </div>

          {taskDateError && (
            <p className="text-xs text-red-500">{taskDateError}</p>
          )}

          {loading ? (
            <div className="rounded-lg border border-pm-border/60 bg-card overflow-hidden">
              <div className="hidden md:grid grid-cols-12 gap-2 px-4 py-2 bg-muted/20 border-b">
                <Skeleton className="col-span-5 h-3 w-12" />
                <Skeleton className="col-span-2 h-3 w-16" />
                <Skeleton className="col-span-2 h-3 w-14" />
                <Skeleton className="col-span-2 h-3 w-14" />
                <div className="col-span-1" />
              </div>
              {[1, 2, 3, 4, 5].map((i) => (
                <div key={i} className="grid grid-cols-12 gap-2 px-4 py-3 border-b last:border-b-0 items-center">
                  <div className="col-span-5 flex items-center gap-2">
                    <Skeleton className="h-5 w-5 rounded-full shrink-0" />
                    <Skeleton className="h-4 w-full max-w-[200px]" />
                  </div>
                  <Skeleton className="col-span-2 h-3 w-20" />
                  <Skeleton className="col-span-2 h-3 w-24" />
                  <Skeleton className="col-span-2 h-3 w-16" />
                  <div className="col-span-1" />
                </div>
              ))}
            </div>
          ) : loadFailed ? (
            <LoadFailed
              title={__('Tasks could not be loaded.', 'wedevs-project-manager')}
              onRetry={() => fetchTasks(taskPage)}
            />
          ) : tasks.length === 0 ? (
            <EmptyState
              bordered
              icon={ListChecks}
              title={(searchTitle || filterProjectId || taskStartDate || taskEndDate)
                ? __("No tasks match your filters.", 'wedevs-project-manager')
                : activeTab === "current"
                ? __("No current tasks", 'wedevs-project-manager')
                : activeTab === "outstanding"
                ? __("No overdue tasks, great job!", 'wedevs-project-manager')
                : __("No completed tasks yet", 'wedevs-project-manager')}
              description={(searchTitle || filterProjectId || taskStartDate || taskEndDate)
                ? __("Try a different search, project or date range.", 'wedevs-project-manager')
                : __("Tasks assigned to you will show up here.", 'wedevs-project-manager')}
            />
          ) : (
            <div className="rounded-lg border border-pm-border/60 bg-card overflow-hidden">
              <div className="overflow-x-auto">
                <div className="min-w-[1040px]">
                  <div className={cn("grid gap-2 px-4 py-2 bg-muted/20 border-b text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70", MYTASK_GRID)}>
                    <div className="flex items-center gap-1.5"><ListChecks className="h-3.5 w-3.5" />{__("Task", 'wedevs-project-manager')}</div>
                    <div className="flex items-center gap-1.5"><Activity className="h-3.5 w-3.5" />{__("Status", 'wedevs-project-manager')}</div>
                    <div className="flex items-center gap-1.5"><AlertTriangle className="h-3.5 w-3.5" />{__("Priority", 'wedevs-project-manager')}</div>
                    <div className="flex items-center gap-1.5"><Tag className="h-3.5 w-3.5" />{__("Type", 'wedevs-project-manager')}</div>
                    <div className="flex items-center gap-1.5"><Tag className="h-3.5 w-3.5" />{__("Labels", 'wedevs-project-manager')}</div>
                    <div className="flex items-center gap-1.5"><FolderKanban className="h-3.5 w-3.5" />{__("Project", 'wedevs-project-manager')}</div>
                    <div className="flex items-center gap-1.5"><Users className="h-3.5 w-3.5" />{__("Assignee", 'wedevs-project-manager')}</div>
                    <div className="flex items-center gap-1.5">
                      <CalendarIcon className="h-3.5 w-3.5" />
                      {activeTab === "complete" ? __("Completed", 'wedevs-project-manager') : __("Due Date", 'wedevs-project-manager')}
                    </div>
                    <div aria-hidden="true" />
                  </div>
                  {tasks.map((task) => (
                    <MyTaskRow
                      key={task.id}
                      task={task}
                      projectTitle={task.project?.data?.title || ""}
                      onToggle={handleToggleTask}
                      onOpen={() => handleOpenTask(task)}
                      onPatched={handleTaskPatched}
                      viewUser={userId ? { id: userId } : null}
                    />
                  ))}
                </div>
              </div>
            </div>
          )}

          <PaginationNav
            page={taskPage}
            totalPages={taskTotalPages}
            onPageChange={fetchTasks}
            className="mt-4"
          />
        </div>
      ) : (
        <div className="space-y-0">
          {actLoading && activities.length === 0 ? (
            <div className="space-y-3">
              {[1, 2, 3, 4, 5].map((i) => (
                <Skeleton key={i} className="h-10 rounded-lg" />
              ))}
            </div>
          ) : activities.length === 0 ? (
            <EmptyState
              bordered
              icon={Activity}
              title={__("No activities found", 'wedevs-project-manager')}
              description={__("Changes you make to tasks and comments will show up here.", 'wedevs-project-manager')}
            />
          ) : (
            <>
              {activities.map((act, i) => {
                const Icon = ACTIVITY_ICON_MAP[act.action] || Activity;
                const actor = act.actor?.data || {};
                const timeStr = act.committed_at?.time?.slice(0, 5) || '';
                const a = act.action || '';
                const t = act.action_type || 'update';
                const tone = (a.startsWith('delete') || t === 'delete') ? 'bg-red-50 text-red-600'
                  : (a.includes('comment') || a.includes('reply')) ? 'bg-violet-50 text-violet-600'
                  : (a.startsWith('create') || a === 'complete_task' || t === 'create') ? 'bg-emerald-50 text-emerald-600'
                  : 'bg-blue-50 text-blue-600';

                const actUrl = resolveActivityUrl(act);

                const handleResourceClick = () => {
                  if (!actUrl) return;
                  if (actUrl.openTaskSheet) {
                    dispatch(openTaskSheet({ id: actUrl.taskId, project_id: actUrl.projectId, task_list_id: actUrl.listId }));
                  } else {
                    navigate(actUrl.path);
                  }
                };

                return (
                  <div
                    key={act.id || i}
                    className="flex items-start gap-3 py-2.5 px-4 hover:bg-pm-hover/50 rounded-lg"
                  >
                    <div className={cn('h-7 w-7 rounded-md flex items-center justify-center shrink-0 -mt-1', tone)}>
                      <Icon className="h-3.5 w-3.5" />
                    </div>
                    <div className="flex-1 min-w-0 flex items-start gap-2">
                      <p className="flex-1 min-w-0 text-sm leading-snug">
                        {/* Avatar beside the name, matching the project Activities
                            and Progress feeds. */}
                        <span className="inline-block align-middle mr-1.5 -mt-0.5">
                          <UserAvatar user={actor} size="xs" className="h-5 w-5" fallbackClassName="text-[9px]" />
                        </span>
                        <button
                          type="button"
                          onClick={() => navigate('/my-tasks')}
                          className="font-medium text-pm-text-primary hover:text-pm-accent cursor-pointer align-baseline"
                        >
                          {actor.display_name || 'Unknown'}
                        </button>{' '}
                        {actUrl ? (
                          <button
                            type="button"
                            onClick={handleResourceClick}
                            className="text-pm-text-muted hover:text-pm-accent cursor-pointer text-left align-baseline"
                          >
                            {parseActivityMessage(act)}
                          </button>
                        ) : (
                          <span className="text-pm-text-muted">{parseActivityMessage(act)}</span>
                        )}
                      </p>
                      {timeStr && (
                        <span className="shrink-0 whitespace-nowrap text-[13px] text-muted-foreground/70 pt-0.5">{timeStr}</span>
                      )}
                    </div>
                  </div>
                );
              })}
              {actHasMore && (
                <div className="text-center pt-4">
                  <Button className="h-11 px-5"
                    variant="outline"
                    size="sm"
                    onClick={loadMoreActivities}
                    busy={actLoading}
                  >
                    {__("Load more", 'wedevs-project-manager')}
                  </Button>
                </div>
              )}
            </>
          )}
        </div>
      )}

      <TaskDetailSheet />

      <NewTaskSheet
        open={newTaskOpen}
        onOpenChange={setNewTaskOpen}
        userId={userId}
        onCreated={() => {
          fetchTasks(taskPage);
          if (userId) {
            api
              .get(`users/${userId}`, { with: "meta" })
              .then((res) => setUser(res.data))
              .catch(() => {});
          }
        }}
      />
    </div>
  );
}
