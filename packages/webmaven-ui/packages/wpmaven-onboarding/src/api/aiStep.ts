/**
 * The wizard's long AI steps as jobs on the API: the style step's design
 * directions and the store's products.
 *
 * The directions took 55 s in production while the dashboard's calls gave up
 * after 35 s, and the visitor read "We couldn't reach WPMaven" with the work
 * still running on the server. Now the start (`async: true`) answers at once
 * with where the work stands, and the wizard asks again (`poll: true`) every
 * AI_STEP_POLL_MS:
 *
 *   working  ask again, with no total limit: the server is on it
 *   ready    the step's answer, as the synchronous call gave it
 *   failed   the server says it stopped: AiStepFailedError, in plain words
 *   idle     no job there (the API restarted): started again, once
 *
 * Only a silence ends the wait on this side: no answer at all for
 * AI_STEP_SILENCE_MS (AiStepConnectionLostError, the connection dropped).
 * A start that got no answer may have reached the API, so the next ask is a
 * status read, never a second start; a second start would only join the
 * running job anyway, and pay nothing. An API from before the jobs ignores
 * the flags and answers the start when the work is done: that answer (no
 * state) is the result, as before, inside the start's long ceiling.
 *
 * A phone pauses a page it puts in the background (a visitor on a German
 * iPhone, 2026-11-30: the polls stopped 72 s into the style step, the three
 * pictures were ready 18 s later, and the page came back eleven minutes on).
 * The job runs on without the page, so a paused page is never a dropped
 * connection: while the page is hidden nothing is asked; once it shows again
 * the wait asks at once (a status read of the same job, never a new start,
 * and a request sent before the pause is not waited for), and the silence
 * counts from then. A wait that took far longer than asked (a computer that
 * slept, a phone that froze the page without saying so) counts the same. A
 * job the API no longer keeps after such a pause ('idle': it keeps a finished
 * one for minutes) is started again with the same inputs, which the API
 * answers with what it made, and that is not counted as a lost job.
 *
 * Runtime imports: the shared error helpers, and the page's language
 * (webmaven-ui's localized; French in src/i18n).
 */
import { localized } from '@yotako/webmaven-ui';
import type { WizardRequest, WizardTransport } from '../host/types';
import { noAnswer, userFacingError } from '../shared/errorMessage';
import { API_COPY } from './apiCopy';

/** How often the wizard asks how a working step stands. */
export const AI_STEP_POLL_MS = 3_000;
/** How long the wizard keeps asking while no answer comes back at all, before it says the connection dropped. */
export const AI_STEP_SILENCE_MS = 2 * 60_000;
/** The longest one start may take: an API from before the jobs does the whole step inside it (a new set of directions took up to 55 s). */
export const AI_STEP_START_TIMEOUT_MS = 150_000;
/** The longest one status read may take (the API answers it at once). */
export const AI_STEP_POLL_TIMEOUT_MS = 30_000;
/** Starts that got no answer before the wizard says the connection dropped (each may have reached the API). */
const MAX_UNANSWERED_STARTS = 3;
/**
 * A wait (or a request) that ended this much later than it could have: the
 * page was frozen meanwhile (a computer asleep, a phone that paused it). A
 * hidden tab's timers are slowed to about once a minute at most, and the
 * hidden page is followed by its own events, so this only catches a freeze.
 */
export const AI_STEP_FROZEN_GAP_MS = 15_000;

/** What a step says when it did not finish, in the visitor's words. */
export interface AiStepWords {
  /** The server says the work failed. */
  failed: string;
  /** The server stopped work that showed no sign of life for minutes. */
  stalled: string;
  /** The work was gone from the server twice (it restarted while working). */
  lost: string;
  /** No answer at all for AI_STEP_SILENCE_MS. */
  connectionLost: string;
}

export const DESIGN_DIRECTIONS_WORDS_EN: AiStepWords = {
  failed: 'We could not finish your design directions. Try again.',
  stalled: 'Your design directions took far too long, so we stopped. Try again.',
  lost: 'Your design directions stopped before they were done. Try again.',
  connectionLost: 'Your connection dropped before your design directions were ready. Check your connection, then try again.',
};

/** The design directions' words in the page's language, read when the step stops (French in src/i18n, namespace 'designDirectionsWords'). */
export const DESIGN_DIRECTIONS_WORDS: AiStepWords = localized(DESIGN_DIRECTIONS_WORDS_EN, 'designDirectionsWords');

export const PRODUCTS_WORDS_EN: AiStepWords = {
  failed: 'We could not get your products ready. Try again.',
  stalled: 'Your products took far too long, so we stopped. Try again.',
  lost: 'Your products stopped before they were ready. Try again.',
  connectionLost: 'Your connection dropped before your products were ready. Check your connection, then try again.',
};

/** The products' words in the page's language (French in src/i18n, namespace 'productsWords'). */
export const PRODUCTS_WORDS: AiStepWords = localized(PRODUCTS_WORDS_EN, 'productsWords');

/** The server said the step's work failed (data.state 'failed'), or lost it twice. Its message is written for the visitor. */
export class AiStepFailedError extends Error {
  /** The server's reason ('stalled', 'model_busy', 'error'...), or 'lost'. */
  readonly reason: string;
  readonly userFacing = true;
  constructor(reason: string, message: string) {
    super(message);
    this.name = 'AiStepFailedError';
    this.reason = reason;
  }
}

/** No answer came back at all for AI_STEP_SILENCE_MS: the connection dropped. Its message is written for the visitor. */
export class AiStepConnectionLostError extends Error {
  readonly userFacing = true;
  constructor(message: string) {
    super(message);
    this.name = 'AiStepConnectionLostError';
  }
}

/** The caller stopped waiting (the wizard went away): nothing to show. */
export class AiStepStoppedError extends Error {
  constructor() {
    super('Stopped waiting');
    this.name = 'AiStepStoppedError';
  }
}

export function isAiStepStopped(e: unknown): boolean {
  return !!e && typeof e === 'object' && (e as { name?: unknown }).name === 'AiStepStoppedError';
}

/** What a working step is on, as the server says it (a hint). */
export interface AiStepProgress {
  phase: string;
  done?: number;
  total?: number;
}

export interface AiStepOptions {
  /** Read after each wait, before the next ask: false ends the wait with AiStepStoppedError. */
  stillWanted?: () => boolean;
  /** Each progress hint a working answer carries (null when it has none). */
  onProgress?: (progress: AiStepProgress | null) => void;
  /** Each working answer's data, whole: what the step can show of the work so far (the style step's pictures). */
  onWorking?: (data: Record<string, unknown>) => void;
}

/** Whether the page is on screen, as the wait reads it (a phone hides and pauses a page in the background). */
export interface AiStepPage {
  /** The page is hidden: another tab, another app, the phone locked. */
  hidden(): boolean;
  /** Calls `onChange` each time the page is hidden or shown again; returns how to stop. */
  watch(onChange: () => void): () => void;
}

/** The browser's own: document.visibilityState, its change, and a page brought back from the back/forward cache. */
const browserPage: AiStepPage = {
  hidden: () => typeof document !== 'undefined' && document.visibilityState === 'hidden',
  watch: (onChange) => {
    if (typeof document === 'undefined' || typeof document.addEventListener !== 'function') return () => {};
    document.addEventListener('visibilitychange', onChange);
    const win = typeof window !== 'undefined' && typeof window.addEventListener === 'function' ? window : null;
    win?.addEventListener('pageshow', onChange);
    return () => {
      document.removeEventListener('visibilitychange', onChange);
      win?.removeEventListener('pageshow', onChange);
    };
  },
};
let page: AiStepPage = browserPage;

/** Tests: a page that hides and shows when the test says (null restores the browser's). */
export function setAiStepPageForTests(p: AiStepPage | null): void {
  page = p ?? browserPage;
}

/** A request sent before the page was hidden, not waited for once it shows again. */
const SHOWN_AGAIN = Object.freeze({ shownAgain: true });

/**
 * The body fields only the first ask carries: a reroll is asked for once.
 * The API counts a reroll when it receives one, so a later ask (a status
 * read, a start again) never carries it: it reads, joins or reuses the set
 * the first one made, and an API from before the jobs (which ignores the
 * flags) answers the set it has.
 */
const ASKED_ONCE = ['regenerate'] as const;

let sleep = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms));
let now = (): number => Date.now();

/** Tests: a clock that does not wait (null restores the real one). */
export function setAiStepClockForTests(clock: { sleep?: (ms: number) => Promise<void>; now?: () => number } | null): void {
  sleep = clock?.sleep ?? ((ms: number) => new Promise((resolve) => setTimeout(resolve, ms)));
  now = clock?.now ?? (() => Date.now());
}

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Body = { success?: boolean; error?: unknown; data?: any } | null | undefined;

function progressOf(v: unknown): AiStepProgress | null {
  if (!v || typeof v !== 'object') return null;
  const p = v as { phase?: unknown; done?: unknown; total?: unknown };
  if (typeof p.phase !== 'string' || !p.phase) return null;
  return {
    phase: p.phase,
    ...(typeof p.done === 'number' && Number.isFinite(p.done) ? { done: p.done } : {}),
    ...(typeof p.total === 'number' && Number.isFinite(p.total) ? { total: p.total } : {}),
  };
}

/** The API answered with its own error (5xx in its envelope): a status read asks again within the silence. */
function serverError(e: unknown): boolean {
  const status = (e as { response?: { status?: number } } | null)?.response?.status ?? 0;
  return status >= 500 && status < 600;
}

/**
 * Run one long AI step: start it (or join the job running for the session),
 * then ask how it stands until it is ready or the server says it failed.
 * Resolves with the step's data (as the synchronous call had it, a build
 * limit's card included); rejects with the transport's error for a refusal
 * (402, 403, 429...), AiStepFailedError, AiStepConnectionLostError or
 * AiStepStoppedError.
 */
export async function runAiStep<T>(
  transport: WizardTransport,
  path: string,
  body: Record<string, unknown>,
  words: AiStepWords,
  opts: AiStepOptions = {},
): Promise<T> {
  let mode: 'start' | 'poll' = 'start';
  let sendBody = body;
  const laterBody = Object.fromEntries(Object.entries(body).filter(([k]) => !(ASKED_ONCE as readonly string[]).includes(k)));
  // The API answered a start with a job (a later 'idle' means it lost it).
  let jobSeen = false;
  let restarted = false;
  let unansweredStarts = 0;
  let lastAnswerAt = now();

  // The page hidden, or frozen, since the last answer: paused by the phone, not cut off.
  let hiddenNow = page.hidden();
  let pausedSinceAnswer = hiddenNow;
  // How many times the page came back on screen, and what is waiting for that.
  let shownAgain = 0;
  let onShown: (() => void) | null = null;
  const stopWatching = page.watch(() => {
    if (page.hidden()) {
      hiddenNow = true;
      pausedSinceAnswer = true;
      return;
    }
    if (!hiddenNow) return;
    hiddenNow = false;
    shownAgain += 1;
    // Back on screen: the silence counts from now, and the wait asks at once.
    lastAnswerAt = now();
    onShown?.();
  });
  const paused = () => {
    pausedSinceAnswer = true;
    lastAnswerAt = now();
  };
  // A wait that ends early when the page comes back on screen.
  const nap = (ms: number) => new Promise<void>((resolve) => {
    let done = false;
    const wake = () => {
      if (done) return;
      done = true;
      if (onShown === wake) onShown = null;
      resolve();
    };
    onShown = wake;
    void sleep(ms).then(wake);
  });
  const stillWanted = () => {
    if (opts.stillWanted && !opts.stillWanted()) throw new AiStepStoppedError();
  };
  // Between two asks: the wait, then whether the answer is still wanted.
  // While the page is hidden nothing is asked (a phone pauses it anyway):
  // the wait goes on once it shows again.
  const pause = async () => {
    const before = now();
    await nap(AI_STEP_POLL_MS);
    if (now() - before > AI_STEP_POLL_MS + AI_STEP_FROZEN_GAP_MS) paused();
    if (page.hidden()) {
      while (page.hidden()) {
        stillWanted();
        await nap(AI_STEP_POLL_MS);
      }
      // Back on screen (said by its event, or only seen here): the silence counts from now.
      paused();
    }
    stillWanted();
  };
  // One ask; a request sent before the page was hidden is not waited for once it shows again.
  const ask = (call: WizardRequest) => new Promise<Body>((resolve, reject) => {
    const at = shownAgain;
    let settled = false;
    const settle = (then: () => void) => {
      if (settled) return;
      settled = true;
      if (onShown === check) onShown = null;
      then();
    };
    const check = () => { if (shownAgain !== at) settle(() => reject(SHOWN_AGAIN)); };
    onShown = check;
    let request: Promise<Body>;
    try {
      request = transport.request<Body>(call);
    } catch (e) {
      request = Promise.reject(e);
    }
    request.then((v) => settle(() => resolve(v)), (e) => settle(() => reject(e)));
  });

  try {
    for (;;) {
      const polling = mode === 'poll';
      const timeoutMs = polling ? AI_STEP_POLL_TIMEOUT_MS : AI_STEP_START_TIMEOUT_MS;
      const sentAt = now();
      const shownAtSend = shownAgain;
      let data: Body;
      try {
        data = await ask({
          method: 'POST',
          path,
          body: { ...sendBody, async: true, ...(polling ? { poll: true } : {}) },
          timeoutMs,
        });
      } catch (e) {
        sendBody = laterBody;
        // Back on screen with a request from before the pause: ask again at once, a status read.
        if (e === SHOWN_AGAIN) {
          mode = 'poll';
          continue;
        }
        const silent = noAnswer(e);
        // A refusal (402, 403, 429...) or a start the API itself failed: as before.
        if (!silent && !(polling && serverError(e))) throw e;
        if (page.hidden() || shownAgain !== shownAtSend || now() - sentAt > timeoutMs + AI_STEP_FROZEN_GAP_MS) {
          // Hidden or frozen while it waited: a paused page, not a dropped connection.
          paused();
        } else {
          if (!polling) unansweredStarts += 1;
          if (now() - lastAnswerAt >= AI_STEP_SILENCE_MS || unansweredStarts >= MAX_UNANSWERED_STARTS) {
            if (silent) throw new AiStepConnectionLostError(words.connectionLost);
            throw e;
          }
        }
        // The start may have reached the API: ask how it stands, never start twice.
        mode = 'poll';
        await pause();
        continue;
      }
      // Paused since the last answer (hidden, or frozen while this one waited).
      const afterPause = pausedSinceAnswer || now() - sentAt > timeoutMs + AI_STEP_FROZEN_GAP_MS;
      pausedSinceAnswer = page.hidden();
      lastAnswerAt = now();
      sendBody = laterBody;
      if (!data?.success) {
        throw userFacingError(typeof data?.error === 'string' && data.error.trim() ? data.error : API_COPY.somethingWrong);
      }
      const d = data.data;
      const state = d && typeof d === 'object' ? (d as { state?: unknown }).state : undefined;
      if (state === 'working') {
        jobSeen = true;
        opts.onProgress?.(progressOf((d as { job?: { progress?: unknown } }).job?.progress));
        opts.onWorking?.(d as Record<string, unknown>);
        mode = 'poll';
        await pause();
        continue;
      }
      if (state === 'failed') {
        const reason = typeof (d as { reason?: unknown }).reason === 'string' && (d as { reason: string }).reason ? (d as { reason: string }).reason : 'error';
        throw new AiStepFailedError(reason, reason === 'stalled' ? words.stalled : words.failed);
      }
      if (state === 'idle') {
        // A start is never answered idle: nothing to wait for.
        if (!polling) throw new AiStepFailedError('lost', words.lost);
        // No job there: the start never reached the API, or the API restarted
        // while it worked. Start again (once for a lost job), without a
        // reroll: it joins or reuses the set the API keeps. After a pause the
        // API may simply no longer keep the job (it keeps a finished one for
        // minutes): the same start reuses what it made, and is not counted.
        if (jobSeen) {
          if (!afterPause) {
            if (restarted) throw new AiStepFailedError('lost', words.lost);
            restarted = true;
          }
          jobSeen = false;
        }
        mode = 'start';
        continue;
      }
      // 'ready', or no state: an API from before the jobs, or a refusal card (build_limit).
      return d as T;
    }
  } finally {
    stopWatching();
  }
}
