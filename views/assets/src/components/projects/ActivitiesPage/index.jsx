import { __, sprintf } from '@wordpress/i18n';
import React, { useEffect, useRef, useMemo, useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import { useLicenseGuard } from '@components/common/LicenseGuard';
import { useAppSelector } from '@store/index';
import { useApi } from '@hooks/useApi';
import { usePermissions } from '@hooks/usePermissions';
import { useProModal } from '@components/common/ProUpgradeModal';
import ProBadge from '@components/common/ProBadge';
import { Button } from '@components/ui/button';
import { Skeleton } from '@components/ui/skeleton';
import { LoadFailed } from '@components/common/LoadFailed';
import { EmptyState } from '@components/common/EmptyState';
import { Badge } from '@components/ui/badge';
import { Separator } from '@components/ui/separator';
import { Avatar, AvatarFallback } from '@components/ui/avatar';
import { Activity, CheckSquare, MessageSquare, FileText, Edit3, ArrowUpDown, ChevronDown, Loader2, BarChart2, Clock, PlusCircle, RefreshCw, Crown } from 'lucide-react';
import { extractDateStr, toLocalDateStr, siteTodayStr } from '@lib/pm-utils';
import { cn } from '@lib/utils';
import { ACTION_SOFT_MAP, ACTION_LABELS } from './constants';
import { groupByDate } from './utils';
import ActivityItem from './parts/ActivityItem';
import TaskDetailSheet from '@components/tasks/TaskDetailSheet';

export default function ActivitiesPage() {
  const { projectId } = useParams();
  const navigate = useNavigate();
  const api = useApi();
  const { isPro, isProLicensed } = usePermissions();
  const { setOpen } = useProModal();

  const licenseGuard = useLicenseGuard();
  if (licenseGuard) return licenseGuard;

  const [activities, setActivities] = useState([]);
  const [loading, setLoading] = useState(true);
  const [loadFailed, setLoadFailed] = useState(false);
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(false);
  const [loadingMore, setLoadingMore] = useState(false);
  const [total, setTotal] = useState(0);

  const loadActivities = () => {
    if (!isPro) return;
    setLoading(true);
    setLoadFailed(false);
    api.get(`projects/${projectId}/activities`, { per_page: 20, page: 1 })
      .then((res) => {
        setActivities(res.data ?? []);
        const p = res.meta?.pagination;
        setHasMore(p ? p.current_page < p.total_pages : false);
        setTotal(p?.total || 0);
        setPage(1);
      })
      .catch(() => setLoadFailed(true))
      .finally(() => setLoading(false));
  };

  useEffect(() => { loadActivities(); }, [projectId, isPro]); // eslint-disable-line react-hooks/exhaustive-deps

  const taskSheetOpen = useAppSelector(s => s.tasks?.taskSheetOpen);
  const taskModified = useAppSelector(s => s.tasks?.taskModifiedInSheet);
  const prevSheetOpen = useRef(false);
  useEffect(() => {
    if (prevSheetOpen.current && !taskSheetOpen && taskModified) {
      loadActivities();
    }
    prevSheetOpen.current = taskSheetOpen;
  }, [taskSheetOpen, taskModified]); // eslint-disable-line react-hooks/exhaustive-deps

  const loadMore = async () => {
    setLoadingMore(true);
    const nextPage = page + 1;
    try {
      const res = await api.get(`projects/${projectId}/activities`, { per_page: 20, page: nextPage });
      setActivities((prev) => [...prev, ...(res.data ?? [])]);
      const p = res.meta?.pagination;
      setHasMore(p ? p.current_page < p.total_pages : false);
      setTotal(p?.total || 0);
      setPage(nextPage);
    } catch {}
    setLoadingMore(false);
  };

  const grouped = useMemo(() => groupByDate(activities, __), [activities, __]);

  // Total comes from pagination and is project-wide. The other three can only
  // count the activities fetched so far, so they climb as you Load More. Saying
  // which scope each number belongs to stops them reading as wrong.
  const loadedHint = sprintf(
    /* translators: %s is the number of activities loaded so far. */
    __('of %s loaded', 'wedevs-project-manager'),
    activities.length
  );

  const stats = useMemo(() => {
    const todayStr = siteTodayStr();
    const todayItems = activities.filter(a => extractDateStr(a.committed_at) === todayStr);
    return {
      total: total || activities.length,
      today: todayItems.length,
      creates: activities.filter(a => a.action_type === 'create').length,
      updates: activities.filter(a => a.action_type === 'update').length,
    };
  }, [activities, total]);

  return (
    <div className="w-full p-4 sm:p-6 space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 data-testid="pm-activities-heading" className="text-xl font-bold text-pm-text">{__('Activities', 'wedevs-project-manager')}</h1>
          <p className="text-sm text-pm-text-muted">{__('All changes and updates in this project', 'wedevs-project-manager')}</p>
        </div>
        {!isPro && <ProBadge label={__('Pro Required', 'wedevs-project-manager')} />}
      </div>

      {!isPro ? (
        <div data-testid="pm-activities-upsell" className="group relative rounded-xl border bg-card overflow-hidden">
          <div className="p-6 space-y-5">
            <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
              {[
                { label: __('Total', 'wedevs-project-manager'),   value: '—', icon: BarChart2,  color: 'text-pm-accent bg-indigo-50' },
                { label: __('Today', 'wedevs-project-manager'),   value: '—', icon: Clock,      color: 'text-emerald-500 bg-emerald-50' },
                { label: __('Created', 'wedevs-project-manager'), value: '—', icon: PlusCircle, color: 'text-blue-500 bg-blue-50' },
                { label: __('Updated', 'wedevs-project-manager'), value: '—', icon: RefreshCw,  color: 'text-amber-500 bg-amber-50' },
              ].map(stat => (
                <div key={stat.label} className="rounded-lg border bg-muted/20 p-4 flex items-center gap-3">
                  <div className={`p-2 rounded-lg ${stat.color.split(' ')[1]}`}>
                    <stat.icon className={`h-5 w-5 ${stat.color.split(' ')[0]}`} />
                  </div>
                  <div>
                    <p className={`text-2xl font-bold tabular-nums ${stat.color.split(' ')[0]}`}>{stat.value}</p>
                    <p className="text-[15px] text-pm-text-muted font-medium">{stat.label}</p>
                  </div>
                </div>
              ))}
            </div>

            <div className="rounded-xl border bg-card">
              <div className="p-4 space-y-4">
                {['Today', 'Yesterday'].map(date => (
                  <div key={date}>
                    <div className="flex items-center gap-3 mb-3 px-1">
                      <h3 className="text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70 whitespace-nowrap">
                        {date}
                      </h3>
                      <Separator className="flex-1" />
                      <span className="text-[13px] text-pm-text-muted/50">3 activities</span>
                    </div>
                    <div className="space-y-0.5">
                      {[
                        { icon: CheckSquare, type: 'create', actor: 'Alex Johnson', message: 'created a task "Design system components"' },
                        { icon: Edit3, type: 'update', actor: 'Emma Davis', message: 'updated task description on "API endpoint setup"' },
                        { icon: ArrowUpDown, type: 'update', actor: 'Michael Chen', message: 'changed status to "In Progress" on "Database migration"' },
                        { icon: CheckSquare, type: 'create', actor: 'Sarah Wilson', message: 'created a task "Code review and testing"' },
                        { icon: MessageSquare, type: 'update', actor: 'James Brown', message: 'commented on "Frontend optimization"' },
                        { icon: FileText, type: 'update', actor: 'Lisa Anderson', message: 'uploaded new document "Requirements.pdf"' },
                      ].map((item, i) => {
                        const Icon = item.icon;
                        const badgeColor = ACTION_SOFT_MAP[item.type] || 'bg-muted text-pm-text-muted';
                        const badgeLabel = ACTION_LABELS[item.type] || item.type;
                        return (
                          <div key={i} className="flex items-start gap-3 py-3 px-4 hover:bg-pm-hover/50 rounded-lg transition-colors opacity-70">
                            <Avatar className="h-8 w-8 shrink-0 mt-0.5">
                              <AvatarFallback className="text-[13px] font-medium bg-pm-accent-light text-pm-accent">
                                {item.actor.split(' ').map(n => n[0]).join('')}
                              </AvatarFallback>
                            </Avatar>
                            <div className="flex-1 min-w-0">
                              <div className="flex items-center gap-2 mb-0.5">
                                <span className="text-sm font-medium text-pm-text">{item.actor}</span>
                                <Badge variant="outline" className={cn('text-[11px] px-1.5 py-0 h-4 font-medium rounded-md border-0', badgeColor)}>
                                  {badgeLabel}
                                </Badge>
                              </div>
                              <p className="text-sm text-pm-text-muted leading-snug">{item.message}</p>
                            </div>
                            <div className="shrink-0 mt-1">
                              <Icon className="h-5 w-5 text-pm-text-muted/40" />
                            </div>
                          </div>
                        );
                      })}
                    </div>
                  </div>
                ))}
              </div>
            </div>
          </div>

          <div
            className="absolute inset-0 bg-black/50 backdrop-blur-[2px] flex flex-col items-center justify-center cursor-pointer rounded-lg opacity-0 group-hover:opacity-100 transition-opacity"
            onClick={() => setOpen(true)}
          >
            <div className="bg-pm-surface rounded-2xl px-8 py-6 shadow-xl text-center">
              <div className="inline-flex items-center justify-center h-14 w-14 rounded-2xl bg-pm-accent/10 mb-4">
                <Activity className="h-7 w-7 text-pm-accent" />
              </div>
              <h3 data-testid="pm-activities-upsell-heading" className="text-lg font-bold text-pm-text-primary mb-1">
                {__('Project Activities', 'wedevs-project-manager')}
              </h3>
              <p className="text-sm text-pm-text-muted mb-4 max-w-[250px]">
                {__('View all changes, updates, and activities happening in your project in real-time.', 'wedevs-project-manager')}
              </p>
              <div
                className="inline-flex items-center gap-2 px-5 py-2.5 rounded-lg text-white font-semibold text-sm"
                style={{ background: 'var(--pm-accent)' }}
              >
                <Crown className="h-5 w-5" />
                {__('Upgrade to Pro', 'wedevs-project-manager')}
              </div>
            </div>
          </div>
        </div>
      ) : loading ? (
        <div className="space-y-4">
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
            {[1, 2, 3, 4].map(i => <Skeleton key={i} className="h-20 rounded-lg" />)}
          </div>
          {[1, 2, 3, 4, 5].map(i => (
            <div key={i} className="flex items-start gap-3 py-3">
              <Skeleton className="h-8 w-8 rounded-full" />
              <div className="flex-1 space-y-2">
                <Skeleton className="h-5 w-50" />
                <Skeleton className="h-3 w-64" />
              </div>
            </div>
          ))}
        </div>
      ) : loadFailed ? (
        <LoadFailed
          title={__('Activities could not be loaded.', 'wedevs-project-manager')}
          onRetry={loadActivities}
        />
      ) : activities.length === 0 ? (
        <EmptyState
          data-testid="pm-activities-empty"
          bordered
          icon={Activity}
          title={__('No activities yet', 'wedevs-project-manager')}
          description={__('Project activity will appear here.', 'wedevs-project-manager')}
        />
      ) : (
        <>
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
            {[
              { label: __('Total', 'wedevs-project-manager'),   value: stats.total,   icon: BarChart2,  color: 'text-pm-accent bg-indigo-50', hint: __('in this project', 'wedevs-project-manager') },
              { label: __('Today', 'wedevs-project-manager'),   value: stats.today,   icon: Clock,      color: 'text-emerald-500 bg-emerald-50', hint: loadedHint },
              { label: __('Created', 'wedevs-project-manager'), value: stats.creates, icon: PlusCircle, color: 'text-blue-500 bg-blue-50', hint: loadedHint },
              { label: __('Updated', 'wedevs-project-manager'), value: stats.updates, icon: RefreshCw,  color: 'text-amber-500 bg-amber-50', hint: loadedHint },
            ].map(stat => (
              <div key={stat.label} data-testid="pm-activities-stat" className="rounded-xl border bg-card p-4 flex items-center gap-3">
                <div className={`p-2 rounded-lg ${stat.color.split(' ')[1]}`}>
                  <stat.icon className={`h-5 w-5 ${stat.color.split(' ')[0]}`} />
                </div>
                <div>
                  <p className={`text-2xl font-bold tabular-nums ${stat.color.split(' ')[0]}`}>{stat.value}</p>
                  <p className="text-[13px] text-pm-text-muted font-medium">{stat.label}</p>
                  {stat.hint && (
                    <p className="text-[11px] text-pm-text-muted/70">{stat.hint}</p>
                  )}
                </div>
              </div>
            ))}
          </div>

          <div className="rounded-xl border bg-card">
            <div className="p-4 space-y-4">
              {grouped.map(group => (
                <div key={group.dateRaw}>
                  <div className="flex items-center gap-3 mb-2 px-1">
                    <h3 className="text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70 whitespace-nowrap">
                      {group.date}
                    </h3>
                    <Separator className="flex-1" />
                    <span className="text-[13px] text-pm-text-muted/50">{group.items.length} {__('activities', 'wedevs-project-manager')}</span>
                  </div>
                  <div className="space-y-0.5">
                    {group.items.map((act, i) => (
                      <ActivityItem key={act.id || i} act={act} projectId={projectId} />
                    ))}
                  </div>
                </div>
              ))}

              {hasMore && (
                <div className="text-center pt-2 pb-1">
                  <Button variant="outline" size="sm" onClick={loadMore} disabled={loadingMore} className="gap-2 h-11 px-5">
                    {loadingMore ? <Loader2 className="h-4 w-4 animate-spin" /> : <ChevronDown className="h-4 w-4" />}
                    {__('Load More', 'wedevs-project-manager')}
                  </Button>
                  <p className="text-[13px] text-pm-text-muted/50 mt-1.5">
                    {sprintf(/* translators: %1$s is the number shown, %2$s is the total number of activities. */ __('Showing %1$s of %2$s activities', 'wedevs-project-manager'), activities.length, total || '...')}
                  </p>
                </div>
              )}
            </div>
          </div>
        </>
      )}
      <TaskDetailSheet />
    </div>
  );
}
