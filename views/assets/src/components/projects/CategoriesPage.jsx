import { __ } from '@wordpress/i18n';
import React, { useEffect, useState, useCallback } from "react";
import { useApi } from "@hooks/useApi";
import { useAppDispatch } from "@store/index";
import { invalidateCategories } from "@store/projectsSlice";
import { useToast } from "@hooks/useToast";
import { useConfirm } from "@hooks/useConfirm";
import { usePermissions } from "@hooks/usePermissions";
import { Button } from "@components/ui/button";
import { PaginationNav } from "@components/ui/pagination";
import { Input } from "@components/ui/input";
import { Label } from "@components/ui/label";
import { Checkbox } from "@components/ui/checkbox";
import { Skeleton } from "@components/ui/skeleton";
import { LoadFailed } from "@components/common/LoadFailed";
import { EmptyState } from "@components/common/EmptyState";
import {
  Sheet,
  SheetContent,
  SheetHeader,
  SheetTitle,
  SheetFooter,
} from "@components/ui/sheet";
import { Textarea } from "@components/ui/textarea";
import {
  Plus,
  Trash2,
  Pencil,
  Tag,
  MoreHorizontal,
} from "lucide-react";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@components/ui/dropdown-menu";

export default function CategoriesPage() {
  const api = useApi();
  const toast = useToast();
  const [ConfirmDialog, confirm] = useConfirm();
  const { canManage } = usePermissions();

  const dispatch = useAppDispatch();
  const [categories, setCategories] = useState([]);
  const [loading, setLoading] = useState(true);
  const [loadFailed, setLoadFailed] = useState(false);
  const [page, setPage] = useState(1);
  const [totalPages, setTotalPages] = useState(1);

  // Sheet state
  const [sheetOpen, setSheetOpen] = useState(false);
  const [sheetMode, setSheetMode] = useState("create"); // 'create' | 'edit'
  const [editingCat, setEditingCat] = useState(null);
  const [formTitle, setFormTitle] = useState("");
  const [formDesc, setFormDesc] = useState("");
  const [saving, setSaving] = useState(false);
  const [deleting, setDeleting] = useState(false);

  // Bulk select
  const [selected, setSelected] = useState(new Set());

  // ── Fetch ──────────────────────────────────────────

  const fetchCategories = useCallback(
    async (pg = 1) => {
      setLoading(true);
      setLoadFailed(false);
      try {
        const res = await api.get("categories", { per_page: 20, page: pg });
        setCategories(res.data ?? []);
        if (res.meta?.pagination) {
          setTotalPages(res.meta.pagination.total_pages || 1);
          setPage(pg);
        }
        setLoading(false);
        return res.meta?.pagination?.total_pages || 1;
      } catch {
        setLoadFailed(true);
      }
      setLoading(false);
      return 0;
    },
    [api],
  );

  useEffect(() => {
    fetchCategories();
  }, [fetchCategories]);

  // ── Open sheet ─────────────────────────────────────

  const openCreate = () => {
    setSheetMode("create");
    setEditingCat(null);
    setFormTitle("");
    setFormDesc("");
    setSheetOpen(true);
  };

  const openEdit = (cat) => {
    setSheetMode("edit");
    setEditingCat(cat);
    setFormTitle(cat.title);
    setFormDesc(cat.description || "");
    setSheetOpen(true);
  };

  // ── Save (create or update) ────────────────────────

  const handleSave = async () => {
    if (!formTitle.trim() || saving) return;
    setSaving(true);
    try {
      if (sheetMode === "create") {
        await api.post("categories", {
          title: formTitle.trim(),
          description: formDesc.trim(),
          categorible_type: "project",
        });
        toast.success(__("Category created", 'wedevs-project-manager'));
      } else {
        await api.post(`categories/${editingCat.id}/update`, {
          id: editingCat.id,
          title: formTitle.trim(),
          description: formDesc.trim(),
          categorible_type: "project",
        });
        toast.success(__("Category updated", 'wedevs-project-manager'));
      }
      setSheetOpen(false);
      const pages = await fetchCategories(page);
      // Categories are listed oldest first, so a new one lands on the last page.
      if (sheetMode === "create" && pages > page) fetchCategories(pages);
      dispatch(invalidateCategories());
    } catch {
      toast.error(
        sheetMode === "create"
          ? __("Failed to create category", 'wedevs-project-manager')
          : __("Failed to update category", 'wedevs-project-manager'),
      );
    }
    setSaving(false);
  };

  // ── Delete ─────────────────────────────────────────

  const handleDelete = async (id) => {
    if (deleting) return;
    const ok = await confirm(__("Are you sure?", 'wedevs-project-manager'), __("Delete Category", 'wedevs-project-manager'));
    if (!ok) return;
    setDeleting(true);
    try {
      await api.post(`categories/${id}/delete`);
      setCategories((prev) => prev.filter((c) => c.id !== id));
      dispatch(invalidateCategories());
      setSelected((prev) => {
        const n = new Set(prev);
        n.delete(id);
        return n;
      });
      toast.success(__("Category deleted", 'wedevs-project-manager'));
    } catch {
      toast.error(__("Failed to delete category", 'wedevs-project-manager'));
    } finally {
      setDeleting(false);
    }
  };

  const handleBulkDelete = async () => {
    if (deleting || selected.size === 0) return;
    const ok = await confirm(__("Delete selected categories?", 'wedevs-project-manager'), __("Bulk Delete", 'wedevs-project-manager'));
    if (!ok) return;
    setDeleting(true);
    try {
      await api.post("categories/bulk-delete", {
        category_ids: Array.from(selected),
      });
      setCategories((prev) => prev.filter((c) => !selected.has(c.id)));
      dispatch(invalidateCategories());
      setSelected(new Set());
      toast.success(__("Categories deleted", 'wedevs-project-manager'));
    } catch {
      toast.error(__("Failed to delete categories", 'wedevs-project-manager'));
    } finally {
      setDeleting(false);
    }
  };

  // ── Selection helpers ──────────────────────────────

  const toggleSelect = (id) => {
    setSelected((prev) => {
      const n = new Set(prev);
      if (n.has(id)) n.delete(id);
      else n.add(id);
      return n;
    });
  };

  const toggleAll = () => {
    if (selected.size === categories.length) setSelected(new Set());
    else setSelected(new Set(categories.map((c) => c.id)));
  };

  // ── Render ─────────────────────────────────────────

  return (
    <>
    <ConfirmDialog />
    <div className="w-full p-4 sm:p-6 space-y-6">
      {/* Header — same pattern as ProjectsPage */}
      <div className="flex items-center justify-between">
        <h1 className="text-xl font-bold text-pm-text-primary">
          {__("Categories", 'wedevs-project-manager')}
        </h1>
        {canManage && (
          <Button data-testid="pm-category-new" size="sm" className="gap-1.5 h-11 px-5" onClick={openCreate}>
            <Plus className="h-5 w-5" />
            {__("New Category", 'wedevs-project-manager')}
          </Button>
        )}
      </div>

      {/* Bulk actions bar */}
      {selected.size > 0 && (
        <div className="flex items-center gap-3 px-4 py-2.5 bg-destructive/5 rounded-lg border border-destructive/20">
          <span className="text-sm text-pm-text-primary font-medium">
            {selected.size} {__("selected", 'wedevs-project-manager')}
          </span>
          <Button
            variant="destructive"
            size="sm"
            className="h-11 text-sm gap-1"
            onClick={handleBulkDelete}
            busy={deleting}
          >
            <Trash2 className="h-3.5 w-3.5" />
            {__("Delete Selected", 'wedevs-project-manager')}
          </Button>
          <Button
            variant="ghost"
            size="sm"
            className="h-11 text-sm ml-auto"
            onClick={() => setSelected(new Set())}
          >
            {__("Clear", 'wedevs-project-manager')}
          </Button>
        </div>
      )}

      {/* Table */}
      {loading ? (
        <div className="space-y-2">
          {[1, 2, 3, 4, 5].map((i) => (
            <Skeleton key={i} className="h-14 rounded-lg" />
          ))}
        </div>
      ) : loadFailed ? (
        <LoadFailed
          title={__('Categories could not be loaded.', 'wedevs-project-manager')}
          onRetry={() => fetchCategories(page)}
        />
      ) : categories.length === 0 ? (
        <EmptyState
          bordered
          icon={Tag}
          title={__("No categories yet", 'wedevs-project-manager')}
          description={__("Create categories to organize your projects.", 'wedevs-project-manager')}
          action={canManage && (
            <Button
              data-testid="pm-category-empty-new"
              size="sm"
              variant="outline"
              className="gap-1.5 h-11 px-5"
              onClick={openCreate}
            >
              <Plus className="h-5 w-5" />
              {__("Add Category", 'wedevs-project-manager')}
            </Button>
          )}
        />
      ) : (
        <div className="rounded-lg border border-pm-border/60 bg-card overflow-hidden">
          {/* Table header */}
          <div className="grid grid-cols-12 gap-4 items-center px-4 py-2 bg-muted/20 border-b text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70">
            <div className="col-span-1">
              <Checkbox
                checked={
                  selected.size === categories.length && categories.length > 0
                }
                onCheckedChange={toggleAll}
                aria-label={__("Select all categories", 'wedevs-project-manager')}
                className="h-4 w-4"
              />
            </div>
            <div className="col-span-4">{__("Name", 'wedevs-project-manager')}</div>
            <div className="col-span-5 hidden md:block">
              {__("Description", 'wedevs-project-manager')}
            </div>
            <div className="col-span-2 text-right">{__("Actions", 'wedevs-project-manager')}</div>
          </div>

          {/* Rows */}
          {categories.map((cat) => (
            <div
              key={cat.id}
              data-testid="pm-category-row"
              className="grid grid-cols-12 gap-4 items-center px-4 py-3 border-b border-pm-border/40 last:border-b-0 hover:bg-muted/40 group"
            >
              <div className="col-span-1">
                <Checkbox
                  checked={selected.has(cat.id)}
                  onCheckedChange={() => toggleSelect(cat.id)}
                  aria-label={cat.title}
                  className="h-4 w-4"
                />
              </div>
              <div className="col-span-4">
                <span data-testid="pm-category-name" className="text-sm font-medium text-pm-text-primary">
                  {cat.title}
                </span>
              </div>
              <div className="col-span-5 hidden md:block">
                <span className="text-sm text-pm-text-muted line-clamp-1">
                  {cat.description || "—"}
                </span>
              </div>
              <div className="col-span-2 flex items-center justify-end">
                <DropdownMenu>
                  <DropdownMenuTrigger asChild>
                    <Button data-testid="pm-category-actions" aria-label={__('Category actions', 'wedevs-project-manager')}
                      variant="ghost"
                      size="icon"
                      className="h-7 w-7 opacity-0 group-hover:opacity-100 focus-visible:opacity-100 data-[state=open]:opacity-100 text-pm-text-muted hover:bg-muted"
                    >
                      <MoreHorizontal className="h-4 w-4" />
                    </Button>
                  </DropdownMenuTrigger>
                  <DropdownMenuContent align="end">
                    <DropdownMenuItem
                      data-testid="pm-category-menu-edit"
                      onClick={() => openEdit(cat)}
                      className="gap-2 text-sm"
                    >
                      <Pencil className="h-3.5 w-3.5" />
                      {__("Edit", 'wedevs-project-manager')}
                    </DropdownMenuItem>
                    <DropdownMenuItem
                      data-testid="pm-category-menu-delete"
                      onClick={() => handleDelete(cat.id)}
                      disabled={deleting}
                      className="gap-2 text-sm text-destructive focus:text-destructive"
                    >
                      <Trash2 className="h-3.5 w-3.5" />
                      {__("Delete", 'wedevs-project-manager')}
                    </DropdownMenuItem>
                  </DropdownMenuContent>
                </DropdownMenu>
              </div>
            </div>
          ))}
        </div>
      )}

      {/* Pagination */}
      {!loading && (
        <PaginationNav
          page={page}
          totalPages={totalPages}
          onPageChange={fetchCategories}
          className="pt-2"
        />
      )}

      {/* Create / Edit Sheet */}
      <Sheet open={sheetOpen} onOpenChange={setSheetOpen}>
        <SheetContent
          data-testid="pm-category-sheet"
          side="right"
          className="w-full sm:max-w-[520px] flex flex-col p-0 gap-0"
        >
          <SheetHeader className="px-6 py-4 border-b">
            <SheetTitle>
              {sheetMode === "create"
                ? __("New Category", 'wedevs-project-manager')
                : __("Edit Category", 'wedevs-project-manager')}
            </SheetTitle>
          </SheetHeader>

          <div className="flex-1 overflow-y-auto px-6 py-5 space-y-5">
            <div className="space-y-2">
              <Label>
                {__("Name", 'wedevs-project-manager')} <span className="text-destructive">*</span>
              </Label>
              <Input
                data-testid="pm-category-sheet-name"
                value={formTitle}
                onChange={(e) => setFormTitle(e.target.value)}
                maxLength={255}
                placeholder={__("Category name", 'wedevs-project-manager')}
                autoFocus
                onKeyDown={(e) => {
                  if (e.key === "Enter") handleSave();
                }}
              />
            </div>

            <div className="space-y-2">
              <Label>{__("Description", 'wedevs-project-manager')}</Label>
              <Textarea
                value={formDesc}
                onChange={(e) => setFormDesc(e.target.value)}
                placeholder={__("Description (optional)", 'wedevs-project-manager')}
                className="min-h-[100px] resize-y"
              />
            </div>
          </div>

          <SheetFooter className="px-6 py-4 border-t">
            <Button variant="outline" className="h-11 px-5" onClick={() => setSheetOpen(false)}>
              {__("Cancel", 'wedevs-project-manager')}
            </Button>
            <Button data-testid="pm-category-sheet-submit" className="h-11 px-5" onClick={handleSave} busy={saving} disabled={!formTitle.trim()}>
              {sheetMode === "create"
                ? __("Create Category", 'wedevs-project-manager')
                : __("Update Category", 'wedevs-project-manager')}
            </Button>
          </SheetFooter>
        </SheetContent>
      </Sheet>
    </div>
    </>
  );
}
