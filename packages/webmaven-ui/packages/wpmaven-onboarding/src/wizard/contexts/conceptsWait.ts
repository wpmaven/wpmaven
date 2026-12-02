/**
 * The style step's wait, slot by slot (2026-12-01).
 *
 * The three styles took about 90 seconds and arrived all together at the
 * end: the screen showed one spinner, and a visitor who put the phone down
 * for a moment came back to nothing new. An API that makes the styles one
 * after the other now says how far it got in every answer of the wait:
 *
 *   partial    { total: 3, concepts: [{ id, ready, name?, tagline?, imageUrl? }] },
 *              cumulative (a style once named or pictured stays so);
 *   startedAt  when the job started (an ISO date);
 *   estimate   { p50Sec, p90Sec }: how long the styles usually take.
 *
 * The step draws one slot per style from the first answer: a style with its
 * picture fills its slot, a style still being made keeps a placeholder (its
 * name as soon as its words are written), and the count says how many are
 * ready. An API from before says none of it: no slots, the wait as it was.
 *
 * Pure (no React): the context keeps the merged state, the step draws it.
 */
import { estimateOf, startedAtOf, type BuildEstimate } from './buildPace';

/** One style of the wait, as the slots draw it. */
export interface ConceptSlot {
  /** The style's id once the API told of it; null for a style it did not name yet. */
  id: string | null;
  /** Its picture is ready (or the API says it is done). */
  ready: boolean;
  /** Its name and line, model text, once written (drawn as plain words). */
  name: string | null;
  tagline: string | null;
  /** The picture's address, once ready. */
  image: string | null;
}

/** What one answer of the wait says. */
export interface ConceptsPartial {
  total: number;
  concepts: ConceptSlot[];
  startedAt: number | null;
  estimate: BuildEstimate | null;
}

/** The wait as the step shows it: every answer so far, merged. */
export interface ConceptsWait {
  /** How many styles are being made. */
  total: number;
  /** The styles the API told of, in the order it first named them; never reordered, never undone. */
  known: ConceptSlot[];
  startedAt: number | null;
  estimate: BuildEstimate | null;
}

/** More slots than this is not a style step's answer. */
export const MAX_CONCEPT_SLOTS = 6;
/** The slots when the API gives no total. */
const DEFAULT_TOTAL = 3;
/** A name or a line longer than this is cut (model text; the final card shows it whole). */
const MAX_TEXT = 140;

const text = (v: unknown): string | null => {
  if (typeof v !== 'string') return null;
  const t = v.trim();
  return t ? t.slice(0, MAX_TEXT) : null;
};

/**
 * A picture's address the page may load: a data URL of an image, an http(s)
 * address, or a path under the API's root ('/onboarding/...', as the
 * wizard's requests name them), made absolute by the transport. Anything
 * else is no picture.
 */
export function conceptImageOf(raw: unknown, apiUrl?: (path: string, query: Record<string, string>) => string): string | null {
  if (typeof raw !== 'string') return null;
  const v = raw.trim();
  if (!v) return null;
  if (/^data:image\/[a-z0-9.+-]+[;,]/i.test(v)) return v;
  if (/^https?:\/\/[^\s]+$/i.test(v)) return v;
  if (v.startsWith('/') && !v.startsWith('//') && apiUrl) {
    const q = v.indexOf('?');
    const path = q === -1 ? v : v.slice(0, q);
    const query = q === -1 ? {} : Object.fromEntries(new URLSearchParams(v.slice(q + 1)));
    try {
      const url = apiUrl(path, query);
      return typeof url === 'string' && url ? url : null;
    } catch {
      return null;
    }
  }
  return null;
}

/**
 * The partial of one answer of the wait (the answer's data: `partial` at its
 * top, or in its job), or null when it has none: an API from before, or
 * anything that is not that shape. `apiUrl` makes a picture's API path
 * absolute (the transport's ticketedUrl).
 */
export function conceptsPartialOf(data: unknown, apiUrl?: (path: string, query: Record<string, string>) => string): ConceptsPartial | null {
  if (!data || typeof data !== 'object') return null;
  const d = data as { partial?: unknown; job?: { partial?: unknown; startedAt?: unknown; estimate?: unknown } | null; startedAt?: unknown; estimate?: unknown };
  const job = d.job && typeof d.job === 'object' ? d.job : null;
  const raw = (d.partial ?? job?.partial) as { total?: unknown; concepts?: unknown } | null | undefined;
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
  const list = Array.isArray(raw.concepts) ? raw.concepts : [];
  const seen = new Set<string>();
  const concepts: ConceptSlot[] = [];
  for (const c of list) {
    if (!c || typeof c !== 'object') continue;
    const o = c as { id?: unknown; ready?: unknown; name?: unknown; tagline?: unknown; imageUrl?: unknown; image?: unknown };
    const id = typeof o.id === 'string' && o.id.trim() ? o.id.trim() : null;
    if (!id || seen.has(id)) continue;
    seen.add(id);
    const image = conceptImageOf(o.imageUrl ?? o.image, apiUrl);
    concepts.push({ id, ready: o.ready === true || image !== null, name: text(o.name), tagline: text(o.tagline), image });
    if (concepts.length >= MAX_CONCEPT_SLOTS) break;
  }
  const given = typeof raw.total === 'number' && Number.isFinite(raw.total) ? Math.round(raw.total) : 0;
  const total = Math.min(MAX_CONCEPT_SLOTS, Math.max(given > 0 ? given : DEFAULT_TOTAL, concepts.length, 1));
  return {
    total,
    concepts,
    startedAt: startedAtOf(d.startedAt) ?? startedAtOf(job?.startedAt),
    estimate: estimateOf(d.estimate) ?? estimateOf(job?.estimate),
  };
}

/**
 * The wait with one more answer. Each style keeps the place it was first
 * named in; a ready style stays ready with its picture, and a name or a
 * picture once known stays when a later answer leaves it out (a newer one
 * replaces it). New styles come after the known ones. An answer that shares
 * no style with the known ones is another set (the API made new ones): the
 * wait starts over from it, since the old pictures will not be offered.
 */
export function mergeConceptsWait(prev: ConceptsWait | null, next: ConceptsPartial): ConceptsWait {
  const incoming = new Map(next.concepts.map((c) => [c.id as string, c]));
  const before = prev?.known ?? [];
  const another = before.length > 0 && next.concepts.length > 0 && !before.some((c) => incoming.has(c.id as string));
  const base = another ? [] : before;
  const known: ConceptSlot[] = base.map((old) => {
    const n = incoming.get(old.id as string);
    if (!n) return old;
    return {
      id: old.id,
      ready: old.ready || n.ready,
      name: n.name ?? old.name,
      tagline: n.tagline ?? old.tagline,
      image: n.image ?? old.image,
    };
  });
  const placed = new Set(known.map((c) => c.id));
  for (const c of next.concepts) if (!placed.has(c.id)) known.push(c);
  const trimmed = known.slice(0, MAX_CONCEPT_SLOTS);
  return {
    total: Math.min(MAX_CONCEPT_SLOTS, Math.max(next.total, trimmed.length, 1)),
    known: trimmed,
    startedAt: next.startedAt ?? (another ? null : prev?.startedAt ?? null),
    estimate: next.estimate ?? prev?.estimate ?? null,
  };
}

/** The slots on screen, in order: the styles told of, then a placeholder for each still to come, up to the total. */
export function conceptSlotsOf(wait: ConceptsWait): ConceptSlot[] {
  const out = [...wait.known];
  while (out.length < wait.total) out.push({ id: null, ready: false, name: null, tagline: null, image: null });
  return out;
}

/** How many styles are ready: the count above the slots. */
export function readyCountOf(wait: ConceptsWait): number {
  return wait.known.filter((c) => c.ready).length;
}
