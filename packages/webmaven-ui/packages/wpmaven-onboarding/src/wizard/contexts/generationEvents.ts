/**
 * The onboarding generation SSE "theater" grammar — ONE implementation shared
 * by the ported plugin context (_pluginDefs, /onboarding/generate) and the
 * dashboard's anonymous site-build stream (/onboarding/site-build/:id/events).
 * Both streams speak the same `{ type, data }` event dialect; extracting the
 * state transitions here keeps the grammar from forking between them.
 *
 * Flow/transport events (connected / attach / preview_ready / complete /
 * error) are deliberately NOT handled here: they drive stream lifecycle and
 * step routing, which each caller owns.
 */
import type { ChecklistVM, CodeFile } from '../types';
import { driftCeiling, phaseAnchored, progressAnchored, type BuildEstimate } from './buildPace';

/** The slice of onboarding state the generation theater renders from. */
export interface TheaterState {
  progress: number;
  displayProgress: number;
  /** When the last anchor (a higher % from the build) arrived, in ms: the drift starts from there (buildPace.ts). */
  anchorAt: number;
  /** The shown % when that anchor arrived. */
  anchorDisplay: number;
  /** The % of the last phase event: where its stage started. */
  stageAnchor: number;
  /** The build moved the % itself in this stage (progress events above its %): no drift there. */
  stageDriven: boolean;
  /** The smallest step between two phases in this run; null before two arrived. */
  minPhaseGap: number | null;
  /** When the build started, by the API's clock (ms); null when it did not say. */
  startedAt: number | null;
  /** How long builds usually take, when the API said; null otherwise (no time line). */
  estimate: BuildEstimate | null;
  /** How many pages the build writes, once a page step said (0 before). */
  pageTotal: number;
  /** The ids of the page steps (those that carry an index or a total). */
  pageIds: string[];
  phase: string;
  /** Machine-readable engine phase id ('' until the first phase event) — the
   *  wizard keys behavior on it (WordPress-preparing overlay at 'compile',
   *  per-phase narration speaker) while `phase` stays presentation copy. */
  phaseId: string;
  /** The operator (job role) doing the current phase, from the same event. */
  phaseOperator: string;
  progressMessage: string;
  buildChecklist: ChecklistVM[];
  finishChecklist: ChecklistVM[];
  beatsChecklist: ChecklistVM[];
  detailFeed: string[];
  tokensUsed: number;
  tokensIn: number;
  tokensOut: number;
  resourceCounts: Record<string, number>;
}

export const initialTheaterState = (now: number = Date.now()): TheaterState => ({
  progress: 0,
  displayProgress: 0,
  anchorAt: now,
  anchorDisplay: 0,
  stageAnchor: 0,
  stageDriven: false,
  minPhaseGap: null,
  startedAt: null,
  estimate: null,
  pageTotal: 0,
  pageIds: [],
  phase: '',
  phaseId: '',
  phaseOperator: '',
  progressMessage: '',
  buildChecklist: [],
  finishChecklist: [],
  beatsChecklist: [],
  detailFeed: [],
  tokensUsed: 0,
  tokensIn: 0,
  tokensOut: 0,
  resourceCounts: {},
});

/**
 * Advance the displayed % toward the drift's ceiling (a few points over the
 * last anchor, under the next one, never 100 before complete: buildPace.ts).
 * Each activity event moves it a little; the increment shrinks as it nears
 * the ceiling so it decelerates instead of overshooting the next real anchor.
 */
export function creepToward(displayProgress: number, serverProgress: number, minPhaseGap?: number | null, driven?: boolean): number {
  const cap = driftCeiling(serverProgress, minPhaseGap, driven);
  if (displayProgress >= cap) return displayProgress;
  return Math.min(cap, displayProgress + Math.max(0.2, (cap - displayProgress) * 0.08));
}

/** A % from an event, when it is one; otherwise the one held. */
const progressOf = (raw: unknown, held: number): number => (typeof raw === 'number' && Number.isFinite(raw) ? raw : held);

const THEATER_TYPES = new Set(['progress', 'phase', 'step', 'detail', 'tokens', 'resource', 'code']);

/** Is this event's `type` part of the theater grammar handled here? */
export function isTheaterEventType(type: unknown): boolean {
  return typeof type === 'string' && THEATER_TYPES.has(type);
}

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type EventEnvelope = { type?: string; data?: any };

/**
 * One SSE theater event → a state updater, or null when no render is needed.
 *
 * `code` events mutate `codeFilesRef` in place at call time — NO setState per
 * delta (one can arrive per token; the GenerationStage reads the ref from its
 * own RAF loop) — and only return an updater for the ≤1/s displayProgress
 * creep (`lastCodeCreepRef` holds the throttle timestamp).
 *
 * A phase event starts a stage and a higher % is a new anchor: the time it
 * came (`now`) and the % shown then are kept, and the drift starts from them
 * (buildPace.ts); progress events above the stage's % mean the build moves
 * that stage itself.
 */
export function processTheaterEvent(
  eventData: EventEnvelope,
  codeFilesRef: { current: CodeFile[] },
  lastCodeCreepRef: { current: number },
  now: number = Date.now(),
): ((prev: TheaterState) => TheaterState) | null {
  const type = eventData.type;

  if (type === 'progress') {
    // The friendly headline now comes from `phase` events; progress events
    // only advance the % bar (their currentTask is the internal/technical
    // label and is intentionally not surfaced).
    const progressData = eventData.data || {};
    return (prev) => {
      const p = progressOf(progressData.progress, prev.progress);
      return { ...prev, ...progressAnchored(prev, p, now), progress: p, displayProgress: Math.max(prev.displayProgress, p) };
    };
  }

  if (type === 'phase') {
    // Friendly top-of-screen headline + % (+ the machine-readable phase id
    // and its operator, which drive overlay timing and narration speakers).
    // Each phase starts a stage (the new ones too: merch, products).
    const d = eventData.data || {};
    return (prev) => {
      const p = progressOf(d.progress, prev.progress);
      return {
        ...prev,
        ...phaseAnchored(prev, p, now),
        progress: p,
        displayProgress: Math.max(prev.displayProgress, p),
        phase: d.phase || prev.phase,
        phaseId: d.phaseId || prev.phaseId,
        phaseOperator: d.operator || prev.phaseOperator,
        progressMessage: d.phase || prev.progressMessage,
      };
    };
  }

  if (type === 'step') {
    // Upsert one checklist row by id into the build / finish / beats list.
    const d = eventData.data || {};
    const id: string | undefined = d.stepId;
    const status: ChecklistVM['status'] =
      d.status === 'active' || d.status === 'done' ? d.status : 'pending';
    if (id && (d.group === 'build' || d.group === 'finish' || d.group === 'beats')) {
      const operator: string | undefined = d.operator;
      const upsert = (list: ChecklistVM[]): ChecklistVM[] => {
        const idx = list.findIndex(r => r.id === id);
        const label = d.label || (idx >= 0 ? list[idx].label : id);
        // Preserve a previously-seeded operator on status-only updates.
        const op = operator ?? (idx >= 0 ? list[idx].operator : undefined);
        return idx >= 0
          ? list.map((r, i) => (i === idx ? { ...r, label, status, operator: op } : r))
          : [...list, { id, label, status, operator: op }];
      };
      // A page step says where it stands among the pages ("Page: About",
      // index 2, total 6): the screen counts the pages written of that total.
      const total = typeof d.total === 'number' && Number.isFinite(d.total) && d.total > 0 ? Math.floor(d.total) : 0;
      const isPage = total > 0 || (typeof d.index === 'number' && Number.isFinite(d.index));
      return (prev) => {
        const displayProgress = creepToward(prev.displayProgress, prev.progress, prev.minPhaseGap, prev.stageDriven);
        const next = d.group === 'build'
          ? { ...prev, displayProgress, buildChecklist: upsert(prev.buildChecklist) }
          : d.group === 'finish'
            ? { ...prev, displayProgress, finishChecklist: upsert(prev.finishChecklist) }
            : { ...prev, displayProgress, beatsChecklist: upsert(prev.beatsChecklist) };
        if (!isPage) return next;
        const pageIds = prev.pageIds ?? [];
        return {
          ...next,
          pageTotal: Math.max(prev.pageTotal ?? 0, total),
          pageIds: pageIds.includes(id) ? pageIds : [...pageIds, id],
        };
      };
    }
    return null;
  }

  if (type === 'detail') {
    // Rolling, friendly narration — keep only the last few lines.
    const line = eventData.data?.detail;
    if (!line) return null;
    return (prev) => ({
      ...prev,
      displayProgress: creepToward(prev.displayProgress, prev.progress, prev.minPhaseGap, prev.stageDriven),
      detailFeed: [...prev.detailFeed, line].slice(-6),
    });
  }

  if (type === 'tokens') {
    const t = eventData.data?.totalTokens;
    const tIn = eventData.data?.promptTokens;
    const tOut = eventData.data?.completionTokens;
    if (typeof t !== 'number') return null;
    return (prev) => ({
      ...prev,
      displayProgress: creepToward(prev.displayProgress, prev.progress, prev.minPhaseGap, prev.stageDriven),
      tokensUsed: Math.max(prev.tokensUsed, t),
      tokensIn: typeof tIn === 'number' ? Math.max(prev.tokensIn, tIn) : prev.tokensIn,
      tokensOut: typeof tOut === 'number' ? Math.max(prev.tokensOut, tOut) : prev.tokensOut,
    });
  }

  if (type === 'resource') {
    // Running TOTAL (not a delta) of a streamed resource kind (image/form).
    // Store it as-is, keyed by kind.
    const d = eventData.data || {};
    if (!d.kind || typeof d.count !== 'number') return null;
    return (prev) => ({
      ...prev,
      displayProgress: creepToward(prev.displayProgress, prev.progress, prev.minPhaseGap, prev.stageDriven),
      resourceCounts: { ...prev.resourceCounts, [d.kind]: d.count },
    });
  }

  if (type === 'code') {
    // Stream of generated page content, grouped by fileName. Mutate the ref
    // in place — NO setState per delta (one fires per token).
    const d = eventData.data || {};
    const fileName: string | undefined = d.fileName;
    if (!fileName) return null;
    let entry = codeFilesRef.current.find(f => f.fileName === fileName);
    if (!entry) {
      entry = { fileName, code: '', label: d.label, operator: d.operator, done: false };
      codeFilesRef.current.push(entry);
    }
    // Store the friendly label on first sight; never overwrite a set label
    // with a later delta that omits it.
    if (d.label && !entry.label) entry.label = d.label;
    if (typeof d.code === 'string') entry.code += d.code;
    if (d.done) entry.done = true;
    // The code stream is exactly when the server goes quiet on progress
    // events (the audit's 3-minute freeze) — nudge the visible % off it,
    // at most ~once per second.
    const now = Date.now();
    if (now - lastCodeCreepRef.current > 1000) {
      lastCodeCreepRef.current = now;
      return (prev) => ({ ...prev, displayProgress: creepToward(prev.displayProgress, prev.progress, prev.minPhaseGap, prev.stageDriven) });
    }
    return null;
  }

  return null;
}
