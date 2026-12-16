/**
 * useProApi — the useApi client for PM Pro REST endpoints.
 * Base URL comes from PHP: PM_Vars.rest_url_pro (e.g. https://site.com/wp-json/pm-pro/v2/),
 * read per request because it only exists while Pro is active.
 */
import { createApi } from './useApi'

const proApi = createApi(() => PM_Vars.rest_url_pro)

export function useProApi() {
  return proApi
}

// Raw singleton for use outside components (slices, utils)
export { proApi }
