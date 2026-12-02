
export { WizardApiError, isWizardApiError } from './host/types';
export type { WizardTransport, WizardRequest, WizardIdentity, DraftStore, WizardStorage, WizardLinkProps } from './host/types';

// ── helpers ──────────────────────────────────────────────────────────────
export * from './shared/errorMessage';
export * from './shared/requestProblem';
export * from './shared/operatorText';
export * from './shared/storeCurrencyCopy';
export * from './shared/productName';
export * from './shared/guidance';
export * from './shared/publishCopy';
export * from './shared/whatsappCountries';

// ── the api, on a host's transport ───────────────────────────────────────
export * from './api/onboarding';
export * from './api/aiStep';
export * from './api/storeCurrency';
export * from './api/businessIdea';
export * from './api/whatsappPrefs';

// ── the host's words inside /create, in the wizard's catalogs ────────────
// (the dashboard's save card and its sign-in with its consent line, the help button)
export {
  SAVE_CARD_COPY, SAVE_CARD_COPY_EN, HELP_CHAT_COPY, HELP_CHAT_COPY_EN,
  START_NOW_CONSENT_VERSION_V2, startNowConsentLine, startNowConsentVersion,
} from './host/hostWordsCopy';
export type { StartNowConsentLine } from './host/hostWordsCopy';

// ── components other screens draw ────────────────────────────────────────
export { WhyDisabled } from './shared/WhyDisabled';
export { StoreCurrencyDialog, StoreCurrencyDialogView, dialogButtons } from './shared/StoreCurrencyDialog';
export type { StoreCurrencyDialogProps } from './shared/StoreCurrencyDialog';
export {
  default as WhatsAppLinkCard,
  startingCountry,
  mintLinkQr,
  QrFallback,
  QR_FALLBACK_LABEL,
  QR_FALLBACK_HELP,
  QR_FALLBACK_FAILED,
} from './wizard/components/WhatsAppLinkCard';
export type { WhatsAppTransport } from './wizard/components/WhatsAppLinkCard';
export { default as BrowserFrame } from './wizard/components/Onboarding/BrowserFrame';
export type { BrowserFrameProps } from './wizard/components/Onboarding/BrowserFrame';
export { default as ScaledSiteFrame, ScaledViewport } from './wizard/components/Onboarding/ScaledSiteFrame';
export type { ScaledSiteFrameProps } from './wizard/components/Onboarding/ScaledSiteFrame';
export { OperatorPortrait } from './wizard/components/Onboarding/OperatorPortrait';
export type { OperatorState } from './wizard/components/Onboarding/OperatorPortrait';
export {
  setOperatorCatalog,
  getOperatorTitle,
  getOperatorSigil,
  getOperatorColor,
  getOperatorIntro,
  getOperatorIntroVariant,
} from './wizard/constants/operators';
export type { OperatorInfo } from './wizard/constants/operators';
export * from './wizard/utils/forecastEngine';
export type {
  BusinessPlanAssumptions,
  BusinessPlanStrategy,
  BusinessPlanMove,
  PlannedCatalogChoice,
} from './wizard/types/businessPlan';
export { default as PublishOutcomePanel, ProblemList } from './shared/PublishOutcomePanel';
export type { PublishOutcomePanelProps, PublishFixHandler } from './shared/PublishOutcomePanel';
