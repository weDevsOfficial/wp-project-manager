import { __ } from '@wordpress/i18n';
import React from 'react';
import { Slot, useSlotFills } from '@hooks/useSlot';
import { usePermissions, pmCanSeeUpgrade } from '@hooks/usePermissions';
import { isProPluginInstalled, useActiveProModules, isProModuleActive } from '@hooks/useActiveProModules';
import ProGate from '@components/common/ProGate';
import ProBadge from '@components/common/ProBadge';
import { useProModal } from '@components/common/ProUpgradeModal';
import { Layers, Sparkles, Lock, Puzzle, CheckCircle2, Circle } from 'lucide-react';

// Sample rows for the preview card; marketing only, never real task data.
function SubtasksMock() {
  const rows = [
    { title: __('Draft the outline', 'wedevs-project-manager'), done: true },
    { title: __('Collect screenshots', 'wedevs-project-manager'), done: true },
    { title: __('Review with the team', 'wedevs-project-manager'), done: false },
    { title: __('Publish and share', 'wedevs-project-manager'), done: false },
  ];

  return (
    <div className="space-y-1.5" aria-hidden="true">
      <div className="flex items-center gap-2 mb-2">
        <div className="h-1.5 flex-1 rounded-full bg-pm-surface-muted overflow-hidden">
          <div className="h-full w-1/2 rounded-full bg-pm-accent" />
        </div>
        <span className="text-xs text-pm-text-muted">2/4</span>
      </div>
      {rows.map((row) => (
        <div key={row.title} className="flex items-center gap-2 rounded-md border border-pm-border bg-pm-surface px-3 py-2 text-sm">
          {row.done
            ? <CheckCircle2 className="h-4 w-4 text-green-600" />
            : <Circle className="h-4 w-4 text-pm-text-muted" />}
          <span className={row.done ? 'text-pm-text-muted line-through' : 'text-pm-text'}>{row.title}</span>
        </div>
      ))}
    </div>
  );
}

// The Subtasks tab when Pro cannot fill it: same three cases as
// ProFeaturePlaceholder (no upgrade rights, module off, upgrade preview).
function SubtasksCard({ isPro }) {
  const { setOpen } = useProModal();

  if (!pmCanSeeUpgrade()) {
    return (
      <div className="rounded-lg border bg-card p-6 text-center">
        <Lock className="mx-auto h-5 w-5 text-pm-text-muted mb-2" />
        <p className="text-sm font-medium text-pm-text-primary">{__('Not available', 'wedevs-project-manager')}</p>
        <p className="text-sm text-pm-text-muted">{__('Subtasks are not enabled on this site. Ask an administrator for access.', 'wedevs-project-manager')}</p>
      </div>
    );
  }

  if (isPro && isProPluginInstalled()) {
    return (
      <div className="rounded-lg border bg-card p-6 text-center">
        <Puzzle className="mx-auto h-5 w-5 text-pm-text-muted mb-2" />
        <p className="text-sm font-medium text-pm-text-primary">{__('The Sub Tasks module is turned off', 'wedevs-project-manager')}</p>
        <p className="text-sm text-pm-text-muted">{__('Enable it under Modules to break this task into steps.', 'wedevs-project-manager')}</p>
        <a href="#/modules" className="inline-flex items-center mt-3 px-3 py-1.5 rounded-md bg-pm-accent text-white text-sm font-medium">
          {__('Go to Modules', 'wedevs-project-manager')}
        </a>
      </div>
    );
  }

  return (
    <div className="group relative rounded-lg border bg-card overflow-hidden" data-testid="pm-subtasks-pro-card">
      <div className="p-4">
        <SubtasksMock />
      </div>
      <button
        type="button"
        onClick={() => setOpen(true)}
        className="absolute inset-0 bg-black/50 backdrop-blur-[2px] flex items-center justify-center rounded-lg opacity-0 group-hover:opacity-100 focus-visible:opacity-100"
      >
        <span className="bg-pm-surface rounded-xl px-5 py-4 shadow-xl text-center">
          <span className="block text-sm font-bold text-pm-text-primary">{__('Break tasks into subtasks', 'wedevs-project-manager')}</span>
          <span className="block text-xs text-pm-text-muted mt-0.5 mb-3">{__('Track every step, assign owners and generate them with AI.', 'wedevs-project-manager')}</span>
          <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md bg-pm-accent text-white text-sm font-medium">
            {__('Upgrade to Pro', 'wedevs-project-manager')}
          </span>
        </span>
      </button>
    </div>
  );
}

export default function ProSubtasksSection({ taskId, projectId, currentTask }) {
  const { isPro } = usePermissions();
  const fills = useSlotFills('task.detail.subtasks');
  const subtasksModuleOn = isProModuleActive(useActiveProModules(), 'Sub_Tasks');

  if (fills.length > 0) {
    return (
      <Slot
        name="task.detail.subtasks"
        taskId={taskId}
        projectId={projectId}
        currentTask={currentTask}
      />
    );
  }

  if (!isPro) {
    return (
      <div className="px-6 py-3">
        <ProGate feature={__('Subtasks', 'wedevs-project-manager')}>
          <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between py-1">
            <div className="flex items-center gap-2 text-sm text-pm-text-muted">
              <Layers className="h-4 w-4" />
              <span className="text-sm">{__('Subtasks', 'wedevs-project-manager')}</span>
              <ProBadge />
            </div>
            <button
              type="button"
              disabled
              aria-disabled="true"
              className="inline-flex items-center gap-1 text-xs font-medium text-pm-accent border border-pm-accent/30 bg-pm-accent/5 rounded px-2 py-1 cursor-not-allowed opacity-70 hover:opacity-70 h-7"
            >
              <Sparkles className="h-3 w-3" />
              {__('Generate with AI', 'wedevs-project-manager')}
              <span className="ml-1 bg-pm-accent/20 text-pm-accent text-[9px] px-1 py-0.5 rounded font-semibold">{__('Pro', 'wedevs-project-manager')}</span>
            </button>
          </div>
        </ProGate>
        <div className="mt-2">
          <SubtasksCard isPro={isPro} />
        </div>
      </div>
    );
  }

  // With the module on, Pro fills the slot once it has booted: render nothing
  // meanwhile rather than flash the "turned off" card.
  if (subtasksModuleOn) return null;

  // Pro is active and the Sub Tasks module is off: say so instead of a blank tab.
  return (
    <div className="px-6 py-3">
      <SubtasksCard isPro={isPro} />
    </div>
  );
}
