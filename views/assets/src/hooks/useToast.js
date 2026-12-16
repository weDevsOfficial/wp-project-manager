/**
 * Toast notifications: Sonner's own toast, as rendered by the app Toaster.
 * Maps the (message, description, opts) signature onto it; opts.user shows
 * that user's avatar as the toast icon.
 */
import { createElement } from 'react'
import { toast } from 'sonner'
import { UserAvatar } from '@components/common/UserAvatar'

const options = (description, opts) => {
  const { user, ...rest } = opts || {}

  return user
    ? { description, icon: createElement(UserAvatar, { user, size: 'sm', className: 'pm-toast-avatar' }), ...rest }
    : { description, ...rest }
}

export function useToast() {
  return {
    success: (message, description, opts) => toast.success(message, options(description, opts)),
    error: (message, description, opts) => toast.error(message, options(description, opts)),
    warning: (message, description, opts) => toast.warning(message, options(description, opts)),
    info: (message, description, opts) => toast.info(message, options(description, opts)),
  }
}
