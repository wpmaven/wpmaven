/**
 * Where the browser's signed-out draft is, as the API answers it (POST
 * /onboarding/draft-progress/:sessionId, 1468 a): read defensively,
 * so an older or a broken answer opens the wizard as it always did. The
 * wizard decides where to reopen (wizard/utils/draftResume). The same
 * answer, for a draft saved to the account, reopens the style choice from
 * the "styles ready" email.
 */

/**
 * Where the style step's designs are:
 * 'working' while their job makes them, 'ready' once they are made, 'none'
 * otherwise (and from an API before it).
 */
export type DraftStyles = 'none' | 'working' | 'ready';

/** The API's answer (POST /onboarding/draft-progress/:sessionId). */
export interface DraftProgress {
  open: boolean;
  /** The session's status, lowercase (describing, analyzing, confirmed, styling, selecting_pages, generating, completed, error). */
  status: string;
  description: string;
  analysis: Record<string, unknown> | null;
  humanVerified: boolean;
  hasBuild: boolean;
  styles: DraftStyles;
}

/** The API's answer, read defensively: null when it is not one. */
export function draftProgressOf(data: unknown): DraftProgress | null {
  if (!data || typeof data !== 'object') return null;
  const d = data as Record<string, unknown>;
  if (typeof d.open !== 'boolean' || typeof d.status !== 'string') return null;
  return {
    open: d.open,
    status: d.status.toLowerCase(),
    description: typeof d.description === 'string' ? d.description : '',
    analysis: d.analysis && typeof d.analysis === 'object' && !Array.isArray(d.analysis) ? (d.analysis as Record<string, unknown>) : null,
    humanVerified: d.humanVerified === true,
    hasBuild: d.hasBuild === true,
    styles: d.styles === 'working' || d.styles === 'ready' ? d.styles : 'none',
  };
}
