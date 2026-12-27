// Separate module ID from admin/main.ts so Rolldown tree-shakes unused namespaces
// instead of hoisting the full catalog into the shared runtime chunk.
// @ts-expect-error Vite query suffix isolates the JSON module per entrypoint
import { common, formInstances, gallery, groupPhotos, portal, portalFormal as rawPortalFormal, quotes, settings } from '../locales/de.json?surface=portal.json'

type Catalog = typeof import('../locales/de.json')

export const portalMessages = {
  common: common as Catalog['common'],
  formInstances: {
    closed: (formInstances as Catalog['formInstances']).closed,
  },
  gallery: gallery as Catalog['gallery'],
  groupPhotos: groupPhotos as Catalog['groupPhotos'],
  portal: portal as Catalog['portal'],
  quotes: quotes as Catalog['quotes'],
  settings: {
    optional: (settings as Catalog['settings']).optional,
    taxNumber: (settings as Catalog['settings']).taxNumber,
    vatId: (settings as Catalog['settings']).vatId,
    registerNumber: (settings as Catalog['settings']).registerNumber,
    registerCourt: (settings as Catalog['settings']).registerCourt,
  },
}

export const portalFormal = rawPortalFormal as Catalog['portalFormal']
