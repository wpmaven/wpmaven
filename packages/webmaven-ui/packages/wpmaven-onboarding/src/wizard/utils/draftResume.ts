/**
 * A signed-out draft reopened where it was (1468 a, 2026-11-23).
 *
 * A visitor got an analysis and a plan, came back the next day in the same
 * browser (from another network) and /create opened on the empty first
 * step: the wizard reopened a draft only when this tab had started its build
 * (or came back from a payment page). The draft's keys are kept by the
 * browser (the host's draft store), and the API answers where the draft is
 * (POST /onboarding/draft-progress/:sessionId). Decided here, purely:
 *
 *  - whether to ask: a draft in this browser, not back from a plan, no build
 *    started from this tab (those reopen as before), and no new idea carried
 *    in (an idea typed on the website or the not-found page is the one
 *    the visitor wants now);
 *  - where to reopen: the build when it started; the confirm step when the
 *    idea was read (the step the analysis opens); past the confirm step, the
 *    style choice when its designs are being made or are made (the
 *    step's start then joins that job or
 *    answers from the designs made, nothing is made or spent again; the
 *    "styles ready" email's button lands there), else the forecast for a
 *    business that sells, else the confirm step with every card done (one
 *    press to the designs, which are made only when asked); an idea not read
 *    yet back in its box; nothing for a draft whose build failed, one that
 *    is gone, or an answer that did not come (the first step, as before:
 *    never worse).
 */
import type { DraftProgress } from '../../api/draftProgress';

export type { DraftProgress };

export type DraftResume =
  | { kind: 'none' }
  | { kind: 'build'; humanVerified: boolean }
  | { kind: 'idea'; description: string; humanVerified: boolean }
  | { kind: 'step'; step: 'confirm' | 'forecast'; pastConfirm: boolean; description: string; analysis: Record<string, unknown>; humanVerified: boolean }
  /** The style step, on its designs (its confirm cards done). */
  | { kind: 'styles'; description: string; analysis: Record<string, unknown>; humanVerified: boolean };

/** The statuses after the visitor confirmed the plan (confirming writes styling, picking a design selecting_pages). */
const PAST_CONFIRM = new Set(['styling', 'selecting_pages']);
/** The statuses whose analysis is the one on screen: the idea was read. */
const READ = new Set(['confirmed', ...PAST_CONFIRM]);

/** Whether /create asks the API where this browser's draft is. */
export function mayResumeDraft(opts: {
  draftMode: boolean;
  sessionId: string | null;
  backFromPlan: boolean;
  buildStartedHere: boolean;
  newIdeaCarried: boolean;
}): boolean {
  return opts.draftMode && !!opts.sessionId && !opts.backFromPlan && !opts.buildStartedHere && !opts.newIdeaCarried;
}

/** Where to reopen the draft. */
export function draftResumeOf(p: DraftProgress | null): DraftResume {
  if (!p || !p.open) return { kind: 'none' };
  if (p.hasBuild) return { kind: 'build', humanVerified: p.humanVerified };
  if (p.analysis && READ.has(p.status)) {
    const pastConfirm = PAST_CONFIRM.has(p.status);
    if (pastConfirm && (p.styles === 'working' || p.styles === 'ready')) {
      return { kind: 'styles', description: p.description, analysis: p.analysis, humanVerified: p.humanVerified };
    }
    const sells = !!p.analysis.earningModel;
    return {
      kind: 'step',
      step: pastConfirm && sells ? 'forecast' : 'confirm',
      pastConfirm,
      description: p.description,
      analysis: p.analysis,
      humanVerified: p.humanVerified,
    };
  }
  if (p.description.trim()) return { kind: 'idea', description: p.description, humanVerified: p.humanVerified };
  return { kind: 'none' };
}
