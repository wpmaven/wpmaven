import type { StylePhase } from '../../types';
import { STYLE_WAYS_COPY } from './steps/styleWaysCopy';

/** The guided path's mockups are built on the liked styles, one each: three at most. */
export const MAX_STYLE_LIKES = 3;
/** How many style tiles a round shows: two full rows of three, three of two on a narrow screen. Never a tile alone on its row. */
export const STYLE_TILES_SHOWN = 6;

/**
 * The tiles on screen: the ones liked in earlier rounds first (a like can be
 * taken back for a better one), then the round's own, to STYLE_TILES_SHOWN in
 * all. They used to be added on top of the round's six, so one like and "Show
 * me others" left a seventh tile alone on its row with a hole beside it.
 */
export function tilesOnScreen<T extends { id: string }>(liked: ReadonlyArray<T>, round: ReadonlyArray<T>, shown = STYLE_TILES_SHOWN): T[] {
  const kept = liked.filter((t) => !round.some((x) => x.id === t.id));
  return [...kept, ...round.slice(0, Math.max(0, shown - kept.length))];
}

const ENTITIES: Record<string, string> = { amp: '&', quot: '"', apos: "'", lt: '<', gt: '>', nbsp: ' ' };
/**
 * A photo's credit as a person reads it. The pictures' authors come from the
 * source's own page (Wikimedia Commons mostly) as they are written there: with
 * HTML entities ("Zuber &amp; Cie"), a file name in front ("Prism_by_X.jpg :
 * X"), a user page's address, "( talk )" links, or a paragraph about how the
 * picture was retouched. The licence, after the last comma, is kept whole.
 */
export function tidyCredit(raw: string | null | undefined): string {
  let t = String(raw || '');
  t = t.replace(/&#(\d+);/g, (_, n) => String.fromCodePoint(Number(n))).replace(/&#x([0-9a-f]+);/gi, (_, n) => String.fromCodePoint(parseInt(n, 16)))
    .replace(/&([a-z]+);/gi, (m, n) => ENTITIES[n.toLowerCase()] ?? m);
  const cut = t.lastIndexOf(', ');
  let author = cut > 0 ? t.slice(0, cut) : t;
  const licence = cut > 0 ? t.slice(cut + 2).trim() : '';
  author = author
    .replace(/https?:\/\/\S*?(?:User:|\/)([^\/\s:]+)(?=\s|$)/gi, '$1') // a user page's address: the user
    .replace(/\b[a-z]{2,3}:User:/gi, '').replace(/\bUser:/gi, '')
    .replace(/\S+\.(?:jpe?g|png|tiff?|webp|svg|gif|pdf)\s*:?/gi, ' ') // a file name is no author
    .replace(/\(\s*talk(?:\s*\/\s*email)?\s*\)/gi, ' ')
    .replace(/\bThis is a retouched picture[\s\S]*$/i, ' ')
    .replace(/(?:\s*\/\s*n\/a)+\s*$/i, ' ')
    .replace(/_/g, ' ').replace(/\s+/g, ' ').replace(/^[\s:;,\/-]+|[\s:;,\/-]+$/g, '');
  if (author.length > 60) author = `${author.slice(0, 60).replace(/\s+\S*$/, '')}…`;
  return [author, licence].filter(Boolean).join(', ');
}

/**
 * Where Back goes from a screen of the style step, or null when it leaves
 * the step. The mockups return to the tiles when the owner picked them, else
 * to the designer's question; the tiles return to the feel, the feel to the
 * question.
 */
export function stylePhaseBefore(phase: StylePhase, mode: 'surprise' | 'guided' | null): StylePhase | null {
  if (phase === 'concepts') return mode === 'guided' ? 'tiles' : 'mode';
  if (phase === 'tiles') return 'vibe';
  if (phase === 'vibe') return 'mode';
  return null;
}

/** The sample button a style tile shows, in the business's own terms. */
export function tileCtaFor(analysis: { siteType?: string | null; earningModel?: string | null } | null | undefined): string {
  if (analysis?.siteType === 'ecommerce' || analysis?.earningModel === 'products') return STYLE_WAYS_COPY.sampleCta.shop;
  if (analysis?.earningModel === 'bookings') return STYLE_WAYS_COPY.sampleCta.book;
  return STYLE_WAYS_COPY.sampleCta.contact;
}
