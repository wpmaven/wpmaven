/**
 * How the build screen's progress moves while the business builds (the wait
 * of 2026-11-30: a visitor watched a % that sat still and left).
 *
 *   - The shown % drifts by itself between the build's events, toward a
 *     ceiling a few points above the last anchor the build sent (the % of its
 *     last phase or progress event), and under the smallest step its phases
 *     took so far, so it never reaches the next phase's % before the build
 *     does. Where the build moves the % itself inside a stage (progress events
 *     above the stage's phase %: each picture of the homepage, each page
 *     written), the drift steps aside and the build's own events move it. It
 *     never goes back, and never shows 100 before the build says complete
 *     (complete holds 97 until the preview is ready; ready is 100).
 *   - The time line says how long a build usually takes, from the estimate the
 *     API sends (half the builds are done by p50, nine in ten by p90), and how
 *     long this one has run, from its start time; past p90 it says the build
 *     is taking a little longer than usual. Without an estimate it says
 *     nothing, as before.
 *   - The screens' cues keyed on the % (14: the homepage, 55: the pages, 70:
 *     the final pass) wait for the phase they stood for, so a build that
 *     spreads its % differently never moves them earlier.
 *
 * Pure: the clock is always passed in.
 */
import type { ChecklistVM } from '../types';

/** How far past the last anchor the % may drift by itself, at most (points). */
export const DRIFT_SPAN = 4;
/** The drift's pace: it covers about two thirds of the way to its ceiling in this time. */
export const DRIFT_TAU_MS = 45_000;
/** How often the drift is looked at (the screen redraws only when the whole number changes). */
export const DRIFT_TICK_MS = 1_000;
/** The % a build's complete event holds while the preview gets ready. */
export const COMPLETE_PROGRESS = 97;
/** The highest the % drifts before the build says complete. */
export const BEFORE_COMPLETE_MAX = 96;
/** The highest it drifts after complete, while the preview gets ready (ready is 100). */
export const AFTER_COMPLETE_MAX = 99;

/**
 * The highest the % may drift to from `progress` (the last anchor).
 * `minGap` is the smallest step between two of the build's phases so far in
 * this run: when phases come closer together than the span, the drift stays
 * under that step, so it never reaches a phase's % before the build does.
 * `driven`: the build moves the % itself in this stage, so no drift.
 */
export function driftCeiling(progress: number, minGap?: number | null, driven?: boolean): number {
  const p = Number.isFinite(progress) ? Math.max(0, progress) : 0;
  if (driven) return p;
  const span = typeof minGap === 'number' && minGap > 0 ? Math.min(DRIFT_SPAN, Math.max(0.5, minGap - 0.5)) : DRIFT_SPAN;
  const top = p >= COMPLETE_PROGRESS ? AFTER_COMPLETE_MAX : BEFORE_COMPLETE_MAX;
  return Math.max(p, Math.min(p + span, top));
}

/** The drifted % `elapsedMs` after the anchor: from `base` toward `ceiling`, slower as it nears it, never reaching it. */
export function driftedProgress(base: number, ceiling: number, elapsedMs: number, tauMs: number = DRIFT_TAU_MS): number {
  if (!(ceiling > base)) return base;
  const t = Math.max(0, Number.isFinite(elapsedMs) ? elapsedMs : 0);
  return ceiling - (ceiling - base) * Math.exp(-t / tauMs);
}

/** What the drift reads of the theater. */
export interface DriftState {
  progress: number;
  displayProgress: number;
  /** When the last anchor arrived (ms). */
  anchorAt?: number;
  /** The shown % when it arrived. */
  anchorDisplay?: number;
  /** The % of the last phase event: where its stage started. */
  stageAnchor?: number;
  /** The build moved the % itself in this stage (progress events above the stage's %). */
  stageDriven?: boolean;
  /** The smallest step between two phases in this run; null before two arrived. */
  minPhaseGap?: number | null;
}

/**
 * One look at the drift: the state with its shown % moved on, or the same
 * object when the whole number it shows would not change (no redraw).
 */
export function driftTick<T extends DriftState>(s: T, now: number): T {
  if (typeof s.anchorAt !== 'number') return s;
  const ceiling = driftCeiling(s.progress, s.minPhaseGap, s.stageDriven);
  const base = Math.max(s.anchorDisplay ?? s.progress, s.progress);
  const target = Math.min(driftedProgress(base, ceiling, now - s.anchorAt), ceiling);
  if (Math.floor(target) <= Math.floor(s.displayProgress)) return s;
  return { ...s, displayProgress: target };
}

/**
 * A phase event (or the build's complete): a stage starts at `progress`
 * (never under the % held). The drift starts again from now, the stage is
 * not driven yet, and the step from the last phase counts toward the
 * smallest one.
 */
export function phaseAnchored(prev: DriftState, progress: number, now: number): Partial<DriftState> {
  const at = Math.max(Number.isFinite(progress) ? progress : 0, prev.progress);
  const from = prev.stageAnchor ?? 0;
  const gap = from > 0 && progress > from ? progress - from : null;
  return {
    anchorAt: now,
    anchorDisplay: Math.max(prev.displayProgress, at),
    stageAnchor: at,
    stageDriven: false,
    minPhaseGap: gap === null ? prev.minPhaseGap ?? null : Math.min(prev.minPhaseGap ?? gap, gap),
  };
}

/** A progress event: a higher % is a new anchor, and above its stage's %, the build moves this stage itself. */
export function progressAnchored(prev: DriftState, progress: number, now: number): Partial<DriftState> {
  if (!(progress > prev.progress)) return {};
  return {
    anchorAt: now,
    anchorDisplay: Math.max(prev.displayProgress, progress),
    stageDriven: progress > (prev.stageAnchor ?? 0) ? true : prev.stageDriven ?? false,
  };
}

// ── The screens' cues keyed on the % ───────────────────────────────────────

/** The cues the build screen and its preview key on the server's %. */
export type StageCue = 'homepage' | 'pages' | 'finalPass';

// The phases in the build's order: the homepage, the kit, the pages (the
// printed products' artwork beside them, 'merch'), the product photos, the
// quality gate, then the compile into WordPress.
const BEFORE_HOMEPAGE = ['directions', 'mocks'];
const BEFORE_PAGES = [...BEFORE_HOMEPAGE, 'homepage', 'kit'];
const BEFORE_FINAL_PASS = [...BEFORE_PAGES, 'pages', 'merch', 'products', 'gate'];
const CUE: Record<StageCue, { at: number; notIn: ReadonlySet<string> }> = {
  homepage: { at: 14, notIn: new Set(BEFORE_HOMEPAGE) },
  pages: { at: 55, notIn: new Set(BEFORE_PAGES) },
  finalPass: { at: 70, notIn: new Set(BEFORE_FINAL_PASS) },
};

/**
 * Has the build reached the cue? The % as before (14, 55, 70), but never
 * during a phase that comes before the one the cue stands for: a build that
 * spends more of its % on the homepage or the pages keeps the final pass for
 * the end (the compile). A complete build has reached every cue.
 */
export function stageReached(progress: number, phaseId: string | null | undefined, cue: StageCue): boolean {
  const c = CUE[cue];
  if (!(progress >= c.at)) return false;
  if (progress >= COMPLETE_PROGRESS) return true;
  return !(phaseId && c.notIn.has(phaseId));
}

// ── How long it takes ───────────────────────────────────────────────────────

/** How long builds take: half are done by p50, nine in ten by p90 (seconds). */
export interface BuildEstimate {
  p50Sec: number;
  p90Sec: number;
}

/** The estimate the API sent, when it is one: both positive; a p90 under the p50 reads as the p50. */
export function estimateOf(raw: unknown): BuildEstimate | null {
  if (!raw || typeof raw !== 'object') return null;
  const { p50Sec, p90Sec } = raw as { p50Sec?: unknown; p90Sec?: unknown };
  if (typeof p50Sec !== 'number' || !Number.isFinite(p50Sec) || p50Sec <= 0) return null;
  const p90 = typeof p90Sec === 'number' && Number.isFinite(p90Sec) && p90Sec > 0 ? p90Sec : p50Sec;
  return { p50Sec, p90Sec: Math.max(p50Sec, p90) };
}

/** The build's start time the API sent (an ISO date), in ms; null when it is none. */
export function startedAtOf(raw: unknown): number | null {
  if (typeof raw !== 'string' || !raw.trim()) return null;
  const t = Date.parse(raw);
  return Number.isFinite(t) ? t : null;
}

/** The time fields of an answer or an event (the build start's, attach's), kept when they are valid. */
export function withTiming<T extends { startedAt?: number | null; estimate?: BuildEstimate | null }>(prev: T, data: unknown): T {
  const d = (data && typeof data === 'object' ? data : {}) as { startedAt?: unknown; estimate?: unknown };
  const startedAt = startedAtOf(d.startedAt);
  const estimate = estimateOf(d.estimate);
  if (startedAt === null && estimate === null) return prev;
  return { ...prev, ...(startedAt !== null ? { startedAt } : {}), ...(estimate ? { estimate } : {}) };
}

/**
 * What the time line says: the usual time (whole minutes, `low` to `high`),
 * or that this build takes longer than usual (past p90); with the time it has
 * run when its start is known. Null without an estimate: no line.
 */
export type BuildTimeLine =
  | { kind: 'usual'; low: number; high: number; elapsedSec: number | null }
  | { kind: 'longer'; elapsedSec: number }
  | null;

export function buildTimeLine(o: { estimate?: BuildEstimate | null; startedAt?: number | null; now: number }): BuildTimeLine {
  const e = o.estimate;
  if (!e) return null;
  const low = Math.max(1, Math.round(e.p50Sec / 60));
  const high = Math.max(low, Math.ceil(e.p90Sec / 60));
  if (typeof o.startedAt !== 'number') return { kind: 'usual', low, high, elapsedSec: null };
  // A browser clock behind the server's never reads a negative time.
  const elapsedSec = Math.max(0, (o.now - o.startedAt) / 1000);
  if (elapsedSec > e.p90Sec) return { kind: 'longer', elapsedSec };
  return { kind: 'usual', low, high, elapsedSec };
}

// ── Real counts ─────────────────────────────────────────────────────────────

/** The pages written so far out of the pages the build said it writes; null until it said how many. */
export function pagesProgress(s: { buildChecklist?: ChecklistVM[]; pageTotal?: number; pageIds?: string[] }): { done: number; total: number } | null {
  const total = s.pageTotal ?? 0;
  if (!(total > 0)) return null;
  const ids = new Set(s.pageIds ?? []);
  const done = (s.buildChecklist ?? []).filter((r) => ids.has(r.id) && r.status === 'done').length;
  return { done: Math.min(done, total), total };
}

/** The build's steps done so far, every list counted once per step. */
export function stepsDoneOf(lists: Array<ChecklistVM[] | undefined>): number {
  const done = new Set<string>();
  for (const list of lists) for (const r of list ?? []) if (r.status === 'done') done.add(r.id);
  return done.size;
}
