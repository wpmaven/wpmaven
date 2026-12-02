import { createContext, useContext } from 'react';
import { siteBrand, type SiteBrand } from './brand';

/**
 * WPMaven's own account on the site (the plugin's WebMaven_Service_Account),
 * which every change WPMaven makes runs as. The plugin's /status tells an
 * administrator of a connected site whether it is there: 'ok', or 'missing'
 * when it was removed (nothing can change the site until an administrator
 * allows it again). null: not an administrator, not connected, or not read
 * yet. AuthProvider keeps it from every /status read.
 */

export type ServiceAccountStatus = 'ok' | 'missing' | null;

export interface ServiceAccountValue {
  status: ServiceAccountStatus;
  setStatus: (status: ServiceAccountStatus) => void;
}

/** The status in a /status answer. */
export function serviceAccountFrom(status: unknown): ServiceAccountStatus {
  const raw = status && typeof status === 'object' ? (status as Record<string, unknown>).service_account : null;
  return raw === 'ok' || raw === 'missing' ? raw : null;
}

export const ServiceAccountContext = createContext<ServiceAccountValue>({ status: null, setStatus: () => undefined });

export function useServiceAccount(): ServiceAccountValue {
  return useContext(ServiceAccountContext);
}

/** What connecting and Settings say about the account (no em dash, as all the app's copy). */
export const ACCOUNT_LINE_TEXT =
  'WPMaven makes its changes through its own "WPMaven" account, which can edit content, media, menus and your store, and nothing else. Remove it under Users to stop it.';

/** The account line in the site's brand: the brand's name, or "The service" while it is unknown. */
export function accountLineText(b: SiteBrand = siteBrand()): string {
  if (b.mode === 'wpmaven') return ACCOUNT_LINE_TEXT;
  const who = b.mode === 'brand' ? b.name : 'The service';
  return `${who} makes its changes through its own account, which can edit content, media, menus and your store, and nothing else. Remove it under Users to stop it.`;
}
