/**
 * The style step before the mockups (StyleWaysIn.tsx): the Web Designer asks
 * whether to surprise the visitor with a few looks or to pick the look
 * together. Picking is two screens: a feel, chosen on a grid of nine squares
 * (three levels of energy by three levels of formality), then sample styles to
 * like, three at most; the three mockups are then made from the liked ones.
 * Also the header's line on each of these screens and what the step says when
 * the styles cannot be shown or saved. French in i18n/fr.json, namespace
 * "styleWays".
 */
import { localized } from '@yotako/webmaven-ui';

export const STYLE_WAYS_COPY_EN = {
  /** The Web Designer speaks, in the first person, before any mockup exists. */
  modeLede: 'Before I sketch anything: shall I surprise you with a few looks, or shall we pick the feel together? Picking takes a minute, and the mockups start from what you like.',
  /** The header's line on the designer's question. */
  modeHead: 'Let the designer surprise you, or pick the feel together.',
  /** The first choice's title: the visitor speaks to the designer. */
  surpriseTitle: 'Surprise me',
  /** Under the first choice's title. */
  surpriseSub: 'The designer explores a few looks for you.',
  /** The first choice's button. */
  surpriseCta: 'See the looks',
  /** The second choice's title: the visitor speaks to the designer. */
  guidedTitle: "Let's pick it together",
  /** Under the second choice's title. */
  guidedSub: 'Choose a feel and up to three styles you like. Your three mockups start from them.',
  /** The second choice's button. */
  guidedCta: 'Pick the feel',
  /** A link under the picking screens: stop picking, the designer chooses. The visitor speaks. */
  surpriseInstead: 'Surprise me instead',

  /** The Web Designer speaks, above the grid of nine squares. */
  vibeLede: 'How should your site feel? Pick the square closest to it. Not sure is fine too.',
  /** The header's line above the grid. */
  vibeHead: 'How should your site feel?',
  /** The grid's name, read by a screen reader. */
  vibeGroup: 'How your site should feel',
  energy: {
    /** A row of the grid, the site's energy: the quietest. One short adjective, as a label. */
    calm: 'Calm',
    /** A row of the grid, the site's energy: the middle one. One short adjective, as a label. */
    lively: 'Lively',
    /** A row of the grid, the site's energy: the strongest (a site that dares, never "bold type"). One short adjective, as a label. */
    loud: 'Bold',
  },
  register: {
    /** A column of the grid, the site's tone: the most formal. One short adjective, as a label. */
    formal: 'Formal',
    /** A column of the grid, the site's tone: between formal and casual. One short adjective, as a label. */
    neutral: 'Balanced',
    /** A column of the grid, the site's tone: relaxed, friendly. One short adjective, as a label. */
    casual: 'Casual',
  },
  /** A square's name: {0} its row's adjective, {1} its column's in small letters ("Calm, formal"). Only the sign between them is the language's. */
  vibeName: (energy: string, register: string) => `${energy}, ${register}`,
  /** The grid's main button: go on with the chosen square. The visitor speaks. */
  showStyles: 'Show me styles',
  /** The grid's other button: no square chosen. The visitor speaks. */
  showMix: 'Not sure, show me a mix',

  /** The Web Designer speaks, above the sample styles (cards with a heart). "Tap" is also a click. */
  tilesLede: 'Tap up to three styles you like. Each of your three mockups starts from one; with fewer, I make variations of them.',
  /** The header's line above the sample styles. */
  tilesHead: 'Tap the styles you like. One is enough.',
  /** The list of sample styles, named for a screen reader. */
  tilesList: 'Styles',
  /** A sample style, described for a screen reader: {0} an art movement or era, {1} what its colours come from, {2} a material, {3} and {4} two typefaces. {0}, {1} and {2} are English names. */
  tileLabel: (movement: string, palette: string, material: string, display: string, body: string) =>
    `${movement}, ${palette} colours, ${material}, set in ${display} and ${body}`,
  /** Before the photographers' names under a sample style. Ends with the colon. */
  photos: 'Photos:',
  sampleCta: {
    /** The sample button drawn on a style, for a business that sells products. Two words at most. */
    shop: 'Shop now',
    /** The sample button drawn on a style, for a business that takes bookings. Two words at most. */
    book: 'Book now',
    /** The sample button drawn on a style, for any other business. Short. */
    contact: 'Get in touch',
  },
  /** How many styles are liked so far: {0}, from 1 to {1}; {1} is the most (3). Write it so that it reads right for 1, 2 and 3, for instance "Styles picked: {0} of {1}." */
  picked: (count: number, max: number) => `${count} of ${max} styles picked.`,
  /** Follows the count when the most is reached: take a heart back to like another style. */
  unlikeOne: ' Unlike one to choose another.',
  /** Nothing liked yet. {0} is the most, 3. */
  pickUpTo: (max: number) => `Pick up to ${max} styles.`,
  /** A button: other sample styles; the liked ones stay. The visitor speaks. */
  showOthers: 'Show me others',
  /** The main button once a style is liked. The visitor speaks. */
  makeMockups: 'Make my three mockups',
  /** The main button while nothing is liked (it is off): what to do first. */
  likeFirst: 'Like a style to continue',
  /** The designer's line while the mockups are made from the liked styles. */
  buildingLede: 'Building your mockups from the styles you liked…',
  /** A link after a notice: ask for the styles again. */
  tryAgain: 'Try again',
  /** The sample styles could not be loaded. */
  showFailed: 'Could not show the styles. Try again.',
  /** The visitor's choice could not be saved. */
  saveFailed: 'Could not save your choice. Try again.',
} as const;

/** The same, in the page's language. */
export const STYLE_WAYS_COPY = localized(STYLE_WAYS_COPY_EN, 'styleWays');
