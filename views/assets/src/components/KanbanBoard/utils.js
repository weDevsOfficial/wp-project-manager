import { toLocalDateStr } from '@lib/pm-utils';

export function fmtDate(val) {
  if (!val) return "";
  if (typeof val === "object") return (val.date || "").substring(0, 10);
  return String(val).substring(0, 10);
}

export function isOverdue(dateStr) {
  if (!dateStr) return false;
  const d = fmtDate(dateStr);
  return d && d < toLocalDateStr(new Date());
}
