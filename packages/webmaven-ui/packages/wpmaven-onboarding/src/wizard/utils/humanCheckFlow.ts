/**
 * The human check before the first idea is read, as the wizard runs it
 * (1468 a, 2026-11-23).
 *
 * A visitor pressed Send three times: each time the page had no answer from
 * the check after six seconds, sent the idea without one, was refused at
 * once, and read a line they took to mean their text was the problem (they
 * rewrote it). Now:
 *
 *  - the idea is sent only with the check's answer (the API refuses it
 *    without one anyway); the wizard waits for it, longer while the check
 *    shows a challenge, and not at all once the script failed to load;
 *  - when no answer came, or the API refused the one sent, the wizard says
 *    "We could not confirm you are human. Retrying…", runs the check again
 *    by itself and sends once more;
 *  - when that fails too, it stops with a sentence that says the idea is
 *    fine, and a Try again button that runs the check again; the idea stays
 *    in the box;
 *  - each time the check did not finish, the reason goes to the funnel.
 *
 * Pure: the waiting, the second try and the reasons, with the clock, the
 * token, the widget's state and the send handed in.
 */
import type { HumanCheckWidgetState } from '../components/TurnstileWidget';

/** How long a check with no challenge may take (the script's load included): most answer in one or two seconds. */
export const HUMAN_CHECK_WAIT_MS = 10_000;
/** How long the wizard waits while the check shows the visitor a challenge. */
export const HUMAN_CHECK_CHALLENGE_WAIT_MS = 120_000;
/** How often the wait looks for the answer. */
export const HUMAN_CHECK_POLL_MS = 250;

/**
 * Why the check did not finish (the funnel's human_check_problem reasons,
 * the API's HUMAN_CHECK_PROBLEMS list): script_blocked,
 * script_slow (still loading when the wait ended), no_token (drawn, no
 * answer), challenge_not_done, challenge_timeout, widget_error (with its
 * code), expired, unsupported, refused (the API refused the answer sent).
 */
export type HumanCheckProblem =
  | 'script_blocked' | 'script_slow' | 'no_token' | 'challenge_not_done' | 'challenge_timeout'
  | 'widget_error' | 'expired' | 'unsupported' | 'refused';

export interface HumanCheckProblemInfo {
  reason: HumanCheckProblem;
  /** The widget's own error code (widget_error only). */
  code: string | null;
}

/** Why no answer came, from where the check stood when the wait ended. */
export function problemOf(state: HumanCheckWidgetState): HumanCheckProblemInfo {
  switch (state.kind) {
    case 'script_blocked': return { reason: 'script_blocked', code: null };
    case 'script_loading': return { reason: 'script_slow', code: null };
    case 'challenge': return { reason: 'challenge_not_done', code: null };
    case 'timeout': return { reason: 'challenge_timeout', code: null };
    case 'error': return { reason: 'widget_error', code: state.code };
    case 'expired': return { reason: 'expired', code: null };
    case 'unsupported': return { reason: 'unsupported', code: null };
    default: return { reason: 'no_token', code: null };
  }
}

/** Waiting longer cannot help: the script did not load, or the check does not run in this browser. */
export function waitingCannotHelp(state: HumanCheckWidgetState): boolean {
  return state.kind === 'script_blocked' || state.kind === 'unsupported';
}

/** The check never got onto the page (its sentence asks to check the connection and the blockers). */
export function scriptNeverLoaded(reason: HumanCheckProblem): boolean {
  return reason === 'script_blocked' || reason === 'script_slow';
}

/** What the analytics event carries as its name: the reason, and the widget's code after a colon. */
export function problemEventName(p: HumanCheckProblemInfo): string {
  return p.code ? `${p.reason}:${p.code}` : p.reason;
}

export interface WaitDeps {
  token: () => string | null;
  state: () => HumanCheckWidgetState;
  /** The check shows the visitor a challenge: the screen says to finish it. */
  onChallenge?: () => void;
  now?: () => number;
  sleep?: (ms: number) => Promise<void>;
  waitMs?: number;
  challengeWaitMs?: number;
}

/**
 * The check's answer, once it is there: up to `waitMs`, up to
 * `challengeWaitMs` once a challenge shows, at once when waiting cannot help.
 */
export async function waitForHumanToken(deps: WaitDeps): Promise<{ token: string | null; waitedMs: number }> {
  const now = deps.now ?? Date.now;
  const sleep = deps.sleep ?? ((ms: number) => new Promise<void>((r) => setTimeout(r, ms)));
  const started = now();
  let deadline = started + (deps.waitMs ?? HUMAN_CHECK_WAIT_MS);
  let challengeSaid = false;
  for (;;) {
    const token = deps.token();
    if (token) return { token, waitedMs: now() - started };
    const state = deps.state();
    if (waitingCannotHelp(state)) break;
    if (state.kind === 'challenge') {
      deadline = Math.max(deadline, started + (deps.challengeWaitMs ?? HUMAN_CHECK_CHALLENGE_WAIT_MS));
      if (!challengeSaid) { challengeSaid = true; deps.onChallenge?.(); }
    }
    if (now() >= deadline) break;
    await sleep(HUMAN_CHECK_POLL_MS);
  }
  return { token: deps.token(), waitedMs: now() - started };
}

export interface CheckedSendDeps<T> {
  /** The check applies: a signed-out draft that has not passed it yet. Otherwise the idea goes as it always did. */
  needsCheck: boolean;
  /** The answer in hand now (sent as is when the check does not apply). */
  currentToken: () => string | null;
  /** waitForHumanToken, bound to the widget. */
  wait: () => Promise<{ token: string | null; waitedMs: number }>;
  /** The widget's state when the wait ended. */
  state: () => HumanCheckWidgetState;
  send: (token: string | null) => Promise<T>;
  /** The answer is in hand and the idea is about to go: the lines about the check are done. */
  sending?: () => void;
  /** The API refused the answer as the human check (HUMAN_VERIFICATION_*). */
  isHumanRefusal: (e: unknown) => boolean;
  /** Throw the answer away, say "Retrying…" and run the check again. */
  rerun: () => void;
  /** One check that did not finish: attempt 1 is followed by the wizard's own second try, attempt 2 by Try again. */
  report: (problem: HumanCheckProblemInfo, attempt: 1 | 2, waitedMs: number) => void;
}

export type CheckedSendOutcome<T> = { ok: true; result: T } | { ok: false; problem: HumanCheckProblemInfo };

/**
 * Send with the check's answer, running the check again once by itself when
 * no answer came or the API refused it. Any other failure of the send is
 * thrown as it came.
 */
export async function sendWithHumanCheck<T>(deps: CheckedSendDeps<T>): Promise<CheckedSendOutcome<T>> {
  if (!deps.needsCheck) return { ok: true, result: await deps.send(deps.currentToken()) };
  let retried = false;
  for (;;) {
    const { token, waitedMs } = await deps.wait();
    if (!token) {
      const problem = problemOf(deps.state());
      if (!retried) {
        retried = true;
        deps.report(problem, 1, waitedMs);
        deps.rerun();
        continue;
      }
      deps.report(problem, 2, waitedMs);
      return { ok: false, problem };
    }
    try {
      deps.sending?.();
      return { ok: true, result: await deps.send(token) };
    } catch (e) {
      if (!deps.isHumanRefusal(e)) throw e;
      const problem: HumanCheckProblemInfo = { reason: 'refused', code: null };
      if (!retried) {
        retried = true;
        deps.report(problem, 1, 0);
        deps.rerun();
        continue;
      }
      deps.report(problem, 2, 0);
      return { ok: false, problem };
    }
  }
}
