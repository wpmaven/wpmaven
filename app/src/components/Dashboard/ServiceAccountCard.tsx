import React, { useLayoutEffect, useRef, useState } from 'react';
import { GlassCard, Button } from '@yotako/webmaven-ui';
import { wpRest } from '../../services/wpRest';
import { siteBrand, type SiteBrand } from '../../utils/brand';
import { currentTier } from '../../utils/tier';
import { useServiceAccount } from '../../utils/serviceAccount';
import './serviceAccount.css';

/**
 * WPMaven makes its changes on the site through its own account
 * (the plugin's WebMaven_Service_Account). When an administrator removed it,
 * /status says service_account: 'missing' and every change is refused: the
 * administrator reads it, with one button that allows the account again
 * (POST webmaven_wp/v1/service-account). Nothing otherwise.
 *
 * It shows on every screen of the app (ServiceAccountFrame, around each
 * screen AuthGate draws once the site is connected), as a bar above the
 * screen: the setup screens too, not only Overview. In WordPress itself, the
 * plugin says it on the Users screen only (WebMaven_Admin's notice).
 */

/** The sentence, in the site's brand (WPMaven, the agency's name, or words that name nobody). */
export function missingText(b: SiteBrand = siteBrand()): string {
  if (b.mode === 'neutral') {
    return "You removed your team's account, so your team can't change anything on this site. Allow it again to let them.";
  }
  return `You removed ${b.name}'s account, so your team can't change anything on this site. Allow it again to let them.`;
}

/** The button's words. */
export function allowLabel(b: SiteBrand = siteBrand()): string {
  return b.mode === 'neutral' ? "Allow your team's account" : `Allow ${b.name}'s account`;
}

export const ALLOW_FAILED_TEXT = 'This could not be done. Reload the page and try again.';

/** Whether the signed-in administrator is told the account is missing. */
export function useAccountMissing(): boolean {
  const { status } = useServiceAccount();
  return currentTier() === 'owner' && status === 'missing';
}

/** 'card': a card in a screen's content; 'bar': the bar above a screen (ServiceAccountFrame). */
export default function ServiceAccountCard({ variant = 'card' }: { variant?: 'card' | 'bar' }) {
  const { setStatus: setServiceAccount } = useServiceAccount();
  const missing = useAccountMissing();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  if (!missing) return null;

  const allow = async () => {
    setBusy(true);
    setError(null);
    try {
      const answer = await wpRest.post<{ service_account?: string }>('webmaven_wp/v1/service-account');
      if (answer.data?.service_account === 'ok') {
        setServiceAccount('ok');
      } else {
        setError(ALLOW_FAILED_TEXT);
      }
    } catch {
      setError(ALLOW_FAILED_TEXT);
    } finally {
      setBusy(false);
    }
  };

  if (variant === 'bar') {
    return (
      <div className="wm-account-bar" role="status" data-testid="wm-service-account-missing">
        <span className="wm-account-bar__text">{missingText()}</span>
        <Button variant="primary" onClick={() => void allow()} disabled={busy} style={{ fontSize: 13, flex: 'none' }}>
          {allowLabel()}
        </Button>
        {error && (
          <span role="alert" className="wm-account-bar__error">
            {error}
          </span>
        )}
      </div>
    );
  }

  return (
    <GlassCard padding="16px 20px" style={{ marginBottom: 16 }}>
      <div data-testid="wm-service-account-missing" style={{ display: 'flex', flexDirection: 'column', alignItems: 'flex-start', gap: 12 }}>
        <p style={{ margin: 0, fontSize: 14, color: 'var(--text)', lineHeight: 1.5 }}>{missingText()}</p>
        <Button variant="primary" onClick={() => void allow()} disabled={busy} style={{ fontSize: 13 }}>
          {allowLabel()}
        </Button>
        {error && (
          <p role="alert" style={{ margin: 0, fontSize: 13, color: 'var(--rose)' }}>
            {error}
          </p>
        )}
      </div>
    </GlassCard>
  );
}

/**
 * Every screen of the app once the site is connected: while the account is
 * missing, the bar above the screen, never over it (the screen takes the
 * height left under it, through --wm-app-height). The same elements with the
 * bar or without it, so the screen below never mounts again when it comes or
 * goes.
 */
export function ServiceAccountFrame({ children }: { children: React.ReactNode }) {
  const on = useAccountMissing();
  const barRef = useRef<HTMLDivElement>(null);
  const [barHeight, setBarHeight] = useState(0);

  useLayoutEffect(() => {
    const bar = barRef.current;
    if (!on || !bar) {
      setBarHeight(0);
      return undefined;
    }
    const measure = () => setBarHeight(Math.ceil(bar.getBoundingClientRect().height));
    measure();
    if (typeof ResizeObserver === 'undefined') return undefined;
    const watch = new ResizeObserver(measure);
    watch.observe(bar);
    return () => watch.disconnect();
  }, [on]);

  const style = on ? ({ '--wm-account-bar-height': `${barHeight}px` } as React.CSSProperties) : undefined;
  return (
    <div className={on ? 'wm-account-frame wm-account-frame--on' : 'wm-account-frame'} style={style}>
      {on && (
        <div className="wm-account-frame__bar" ref={barRef}>
          <ServiceAccountCard variant="bar" />
        </div>
      )}
      <div className="wm-account-frame__app">{children}</div>
    </div>
  );
}
