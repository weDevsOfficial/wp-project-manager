import { Loader2 } from 'lucide-react'
import { __, _n, sprintf } from '@wordpress/i18n';
import React, { useEffect, useState, useCallback, useRef } from "react";
import { useParams, useNavigate } from "react-router-dom";
import { useApi } from "@hooks/useApi";
import { useToast } from "@hooks/useToast";
import { useConfirm } from "@hooks/useConfirm";
import { Button } from "@components/ui/button";
import { Input } from "@components/ui/input";
import RichTextEditor from "@components/common/RichTextEditor";
import GitHubPreviewContainer from "@components/common/GitHubPreviewContainer";
import NotionPreviewContainer from "@components/common/NotionPreviewContainer";
import LoomPreviewContainer from "@components/common/LoomPreviewContainer";
import { decorateIntegrationLinks } from "@/lib/url-strippers";
import { decorateGoogleLinks } from "@lib/google-links";
import { renderRichText } from "@lib/markdown";
import { Skeleton } from "@components/ui/skeleton";
import { UserAvatar } from "@components/common/UserAvatar";
import { CopyMarkdownButton } from "@components/common/CopyMarkdownButton";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@components/ui/select";
import {
  MessageSquare,
  Trash2,
  Lock,
  Unlock,
  Send,
  Pencil,
  Check,
  X,
  Calendar,
  ArrowLeft,
  MoreHorizontal,
} from "lucide-react";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@components/ui/dropdown-menu";
import FileUploadArea from "@components/common/FileUploadArea";
import NotifyUsers from "@components/common/NotifyUsers";
import ProBadge from "@components/common/ProBadge";
import CommentAttachment from "@components/common/CommentAttachment";
import { CommentReplies } from "@components/common/CommentReplies";
import { formatPmDateTime, isPrivate as checkPrivate } from "@lib/pm-utils";
import { usePermissions } from "@hooks/usePermissions";
import GoogleDriveAttach from "@components/google-workspace/GoogleDriveAttach";
import CommentLinkActions from "@components/google-workspace/CommentLinkActions";
import { useCurrentProject } from "@hooks/useCurrentProject";
import DiscussionFiles from "./parts/DiscussionFiles";

function extractMentionedUsers(html) {
  const parser = new DOMParser()
  const doc = parser.parseFromString(html, 'text/html')
  const ids = []
  doc.querySelectorAll('span[data-type="mention"][data-id]').forEach(el => {
    const id = el.getAttribute('data-id')
    if (id && !ids.includes(id)) ids.push(id)
  })
  return ids.join(',')
}

export default function DiscussionDetailPage({ onPrivacyChange, onDeleted, syncedPrivacy } = {}) {
  const { projectId, discussionId } = useParams();
  const navigate = useNavigate();
  const api = useApi();
  const toast = useToast();
  const [ConfirmDialog, confirm] = useConfirm();
  const project = useCurrentProject(projectId);
  const { isPro, userCan, isManager, canEditComment, currentUserId } = usePermissions(project);
  const projectUsers = project?.assignees?.data ?? [];

  const canEditDiscussion = (d) => {
    if (isManager) return true;
    const creatorId = d?.creator?.data?.id ?? d?.created_by;
    return currentUserId && creatorId && String(currentUserId) === String(creatorId);
  };
  const canViewPrivateDiscussion = isManager || userCan("view_private_message");

  const [discussion, setDiscussion] = useState(null);
  const [comments, setComments] = useState([]);
  const [loading, setLoading] = useState(true);

  const [editing, setEditing] = useState(false);
  const [editTitle, setEditTitle] = useState("");
  const [editDesc, setEditDesc] = useState("");
  const [editMilestone, setEditMilestone] = useState("-1");
  const [editNewFiles, setEditNewFiles] = useState([]);
  const [editDeletedFileIds, setEditDeletedFileIds] = useState([]);
  const [savingDiscussion, setSavingDiscussion] = useState(false);
  const [milestones, setMilestones] = useState([]);

  const [newComment, setNewComment] = useState("");
  const [commentFiles, setCommentFiles] = useState([]);
  const [commentNotifyUsers, setCommentNotifyUsers] = useState([]);
  const [submitting, setSubmitting] = useState(false);

  const [editingCommentId, setEditingCommentId] = useState(null);
  const [editCommentText, setEditCommentText] = useState("");
  const [editCommentNewFiles, setEditCommentNewFiles] = useState([]);
  const [editCommentDeletedFileIds, setEditCommentDeletedFileIds] = useState([]);
  const [savingEditComment, setSavingEditComment] = useState(false);
  const [actionBusy, setActionBusy] = useState(false);
  const [deletingCommentId, setDeletingCommentId] = useState(null);

  const fetchDiscussion = useCallback(async () => {
    setLoading(true);
    try {
      const res = await api.get(
        `projects/${projectId}/discussion-boards/${discussionId}`,
        { with: "comments,comments.replies" }
      );
      const d = res?.data ?? res;
      setDiscussion(d);
      setComments(d.comments?.data ?? []);
    } catch {
      toast.error(__("Failed to load discussion", 'wedevs-project-manager'));
    }
    setLoading(false);
  }, [api, projectId, discussionId]);

  useEffect(() => {
    fetchDiscussion();
  }, [fetchDiscussion]);

  // Reflect a privacy toggle done from the list card into this open pane.
  // Skip the first run so the pane's own fetch stays authoritative on mount.
  const firstPrivacySync = useRef(true);
  useEffect(() => {
    if (firstPrivacySync.current) {
      firstPrivacySync.current = false;
      return;
    }
    if (syncedPrivacy == null) return;
    setDiscussion((prev) =>
      prev ? { ...prev, meta: { ...prev.meta, privacy: syncedPrivacy } } : prev
    );
  }, [syncedPrivacy]);

  useEffect(() => {
    api
      .get(`projects/${projectId}/milestones`, { per_page: 50 })
      .then((res) => setMilestones(res.data ?? []))
      .catch(() => {});
  }, [projectId]);

  const startEdit = () => {
    setEditTitle(discussion.title || "");
    setEditDesc(typeof discussion.description === 'string' ? discussion.description : (discussion.description?.content || discussion.description?.html || ""));
    setEditMilestone(discussion.milestone?.data?.id ? String(discussion.milestone.data.id) : "-1");
    setEditNewFiles([]);
    setEditDeletedFileIds([]);
    setEditing(true);
  };

  const cancelEdit = () => {
    setEditing(false);
    setEditTitle("");
    setEditDesc("");
    setEditMilestone("-1");
    setEditNewFiles([]);
    setEditDeletedFileIds([]);
  };

  const markDeleteDiscussionFile = (fileId) => {
    setEditDeletedFileIds((prev) => (prev.includes(fileId) ? prev : [...prev, fileId]));
  };

  const handleUpdate = useCallback(async () => {
    if (!editTitle.trim() || savingDiscussion) return;
    setSavingDiscussion(true);
    try {
      const hasFileChange = editNewFiles.length > 0 || editDeletedFileIds.length > 0;
      if (hasFileChange) {
        const fd = new FormData();
        fd.append("title", editTitle.trim());
        fd.append("description", editDesc.trim());
        fd.append("project_id", projectId);
        fd.append("milestone_id", editMilestone !== "-1" ? editMilestone : "");
        editNewFiles.forEach((f) => fd.append("files[]", f));
        editDeletedFileIds.forEach((id) => fd.append("files_to_delete[]", String(id)));
        await api.upload(`projects/${projectId}/discussion-boards/${discussionId}`, fd);
      } else {
        await api.post(`projects/${projectId}/discussion-boards/${discussionId}`, {
          title: editTitle.trim(),
          description: editDesc.trim(),
          project_id: projectId,
          milestone_id: editMilestone !== "-1" ? editMilestone : "",
        });
      }
      await fetchDiscussion();
      cancelEdit();
      toast.success(__("Discussion updated", 'wedevs-project-manager'));
    } catch {
      toast.error(__("Failed to update discussion", 'wedevs-project-manager'));
    }
    setSavingDiscussion(false);
  }, [api, projectId, discussionId, editTitle, editDesc, editMilestone, editNewFiles, editDeletedFileIds, fetchDiscussion, toast, __, savingDiscussion]);

  const handleDelete = async () => {
    if (actionBusy) return;
    const ok = await confirm(__("Are you sure?", 'wedevs-project-manager'), __("Delete Discussion", 'wedevs-project-manager'));
    if (!ok) return;
    setActionBusy(true);
    try {
      await api.post(`projects/${projectId}/discussion-boards/${discussionId}/delete`);
      // The list stays mounted across the route change, so it must drop the item itself.
      onDeleted?.(discussionId);
      toast.success(__("Discussion deleted", 'wedevs-project-manager'));
      navigate(`/projects/${projectId}/discussions`);
    } catch {
      toast.error(__("Failed to delete", 'wedevs-project-manager'));
    } finally {
      setActionBusy(false);
    }
  };

  const handleTogglePrivacy = async () => {
    if (actionBusy) return;
    const newPrivacy = checkPrivate(discussion.meta?.privacy) ? 0 : 1;
    setActionBusy(true);
    try {
      await api.post(`projects/${projectId}/discussion-boards/privacy/${discussionId}`, {
        is_private: newPrivacy,
      });
      setDiscussion((prev) => ({ ...prev, meta: { ...prev.meta, privacy: newPrivacy } }));
      onPrivacyChange?.(discussionId, newPrivacy);
      toast.success(newPrivacy ? __("Set to private", 'wedevs-project-manager') : __("Set to public", 'wedevs-project-manager'));
    } catch {
      toast.error(__("Failed to update privacy", 'wedevs-project-manager'));
    } finally {
      setActionBusy(false);
    }
  };

  const handleAddComment = useCallback(async () => {
    if (!newComment.trim() || submitting) return;
    setSubmitting(true);
    const mentionedUsers = extractMentionedUsers(newComment);
    try {
      const fd = new FormData();
      fd.append("content", newComment.trim());
      fd.append("commentable_id", discussionId);
      fd.append("commentable_type", "discussion_board");
      fd.append("mentioned_users", mentionedUsers);
      commentNotifyUsers.forEach((id) => fd.append("notify_users[]", String(id)));
      fd.append("project_id", projectId);
      commentFiles.forEach((f) => fd.append("files[]", f));
      const res = await api.upload(`projects/${projectId}/comments`, fd);
      if (res.data) setComments((prev) => [...prev, res.data]);
      setNewComment("");
      setCommentFiles([]);
      setCommentNotifyUsers([]);
      toast.success(__("Comment added", 'wedevs-project-manager'));
    } catch (err) {
      // Show the server's reason (for example the file size limit).
      toast.error(__("Failed to add comment", 'wedevs-project-manager'), typeof err === 'string' ? err : err?.message);
    }
    setSubmitting(false);
  }, [api, projectId, discussionId, newComment, commentFiles, commentNotifyUsers, submitting, toast, __]);

  const startEditComment = (c) => {
    setEditingCommentId(c.id);
    setEditCommentText(c.content || "");
    setEditCommentNewFiles([]);
    setEditCommentDeletedFileIds([]);
  };

  const cancelEditComment = () => {
    setEditingCommentId(null);
    setEditCommentText("");
    setEditCommentNewFiles([]);
    setEditCommentDeletedFileIds([]);
  };

  const markDeleteCommentFile = (fileId) => {
    setEditCommentDeletedFileIds((prev) => (prev.includes(fileId) ? prev : [...prev, fileId]));
  };

  const handleUpdateComment = useCallback(async () => {
    if (!editCommentText.trim() || !editingCommentId || savingEditComment) return;
    setSavingEditComment(true);
    const mentionedUsers = extractMentionedUsers(editCommentText);
    try {
      const hasFileChange = editCommentNewFiles.length > 0 || editCommentDeletedFileIds.length > 0;
      let res;
      if (hasFileChange) {
        const fd = new FormData();
        fd.append("content", editCommentText.trim());
        fd.append("project_id", projectId);
        fd.append("mentioned_users", mentionedUsers);
        fd.append("notify_users", "");
        editCommentNewFiles.forEach((f) => fd.append("files[]", f));
        editCommentDeletedFileIds.forEach((id) => fd.append("files_to_delete[]", String(id)));
        res = await api.upload(`projects/${projectId}/comments/${editingCommentId}`, fd);
      } else {
        res = await api.post(`projects/${projectId}/comments/${editingCommentId}`, {
          content: editCommentText.trim(),
          project_id: projectId,
          mentioned_users: mentionedUsers,
          notify_users: '',
        });
      }
      if (res?.data) {
        setComments((prev) => prev.map((c) => (c.id === editingCommentId ? { ...res.data, replies: c.replies } : c)));
      } else {
        setComments((prev) =>
          prev.map((c) =>
            c.id === editingCommentId ? { ...c, content: editCommentText.trim() } : c
          )
        );
      }
      await fetchDiscussion();
      cancelEditComment();
      toast.success(__("Comment updated", 'wedevs-project-manager'));
    } catch (err) {
      // Show the server's reason (for example the file size limit).
      toast.error(__("Failed to update comment", 'wedevs-project-manager'), typeof err === 'string' ? err : err?.message);
    }
    setSavingEditComment(false);
  }, [api, projectId, editingCommentId, editCommentText, editCommentNewFiles, editCommentDeletedFileIds, fetchDiscussion, toast, __, savingEditComment]);

  const handleDeleteComment = useCallback(
    async (commentId) => {
      if (deletingCommentId) return;
      const replyCount = comments.find((c) => c.id === commentId)?.replies?.data?.length ?? 0;
      if (replyCount > 0) {
        const ok = await confirm(
          sprintf(/* translators: %d is the number of replies to the comment. */ _n('This comment has %d reply. Deleting the comment deletes the reply too.', 'This comment has %d replies. Deleting the comment deletes the replies too.', replyCount, 'wedevs-project-manager'), replyCount),
          __("Delete comment?", 'wedevs-project-manager')
        );
        if (!ok) return;
      }
      setDeletingCommentId(commentId);
      try {
        await api.post(`projects/${projectId}/comments/${commentId}/delete`);
        setComments((prev) => prev.filter((c) => c.id !== commentId));
        toast.success(__("Comment deleted", 'wedevs-project-manager'));
      } catch {
        toast.error(__("Failed to delete comment", 'wedevs-project-manager'));
      } finally {
        setDeletingCommentId(null);
      }
    },
    [api, projectId, comments, confirm, toast, __, deletingCommentId]
  );

  const handleRepliesChange = useCallback((commentId, replies) => {
    setComments((prev) =>
      prev.map((c) =>
        c.id === commentId
          ? { ...c, replies: { ...(c.replies || {}), data: replies }, meta: { ...(c.meta || {}), total_replies: replies.length } }
          : c
      )
    );
  }, []);

  if (loading) {
    return (
      <div className="space-y-4">
        <Skeleton className="h-40 rounded-xl" />
        <Skeleton className="h-24 rounded-xl" />
      </div>
    );
  }

  if (!discussion) return null;

  const isPrivate = checkPrivate(discussion.meta?.privacy);
  const commentCount = comments.length;

  const descHtml = typeof discussion.description === 'string'
    ? discussion.description
    : (discussion.description?.content || discussion.description?.html || "");

  return (
    <>
    <ConfirmDialog />
    <div className="space-y-4">
      {/* Forum header card */}
      <div className="rounded-xl border border-pm-border bg-card p-4 sm:p-5">
        {editing ? (
          <div className="space-y-3">
            <Input
              autoFocus
              value={editTitle}
              onChange={(e) => setEditTitle(e.target.value)}
              maxLength={255}
              className="text-base font-semibold h-11"
            />
            <RichTextEditor
              content={editDesc}
              onChange={setEditDesc}
              minHeight="80px"
              users={projectUsers}
            />
            <Select value={editMilestone} onValueChange={setEditMilestone}>
              <SelectTrigger className="h-11 text-sm w-full sm:w-[200px]">
                <SelectValue placeholder={__("- Milestone -", 'wedevs-project-manager')} />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="-1">{__("- Milestone -", 'wedevs-project-manager')}</SelectItem>
                {milestones.map((m) => (
                  <SelectItem key={m.id} value={String(m.id)}>
                    {m.title}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
            {discussion.files?.data?.filter((f) => !editDeletedFileIds.includes(f.id)).length > 0 && (
              <div className="flex gap-2 flex-wrap">
                {discussion.files.data.filter((f) => !editDeletedFileIds.includes(f.id)).map((f) => (
                  <CommentAttachment key={f.id} file={f} onRemove={markDeleteDiscussionFile} />
                ))}
              </div>
            )}
            <FileUploadArea files={editNewFiles} onFilesChange={setEditNewFiles} compact />
            <div className="flex gap-2">
              <Button size="sm" variant="outline" className="gap-1 h-8 px-3 text-[13px]" onClick={cancelEdit} disabled={savingDiscussion}>
                <X className="h-3.5 w-3.5" />
                {__("Cancel", 'wedevs-project-manager')}
              </Button>
              <Button size="sm" className="gap-1 h-8 px-3 text-[13px]" onClick={handleUpdate} busy={savingDiscussion} disabled={!editTitle.trim()}>
                <Check className="h-3.5 w-3.5" />
                {__("Save", 'wedevs-project-manager')}
              </Button>
            </div>
          </div>
        ) : (
          <>
            <div className="flex items-start justify-between gap-3">
              <div className="min-w-0 flex-1">
                <h2 data-testid="pm-discussion-detail-title" className="text-lg font-bold text-pm-text-primary flex items-center gap-2">
                  <span className="truncate">{discussion.title}</span>
                  {isPrivate && <Lock className="h-4 w-4 text-pm-text-muted shrink-0" />}
                </h2>
                {discussion.milestone?.data && (
                  <button
                    type="button"
                    className="mt-0.5 block text-[13px] text-pm-text-muted hover:text-pm-accent hover:underline"
                    onClick={() => navigate(`/projects/${projectId}/milestones`)}
                  >
                    {discussion.milestone.data.title}
                  </button>
                )}
              </div>
              <div className="flex items-center gap-1 shrink-0">
              <CopyMarkdownButton html={descHtml} className="h-7 w-7 justify-center shrink-0" />
              {canEditDiscussion(discussion) && (
                <DropdownMenu>
                  <DropdownMenuTrigger asChild>
                    <Button data-testid="pm-discussion-detail-actions" variant="ghost" size="icon" className="h-7 w-7 shrink-0" aria-label={__('Discussion actions', 'wedevs-project-manager')}>
                      <MoreHorizontal className="h-4 w-4" />
                    </Button>
                  </DropdownMenuTrigger>
                  <DropdownMenuContent align="end">
                    <DropdownMenuItem data-testid="pm-discussion-menu-edit" onClick={startEdit}>
                      <Pencil className="h-4 w-4 mr-2" />
                      {__("Edit", 'wedevs-project-manager')}
                    </DropdownMenuItem>
                    {canViewPrivateDiscussion && (
                      <DropdownMenuItem
                        data-testid="pm-discussion-menu-privacy"
                        onClick={() => isPro && handleTogglePrivacy()}
                        disabled={!isPro || actionBusy}
                      >
                        {isPrivate ? (
                          <><Unlock className="h-4 w-4 mr-2" />{__("Make Public", 'wedevs-project-manager')}</>
                        ) : (
                          <><Lock className="h-4 w-4 mr-2" />{__("Make Private", 'wedevs-project-manager')}</>
                        )}
                        {!isPro && <ProBadge className="ml-auto" />}
                      </DropdownMenuItem>
                    )}
                    <DropdownMenuItem
                      data-testid="pm-discussion-menu-delete"
                      className="text-destructive focus:text-destructive"
                      onClick={handleDelete}
                      disabled={actionBusy}
                    >
                      <Trash2 className="h-4 w-4 mr-2" />
                      {__("Delete", 'wedevs-project-manager')}
                    </DropdownMenuItem>
                  </DropdownMenuContent>
                </DropdownMenu>
              )}
              </div>
            </div>

            {/* Meta chips */}
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2 mt-3 pt-3 border-t border-pm-border/60">
              {discussion.creator?.data && (
                <span className="flex items-center gap-1.5 text-[13px] text-pm-text-muted">
                  <UserAvatar user={discussion.creator.data} size="sm" />
                  <span className="font-medium text-pm-text-primary">{discussion.creator.data.display_name}</span>
                </span>
              )}
              <span className="flex items-center gap-1.5 text-[13px] text-pm-text-muted">
                <Calendar className="h-3.5 w-3.5" />
                {formatPmDateTime(discussion.created_at)}
              </span>
            </div>

            {descHtml && (
              <div className="mt-3">
                <div
                  className="prose prose-sm max-w-none text-foreground text-sm [&>*:first-child]:mt-0 [&>*:last-child]:mb-0"
                  dangerouslySetInnerHTML={{
                    __html: decorateGoogleLinks(decorateIntegrationLinks(renderRichText(descHtml))),
                  }}
                />
                <GitHubPreviewContainer content={descHtml} />
                <NotionPreviewContainer content={descHtml} />
                <LoomPreviewContainer content={descHtml} />
              </div>
            )}

            <DiscussionFiles files={discussion.files} />
            <div className="mt-3">
              <GoogleDriveAttach projectId={projectId} attachableType="discussion" attachableId={discussionId} variant="plain" allowEdit={canEditDiscussion(discussion)} />
            </div>
          </>
        )}
      </div>

      {/* Conversation */}
      <div className="space-y-4">
        <h3 className="text-[12px] font-medium uppercase tracking-wide text-muted-foreground/70 flex items-center gap-1.5">
          <MessageSquare className="h-3.5 w-3.5" />
          {commentCount > 0 ? `${commentCount} ${__("Comments", 'wedevs-project-manager')}` : __("Comments", 'wedevs-project-manager')}
        </h3>

        {comments.length > 0 && (
          <div className="space-y-4">
            {comments.map((c) => (
              <div key={c.id} className="flex gap-3 group" data-testid="pm-comment">
                <UserAvatar user={c.creator?.data} size="md" />
                <div className="flex-1 min-w-0">
                  <div className="flex items-center gap-2 mb-1">
                    <span className="text-sm font-semibold text-pm-text-primary">
                      {c.creator?.data?.display_name}
                    </span>
                    <span className="text-[13px] text-pm-text-muted">
                      {formatPmDateTime(c.created_at)}
                    </span>
                    {editingCommentId !== c.id && (
                      <div className="flex items-center gap-0.5 opacity-0 group-hover:opacity-100 focus-within:opacity-100 ml-auto">
                        <CopyMarkdownButton html={c.content || ""} className="p-1.5" />
                        {canEditComment(c) && (<>
                        <button
                          type="button"
                          data-testid="pm-comment-edit"
                          className="p-1.5 rounded-md text-pm-text-muted hover:text-pm-accent hover:bg-pm-accent-light"
                          onClick={() => startEditComment(c)}
                          aria-label={__("Edit", 'wedevs-project-manager')}
                        >
                          <Pencil className="h-3.5 w-3.5" />
                        </button>
                        <button
                          type="button"
                          data-testid="pm-comment-delete"
                          className="p-1.5 rounded-md text-pm-text-muted hover:text-destructive hover:bg-destructive/10 disabled:opacity-50"
                          onClick={() => handleDeleteComment(c.id)}
                          disabled={!!deletingCommentId}
                          aria-busy={deletingCommentId === c.id || undefined}
                          aria-label={__("Delete", 'wedevs-project-manager')}
                        >
                          {deletingCommentId === c.id ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <Trash2 className="h-3.5 w-3.5" />}
                        </button>
                        </>)}
                      </div>
                    )}
                  </div>
                  {editingCommentId === c.id ? (
                    <div className="space-y-1.5">
                      <RichTextEditor
                        data-testid="pm-comment-edit-editor"
                        content={editCommentText}
                        onChange={setEditCommentText}
                        autofocus
                        minHeight="36px"
                        users={projectUsers}
                      />
                      {c.files?.data?.filter((f) => !editCommentDeletedFileIds.includes(f.id)).length > 0 && (
                        <div className="flex gap-2 flex-wrap">
                          {c.files.data.filter((f) => !editCommentDeletedFileIds.includes(f.id)).map((f) => (
                            <CommentAttachment key={f.id} file={f} onRemove={markDeleteCommentFile} />
                          ))}
                        </div>
                      )}
                      <FileUploadArea files={editCommentNewFiles} onFilesChange={setEditCommentNewFiles} compact />
                      <div className="flex flex-wrap gap-1">
                        <Button
                          size="sm"
                          variant="outline"
                          className="h-8 px-3 text-[13px]"
                          onClick={cancelEditComment}
                          disabled={savingEditComment}
                        >
                          {__("Cancel", 'wedevs-project-manager')}
                        </Button>
                        <Button
                          data-testid="pm-comment-save"
                          size="sm"
                          className="h-8 px-3 text-[13px] gap-1"
                          onClick={handleUpdateComment}
                          busy={savingEditComment}
                          disabled={!editCommentText.trim()}
                        >
                          <Check className="h-3 w-3" />
                          {__("Save", 'wedevs-project-manager')}
                        </Button>
                        <CommentLinkActions projectId={projectId} onInsert={(html) => setEditCommentText(prev => (prev || '') + html)} />
                      </div>
                    </div>
                  ) : (
                    <div className="rounded-lg bg-muted/40 px-4 py-3">
                      <div
                        className="text-sm leading-relaxed prose prose-sm max-w-none text-foreground [&>*:first-child]:mt-0 [&>*:last-child]:mb-0"
                        dangerouslySetInnerHTML={{
                          __html: decorateGoogleLinks(decorateIntegrationLinks(renderRichText(c.content || ""))),
                        }}
                      />
                      <GitHubPreviewContainer content={c.content || ""} />
                      <NotionPreviewContainer content={c.content || ""} />
                      <LoomPreviewContainer content={c.content || ""} />
                      <DiscussionFiles files={c.files} />
                    </div>
                  )}
                  {editingCommentId !== c.id && (
                    <CommentReplies
                      comment={c}
                      projectId={projectId}
                      users={projectUsers}
                      canEditComment={canEditComment}
                      onRepliesChange={handleRepliesChange}
                    />
                  )}
                </div>
              </div>
            ))}
          </div>
        )}

        {/* Composer */}
        <div className="space-y-2 pt-1">
          <div className="relative rounded-xl border border-pm-border bg-card overflow-hidden focus-within:border-pm-accent/60">
            <RichTextEditor
              data-testid="pm-comment-composer"
              content={newComment}
              onChange={setNewComment}
              placeholder={__("Write a comment...", 'wedevs-project-manager')}
              minHeight="44px"
              className="border-0 rounded-none"
              users={projectUsers}
            />
            <Button
              data-testid="pm-comment-submit"
              size="icon"
              className="absolute bottom-2 right-2 h-9 w-9 shrink-0 rounded-lg"
              onClick={handleAddComment}
              busy={submitting}
              disabled={!newComment.trim()}
              aria-label={__("Add Comment", 'wedevs-project-manager')}
            >
              <Send className="h-4 w-4" />
            </Button>
          </div>
          <FileUploadArea
            files={commentFiles}
            onFilesChange={setCommentFiles}
            compact
          />
          <NotifyUsers
            users={projectUsers}
            value={commentNotifyUsers}
            onChange={setCommentNotifyUsers}
          />
          <CommentLinkActions projectId={projectId} onInsert={(html) => setNewComment(prev => (prev || '') + html)} />
        </div>
      </div>
    </div>
    </>
  );
}
