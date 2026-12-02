import { useEffect, useRef } from 'react';
import { getLanguage } from '@yotako/webmaven-ui';
import { useHost } from '../../host/HostContext';

// Cloudflare Turnstile widget — the bot gate in front of the anonymous
// onboarding's paid generation (strategy doc 22.7). Renders ONLY when the
// host asks for it (humanCheck 'turnstile', with its site key: the
// dashboard's anonymous draft); a site builds as the site principal and never
// loads the script (the API skips verification too when its secret is
// absent). Most humans see nothing or a brief inline "verifying" flicker.

declare global {
  interface Window {
    turnstile?: {
      render: (el: HTMLElement, opts: Record<string, unknown>) => string;
      remove: (id: string) => void;
      reset: (id: string) => void;
    };
  }
}

/**
 * Where the check stands, as the widget tells it (1468 a: a visitor
 * was refused three times and nobody could say why). The wizard waits on it,
 * says the right thing and reports why a check did not finish:
 *  - script_loading: the check's script is still on its way;
 *  - checking: the check runs, no answer yet;
 *  - ready: an answer (the token) is in hand;
 *  - challenge: the check shows the visitor a challenge to finish;
 *  - script_blocked: the script did not load (a blocker, a network that refuses it);
 *  - error: the check reported an error (its own code);
 *  - expired: the answer expired before it was sent;
 *  - timeout: the challenge was not finished in time;
 *  - unsupported: the check does not run in this browser.
 */
export type HumanCheckWidgetState =
  | { kind: 'script_loading' }
  | { kind: 'checking' }
  | { kind: 'ready' }
  | { kind: 'challenge' }
  | { kind: 'script_blocked' }
  | { kind: 'error'; code: string | null }
  | { kind: 'expired' }
  | { kind: 'timeout' }
  | { kind: 'unsupported' };

const SCRIPT_SRC = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
let scriptLoading: Promise<void> | null = null;
let scriptFailed = false;

/**
 * The script, once per page. A load that failed (a blocker, the network) is
 * tried again when the check is run again (`again`): its tag is taken out and
 * a new one goes in.
 */
function loadScript(again = false): Promise<void> {
  if (window.turnstile) return Promise.resolve();
  if (again && scriptFailed) {
    scriptLoading = null;
    scriptFailed = false;
    document.querySelectorAll(`script[src="${SCRIPT_SRC}"]`).forEach((el) => el.remove());
  }
  if (!scriptLoading) {
    scriptLoading = new Promise((resolve, reject) => {
      const s = document.createElement('script');
      s.src = SCRIPT_SRC;
      s.async = true;
      s.onload = () => resolve();
      s.onerror = () => {
        scriptFailed = true;
        reject(new Error('Turnstile script failed to load'));
      };
      document.head.appendChild(s);
    });
  }
  return scriptLoading;
}

/** The widget's own error code, as text, when it gave one. */
function codeOf(raw: unknown): string | null {
  if (typeof raw === 'number' && Number.isFinite(raw)) return String(raw);
  if (typeof raw === 'string' && /^[A-Za-z0-9_-]{1,24}$/.test(raw)) return raw;
  return null;
}

export default function TurnstileWidget({ onToken, onState, resetKey = 0 }: {
  onToken: (token: string | null) => void;
  /** Where the check stands (HumanCheckWidgetState), each time it moves. */
  onState?: (state: HumanCheckWidgetState) => void;
  /** Bump to throw the current token away and run a fresh check (the
   *  "Try again" after the API turned a request away as not human, and the
   *  wizard's own second try). A script that did not load is loaded again. */
  resetKey?: number;
}) {
  const { humanCheck } = useHost();
  const TURNSTILE_SITE_KEY = humanCheck.kind === 'turnstile' && humanCheck.siteKey ? humanCheck.siteKey : null;
  const ref = useRef<HTMLDivElement>(null);
  const widgetIdRef = useRef<string | null>(null);
  // The latest callbacks, for the widget's own callbacks (rendered once).
  const onTokenRef = useRef(onToken);
  onTokenRef.current = onToken;
  const onStateRef = useRef(onState);
  onStateRef.current = onState;
  const tell = (state: HumanCheckWidgetState) => onStateRef.current?.(state);
  // Whether this mount is still on the page (the async script load may land after it left).
  const disposedRef = useRef(false);

  /** Load the script (again, after a failed load) and draw the widget, when none is drawn. */
  const draw = (again: boolean) => {
    if (!TURNSTILE_SITE_KEY || !ref.current) return;
    if (!window.turnstile) tell({ kind: 'script_loading' });
    loadScript(again)
      .then(() => {
        if (disposedRef.current || !ref.current || !window.turnstile || widgetIdRef.current) return;
        tell({ kind: 'checking' });
        widgetIdRef.current = window.turnstile.render(ref.current, {
          sitekey: TURNSTILE_SITE_KEY,
          callback: (token: string) => { onTokenRef.current(token); tell({ kind: 'ready' }); },
          'expired-callback': () => { onTokenRef.current(null); tell({ kind: 'expired' }); },
          'error-callback': (code?: unknown) => { onTokenRef.current(null); tell({ kind: 'error', code: codeOf(code) }); },
          'timeout-callback': () => { onTokenRef.current(null); tell({ kind: 'timeout' }); },
          'unsupported-callback': () => tell({ kind: 'unsupported' }),
          'before-interactive-callback': () => tell({ kind: 'challenge' }),
          'after-interactive-callback': () => tell({ kind: 'checking' }),
          'refresh-expired': 'auto',
          appearance: 'interaction-only', // invisible unless a challenge is needed
          // A challenge, when one shows, speaks the page's language; an English page keeps the widget's own choice.
          ...(getLanguage() !== 'en' ? { language: getLanguage() } : {}),
        });
      })
      .catch(() => {
        if (disposedRef.current) return;
        onTokenRef.current(null);
        tell({ kind: 'script_blocked' });
      });
  };

  useEffect(() => {
    if (!resetKey) return;
    onToken(null);
    if (widgetIdRef.current && window.turnstile) {
      tell({ kind: 'checking' });
      try { window.turnstile.reset(widgetIdRef.current); } catch { /* re-rendered below on remount */ }
    } else {
      // Never drawn: the script did not load, or is still loading. Load it again.
      draw(true);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [resetKey]);

  // StrictMode note: the double-invoked effect must be fully symmetric — the
  // async script load means a once-only ref guard would let the FIRST (already
  // cleaned-up) instance swallow the render and block the second. Each effect
  // instance renders if (and only if) no widget currently exists.
  useEffect(() => {
    if (!TURNSTILE_SITE_KEY || !ref.current) return;
    disposedRef.current = false;
    draw(false);
    return () => {
      disposedRef.current = true;
      if (widgetIdRef.current && window.turnstile) {
        try { window.turnstile.remove(widgetIdRef.current); } catch { /* gone */ }
        widgetIdRef.current = null;
      }
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  if (!TURNSTILE_SITE_KEY) return null;
  return <div ref={ref} style={{ minHeight: 0 }} />;
}
