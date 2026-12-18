// Targeted mutation tests for the Club retry/idempotency and error-mapping
// rules. Each mutant applies ONE exact source edit, runs the Club test suite
// and must make it FAIL. Sources are restored in `finally` and verified by
// SHA-256 at the end. Line endings (LF/CRLF) are handled transparently.
// CI runs it as two independent shards (see the driver at the bottom of this file).
import { spawn, spawnSync } from "node:child_process";
import { createHash } from "node:crypto";
import { readFileSync, writeFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { assertUniqueIds, classifyRun, evidenceLine, parseShard, summarize, validatePlan, verifyPartition } from "./mutation-shard.mjs";

const appDir = join(dirname(fileURLToPath(import.meta.url)), "..");
const src = (f) => join(appDir, "src", f.includes("/") ? f : `club/${f}`);

const mutants = [
  {
    id: "F1-new-uuid-on-every-retry",
    file: "redemptionIntent.ts",
    search: "      return open;\n",
    replace: "      this.intent = { ...payload, requestId: this.makeId(), attempts: 0 };\n      return this.intent;\n",
  },
  {
    id: "F2-network-error-closes-intent",
    file: "errors.ts",
    search: '  "network_error",\n  "invalid_response",\n  "server_error",',
    replace: '  "invalid_response",\n  "server_error",',
  },
  {
    id: "F3-server-error-closes-intent",
    file: "errors.ts",
    search: '  "invalid_response",\n  "server_error",\n  "rate_limited",',
    replace: '  "invalid_response",\n  "rate_limited",',
  },
  {
    id: "F4-coffee-change-reuses-old-id",
    file: "redemptionIntent.ts",
    search: " &&\n      open.coffeeCode === payload.coffeeCode",
    replace: "",
  },
  {
    id: "F5-member-reset-is-noop",
    file: "redemptionIntent.ts",
    search: "  reset(): void {\n    this.intent = null;\n  }",
    replace: "  reset(): void {\n  }",
  },
  {
    id: "F6-details-not-mapped-to-camelCase",
    file: "restClubService.ts",
    search: "if (isInstant(raw.redeemed_at)) details.redeemedAt = raw.redeemed_at;",
    replace: "if (isInstant(raw.redeemedAt)) details.redeemedAt = raw.redeemedAt;",
  },
  {
    id: "F7-bare-404-treated-as-member-not-found",
    file: "restClubService.ts",
    search: '  return clubError("invalid_response", undefined, status);\n}',
    replace: '  return clubError(status === 404 ? "member_not_found" : "invalid_response", undefined, status);\n}',
  },
  {
    id: "F8-ignore-status-envelope-consistency",
    file: "restClubService.ts",
    search: "EXPECTED_STATUS[envelope.code](status)",
    replace: "true",
  },
  {
    id: "F9-show-server-message",
    file: "restClubService.ts",
    search: "return new ClubApiError(envelope.code, CLUB_ERROR_MESSAGES[envelope.code], details, status);",
    replace: "return new ClubApiError(envelope.code, String(envelope.message), details, status);",
  },
  {
    id: "F10-skip-request-id-echo-check",
    file: "restClubService.ts",
    search: " || request_id !== request.requestId",
    replace: "",
  },
  {
    id: "F11-accept-naive-timestamps",
    file: "restClubService.ts",
    search: "(?:Z|[+-]\\d{2}:\\d{2})$/;",
    replace: "(?:Z|[+-]\\d{2}:\\d{2})?$/;",
  },
  {
    id: "F12-transport-error-not-mapped",
    file: "restClubService.ts",
    search: '      throw clubError("network_error");',
    replace: '      throw new Error("network down");',
  },
  {
    id: "F13-business-date-in-utc",
    file: "format.ts",
    search: "    timeZone: BUSINESS_TIME_ZONE,\n    year:",
    replace: '    timeZone: "UTC",\n    year:',
  },
  {
    id: "F14-mock-ignores-idempotency-conflict",
    file: "clubService.ts",
    search: '        throw clubError("idempotency_key_reused");',
    replace: "        return outcomeFrom(previous, requestId, true);",
  },
  {
    id: "F15-mock-allows-second-coffee-per-day",
    file: "clubService.ts",
    search: "      if (winner) {",
    replace: "      if (winner && false) {",
  },
  {
    id: "F16-unknown-throwable-closes-intent",
    file: "errors.ts",
    search: "return !(err instanceof ClubApiError) || RETRY_SAME_INTENT.has(err.code);",
    replace: "return err instanceof ClubApiError && RETRY_SAME_INTENT.has(err.code);",
  },
  // Task 1C-D: real staff app (/club-admin/).
  {
    id: "S1-idle-lock-boundary-off-by-one",
    file: "staff/idleLock.ts",
    search: "if (!this.locked && this.clock.now() - this.last >= this.timeoutMs) {",
    replace: "if (!this.locked && this.clock.now() - this.last > this.timeoutMs) {",
  },
  {
    id: "S2-idle-lock-bypassed",
    file: "staff/idleLock.ts",
    search: "    if (!this.locked && this.clock.now() - this.last >= this.timeoutMs) {\n      this.lock();\n    }\n",
    replace: "",
  },
  {
    id: "S3-late-touch-revives-expired-session",
    file: "staff/idleLock.ts",
    search: "    if (this.check()) return; // interaction after the deadline cannot revive the session\n",
    replace: "",
  },
  {
    id: "S4-mousemove-counts-as-activity",
    file: "staff/idleLock.ts",
    search: '["pointerdown", "keydown", "touchstart", "wheel"] as const;',
    replace: '["pointerdown", "keydown", "touchstart", "wheel", "mousemove", "scroll", "focus", "visibilitychange", "pageshow"] as const;',
  },
  {
    id: "S5-stale-responses-not-discarded",
    file: "staff/staffController.ts",
    search: "    this.epoch++;\n",
    replace: "",
  },
  {
    id: "S6-reload-bypasses-lock",
    file: "staff/staffController.ts",
    search: 'if (ref !== "" && marker === ref) {',
    replace: "if (false) {",
  },
  {
    id: "S7-lock-keeps-server-session",
    file: "staff/staffController.ts",
    search: "        await this.deps.api.endSession();\n",
    replace: "",
  },
  {
    id: "S8-unlock-in-place-without-login",
    file: "staff/staffController.ts",
    search: "    this.deps.navigate(this.deps.config.loginUrl);\n",
    replace: "    this.setState({ phase: \"loading\" });\n",
  },
  {
    id: "S9-refreshed-nonce-ignored",
    file: "staff/staffApi.ts",
    search: '    nonce.update(res.headers.get("X-WP-Nonce"));\n',
    replace: "",
  },
  {
    id: "S10-cross-origin-config-accepted",
    file: "staff/config.ts",
    search: "    if (url.origin !== origin) return null;\n",
    replace: "",
  },
  {
    id: "S11-staff-bundle-imports-mock",
    file: "staff/staffApi.ts",
    search: 'import { isValidNonce, type StaffConfig } from "./config";',
    replace: 'import { isValidNonce, type StaffConfig } from "./config";\nimport { mockClubService as __demo } from "../club/clubService";\nexport const __leak = __demo;',
  },
  {
    id: "S12-401-not-treated-as-expired",
    file: "staff/staffController.ts",
    search: 'if (error.kind === "unauthorized") {',
    replace: 'if (error.kind === "never") {',
  },
  {
    id: "S13-nonce-sent-cross-origin",
    file: "staff/staffApi.ts",
    search: '    if (url.origin !== origin) throw new StaffApiError("invalid_response");\n',
    replace: "",
  },
  {
    id: "S14-session-request-timeout-removed",
    file: "staff/staffApi.ts",
    search: "    const timer = timers.setTimeout(() => {\n      timedOut = true;\n      controller.abort();\n    }, timeoutMs);\n",
    replace: "    const timer = undefined;\n",
  },
  {
    id: "S15-sensitive-data-in-forbidden-offline",
    file: "staff/staffController.ts",
    search: "    if (!this.isReady) return false;\n",
    replace: "",
  },
  {
    id: "S16-protected-op-runs-when-not-ready",
    file: "staff/staffController.ts",
    search: '    if (!this.isReady) return { status: "stale" };\n    const result = await this.track(fn, () => this.isReady);',
    replace: "    const result = await this.track(fn, () => true);",
  },
  {
    id: "S17-late-private-response-restored",
    file: "staff/staffController.ts",
    search: '      if (epoch !== this.epoch || !stillValid()) return { status: "stale" };\n      return { status: "ok", value };',
    replace: '      return { status: "ok", value };',
  },
  {
    id: "S18-unknown-logout-reported-as-success",
    file: "staff/staffController.ts",
    search: "      } catch {\n        // Outcome unknown (or session possibly still alive): never claim it.\n",
    replace: "      } catch {\n        confirmed = true;\n",
  },
  {
    id: "S19-timeout-reported-as-network",
    file: "staff/staffApi.ts",
    search: '      if (timedOut) throw new StaffApiError("timeout");\n',
    replace: "",
  },
  // ---- Task 1D-C: protected 401/403 gate + latest-request-wins status checks
  {
    id: "S20-protected-auth-loss-ignored",
    file: "staff/staffController.ts",
    search: "    if (loss !== null) {",
    replace: "    if (false) {",
  },
  {
    id: "S21-protected-club-401-ignored",
    file: "staff/staffController.ts",
    search: "    if (error.code === \"unauthorized\" && error.httpStatus === 401) return \"unauthorized\";\n",
    replace: "",
  },
  {
    id: "S22-protected-club-403-ignored",
    file: "staff/staffController.ts",
    search: "    if (error.code === \"forbidden\" && error.httpStatus === 403) return \"forbidden\";\n",
    replace: "",
  },
  {
    id: "S23-409-treated-as-auth-failure",
    file: "staff/staffController.ts",
    search: "    if (error.code === \"forbidden\" && error.httpStatus === 403) return \"forbidden\";\n",
    replace: "    if (error.code === \"forbidden\" && error.httpStatus === 403) return \"forbidden\";\n    if (error.httpStatus === 409) return \"unauthorized\";\n",
  },
  {
    id: "S24-auth-loss-keeps-sensitive-data",
    file: "staff/staffController.ts",
    search: "    this.sensitive = null;\n",
    replace: "",
  },
  {
    id: "S25-older-status-success-overwrites-newer",
    file: "staff/staffController.ts",
    search: "      if (!superseded) this.setState({ phase: \"ready\", session: result.value });",
    replace: "      this.setState({ phase: \"ready\", session: result.value });",
  },
  {
    id: "S26-older-status-failure-overwrites-newer",
    file: "staff/staffController.ts",
    search: "      if (!superseded || authLossOf(result.error) !== null) this.handleError(result.error);",
    replace: "      this.handleError(result.error);",
  },
  {
    id: "S27-superseded-401-ignored",
    file: "staff/staffController.ts",
    search: "      if (!superseded || authLossOf(result.error) !== null) this.handleError(result.error);",
    replace: "      if (!superseded) this.handleError(result.error);",
  },
  {
    id: "S28-superseded-check-not-aborted",
    file: "staff/staffController.ts",
    search: "        this.statusRequest?.abort();\n",
    replace: "",
  },
  {
    id: "S29-untrusted-staff-error-without-status",
    file: "staff/staffController.ts",
    search: "    if (error.kind === \"unauthorized\" && error.status === 401) return \"unauthorized\";",
    replace: "    if (error.kind === \"unauthorized\") return \"unauthorized\";",
  },
  {
    id: "S30-client-made-club-error-trusted",
    file: "staff/staffController.ts",
    search: "    if (error.code === \"unauthorized\" && error.httpStatus === 401) return \"unauthorized\";",
    replace: "    if (error.code === \"unauthorized\") return \"unauthorized\";",
  },
  // ---- UI-01 design preview: routing, build gate, isolation -----------------
  {
    id: "U1-preview-prefix-match-captures-lookalikes",
    file: "./entryRoute.ts",
    search: "const CLUB_PREVIEW_PATH = /^\\/club-preview(?:\\/|$)/;",
    replace: "const CLUB_PREVIEW_PATH = /^\\/club-preview/;",
  },
  {
    id: "U2-club-prefix-checked-before-preview",
    file: "./entryRoute.ts",
    search: "  if (previewEnabled && isClubPreviewPath(pathname)) return \"club-preview\";\n  if (pathname.startsWith(\"/club\")) return \"club\";",
    replace: "  if (pathname.startsWith(\"/club\")) return \"club\";\n  if (previewEnabled && isClubPreviewPath(pathname)) return \"club-preview\";",
  },
  {
    id: "U3-preview-route-ignores-build-gate",
    file: "./entryRoute.ts",
    search: "  if (previewEnabled && isClubPreviewPath(pathname)) return \"club-preview\";",
    replace: "  if (isClubPreviewPath(pathname)) return \"club-preview\";",
  },
  {
    id: "U4-preview-built-into-vercel-production",
    file: "preview/buildFlag.ts",
    search: "  if (env.VERCEL_ENV === \"production\") return false;\n",
    replace: "",
  },
  {
    id: "U5-preview-code-not-gated-out-of-public-bundle",
    file: "./main.tsx",
    search: "const ClubPreviewApp = __EVC_CLUB_PREVIEW__\n  ? lazy(",
    replace: "const ClubPreviewApp = true\n  ? lazy(",
  },
  {
    id: "U6-preview-makes-network-call",
    file: "preview/ClubPreviewApp.tsx",
    search: "  const today = useMemo(() => athensToday(), []);",
    replace: "  const today = useMemo(() => athensToday(), []);\n  useEffect(() => { void fetch(\"/api/orders\"); }, []);",
  },
  {
    id: "U7-welcome-says-membership-lasts-30-days",
    file: "preview/clubWelcome.tsx",
    search: "Η συνδρομή ισχύει έναν ημερολογιακό μήνα και λήγει με ώρα Ελλάδας.",
    replace: "Πληρώνετε μία φορά για 30 ημέρες.",
  },
  {
    id: "U8-pass-renewal-says-30-days",
    file: "preview/CustomerSignature.tsx",
    search: "€ / ημερολογιακό μήνα",
    replace: "€ / 30 ημέρες",
  },
  {
    id: "U9-coffee-list-advertised-as-final",
    file: "preview/clubWelcome.tsx",
    search: 'title: "ενδεικτικές επιλογές", body: `Για παράδειγμα: ${COFFEES.map((c) => c.label).join(", ")}. Ο τελικός κατάλογος δεν έχει οριστικοποιηθεί.`',
    replace: 'title: "επιλογές", body: `${COFFEES.map((c) => c.label).join(", ")}.`',
  },
  {
    id: "U10-offer-payment-button-enabled",
    file: "preview/CustomerPreview.tsx",
    // Re-aimed CUSTOMER-01: the Offer takes an optional journey pay action; without it (design preview) it must stay disabled.
    // Round 18: the tooltip comes from PreviewCopyContext (previewCopy.ts).
    search: '<Btn tone="brass" disabled={!onPay} title={onPay || live ? undefined : copy?.paymentUnavailable}',
    replace: '<Btn tone="brass" disabled={false} title={onPay || live ? undefined : copy?.paymentUnavailable}',
  },
  {
    id: "U11-offer-says-30-days",
    file: "preview/CustomerPreview.tsx",
    search: '<span className="t-body text-[var(--milk)]/70">για έναν ημερολογιακό μήνα</span>',
    replace: '<span className="t-body text-[var(--milk)]/70">για 30 ημέρες</span>',
  },
  {
    id: "U12-today-coffee-list-not-illustrative",
    // Round 18: the preview's words moved to previewCopy.ts (preview-only).
    file: "preview/previewCopy.ts",
    search: 'coffeesTitle: "Ενδεικτικές επιλογές",',
    replace: 'coffeesTitle: "Επιλογές",',
  },
  {
    id: "U13-staff-confirm-drops-not-recorded-notice",
    file: "preview/StaffPreview.tsx",
    search: "Δεν καλείται κανένα API και δεν καταχωρείται εξαργύρωση.",
    replace: "Ο καφές καταχωρήθηκε.",
  },
  {
    id: "U14-sweetener-shown-without-sweetness",
    file: "preview/coffeeConfig.ts",
    search: '(g !== "sweetener" || (order.choices.sweetness !== undefined && order.choices.sweetness !== "none"))',
    replace: "true",
  },
  {
    id: "U15-coffee-change-keeps-incompatible-options",
    file: "preview/coffeeConfig.ts",
    search: "  return normalize({ ...order, coffee });",
    replace: "  return ({ ...order, coffee });",
  },
  {
    id: "U16-new-member-keeps-previous-order",
    file: "preview/coffeeConfig.ts",
    search: "      return action.memberId === state.memberId ? state : { memberId: action.memberId, order: EMPTY_ORDER };",
    replace: "      return { ...state, memberId: action.memberId };",
  },
  {
    id: "U17-required-choices-assumed",
    file: "preview/coffeeConfig.ts",
    search: ".filter((g) => GROUPS[g].required && order.choices[g] === undefined)",
    replace: ".filter((g) => false && GROUPS[g].required && order.choices[g] === undefined)",
  },
  {
    id: "U18-prefill-bypasses-normalisation",
    file: "preview/coffeeConfig.ts",
    search: "order: normalize({ coffee: action.order.coffee, choices: { ...action.order.choices }, extras: [...action.order.extras], quickNotes: [...action.order.quickNotes] })",
    replace: "order: { ...action.order }",
  },
  {
    id: "U19-continue-enabled-for-incomplete-order",
    file: "preview/StaffOrder.tsx",
    search: "disabled={!ready || busy} aria-busy",
    replace: "disabled={busy} aria-busy",
  },
  {
    id: "U21-cold-drinks-offered-hot-notes",
    file: "preview/coffeeConfig.ts",
    search: '(q.when === "hot" && !cold)',
    replace: '(q.when === "hot")',
  },
  {
    id: "U22-foam-notes-offered-everywhere",
    file: "preview/coffeeConfig.ts",
    search: '(q.when === "foam" && foam)',
    replace: '(q.when === "foam")',
  },
  {
    id: "U23-coffee-change-keeps-incompatible-quick-notes",
    file: "preview/coffeeConfig.ts",
    search: "resolveExclusive(order.quickNotes.filter((q) => allowedNotes.includes(q)))",
    replace: "resolveExclusive(order.quickNotes)",
  },
  {
    id: "U24-normalize-keeps-extra-keys-of-input",
    file: "preview/coffeeConfig.ts",
    search: "  return { coffee, choices, extras: order.extras.filter",
    replace: "  return { ...order, coffee, choices, extras: order.extras.filter",
  },
  {
    id: "U25-reducer-accepts-unknown-actions",
    file: "preview/coffeeConfig.ts",
    search: "      // Unknown actions (including any attempt to add text) change nothing.\n      return state;",
    replace: "      return { ...state, order: { ...state.order, ...(action as object) } as CoffeeOrder };",
  },
  {
    id: "U30-completeness-ignores-structured-choices",
    file: "preview/coffeeConfig.ts",
    search: "  return missing(order).length === 0;",
    replace: "  return true;",
  },
  {
    id: "U31-snapshot-carries-a-note-field",
    file: "preview/coffeeConfig.ts",
    search: ".map((q) => ({ id: q.id, label: q.label })) };",
    replace: ".map((q) => ({ id: q.id, label: q.label })), note: null } as RedemptionPreparationSnapshot;",
  },
  {
    id: "U32-summary-drops-quick-notes",
    file: "preview/coffeeConfig.ts",
    search: '  if (quickNoteLabels(order).length) rows.push(["Οδηγίες", quickNoteLabels(order).join(", ")]);',
    replace: "",
  },
  {
    id: "U33-configurator-renders-a-text-input",
    file: "preview/StaffOrder.tsx",
    search: '                  <div className="flex flex-wrap gap-2" aria-label="Γρήγορες οδηγίες για αυτόν τον καφέ">',
    replace: '                  <input aria-label="x" /><div className="flex flex-wrap gap-2" aria-label="Γρήγορες οδηγίες για αυτόν τον καφέ">',
  },
  {
    id: "U34-state-keeps-a-text-field",
    file: "preview/coffeeConfig.ts",
    search: "export const EMPTY_ORDER: CoffeeOrder = { coffee: null, choices: {}, extras: [], quickNotes: [] };",
    replace: 'export const EMPTY_ORDER: CoffeeOrder = { coffee: null, choices: {}, extras: [], quickNotes: [], note: "" } as CoffeeOrder;',
  },
  {
    id: "U26-inapplicable-quick-note-accepted",
    file: "preview/coffeeConfig.ts",
    search: "  if (!quickNotesFor(order.coffee).some((q) => q.id === id)) return order;\n",
    replace: "",
  },
  {
    id: "U27-toggle-allows-contradictory-temperatures",
    file: "preview/coffeeConfig.ts",
    search: ": resolveExclusive([...order.quickNotes, id]);",
    replace: ": [...order.quickNotes, id];",
  },
  {
    id: "U28-normalize-keeps-contradictory-temperatures",
    file: "preview/coffeeConfig.ts",
    search: "quickNotes: resolveExclusive(order.quickNotes.filter((q) => allowedNotes.includes(q)))",
    replace: "quickNotes: order.quickNotes.filter((q) => allowedNotes.includes(q))",
  },
  {
    id: "U29-lukewarm-not-in-temperature-group",
    file: "preview/coffeeConfig.ts",
    search: '{ id: "lukewarm", label: "χλιαρός", when: "hot", exclusive: "temperature" }',
    replace: '{ id: "lukewarm", label: "χλιαρός", when: "hot" }',
  },
  // UI-03C preparation contract (client mirror; shared vectors with PHP).
  {
    id: "V1-free-text-note-accepted",
    file: "preparationContract.ts",
    search: 'if ("note" in preparation && preparation.note !== null) return reject("invalid_preparation", "free_text_not_supported");',
    replace: "",
  },
  {
    id: "V2-modifiers-not-sorted",
    file: "preparationContract.ts",
    search: "modifiers: [...modifiers.entries()].sort((a, b) => byteOrder(a[0], b[0]))",
    replace: "modifiers: [...modifiers.entries()]",
  },
  {
    id: "V3-hidden-group-accepted",
    file: "preparationContract.ts",
    search: 'for (const [group] of parsed.modifiers) if (!visible.includes(group)) return reject("invalid_preparation", "hidden_group_present");',
    replace: "",
  },
  {
    id: "V4-temperature-notes-not-exclusive",
    file: "preparationContract.ts",
    search: 'if (sets.has(set)) return reject("invalid_preparation", "exclusive_conflict");',
    replace: "",
  },
  {
    id: "V5-quick-note-applicability-ignored",
    file: "preparationContract.ts",
    search: 'if (!coffee.quickNotes.includes(id)) return reject("invalid_preparation", "quick_note_not_applicable");',
    replace: "",
  },
  {
    id: "V6-catalogue-allows-free-text",
    file: "preparationContract.ts",
    search: 'if (typeof c.free_text_note !== "boolean") fail("free_text_note");',
    replace: "",
  },
  {
    id: "V7-hyphenated-ids-accepted",
    file: "preparationContract.ts",
    search: "export const ID_PATTERN = /^[a-z][a-z0-9_]{1,31}$/;",
    replace: "export const ID_PATTERN = /^[a-z][a-z0-9_-]{1,31}$/;",
  },
  {
    id: "V8-required-group-not-enforced",
    file: "preparationContract.ts",
    search: 'for (const id of visible) if (groups.get(id)!.required && !selections.has(id)) return reject("invalid_preparation", "required_missing");',
    replace: "",
  },
  {
    id: "V9-hot-note-allowed-on-cold-coffee",
    file: "preparationContract.ts",
    search: '(applies === "hot" && cr.temperature === "hot")',
    replace: '(applies === "hot")',
  },
  {
    id: "V10-catalogue-accepts-pricing",
    file: "preparationContract.ts",
    search: 'if (c.pricing_policy !== "undecided") fail("pricing_policy");',
    replace: "",
  },
  {
    id: "V11-label-counts-utf16-units",
    file: "preparationContract.ts",
    search: "return [...v].length <= MAX_LABEL_CODE_POINTS;",
    replace: "return v.length <= MAX_LABEL_CODE_POINTS;",
  },
  {
    id: "U20-summary-drops-extras",
    file: "preview/coffeeConfig.ts",
    search: '  if (order.extras.length) rows.push(["Επιπλέον", order.extras.map((e) => EXTRAS[e].label).join(", ")]);',
    replace: "",
  },
  // UI-03D.D staff redemption + handoff recovery state machine (R1-R28).
  {
    id: "R1-replay-reply-may-say-prepare",
    file: "staff/redemptionRecovery/wire.ts",
    search: "    if (instruction !== expected) return null;\n",
    replace: "",
  },
  {
    id: "R2-replay-state-offers-prepare",
    file: "staff/redemptionRecovery/machine.ts",
    search: "  return { phase: \"previously_recorded_unconfirmed\", intent, record, manuallyVerified: false };\n}",
    replace: "  return { phase: \"recorded_now\", intent, record, prepareAcknowledged: false };\n}",
  },
  {
    id: "R3-status-recovery-offers-prepare",
    file: "staff/redemptionRecovery/machine.ts",
    search: "        this.set({ phase: \"previously_recorded_unconfirmed\", intent, record: status.record, manuallyVerified: false });",
    replace: "        this.set({ phase: \"recorded_now\", intent, record: status.record, prepareAcknowledged: false });",
  },
  {
    id: "R4-unknown-outcome-lists-prepare",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    case \"redemption_unresolved\":\n      return [\"retry_redemption\", \"check_status\"];",
    replace: "    case \"redemption_unresolved\":\n      return [\"acknowledge_prepare\", \"retry_redemption\", \"check_status\"];",
  },
  {
    id: "R5-prepare-offered-outside-fresh-commit",
    file: "staff/redemptionRecovery/machine.ts",
    search: "  return s.phase === \"recorded_now\" && !s.prepareAcknowledged;",
    replace: "  return s.phase === \"recorded_now\" || s.phase === \"redemption_unresolved\";",
  },
  {
    id: "R6-unknown-reply-may-claim-consumption",
    file: "staff/redemptionRecovery/wire.ts",
    search: "    if (!nothingRecorded || consumed !== null || raw.retry_request_id !== sent.requestId) return null;",
    replace: "    if (raw.retry_request_id !== sent.requestId) return null;",
  },
  {
    id: "R7-redemption-retry-mints-new-id",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    // The earlier attempt may have committed: if this retry is blocked, it can never be abandoned.\n    return this.submitRedemption(s.intent, true);",
    replace: "    // The earlier attempt may have committed: if this retry is blocked, it can never be abandoned.\n    return this.submitRedemption({ ...s.intent, requestId: this.deps.newId() }, true);",
  },
  {
    id: "R8-resubmit-ignores-payload-binding",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (digest === null || digest !== s.intent.payloadSha256) return \"rejected\";",
    replace: "    if (digest === null) return \"rejected\";",
  },
  {
    id: "R9-handoff-retry-mints-new-id",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    return this.submitHandoff(s.intent, s.record, s.handoffIntent, true);",
    replace: "    return this.submitHandoff(s.intent, s.record, { ...s.handoffIntent, handoffRequestId: this.deps.newId() }, true);",
  },
  {
    id: "R10-handoff-reply-accepts-foreign-confirmation",
    file: "staff/redemptionRecovery/wire.ts",
    search: "    if (!ours || handoff.claim !== sent.claim) return null;",
    replace: "    if (handoff.claim !== sent.claim) return null;",
  },
  {
    id: "R11-already-confirmed-may-carry-our-id",
    file: "staff/redemptionRecovery/wire.ts",
    search: "      if (ours) return null;\n",
    replace: "",
  },
  {
    id: "R12-stale-reply-applied",
    file: "staff/redemptionRecovery/machine.ts",
    search: "  private current(op: number): boolean {\n    return op === this.seq;",
    replace: "  private current(op: number): boolean {\n    return op === op;",
  },
  {
    id: "R13-session-end-keeps-in-flight-ops",
    file: "staff/redemptionRecovery/machine.ts",
    search: "  private block(reason: BlockReason): void {\n    this.seq++;\n",
    replace: "  private block(reason: BlockReason): void {\n",
  },
  {
    id: "R14-known-confirmation-downgraded",
    file: "staff/redemptionRecovery/machine.ts",
    search: "        const handoff = status.handoff ?? (known && known.redemptionRequestId === intent.requestId ? known : null);",
    replace: "        const handoff = known === undefined ? null : status.handoff;",
  },
  {
    id: "R15-401-not-blocking",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (err.kind === \"unauthorized\") return \"unauthorized\";\n",
    replace: "",
  },
  {
    id: "R16-403-status-not-blocking",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      case \"forbidden\":\n        this.block(\"forbidden\");\n        return \"applied\";\n      case \"integrity_failure\":\n        this.payload = null;",
    replace: "      case \"forbidden\":\n        this.set(unresolvedAfterStatus(intent, handoffIntent, before, \"status_unavailable\"));\n        return \"applied\";\n      case \"integrity_failure\":\n        this.payload = null;",
  },
  {
    id: "R17-earlier-day-replay-parsed-as-today",
    file: "staff/redemptionRecovery/wire.ts",
    search: "    const expected = record.businessDate < today ? \"do_not_prepare_for_today\" : handoff ? \"do_not_prepare\" : \"verify_handoff\";",
    replace: "    const expected = handoff ? \"do_not_prepare\" : \"verify_handoff\";",
  },
  {
    id: "R18-earlier-day-status-treated-as-today",
    file: "staff/redemptionRecovery/machine.ts",
    search: "        if (!status.isCurrentBusinessDate) {",
    replace: "        if (false) {",
  },
  {
    id: "R19-earlier-day-replay-mapped-as-today",
    file: "staff/redemptionRecovery/machine.ts",
    search: "        this.set(recordedState(intent, reply.record, reply.instruction === \"do_not_prepare_for_today\", reply.handoff));",
    replace: "        this.set(recordedState(intent, reply.record, false, reply.handoff));",
  },
  {
    id: "R20-athens-date-of-instant-unchecked",
    file: "staff/redemptionRecovery/wire.ts",
    search: "  if (athensDateOfStamp(v.redeemed_at_utc) !== v.business_date) return null;\n",
    replace: "",
  },
  {
    id: "R21-unresolved-intent-abandonable",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (this.busy || (!neverSent && (s.phase !== \"recovery_required\" || (s.reason !== \"not_recorded\" && s.reason !== \"storage_corrupt\" && s.reason !== \"storage_outdated\")))) return \"rejected\";",
    replace: "    if (this.busy) return \"rejected\";",
  },
  {
    id: "R22-new-order-while-intent-open",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (this.state.phase !== \"idle\" || this.busy || !MEMBER_ID.test(memberId)) return \"rejected\";",
    replace: "    if (this.busy || !MEMBER_ID.test(memberId)) return \"rejected\";",
  },
  {
    id: "R23-session-binding-ignored",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (ctx.session_ref !== this.deps.sessionRef) {",
    replace: "    if (false) {",
  },
  {
    id: "R24-persisted-extra-keys-accepted",
    file: "staff/redemptionRecovery/machine.ts",
    search: "  if (keys.length !== PERSISTED_KEYS.length || !PERSISTED_KEYS.every((k) => keys.includes(k))) return null;\n",
    replace: "",
  },
  {
    id: "R25-lost-response-treated-as-failure",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    this.set({ phase: \"redemption_unresolved\", intent, reason: unresolvedOf(err) });",
    replace: "    this.forget();\n    this.set({ phase: \"redemption_refused\", intent, code: \"invalid_request\" });",
  },
  {
    id: "R28-unresolved-intent-finishable",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (!settled || this.busy) return \"rejected\";",
    replace: "    if (this.busy) return \"rejected\";",
  },
  {
    id: "R26-earlier-claim-may-carry-a-time",
    file: "staff/redemptionRecovery/wire.ts",
    search: "  } else if (at !== null || time !== \"not_recorded\") {",
    replace: "  } else if (time !== \"not_recorded\") {",
  },
  {
    id: "R27-handoff-double-tap-sent",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (this.busy || !HANDOFF_CLAIMS.includes(claim)) return \"rejected\";\n    const allowed = (s.phase === \"recorded_now\" && s.prepareAcknowledged) || (s.phase === \"previously_recorded_unconfirmed\" && s.manuallyVerified);",
    replace: "    if (!HANDOFF_CLAIMS.includes(claim)) return \"rejected\";\n    const allowed = (s.phase === \"recorded_now\" && s.prepareAcknowledged) || (s.phase === \"previously_recorded_unconfirmed\" && s.manuallyVerified) || s.phase === \"handoff_confirmation_pending\";",
  },
  // UI-04B pure-core hardening: manual verification + SHA-256 payload identity (W1-W10).
  {
    id: "W1-replay-handoff-without-manual-verification",
    file: "staff/redemptionRecovery/machine.ts",
    search: "(s.phase === \"previously_recorded_unconfirmed\" && s.manuallyVerified)",
    replace: "s.phase === \"previously_recorded_unconfirmed\"",
  },
  {
    id: "W2-status-read-marks-verified",
    file: "staff/redemptionRecovery/machine.ts",
    search: "        this.set({ phase: \"previously_recorded_unconfirmed\", intent, record: status.record, manuallyVerified: false });",
    replace: "        this.set({ phase: \"previously_recorded_unconfirmed\", intent, record: status.record, manuallyVerified: true });",
  },
  {
    id: "W3-verification-survives-unreadable-status",
    file: "staff/redemptionRecovery/machine.ts",
    search: "  if (before.phase === \"previously_recorded_unconfirmed\") return { ...before, manuallyVerified: false };",
    replace: "  if (before.phase === \"previously_recorded_unconfirmed\") return before;",
  },
  {
    id: "W4-unverified-replay-lists-handoff-actions",
    file: "staff/redemptionRecovery/machine.ts",
    search: "        : [\"confirm_manual_verification\", \"check_status\", \"finish\"];",
    replace: "        : [\"confirm_handed_now\", \"confirm_handed_earlier\", \"check_status\", \"finish\"];",
  },
  {
    id: "W5-malformed-digest-accepted",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      return typeof digest === \"string\" && SHA256_HEX.test(digest) ? digest : null;",
    replace: "      return typeof digest === \"string\" ? digest : null;",
  },
  {
    id: "W6-outdated-record-not-identified",
    file: "staff/redemptionRecovery/machine.ts",
    search: "  if (o.v === 1) return \"outdated\";\n",
    replace: "",
  },
  {
    id: "W7-retry-uses-callers-mutable-object",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    this.payload = frozen;\n    return this.submitRedemption({ memberId, requestId, payloadSha256: digest }, false);",
    replace: "    this.payload = payload;\n    return this.submitRedemption({ memberId, requestId, payloadSha256: digest }, false);",
  },
  {
    id: "W8-session-end-during-hashing-ignored",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (guard !== this.seq || this.state.phase !== \"idle\") return \"stale\";",
    replace: "    if (this.state.phase === \"submitting_redemption\") return \"stale\";",
  },
  {
    id: "W9-double-tap-during-hashing",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    this.busy = true;\n    const guard = this.seq;\n    const digest = await this.identityOf(frozen);\n    this.busy = false;\n    if (guard !== this.seq || this.state.phase !== \"idle\") return \"stale\";",
    replace: "    const guard = this.seq;\n    const digest = await this.identityOf(frozen);\n    this.busy = false;\n    if (guard !== this.seq || this.state.phase !== \"idle\") return \"stale\";",
  },
  {
    id: "W10-non-canonical-codes-accepted",
    file: "staff/redemptionRecovery/machine.ts",
    search: " || typeof o.coffeeCode !== \"string\" || !CODE.test(o.coffeeCode)) return null;",
    replace: " || typeof o.coffeeCode !== \"string\") return null;",
  },
  // UI-04G lookup / usual coffee parsers and HTTP reply classification (X1-X15).
  {
    id: "X1-forged-lookup-ref-accepted",
    file: "staff/redemptionRecovery/wire.ts",
    search: " || ref.length > 512 || !LOOKUP_REF.test(ref) ||",
    replace: " || ref.length > 512 ||",
  },
  {
    id: "X2-oversized-lookup-ref-accepted",
    file: "staff/redemptionRecovery/wire.ts",
    search: " || ref.length > 512 || !LOOKUP_REF",
    replace: " || !LOOKUP_REF",
  },
  {
    id: "X3-lookup-member-extra-fields",
    file: "staff/redemptionRecovery/wire.ts",
    search: "if (!isObj(member) || !hasKeys(member, [\"member_public_id\", \"lookup_ref\", \"lookup_ref_expires_at_utc\"])) return null;",
    replace: "if (!isObj(member)) return null;",
  },
  {
    id: "X4-lookup-refusal-with-member",
    file: "staff/redemptionRecovery/wire.ts",
    search: "  if (member !== null || typeof result",
    replace: "  if (typeof result",
  },
  {
    id: "X5-lookup-expiry-not-canonical",
    file: "staff/redemptionRecovery/wire.ts",
    search: " || !isUtcStamp(expires)) return null;",
    replace: ") return null;",
  },
  {
    id: "X6-usual-confirmed-order-accepted",
    file: "staff/redemptionRecovery/wire.ts",
    search: " || raw.confirmed_order !== false) return null;",
    replace: ") return null;",
  },
  {
    id: "X7-usual-basis-impossible",
    file: "staff/redemptionRecovery/wire.ts",
    search: " || (occurrences as number) > (considered as number)) return null;",
    replace: ") return null;",
  },
  {
    id: "X8-usual-modifier-codes-unchecked",
    file: "staff/redemptionRecovery/wire.ts",
    search: "typeof m.group !== \"string\" || !CODE.test(m.group) || typeof m.option !== \"string\" || !CODE.test(m.option) ||",
    replace: "typeof m.group !== \"string\" || typeof m.option !== \"string\" ||",
  },
  {
    id: "X9-usual-free-text-reason",
    file: "staff/redemptionRecovery/wire.ts",
    search: "USUAL_REASONS.includes(reason) ?",
    replace: "reason.length > 0 ?",
  },
  {
    id: "X10-error-envelope-routed-as-domain",
    file: "staff/redemptionRecovery/wire.ts",
    search: "if (isObj(body) && !(\"error\" in body) && ",
    replace: "if (isObj(body) && ",
  },
  {
    id: "X11-unknown-error-code-borrows-auth-status",
    file: "staff/redemptionRecovery/wire.ts",
    search: "if (code === \"unauthorized\" || (code === null && status === 401))",
    replace: "if (code === \"unauthorized\" || status === 401)",
  },
  {
    id: "X12-rate-limit-reported-unavailable",
    file: "staff/redemptionRecovery/wire.ts",
    search: "(code === null && status === 429)) return { kind: \"transport\", failure: \"rate_limited\" };",
    replace: "(code === null && status === 429)) return { kind: \"transport\", failure: \"unavailable\" };",
  },
  {
    id: "X13-contradictory-status-routed-as-domain",
    file: "staff/redemptionRecovery/wire.ts",
    search: "return map[key] === status ? { kind: \"domain\", body } : { kind: \"transport\", failure: \"unavailable\" };",
    replace: "return { kind: \"domain\", body };",
  },
  {
    id: "X14-usual-suggestion-with-reason",
    file: "staff/redemptionRecovery/wire.ts",
    search: "    if (reason !== null || !isObj(s) || !hasKeys(s, [\"catalogue_version\"",
    replace: "    if (!isObj(s) || !hasKeys(s, [\"catalogue_version\"",
  },
  {
    id: "X15-no-suggestion-carrying-suggestion",
    file: "staff/redemptionRecovery/wire.ts",
    search: "  if (s !== null) return null;\n  if (result === \"no_suggestion\")",
    replace: "  if (result === \"no_suggestion\")",
  },
  // UI-04H surface-aware status/body consistency (X13 re-aimed, X16-X17).
  {
    id: "X16-http-401-accepted-as-domain",
    file: "staff/redemptionRecovery/wire.ts",
    search: "if (isObj(body) && !(\"error\" in body) && status !== 401) {",
    replace: "if (isObj(body) && !(\"error\" in body)) {",
  },
  {
    id: "X17-body-of-another-surface-routed",
    file: "staff/redemptionRecovery/wire.ts",
    search: "    const key = surface === \"redemption\" || surface === \"handoff\" ? body.outcome : body.result;\n    const map = CONTRACT_STATUS[surface];",
    replace: "    const key = surface === \"redemption\" || surface === \"handoff\" ? body.outcome : body.result;\n    const map = { ...CONTRACT_STATUS.redemption, ...CONTRACT_STATUS.lookup };",
  },
  // UI-04J per-tab recovery storage adapter + unreadable-store fix (Y1-Y12).
  {
    id: "Y1-unreadable-store-treated-as-corrupt",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      this.set({ phase: \"recovery_required\", intent: null, handoffIntent: null, reason: \"storage_unavailable\" });\n      return \"applied\";\n    }\n    if (raw === null) {",
    replace: "      this.set({ phase: \"recovery_required\", intent: null, handoffIntent: null, reason: \"storage_corrupt\" });\n      return \"applied\";\n    }\n    if (raw === null) {",
  },
  {
    id: "Y2-unreadable-store-treated-as-empty",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      this.set({ phase: \"recovery_required\", intent: null, handoffIntent: null, reason: \"storage_unavailable\" });\n      return \"applied\";\n    }\n    if (raw === null) {",
    replace: "      raw = null;\n    }\n    if (raw === null) {",
  },
  {
    id: "Y3-unreadable-store-offers-abandon",
    file: "staff/redemptionRecovery/machine.ts",
    search: "if (s.reason === \"storage_unavailable\") return [\"retry_restore\", \"manager_review\"];",
    replace: "if (s.reason === \"storage_unavailable\") return [\"abandon_intent\", \"retry_restore\", \"manager_review\"];",
  },
  {
    id: "Y4-unreadable-store-can-be-abandoned",
    file: "staff/redemptionRecovery/machine.ts",
    search: "(s.reason !== \"not_recorded\" && s.reason !== \"storage_corrupt\" && s.reason !== \"storage_outdated\")",
    replace: "(s.reason !== \"not_recorded\" && s.reason !== \"storage_corrupt\" && s.reason !== \"storage_outdated\" && s.reason !== \"storage_unavailable\")",
  },
  {
    id: "Y5-restore-overrides-live-flow",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (this.busy || !(s.phase === \"idle\" || (s.phase === \"recovery_required\" && s.reason === \"storage_unavailable\"))) return \"rejected\";",
    replace: "    if (this.busy) return \"rejected\";",
  },
  {
    id: "Y6-restore-not-retryable",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (this.busy || !(s.phase === \"idle\" || (s.phase === \"recovery_required\" && s.reason === \"storage_unavailable\"))) return \"rejected\";",
    replace: "    if (this.busy || !(s.phase === \"idle\")) return \"rejected\";",
  },
  {
    id: "Y7-unavailable-store-reads-as-empty",
    file: "staff/redemptionRecovery/browserStorage.ts",
    search: "    read(): string | null {\n      const s = storageOf(provider);",
    replace: "    read(): string | null {\n      let s: Storage;\n      try {\n        s = storageOf(provider);\n      } catch {\n        return null;\n      }",
  },
  {
    id: "Y8-read-error-reads-as-empty",
    file: "staff/redemptionRecovery/browserStorage.ts",
    search: "      try {\n        value = s.getItem(RECOVERY_STORAGE_KEY);\n      } catch (err) {\n        throw new RecoveryStorageError(failureOf(err));\n      }",
    replace: "      try {\n        value = s.getItem(RECOVERY_STORAGE_KEY);\n      } catch {\n        return null;\n      }",
  },
  {
    id: "Y9-any-value-stored",
    file: "staff/redemptionRecovery/browserStorage.ts",
    search: "      if (parsed === null || parsed === \"outdated\") throw new RecoveryStorageError(\"refused\");\n",
    replace: "",
  },
  {
    id: "Y10-key-collides-with-lock-marker",
    file: "staff/redemptionRecovery/browserStorage.ts",
    search: "export const RECOVERY_STORAGE_KEY = \"evc-staff-redemption-recovery:v2\";",
    replace: "export const RECOVERY_STORAGE_KEY = \"evc-staff-locked-session\";",
  },
  {
    id: "Y11-security-error-hidden",
    file: "staff/redemptionRecovery/browserStorage.ts",
    search: "throw new RecoveryStorageError(failureOf(err) === \"security\" ? \"security\" : \"unavailable\");",
    replace: "throw new RecoveryStorageError(\"unavailable\");",
  },
  {
    id: "Y12-window-touched-eagerly",
    file: "staff/redemptionRecovery/browserStorage.ts",
    search: "  if (typeof window === \"undefined\") return null;\n",
    replace: "",
  },
  // UI-04K persistence before side effects (Z1-Z13).
  {
    id: "Z1-redemption-sent-without-durable-context",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (!this.persistDurably(intent, \"redemption_sent\", null)) {",
    replace: "    if (false) {",
  },
  {
    id: "Z2-write-result-not-verified",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      this.deps.storage.write(text);\n      return this.deps.storage.read() === text;",
    replace: "      this.deps.storage.write(text);\n      this.deps.storage.read();\n      return true;",
  },
  {
    id: "Z3-read-back-skipped",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      this.deps.storage.write(text);\n      return this.deps.storage.read() === text;",
    replace: "      this.deps.storage.write(text);\n      return true;",
  },
  {
    id: "Z4-storage-exception-treated-as-durable",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      return this.deps.storage.read() === text;\n    } catch {\n      return false;\n    }",
    replace: "      return this.deps.storage.read() === text;\n    } catch {\n      return true;\n    }",
  },
  {
    id: "Z5-handoff-sent-without-durable-context",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (!this.persistDurably(intent, \"handoff_sent\", handoffIntent)) {",
    replace: "    if (false) {",
  },
  {
    id: "Z6-retried-redemption-treated-as-never-sent",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    return this.submitRedemption(s.intent, true);",
    replace: "    return this.submitRedemption(s.intent, false);",
  },
  {
    id: "Z7-retried-handoff-treated-as-never-sent",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    return this.submitHandoff(s.intent, s.record, s.handoffIntent, true);",
    replace: "    return this.submitHandoff(s.intent, s.record, s.handoffIntent, false);",
  },
  {
    id: "Z8-new-id-minted-after-storage-failure",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    return this.submitRedemption(s.intent, s.mayHaveBeenSent);",
    replace: "    return this.submitRedemption({ ...s.intent, requestId: this.deps.newId() }, s.mayHaveBeenSent);",
  },
  {
    id: "Z9-possibly-committed-intent-abandoned",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    const neverSent = s.phase === \"persistence_blocked\" && s.operation === \"redemption\" && !s.mayHaveBeenSent;",
    replace: "    const neverSent = s.phase === \"persistence_blocked\" && s.operation === \"redemption\";",
  },
  {
    id: "Z10-possibly-sent-statement-finished",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      (s.phase === \"persistence_blocked\" && s.operation === \"handoff\" && !s.mayHaveBeenSent);",
    replace: "      (s.phase === \"persistence_blocked\" && s.operation === \"handoff\");",
  },
  {
    id: "Z11-status-read-for-never-sent-redemption",
    file: "staff/redemptionRecovery/machine.ts",
    search: "    if (s.phase === \"persistence_blocked\" && (s.mayHaveBeenSent || s.operation === \"handoff\")) {",
    replace: "    if (s.phase === \"persistence_blocked\") {",
  },
  {
    id: "Z12-blocked-actions-ignore-may-have-been-sent",
    file: "staff/redemptionRecovery/machine.ts",
    search: "if (s.operation === \"redemption\") return s.mayHaveBeenSent ? [\"retry_persistence\", \"check_status\"] : [\"retry_persistence\", \"abandon_intent\"];",
    replace: "if (s.operation === \"redemption\") return [\"retry_persistence\", \"abandon_intent\"];",
  },
  {
    id: "Z13-blocked-redemption-still-sent",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      this.set({ phase: \"persistence_blocked\", operation: \"redemption\", intent, mayHaveBeenSent });\n      return \"applied\";\n",
    replace: "      this.set({ phase: \"persistence_blocked\", operation: \"redemption\", intent, mayHaveBeenSent });\n",
  },
  // UI-04L staff recovery view model (VM1-VM17).
  {
    id: "VM1-action-not-from-the-machine",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "  const offered = availableActions(state);",
    replace: "  const offered: Action[] = [...availableActions(state), \"start_redemption\"];",
  },
  {
    id: "VM2-prepare-allowed-not-from-the-machine",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "    prepareAllowed: shouldOfferPrepare(state),",
    replace: "    prepareAllowed: state.phase === \"recorded_now\",",
  },
  {
    id: "VM3-escalation-never-derived",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "  const level: EscalationLevel = !hasManager ? \"none\" : offered.length === 1 ? \"required\" : \"recommended\";",
    replace: "  const level: EscalationLevel = \"none\";",
  },
  {
    id: "VM4-sole-manager-action-not-required",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "offered.length === 1 ? \"required\" : \"recommended\"",
    replace: "offered.length === 1 ? \"recommended\" : \"recommended\"",
  },
  {
    id: "VM5-manager-review-not-quiet",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "    const quiet = action === \"manager_review\";",
    replace: "    const quiet = false;",
  },
  {
    id: "VM6-never-sent-shown-as-unknown",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "              uncertain: false,\n              redemption: \"not_sent\",",
    replace: "              uncertain: true,\n              redemption: \"unknown\",",
  },
  {
    id: "VM7-possibly-sent-claims-nothing-recorded",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "Δεν γνωρίζουμε αν έχει γίνει η καταχώρηση. Ελέγξτε την καταχώρηση ή δοκιμάστε ξανά.",
    replace: "Δεν έχει καταχωρηθεί καφές. Δοκιμάστε ξανά.",
  },
  {
    id: "VM8-unknown-outcome-worded-as-success",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "headline: \"Δεν έχει επιβεβαιωθεί το αποτέλεσμα\",",
    replace: "headline: \"Η καταχώρηση ολοκληρώθηκε\",",
  },
  {
    id: "VM9-replay-tells-staff-to-prepare",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "Ο καφές έχει καταχωρηθεί νωρίτερα. Μην ετοιμάσετε νέο καφέ.",
    replace: "Ετοιμάστε τον καφέ του πελάτη.",
  },
  {
    id: "VM10-handoff-statement-presented-as-proof",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "Το προσωπικό έχει δηλώσει ότι ο καφές παραδόθηκε. Αυτό δεν είναι ανεξάρτητη απόδειξη.",
    replace: "Ο καφές παραδόθηκε και επιβεβαιώθηκε η παράδοση.",
  },
  {
    id: "VM11-manual-verification-presented-as-proof",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "Ο δικός σας έλεγχος δεν αποτελεί απόδειξη παράδοσης.",
    replace: "Ο δικός σας έλεγχος επιβεβαίωσε την παράδοση.",
  },
  {
    id: "VM12-confirmed-handoff-fact-dropped",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "        redemption: \"recorded\",\n        handoff: \"staff_statement_recorded\",\n      };\n    case \"previous_business_date\":",
    replace: "        redemption: \"recorded\",\n        handoff: \"none\",\n      };\n    case \"previous_business_date\":",
  },
  {
    id: "VM13-lock-copy-drops-recovery-note",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "body: [c.body, RECOVER_AFTER_LOGIN], tone",
    replace: "body: [c.body], tone",
  },
  {
    id: "VM14-unreadable-storage-copy-allows-new-start",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "Μην ξεκινήσετε νέα καταχώρηση. Δοκιμάστε ξανά ή ζητήστε βοήθεια.",
    replace: "Δοκιμάστε ξανά.",
  },
  {
    id: "VM15-label-collision",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "  retry_persistence: \"Δοκιμή καταχώρησης ξανά\",",
    replace: "  retry_persistence: \"Δοκιμή ξανά\",",
  },
  {
    id: "VM16-escalation-steps-dropped",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "steps: level === \"none\" ? Object.freeze([]) : ESCALATION_STEPS",
    replace: "steps: Object.freeze([])",
  },
  {
    id: "VM17-state-interpolated-into-copy",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "        body: [\"Η καταχώρηση έχει ασυνέπεια και δεν μπορεί να συνεχιστεί από εδώ.\",",
    replace: "        body: [\"Η καταχώρηση \" + s.redemptionRequestId + \" έχει ασυνέπεια και δεν μπορεί να συνεχιστεί από εδώ.\",",
  },
  // ---- UI-04L follow-up: request-scoped Greek copy
  {
    id: "VM18-refusal-copy-claims-member-day",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "Ο επιλεγμένος καφές δεν γίνεται δεκτός. Με το συγκεκριμένο αίτημα δεν καταχωρήθηκε καφές.",
    replace: "Ο επιλεγμένος καφές δεν γίνεται δεκτός. Δεν έχει καταχωρηθεί καφές.",
  },
  {
    id: "VM19-not-recorded-headline-overbroad",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "headline: \"Δεν βρέθηκε καταχώρηση για το συγκεκριμένο αίτημα\",",
    replace: "headline: \"Ο διακομιστής δεν έχει καταχώρηση\",",
  },
  {
    id: "VM20-not-sent-claims-nothing-was-sent",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "γι' αυτό το συγκεκριμένο αίτημα δεν στάλθηκε.",
    replace: "γι' αυτό δεν στάλθηκε τίποτα.",
  },
  {
    id: "VM21-already-redeemed-narrowed-to-request",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "body: \"Ο πελάτης έχει ήδη καφέ για σήμερα. Δεν δημιουργείται δεύτερος.\" },",
    replace: "body: \"Με το συγκεκριμένο αίτημα δεν καταχωρήθηκε καφές.\" },",
  },
  {
    id: "VM22-idle-claims-nothing-pending-anywhere",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "headline: \"Δεν υπάρχει εκκρεμές αίτημα σε αυτή την οθόνη\",",
    replace: "headline: \"Δεν υπάρχει εκκρεμότητα\",",
  },
  {
    id: "VM23-refusal-loses-request-scope",
    file: "staff/redemptionRecovery/viewModel.ts",
    search: "Η δωρεάν παροχή δεν είναι διαθέσιμη. Με το συγκεκριμένο αίτημα δεν καταχωρήθηκε καφές.",
    replace: "Η δωρεάν παροχή δεν είναι διαθέσιμη.",
  },
  // ---- UI-04M accessibility / focus / announcement contract
  {
    id: "AX1-invented-action",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "const actions = view.actions.map((a, order) =>",
    replace: "const actions = [...view.actions, { action: \"start_redemption\" as const, label: ACTION_LABELS.start_redemption, emphasis: \"secondary\" as const }].map((a, order) =>",
  },
  {
    id: "AX2-keyboard-order-not-machine-order",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "const actions = view.actions.map((a, order) =>",
    replace: "const actions = view.actions.slice().reverse().map((a, order) =>",
  },
  {
    id: "AX3-everything-is-an-alert",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "  return isUrgentBlock(view.caseKey) ? \"assertive\" : \"polite\";",
    replace: "  return \"assertive\";",
  },
  {
    id: "AX4-urgent-block-only-polite",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "  return caseKey.startsWith(\"blocked_authorization:\") || caseKey === \"blocked_integrity\";",
    replace: "  return false;",
  },
  {
    id: "AX5-repeated-announcement-on-rerender",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "  if (prev !== null && prev.caseKey === next.caseKey) return null;\n",
    replace: "",
  },
  {
    id: "AX6-stale-success-after-lock-announced",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "  if (suspectAfterBlock(prev, next)) return null;\n",
    replace: "",
  },
  {
    id: "AX7-uncertain-marker-not-announced",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "const text = [next.certainty === \"uncertain\" && !next.waiting ? UNCERTAIN_MARKER + \".\" : null,",
    replace: "const text = [null,",
  },
  {
    id: "AX8-focus-moves-to-first-button",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "  return next.waiting ? { kind: \"status\" } : { kind: \"heading\" };",
    replace: "  return next.actions.length > 0 ? ({ kind: \"action\", action: next.actions[0].action } as unknown as FocusIntent) : { kind: \"heading\" };",
  },
  {
    id: "AX9-focus-stolen-on-poll",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "    if (focusedAction === null) return { kind: \"keep\" };",
    replace: "    if (focusedAction === null) return { kind: \"heading\" };",
  },
  {
    id: "AX10-focus-kept-on-vanished-action",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "    return next.actions.some((a) => a.action === focusedAction) ? { kind: \"keep\" } : { kind: \"heading\" };",
    replace: "    return { kind: \"keep\" };",
  },
  {
    id: "AX11-touch-target-too-small",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "minTargetCssPx: TOUCH_TARGET.preferredCssPx }",
    replace: "minTargetCssPx: 32 }",
  },
  {
    id: "AX12-uncertainty-by-colour-only",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "    uncertainMarker: view.certainty === \"uncertain\" && !view.waiting ? UNCERTAIN_MARKER : null,",
    replace: "    uncertainMarker: null,",
  },
  {
    id: "AX13-busy-state-not-exposed",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "    busy: view.waiting,",
    replace: "    busy: false,",
  },
  {
    id: "AX14-prepare-shown-on-replay",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "    showPrepare: view.prepareAllowed,",
    replace: "    showPrepare: view.redemption === \"recorded\",",
  },
  {
    id: "AX15-required-escalation-downgraded",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "view.escalation.level === \"required\" ? \"panel_primary\" : \"panel_secondary\"",
    replace: "\"panel_secondary\"",
  },
  {
    id: "AX16-input-not-locked-while-busy",
    file: "staff/redemptionRecovery/a11yContract.ts",
    search: "    inputLocked: view.waiting,",
    replace: "    inputLocked: false,",
  },
  // ---- isolated-build comparator and cleanup helpers (scripts/isolated-build-compare.mjs)
  {
    id: "IB1-compare-ignores-content-hashes",
    file: "../scripts/isolated-build-compare.mjs",
    search: "  const changed = [...a.keys()].filter((k) => b.has(k) && a.get(k) !== b.get(k));",
    replace: "  const changed = [];",
  },
  {
    id: "IB2-changed-files-not-part-of-same",
    file: "../scripts/isolated-build-compare.mjs",
    search: "onlyB.length === 0 && changed.length === 0, onlyA",
    replace: "onlyB.length === 0, onlyA",
  },
  {
    id: "IB3-added-files-ignored",
    file: "../scripts/isolated-build-compare.mjs",
    search: "onlyA.length === 0 && onlyB.length === 0 && changed",
    replace: "onlyA.length === 0 && changed",
  },
  {
    id: "IB4-removed-files-ignored",
    file: "../scripts/isolated-build-compare.mjs",
    search: "onlyA.length === 0 && onlyB.length === 0 && changed",
    replace: "onlyB.length === 0 && changed",
  },
  {
    id: "IB5-unlink-deletes-real-directories",
    file: "../scripts/isolated-build-compare.mjs",
    search: "  if (!stat.isSymbolicLink()) return false;\n",
    replace: "",
  },
  {
    id: "IB6-cleanup-without-proving-link-gone",
    file: "../scripts/isolated-build-compare.mjs",
    search: "  if (!unlinkLinkOnly(link)) return false;\n",
    replace: "",
  },
  // ---- UI-04N standalone Staff Recovery Screen (DOM tests)
  {
    id: "RS1-click-sends-another-action",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "onClick={() => onAction(a.action)}",
    replace: "onClick={() => onAction(\"start_redemption\")}",
  },
  {
    id: "RS2-actions-in-reverse-order",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "{contract.actions.map((a) => (",
    replace: "{[...contract.actions].reverse().map((a) => (",
  },
  {
    id: "RS3-focus-moves-to-a-button",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "if (intent.kind === \"heading\") headingRef.current?.focus();",
    replace: "if (intent.kind === \"heading\") (headingRef.current?.parentElement?.parentElement?.querySelector(\"button\") ?? headingRef.current)?.focus();",
  },
  {
    id: "RS4-focus-stolen-on-rerender",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "const intent = focusFor(prev, view, focusedAction.current);",
    replace: "const intent = focusFor(null, view, null);",
  },
  {
    id: "RS5-announcement-ignores-previous-state",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "announcementFor(prev, view)",
    replace: "announcementFor(null, view)",
  },
  {
    id: "RS6-busy-not-exposed",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "aria-busy={contract.busy ? \"true\" : \"false\"}",
    replace: "aria-busy=\"false\"",
  },
  {
    id: "RS7-prepare-callout-always-shown",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "evc-rs__body${contract.showPrepare ? \" evc-rs__body--prepare\" : \"\"}",
    replace: "evc-rs__body evc-rs__body--prepare",
  },
  {
    id: "RS8-alert-region-never-used",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "if (announcement.priority === \"assertive\") {",
    replace: "if (false) {",
  },
  {
    id: "RS9-uncertain-marker-dropped",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "{contract.uncertainMarker !== null && (",
    replace: "{false && (",
  },
  {
    id: "RS10-escalation-panel-dropped",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "{escalation.presentation !== \"hidden\" && (",
    replace: "{false && (",
  },
  {
    id: "RS11-touch-target-too-small",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "`${TOUCH_TARGET.preferredCssPx}px`",
    replace: "`32px`",
  },
  {
    id: "RS12-tone-icon-dropped",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "<ToneIcon icon={contract.icon} />",
    replace: "",
  },
  {
    id: "RS13-spinner-read-by-screen-readers",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "<span className=\"evc-rs__spinner\" aria-hidden=\"true\" />",
    replace: "<span className=\"evc-rs__spinner\" />",
  },
  {
    id: "RS14-click-makes-a-request",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "onClick={() => onAction(a.action)}",
    replace: "onClick={() => { void fetch(\"/api\"); onAction(a.action); }}",
  },
  {
    id: "RS15-busy-status-not-focusable",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "else if (intent.kind === \"status\") busyRef.current?.focus();",
    replace: "else if (intent.kind === \"status\") headingRef.current?.focus();",
  },
  {
    id: "RS16-decoy-disabled-control",
    file: "staff/recoveryScreen/RecoveryScreen.tsx",
    search: "{contract.actions.length > 0 && (",
    replace: "{contract.actions.length >= 0 && (",
  },
  // ---- UI-04O integrated counter-flow preview (flow, DOM and payload tests)
  {
    id: "CF1-retry-starts-a-new-intent",
    file: "staff/counterPreview/counterFlow.ts",
    search: "result = await m.retryRedemption();",
    replace: "result = await m.startRedemption(this.summary?.member.id ?? \"\", this.intentPayload!);",
  },
  {
    id: "CF2-navigation-allowed-during-open-intent",
    file: "staff/counterPreview/counterFlow.ts",
    search: 'return this.controller?.getState().phase === "ready" && this.machine.getState().phase === "idle" && !this.busy;',
    replace: 'return this.controller?.getState().phase === "ready" && !this.busy;',
  },
  {
    id: "CF3-member-data-kept-after-session-loss",
    file: "staff/counterPreview/counterFlow.ts",
    search: "      // Fail closed: member data goes, and the redemption machine stops accepting replies.\n      this.clearMemberContext();\n",
    replace: "      // Fail closed: member data goes, and the redemption machine stops accepting replies.\n",
  },
  {
    id: "CF4-machine-not-told-about-session-end",
    file: "staff/counterPreview/counterFlow.ts",
    search: 'if (reason && machine.getState().phase !== "blocked_authorization") machine.sessionEnded(reason);',
    replace: 'if (reason && machine.getState().phase === "never") machine.sessionEnded(reason);',
  },
  {
    id: "CF5-coffee-selection-without-available-benefit",
    file: "staff/counterPreview/counterFlow.ts",
    search: '    this.screen = summary.value.benefit.state === "available" ? "coffee" : "member";',
    replace: '    this.screen = "coffee";',
  },
  {
    id: "CF6-resend-without-the-original-order",
    file: "staff/counterPreview/counterFlow.ts",
    search: "if (!this.intentPayload) {",
    replace: "if (false) {",
  },
  {
    id: "CF7-member-data-survives-reload",
    file: "staff/counterPreview/counterFlow.ts",
    search: "    this.generation++;\n    this.clearMemberContext();\n",
    replace: "    this.generation++;\n",
  },
  {
    id: "CF8-order-shown-for-every-recorded-state",
    file: "staff/counterPreview/CounterApp.tsx",
    search: "const prepare = shouldOfferPrepare(state.machine) && state.person !== null;",
    replace: 'const prepare = state.machine.phase !== "idle" && state.person !== null;',
  },
  {
    id: "CF9-401-not-routed-through-the-controller",
    file: "staff/counterPreview/previewTransport.ts",
    search: 'if (classified.failure === "unauthorized") throw new StaffApiError("unauthorized", 401);',
    replace: 'if (classified.failure === "unauthorized") throw new StaffApiError("server", 401);',
  },
  {
    id: "CF10-transport-body-trusted-without-classification",
    file: "staff/counterPreview/previewTransport.ts",
    search: 'if (classified.kind === "domain") return classified.body;',
    replace: 'if (classified.kind === "domain" || reply.status === 401 || reply.status === 403) return reply.body;',
  },
  {
    id: "CF11-decaf-dropped-from-payload",
    file: "staff/counterPreview/orderPayload.ts",
    search: 'if (order.extras.includes("decaf")) modifiers.push({ group: "caffeine", option: "decaf" });',
    replace: "",
  },
  {
    id: "CF12-preview-code-sent-uncanonicalised",
    file: "staff/counterPreview/orderPayload.ts",
    search: "coffeeCode: CANONICAL_COFFEE[order.coffee],",
    replace: "coffeeCode: order.coffee,",
  },
  {
    id: "CF13-fake-server-allows-second-coffee",
    file: "staff/counterPreview/fakeServer.ts",
    search: 'if (this.byDay.has(`${memberId}|${today}`)) return refused("benefit_already_redeemed", 409);',
    replace: "",
  },
  {
    id: "CF14-lookup-refusal-shows-a-member",
    file: "staff/counterPreview/counterFlow.ts",
    search: "    if (found.value.kind !== \"found\") {\n      this.lookupNotice = found.value.kind;\n      this.emit();\n      return;\n    }\n",
    replace: "    if (found.value.kind !== \"found\") {\n      this.lookupNotice = found.value.kind;\n    }\n",
  },
  // UI-04O fast counter (owner decision 2026-10-19): one tap, close only a FRESH commit (CF15, CF17, CF19, CF21-CF24, R29-R30).
  // CF16/CF18/CF20 were dropped as EQUIVALENT: toPreparedPayload() itself rejects an incomplete order; a stale result
  // never leaves the machine in recorded_now; finish() always succeeds from recorded_now.
  {
    id: "CF15-double-tap-sends-twice",
    file: "staff/counterPreview/counterFlow.ts",
    search: "    if (this.submitting || !this.canNavigate() || !this.summary || this.screen !== \"coffee\") return \"rejected\";",
    replace: "    if (!this.canNavigate() || !this.summary || this.screen !== \"coffee\") return \"rejected\";",
  },
  {
    id: "CF17-replay-closed-as-fresh-success",
    file: "staff/counterPreview/counterFlow.ts",
    search: "    if (result !== \"applied\" || machine !== this.machine || machine.getState().phase !== \"recorded_now\") return;",
    replace: "    if (result !== \"applied\" || machine !== this.machine || machine.getState().phase === \"idle\") return;",
  },
  {
    id: "CF19-fresh-commit-not-closed",
    file: "staff/counterPreview/counterFlow.ts",
    search: "    if (result === \"rejected\") this.intentPayload = null;\n    this.closeIfFresh(machine, result);",
    replace: "    if (result === \"rejected\") this.intentPayload = null;",
  },
  {
    id: "CF21-recovery-fresh-commit-not-closed",
    file: "staff/counterPreview/counterFlow.ts",
    search: "        result = await m.retryPersistence();\n        this.closeIfFresh(m, result);",
    replace: "        result = await m.retryPersistence();",
  },
  {
    id: "CF22-success-notice-not-dismissable-by-seq",
    file: "staff/counterPreview/counterFlow.ts",
    search: "    if (this.success?.seq !== seq) return;",
    replace: "    if (!this.success) return;",
  },
  {
    id: "CF23-configurator-hidden-while-sending",
    file: "staff/counterPreview/counterFlow.ts",
    search: "    const sending = this.submitting && (machine.phase === \"submitting_redemption\" || machine.phase === \"recorded_now\");",
    replace: "    const sending = false;",
  },
  {
    id: "CF24-final-button-not-busy",
    file: "staff/counterPreview/CounterApp.tsx",
    search: "        busy={state.submitting}",
    replace: "        busy={false}",
  },
  {
    id: "R29-fresh-commit-not-closable",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      s.phase === \"recorded_now\" ||\n",
    replace: "      (s.phase === \"recorded_now\" && s.prepareAcknowledged) ||\n",
  },
  {
    id: "R30-any-recorded-state-closable-as-fresh",
    file: "staff/redemptionRecovery/machine.ts",
    search: "      s.phase === \"recorded_now\" ||\n",
    replace: "      s.phase === \"recorded_now\" || s.phase === \"redemption_unresolved\" ||\n",
  },
  // CUSTOMER-01 local-only customer journey: the rules it simulates and its gates (K1-K13).
  {
    id: "K1-membership-end-inclusive",
    file: "customerPreview/customerServer.ts",
    search: "    if (this.periods.some((p) => p.start <= now && now < p.end)) return \"active\";",
    replace: "    if (this.periods.some((p) => p.start <= now && now <= p.end)) return \"active\";",
  },
  {
    id: "K2-pending-payment-treated-as-active",
    file: "customerPreview/customerServer.ts",
    search: "    return this.periods.length === 0 ? \"pending\" : \"expired\";",
    replace: "    return this.periods.length === 0 ? \"active\" : \"expired\";",
  },
  {
    id: "K3-second-coffee-same-athens-day",
    file: "customerPreview/customerServer.ts",
    search: "    if (this.redemptions.some((r) => r.date === date)) return this.refuse(",
    replace: "    if (false) return this.refuse(",
  },
  {
    id: "K4-coffee-without-active-membership",
    file: "customerPreview/customerServer.ts",
    search: "    if (state !== \"active\") return this.refuse(",
    replace: "    if (state === \"cancelled\") return this.refuse(",
  },
  {
    id: "K5-cancellation-ignored",
    file: "customerPreview/customerServer.ts",
    search: "    if (this.cancelledAt !== null && this.cancelledAt <= now) return \"cancelled\";\n",
    replace: "",
  },
  {
    id: "K6-registration-without-terms",
    file: "customerPreview/customerServer.ts",
    search: "    if (!input.termsAccepted) return this.refuse(",
    replace: "    if (false) return this.refuse(",
  },
  {
    id: "K7-early-renewal-loses-remaining-days",
    file: "customerPreview/membershipCalendar.ts",
    search: "  const start = confirmedAt < currentPaidEnd ? currentPaidEnd : confirmedAt;",
    replace: "  const start = confirmedAt;",
  },
  {
    id: "K8-month-not-clamped",
    file: "customerPreview/membershipCalendar.ts",
    search: "  return athensInstant({ ...w, y, m, d: Math.min(w.d, daysInMonth(y, m)) });",
    replace: "  return athensInstant({ ...w, y, m, d: Math.min(w.d, 30) });",
  },
  {
    id: "K9-dst-repeated-time-latest",
    file: "customerPreview/membershipCalendar.ts",
    search: "  if (valid.length > 0) return Math.min(...valid);",
    replace: "  if (valid.length > 0) return Math.max(...valid);",
  },
  {
    id: "K10-form-submits-with-errors",
    file: "customerPreview/CustomerJourney.tsx",
    search: "    if (first) {\n      const count",
    replace: "    if (false) {\n      const count",
  },
  {
    id: "K11-consents-gate-open",
    file: "customerPreview/CustomerJourney.tsx",
    search: "          <Btn onClick={() => go(\"offer\")} disabled={!terms} className=\"px-8\">Συνέχεια</Btn>",
    replace: "          <Btn onClick={() => go(\"offer\")} disabled={false} className=\"px-8\">Συνέχεια</Btn>",
  },
  {
    id: "K12-active-member-not-on-card",
    file: "customerPreview/journey.ts",
    search: "  return s.state === \"active\" ? \"card\" : \"dashboard\";",
    replace: "  return \"dashboard\";",
  },
  {
    id: "K13-greek-mobile-not-required",
    file: "customerPreview/registration.ts",
    search: "  return /^69\\d{8}$/.test(national) ? `+30${national}` : null;",
    replace: "  return /^\\d{10}$/.test(national) ? `+30${national}` : null;",
  },
  // STAGE-01 real customer app: fail-closed /me parsing, nonce, unavailable Club data, no preview fiction (S1-S7).
  {
    id: "S1-active-without-end-accepted",
    file: "customer/customerApi.ts",
    search: "  if (state === \"active\" && until === null) return null;\n",
    replace: "",
  },
  {
    id: "S2-club-data-claims-not-checked",
    file: "customer/customerApi.ts",
    search: "  if (club.coffee_today !== \"not_connected\" || club.card !== \"sample_only\") return null;",
    replace: "  if (false) return null;",
  },
  {
    id: "S3-any-503-is-unavailable",
    file: "customer/customerApi.ts",
    search: "        if (reply.status === 503 && isRecord(reply.body) && reply.body.result === \"unavailable\" && Object.keys(reply.body).length === 1) return { kind: \"unavailable\" };",
    replace: "        if (reply.status === 503) return { kind: \"unavailable\" };",
  },
  {
    id: "S4-nonce-header-missing",
    file: "customer/customerApi.ts",
    search: "              headers: { Accept: \"application/json\", \"X-WP-Nonce\": nonceBox.get() },",
    replace: "              headers: { Accept: \"application/json\" },",
  },
  {
    id: "S5-live-view-claims-club-data",
    file: "customer/liveView.ts",
    search: "    ...(known ? {} : { clubData: \"unavailable\" as const }),",
    replace: "    ...(known ? {} : { clubData: undefined }),",
  },
  {
    id: "S6-config-accepts-other-origin",
    file: "customer/config.ts",
    search: "    if (url.origin !== origin || (url.protocol",
    replace: "    if (((url.protocol",
  },

  // STAGE-05D: the real counter (staff) and the member's own QR (customer).
  {
    id: "C1-other-coffee-missing",
    file: "staff/member/coffeeCatalogue.ts",
    search: "  { code: \"other_coffee\", label: \"Άλλος καφές\" },\n",
    replace: "",
  },
  {
    id: "C2-bare-404-is-not-found",
    file: "staff/member/memberApi.ts",
    search: "  if (status === 404 && code === \"member_not_found\") return { kind: \"not_found\" };",
    replace: "  if (status === 404) return { kind: \"not_found\" };",
  },
  {
    id: "C3-lookup-body-extra-keys",
    file: "staff/member/memberApi.ts",
    search: "  if (!isRecord(body) || (!keysAre(body, [\"member\", \"status\"]) && !extended) || !isRecord(body.member)) return null;",
    replace: "  if (!isRecord(body) || !isRecord(body.member)) return null;",
  },
  {
    id: "C4-lookup-member-extra-keys",
    file: "staff/member/memberApi.ts",
    search: "  if (!keysAre(member, [\"member_id\", \"first_name\"])) return null;\n",
    replace: "",
  },
  {
    id: "C5-retry-after-header-ignored",
    file: "staff/member/memberApi.ts",
    search: "  if (header && /^\\d{1,6}$/.test(header.trim())) seconds = Number(header.trim());\n  else if",
    replace: "  if",
  },
  {
    id: "C6-lookup-401-not-an-auth-loss",
    file: "staff/member/memberApi.ts",
    search: "  if (status === 401) throw new StaffApiError(\"unauthorized\", 401);",
    replace: "  if (status === 401) return { kind: \"unavailable\" };",
  },
  {
    id: "C7-counter-ignores-qr-lookup-flag",
    file: "staff/member/counterFlow.ts",
    search: "    return s.phase === \"ready\" && s.session.features.qrLookup === true;",
    replace: "    return s.phase === \"ready\";",
  },
  {
    id: "C8-member-kept-after-lock",
    file: "staff/member/counterFlow.ts",
    search: "      if (!this.ready() && this.state.screen !== \"home\") this.go({ screen: \"home\" });",
    replace: "      if (false) this.go({ screen: \"home\" });",
  },
  {
    id: "C9-coffee-changeable-while-unresolved",
    file: "staff/member/counterFlow.ts",
    search: " || s.redeem !== \"idle\" || !isCounterCoffee(code)) return;",
    replace: " || !isCounterCoffee(code)) return;",
  },
  {
    id: "C10-redeem-401-shown-as-retry",
    file: "staff/member/counterFlow.ts",
    search: "      if ((attempt.kind === \"retry_needed\" || attempt.kind === \"rejected\") && authLossOf(attempt.error) !== null) throw attempt.error;\n",
    replace: "",
  },
  {
    id: "C11-rate-limit-not-enforced",
    file: "staff/member/counterFlow.ts",
    search: "    if (blockedUntil !== null) {\n      this.patch({ ...s, notice: { kind: \"rate_limited\" }, blockedUntil });",
    replace: "    if (false) {\n      this.patch({ ...s, notice: { kind: \"rate_limited\" }, blockedUntil });",
  },
  {
    id: "C12-coffee-for-an-inactive-member",
    file: "staff/member/counterFlow.ts",
    search: "    if (s.screen !== \"member\" || s.status !== \"active\" || s.redeem !== \"idle\"",
    replace: "    if (s.screen !== \"member\" || s.redeem !== \"idle\"",
  },
  {
    id: "C13-scan-shown-without-the-flag",
    file: "staff/StaffApp.tsx",
    search: "  const qrOn = state.session.features.qrLookup && counter !== undefined;",
    replace: "  const qrOn = counter !== undefined;",
  },
  {
    id: "Q1-missing-route-is-an-error",
    file: "customer/qrApi.ts",
    search: "      if (reply.status === 404) return { kind: \"off\" };",
    replace: "      if (reply.status === 404) return { kind: \"error\" };",
  },
  {
    id: "Q2-token-accepted-in-a-get",
    file: "customer/qrApi.ts",
    search: "  if (qr.state === \"active\") return keysAre(qr, [\"state\", \"issued_at\"]) && isInstant(qr.issued_at)",
    replace: "  if (qr.state === \"active\") return isInstant(qr.issued_at)",
  },
  {
    id: "Q3-token-format-loosened",
    file: "customer/qrApi.ts",
    search: "export const QR_TOKEN_RE = /^evc_[0-9a-f]{48}$/;",
    replace: "export const QR_TOKEN_RE = /^evc_/;",
  },
  {
    id: "Q6-plaintext-kept-after-sign-out",
    file: "customer/CustomerApp.tsx",
    search: "      await qrFlow?.forget();\n",
    replace: "",
  },
  {
    id: "Q7-every-post-replaces",
    file: "customer/qrApi.ts",
    search: "const reply = await call(\"POST\", \"{}\");",
    replace: "const reply = await call(\"POST\", JSON.stringify({ replace: true }));",
  },
  {
    id: "Q8-old-kept-qr-shown",
    file: "customer/memberQr.ts",
    search: "      if (kept && kept.account === a && kept.issuedAt === issuedAt) return kept.token;",
    replace: "      if (kept && kept.account === a) return kept.token;",
  },
  {
    id: "Q9-mask-not-applied",
    file: "customer/qrEncode.ts",
    search: "  matrix.applyMask(best);\n  matrix.drawFormatBits(best);",
    replace: "  matrix.drawFormatBits(best);",
  },
  {
    id: "Q10-reed-solomon-generator-wrong",
    file: "customer/qrEncode.ts",
    search: "    root = gfMultiply(root, 0x02);",
    replace: "    root = gfMultiply(root, 0x03);",
  },
  {
    id: "Q11-sample-instead-of-the-real-qr",
    file: "customer/CustomerApp.tsx",
    // Re-pointed STAGE-08 round 17: there is no sample in the live app any more; the real panel must stay.
    search: "          qr={qrFlow ? <MemberQrPanel flow={qrFlow} /> : <QrNotAvailable />}",
    replace: "          qr={<QrNotAvailable />}",
  },
  // STAGE-05D round 2: camera leak, hand-scanner text, Retry-After, focus, the jsQR fallback; the phone's QR record and its guard.
  {
    id: "C14-late-camera-not-stopped",
    file: "staff/member/qrCamera.ts",
    search: "  if (signal.aborted) {\n    release();\n    throw \"aborted\" satisfies CameraFailure;\n  }\n\n  let stopped = false;",
    replace: "  let stopped = false;",
  },
  {
    id: "C15-screen-close-leaves-camera",
    file: "staff/member/CounterScreens.tsx",
    search: "  useEffect(() => () => camRun.current?.abort(), []);",
    replace: "  useEffect(() => () => {}, []);",
  },
  {
    id: "C16-close-does-not-abort-a-start",
    file: "staff/member/CounterScreens.tsx",
    search: "    camRun.current?.abort();\n    camRun.current = null;\n    setCameraOn(false);",
    replace: "    camRun.current = null;\n    setCameraOn(false);",
  },
  {
    id: "C17-greek-layout-not-mapped",
    file: "staff/member/memberApi.ts",
    search: "    out += GREEK_LAYOUT[lower] ?? lower.toLowerCase();",
    replace: "    out += lower.toLowerCase();",
  },
  {
    id: "C18-greek-caps-lock-not-lowered",
    file: "staff/member/memberApi.ts",
    search: "    const lower = ch.toLocaleLowerCase(\"el-GR\");",
    replace: "    const lower = ch;",
  },
  {
    id: "C19-bad-format-sent-to-the-server",
    file: "staff/member/memberApi.ts",
    search: "      if (!QR_TOKEN_RE.test(scanned)) return { kind: \"invalid_qr\" };",
    replace: "      if (scanned === \"\") return { kind: \"invalid_qr\" };",
  },
  {
    id: "C20-retry-after-zero-becomes-300",
    file: "staff/member/memberApi.ts",
    search: "  if (seconds === null) return DEFAULT_RETRY_AFTER_SECONDS;",
    replace: "  if (seconds === null || seconds < 1) return DEFAULT_RETRY_AFTER_SECONDS;",
  },
  {
    id: "C21-zero-wait-still-blocks",
    file: "staff/member/counterFlow.ts",
    search: "outcome.retryAfterSeconds > 0 ? this.now() + outcome.retryAfterSeconds * 1000 : null;",
    replace: "this.now() + outcome.retryAfterSeconds * 1000;",
  },
  {
    id: "C22-countdown-never-redrawn",
    file: "staff/member/CounterScreens.tsx",
    search: "    const id = flow.timers.setInterval(() => redraw((n) => n + 1), 1000);",
    replace: "    const id = flow.timers.setInterval(() => {}, 1000);",
  },
  {
    id: "C23-scanner-field-not-focused",
    file: "staff/member/CounterScreens.tsx",
    search: "    if (field && free) field.focus({ preventScroll: true });\n",
    replace: "",
  },
  {
    id: "C24-no-refocus-after-a-lookup",
    file: "staff/member/CounterScreens.tsx",
    search: "          inputMode={keyboard ? \"text\" : \"none\"}",
    replace: "          inputMode=\"text\"",
  },
  {
    id: "C25-no-camera-without-barcodedetector",
    file: "staff/member/qrCamera.ts",
    search: "  return typeof env.BarcodeDetector === \"function\" || (typeof env.loadDecoder === \"function\" && typeof env.createCanvas === \"function\");",
    replace: "  return typeof env.BarcodeDetector === \"function\";",
  },
  {
    id: "C26-frames-not-downscaled",
    file: "staff/member/qrCamera.ts",
    search: "    const scale = Math.min(1, DECODE_MAX_SIDE / Math.max(w, h));",
    replace: "    const scale = 1;",
  },
  {
    id: "C27-aborted-lookup-stays-busy",
    file: "staff/member/counterFlow.ts",
    search: "        this.patch({ ...s, busy: false, notice: null });\n        return;",
    replace: "        return;",
  },
  {
    id: "Q12-another-issued-at-shown",
    file: "customer/qrStore.ts",
    search: "        const want = await recordKey(account, issuedAt);",
    replace: "        const want = ownKeys()[0] ?? \"\";",
  },
  {
    id: "Q13-mismatch-not-deleted",
    file: "customer/qrStore.ts",
    search: "      if (r === null || (r.a === a && k !== keep)) remove(k);",
    replace: "      if (r === null) remove(k);",
  },
  {
    id: "Q14-record-kept-after-sign-out",
    file: "customer/memberQr.ts",
    search: "    this.set({ phase: \"loading\" });\n    await this.keeper.forgetAll();\n  }\n}",
    replace: "    this.set({ phase: \"loading\" });\n  }\n}",
  },
  {
    id: "Q15-signed-out-keeps-the-record",
    file: "customer/memberQr.ts",
    search: "      case \"signed_out\":\n        await this.keeper.forgetAll();",
    replace: "      case \"signed_out\":",
  },
  {
    id: "Q16-not-member-or-disabled-keeps-it",
    file: "customer/memberQr.ts",
    search: "      case \"member_disabled\":\n        await this.keeper.forget(account);\n        return { phase: r.kind };",
    replace: "      case \"member_disabled\":\n        return { phase: r.kind };",
  },
  {
    id: "Q17-route-off-keeps-it",
    file: "customer/memberQr.ts",
    search: "    if (status.kind === \"off\") {\n      await this.keeper.forgetAll();",
    replace: "    if (status.kind === \"off\") {",
  },
  {
    id: "Q18-new-qr-keeps-the-old-record",
    file: "customer/memberQr.ts",
    search: "    // The old record goes first, so a dead code is never kept even if the new one does not arrive.\n    await this.keeper.forget(account);\n",
    replace: "",
  },
  {
    id: "Q19-record-not-per-account",
    file: "customer/qrStore.ts",
    search: "  const accountHash = (account: string) => sha256(subtle, `evc-club-qr-account|${account.trim().toLowerCase()}`);",
    replace: "  const accountHash = (_account: string) => sha256(subtle, \"evc-club-qr-account|\");",
  },
  // Q20-sample-hidden-by-loading removed in STAGE-08 round 17: it guarded the rule that kept the sample code on the
  // card until the first GET /me/qr answer, i.e. the owner-found bug itself (replaced by the S8R17 mutants).
  {
    id: "Q21-storage-allowed-everywhere",
    file: "../scripts/storage-guard.mjs",
    search: "    const allowed = path === STORAGE_ALLOWED_FILE && ALLOWED_FILE_NAMES.includes(api);",
    replace: "    const allowed = true;",
  },
  {
    id: "Q22-any-store-in-the-allowed-file",
    file: "../scripts/storage-guard.mjs",
    search: "path === STORAGE_ALLOWED_FILE && ALLOWED_FILE_NAMES.includes(api)",
    replace: "path === STORAGE_ALLOWED_FILE",
  },
  {
    id: "Q23-forced-mask-ignored",
    file: "customer/qrEncode.ts",
    search: "    if (forced !== undefined && mask !== forced) continue;\n",
    replace: "",
  },
  // STAGE-05D round 3: sign-out race, guard bypasses, camera answers after Close, last frame.
  {
    id: "C28-error-shown-after-close",
    file: "staff/member/CounterScreens.tsx",
    search: "      if (failure === \"aborted\" || run.signal.aborted) return;\n",
    replace: "",
  },
  {
    id: "C29-late-refusal-reported-as-denied",
    file: "staff/member/qrCamera.ts",
    search: "    if (signal.aborted) throw \"aborted\" satisfies CameraFailure;\n",
    replace: "",
  },
  {
    id: "C30-last-frame-kept-after-stop",
    file: "staff/member/qrCamera.ts",
    search: "    for (const fn of onStops) fn();\n",
    replace: "",
  },
  {
    id: "Q24-write-lands-after-sign-out",
    file: "customer/qrStore.ts",
    search: "        if (mine !== epoch) return;\n",
    replace: "",
  },
  {
    id: "Q25-forget-does-not-void-pending-writes",
    file: "customer/qrStore.ts",
    search: "    async forget(account) {\n      epoch++;",
    replace: "    async forget(account) {",
  },
  {
    id: "Q26-forget-all-does-not-void-pending-writes",
    file: "customer/qrStore.ts",
    search: "    async forgetAll() {\n      epoch++;",
    replace: "    async forgetAll() {",
  },
  {
    id: "Q27-guard-escapes-not-decoded",
    file: "../scripts/storage-guard.mjs",
    search: "minifySyntax: true, legalComments",
    replace: "minifySyntax: false, legalComments",
  },
  {
    id: "Q30-generic-names-skipped-in-app-code",
    file: "../scripts/storage-guard.mjs",
    search: "    if (dependency && APP_ONLY_APIS.includes(api)) continue;",
    replace: "    if (APP_ONLY_APIS.includes(api)) continue;",
  },
  // STAGE-05D round 4: shared phone / other tabs, guard destructuring and joins, focus, tap, title, decoder abort.
  {
    id: "Q31-sign-in-keeps-another-members-record",
    file: "customer/qrStore.ts",
    search: "        pruneOthers(want);",
    replace: "        prune(a, want);",
  },
  {
    id: "Q32-write-keeps-another-members-record",
    file: "customer/qrStore.ts",
    search: "        pruneOthers(null);\n        storage.setItem",
    replace: "        prune(a, null);\n        storage.setItem",
  },
  {
    id: "Q33-read-in-flight-refills-memory",
    file: "customer/memberQr.ts",
    search: "      if (mine !== epoch) return null;\n      if (kept",
    replace: "      if (kept",
  },
  {
    id: "Q34-other-tab-sign-out-keeps-memory",
    file: "customer/memberQr.ts",
    search: "    epoch++;\n    kept = null;\n    for (const l of external) l();",
    replace: "    for (const l of external) l();",
  },
  {
    id: "Q35-other-tab-change-not-re-read",
    file: "customer/memberQr.ts",
    search: "      if (this.state.phase === \"shown\" || this.state.phase === \"unchecked\" || this.state.phase === \"checking\") void this.open();\n",
    replace: "",
  },
  {
    id: "Q36-every-storage-event-drops-the-qr",
    file: "customer/qrStore.ts",
    search: "      if (key === null || (key.startsWith(QR_STORE_PREFIX) && newValue === null)) onRemoved();",
    replace: "      onRemoved();",
  },
  {
    id: "Q37-guard-join-not-folded",
    file: "../scripts/storage-guard.mjs",
    search: "  code = code.replace(/\\[((?:\\s*([\"'`])[^\"'`\\\\\\n]*\\2\\s*,?)+)\\]\\s*\\.\\s*join",
    replace: "  code = code.replace(/NEVER((?:\\s*([\"'`])[^\"'`\\\\\\n]*\\2\\s*,?)+)\\]\\s*\\.\\s*join",
  },
  {
    id: "Q38-guard-cookie-storage-names-allowed",
    file: "../scripts/storage-guard.mjs",
    search: "\"navigator.storage\", \"document.cookie\", \"cookie\", \"storage\"];",
    replace: "\"navigator.storage\", \"document.cookie\"];",
  },
  {
    id: "Q39-unparseable-module-passes",
    file: "../scripts/storage-guard.mjs",
    search: "  if (code === null) return [`${path}: cannot be parsed, so it cannot be checked for browser storage`];",
    replace: "  if (code === null) return [];",
  },
  {
    id: "C31-focus-stolen-after-a-wait",
    file: "staff/member/CounterScreens.tsx",
    search: "    const free = active === null || active === field?.ownerDocument.body || !active.isConnected || (field?.form?.contains(active) ?? false);",
    replace: "    const free = true;",
  },
  {
    id: "C32-tap-gives-no-keyboard",
    file: "staff/member/CounterScreens.tsx",
    search: "            if (e.pointerType !== \"mouse\") setKeyboard(true);\n",
    replace: "",
  },
  {
    id: "C33-field-not-described-by-the-title",
    file: "staff/member/CounterScreens.tsx",
    search: "          aria-describedby=\"evc-scan-title evc-scan-help\"",
    replace: "          aria-describedby=\"evc-scan-help\"",
  },
  {
    id: "C34-decoder-failure-after-close-reported",
    file: "staff/member/qrCamera.ts",
    search: "    throw (signal.aborted ? \"aborted\" : \"unavailable\") satisfies CameraFailure;",
    replace: "    throw \"unavailable\" satisfies CameraFailure;",
  },
  // STAGE-07 (JM1-JM15): in-store join flow and tablet poster.
  {
    id: "JM1-config-url-of-another-site",
    file: "customer/joinConfig.ts",
    search: "    if (url.origin !== origin || (url.protocol !== \"https:\" && url.protocol !== \"http:\")) return null;\n    return url.href;",
    replace: "    return url.href;",
  },
  {
    id: "JM2-poster-url-with-extra-data",
    file: "customer/joinConfig.ts",
    search: "    if (!(name === \"evc_club_join\" && value === \"1\") && !(name === \"src\" && value === \"store\")) return { ok: false, reason: \"join_url\" };\n",
    replace: "",
  },
  {
    id: "JM3-poster-config-with-extra-keys",
    file: "customer/joinConfig.ts",
    search: "  if (keys !== \"appVersion,joinUrl,mode\") return { ok: false, reason: \"unexpected_keys\" };\n",
    replace: "",
  },
  {
    id: "JM4-checkout-url-not-checked",
    file: "customer/joinApi.ts",
    search: "  const url = sameOrigin(body.url, origin);\n  return url ? { kind: body.next, url } : { kind: \"error\" };",
    replace: "  return { kind: body.next, url: String(body.url) };",
  },
  {
    id: "JM5-register-answer-with-extra-keys",
    file: "customer/joinApi.ts",
    search: "      return Object.keys(body).length === 1 ? { kind: body.result } : { kind: \"error\" };",
    replace: "      return { kind: body.result };",
  },
  {
    id: "JM6-unknown-step-accepted",
    file: "customer/joinConfig.ts",
    search: "  if (typeof d.step !== \"string\" || !(JOIN_STEPS_ALLOWED as readonly string[]).includes(d.step)) return { ok: false, reason: \"step\" };\n",
    replace: "",
  },
  {
    id: "JM7-double-tap-sends-twice",
    file: "customer/JoinApp.tsx",
    search: "    if (busyRef.current) return;\n",
    replace: "",
  },
  {
    id: "JM8-new-account-goes-elsewhere",
    file: "customer/JoinApp.tsx",
    search: "      if (r.kind === \"ok\" || r.kind === \"signed_in\") return navigate(config.joinUrl);",
    replace: "      if (r.kind === \"ok\" || r.kind === \"signed_in\") return navigate(config.memberUrl);",
  },
  {
    id: "JM9-terms-not-required",
    file: "customer/JoinApp.tsx",
    search: "<Btn onClick={() => void acceptTerms()} disabled={!terms || busy}",
    replace: "<Btn onClick={() => void acceptTerms()} disabled={busy}",
  },
  {
    id: "JM10-honeypot-not-sent",
    file: "customer/joinApi.ts",
    search: "password_confirm: form.confirm, evc_extra: honeypot });",
    replace: "password_confirm: form.confirm, evc_extra: \"\" });",
  },
  {
    id: "JM11-checkout-url-ignored",
    file: "customer/JoinApp.tsx",
    search: "      if (r.kind === \"checkout\" || r.kind === \"member\") return navigate(r.url);",
    replace: "      if (r.kind === \"checkout\" || r.kind === \"member\") return navigate(config.memberUrl);",
  },
  {
    id: "JM12-browser-checks-skipped",
    file: "customer/JoinApp.tsx",
    search: "    if (Object.keys(found).length > 0) return showErrors(found);\n",
    replace: "",
  },
  {
    id: "JM13-password-min-two",
    file: "customer/joinRules.ts",
    search: "  if (length < PASSWORD_MIN) return JOIN_MESSAGES.passwordShort;",
    replace: "  if (length < 2) return JOIN_MESSAGES.passwordShort;",
  },
  {
    id: "JM14-email-optional",
    file: "customer/joinRules.ts",
    search: "  if (email === \"\") errors.email = JOIN_MESSAGES.emailMissing;",
    replace: "  if (email === \"\") void 0;",
  },
  {
    id: "JM15-poster-qr-of-another-text",
    file: "customer/PosterApp.tsx",
    search: "<QrSvg text={config.joinUrl} size={420}",
    replace: "<QrSvg text={config.joinUrl + \"#poster\"} size={420}",
  },
  {
    id: "JM16-try-later-not-parsed",
    file: "customer/joinApi.ts",
    search: "    case \"try_later\":\n",
    replace: "",
  },
  {
    id: "JM17-try-later-shown-as-rate-limit",
    file: "customer/JoinApp.tsx",
    search: "return setNotice({ body: JOIN_COPY.errors.tryLater });",
    replace: "return setNotice({ body: JOIN_COPY.errors.rateLimited });",
  },
  {
    id: "JM18-honeypot-autofill-name",
    file: "customer/JoinApp.tsx",
    search: "name=\"evc_extra\" type=\"text\"",
    replace: "name=\"website\" type=\"text\"",
  },
  // STAGE-08 round 4: plain permalinks (…/index.php?rest_route=…) for the staff and customer apps, and the logo.
  {
    id: "PP1-plain-any-rest-route",
    file: "lib/restRoute.ts",
    search: "if (aliases !== 1 || routes.length !== 1 || routes[0] !== namespace) return null;",
    replace: "if (aliases !== 1 || routes.length !== 1) return null;",
  },
  {
    id: "PP2-plain-two-rest-routes",
    file: "lib/restRoute.ts",
    search: "if (aliases !== 1 || routes.length !== 1 || routes[0] !== namespace) return null;",
    replace: "if (routes[0] !== namespace) return null;",
  },
  {
    id: "PP3-plain-any-path",
    file: "lib/restRoute.ts",
    search: "    if (home === null || (url.pathname !== home && url.pathname !== `${home}index.php`)) return null;\n",
    replace: "",
  },
  {
    id: "PP4-cross-origin-base",
    file: "lib/restRoute.ts",
    search: "if (url.origin !== origin || (url.protocol",
    replace: "if ((url.protocol",
  },
  {
    id: "PP5-fragment-accepted",
    file: "lib/restRoute.ts",
    search: "  if (value.includes(\"#\") || hasDotSegment(value)) return null;",
    replace: "  if (hasDotSegment(value)) return null;",
  },
  {
    id: "PP6-plain-route-appended-to-path",
    file: "lib/restRoute.ts",
    search: "  if (current !== null) {",
    replace: "  if (current === \"never\") {",
  },
  {
    id: "PP7-plain-other-params-dropped",
    file: "lib/restRoute.ts",
    search: "    url.searchParams.set(REST_ROUTE, `${current.replace(/\\/+$/, \"\")}${route}`);",
    replace: "    url.search = \"\";\n    url.searchParams.set(REST_ROUTE, `${current.replace(/\\/+$/, \"\")}${route}`);",
  },
  {
    id: "PP8-staff-session-concatenated",
    file: "staff/staffApi.ts",
    search: "staffFetch(restRouteUrl(config.restBase, path),",
    replace: "staffFetch(`${config.restBase}${path}`,",
  },
  {
    id: "PP9-staff-lookup-concatenated",
    file: "staff/member/memberApi.ts",
    search: "  const lookupUrl = restRouteUrl(base, \"/members/lookup\");",
    replace: "  const lookupUrl = `${base}/members/lookup`;",
  },
  {
    id: "PP10-redeem-concatenated",
    file: "restClubService.ts",
    search: "res = await doFetch(restRouteUrl(baseUrl, path), {",
    replace: "res = await doFetch(`${baseUrl}${path}`, {",
  },
  {
    id: "PP11-staff-old-pretty-only-check",
    file: "staff/config.ts",
    search: "  const restBase = sameOriginRestBase(d.restBase, origin, STAFF_NAMESPACE, d.homePath);",
    replace: "  const restBase = sameOriginRestBase(d.restBase, origin, STAFF_NAMESPACE, d.homePath);\n  if (restBase && new URL(restBase).searchParams.has(\"rest_route\")) return { ok: false, reason: \"rest_base\" };",
  },
  {
    id: "PP12-logo-site-root-path",
    file: "preview/ds.tsx",
    search: "<img src={logoUrl}",
    replace: "<img src=\"/logo-evaggelou-color.png\"",
  },
  {
    id: "PP13-offer-pay-not-full-width",
    file: "preview/CustomerPreview.tsx",
    search: 'className="w-full min-h-14 px-8',
    replace: 'className="min-h-14 px-8',
  },
  {
    id: "PP14-offer-account-link-as-a-button",
    file: "preview/CustomerPreview.tsx",
    search: 'className="t-small self-center py-3',
    replace: 'className="rounded-full bg-[var(--brass)] w-full py-3',
  },
  // STAGE-08 round 5: PHP aliases of rest_route, the home path, empty fragments, dot-segments, relative bases.
  {
    id: "PP15-php-alias-not-counted",
    file: "lib/restRoute.ts",
    search: "    if (phpParamNames(key).includes(REST_ROUTE)) count += 1;",
    replace: "    if (key === REST_ROUTE) count += 1;",
  },
  {
    id: "PP16-unmatched-bracket-not-aliased",
    file: "lib/restRoute.ts",
    search: "  return [`${head}_${tail}`, `${head}_${tail.replace(/[ .[]/g, \"_\")}`];",
    replace: "  return [name];",
  },
  {
    id: "PP17-pretty-base-alias-accepted",
    file: "lib/restRoute.ts",
    search: "  if (aliases !== 0) return null;\n",
    replace: "",
  },
  {
    id: "PP18-plain-old-any-folder-rule",
    file: "lib/restRoute.ts",
    search: "    if (home === null || (url.pathname !== home && url.pathname !== `${home}index.php`)) return null;",
    replace: "    if (!/\\/(?:index\\.php)?$/.test(url.pathname)) return null;",
  },
  {
    id: "PP19-plain-without-home-path-defaults-to-root",
    file: "lib/restRoute.ts",
    search: "    const home = validHomePath(homePath, origin);\n    if (home === null || (url.pathname",
    replace: "    const home = validHomePath(homePath, origin) ?? \"/\";\n    if (home === null || (url.pathname",
  },
  {
    id: "PP20-raw-dot-segments-normalised-away",
    file: "lib/restRoute.ts",
    search: "  if (value.includes(\"#\") || hasDotSegment(value)) return null;",
    replace: "  if (value.includes(\"#\")) return null;",
  },
  {
    id: "PP21-relative-base-text-join",
    file: "lib/restRoute.ts",
    search: "    url = new URL(base, RELATIVE_ORIGIN);\n    relative = true;",
    replace: "    return `${base.replace(/\\/+$/, \"\")}${route}`;",
  },
  {
    id: "PP22-staff-home-path-not-passed",
    file: "staff/config.ts",
    search: "sameOriginRestBase(d.restBase, origin, STAFF_NAMESPACE, d.homePath);\n  if (!restBase)",
    replace: "sameOriginRestBase(d.restBase, origin, STAFF_NAMESPACE, \"/\");\n  if (!restBase)",
  },
  {
    id: "PP23-join-home-path-not-passed",
    file: "customer/joinConfig.ts",
    search: "  const restBase = restBaseOk(d.restBase, origin, d.homePath);",
    replace: "  const restBase = restBaseOk(d.restBase, origin, \"/\");",
  },
  {
    id: "PP24-customer-home-path-not-passed",
    file: "customer/config.ts",
    search: "sameOriginRestBase(d.restBase, origin, CUSTOMER_NAMESPACE, d.homePath);",
    replace: "sameOriginRestBase(d.restBase, origin, CUSTOMER_NAMESPACE, \"/\");",
  },
  // STAGE-08 round 6, owner decision D21: the QR is always shown; automatic issuing with backoff and a hard cap.
  {
    id: "QR21-1-not-kept-shows-no-qr",
    file: "customer/memberQr.ts",
    search: "    return this.issue(mine, account, concurrentRetries);\n  }\n\n  private async issue",
    replace: "    return this.settle(mine, { phase: \"error\" });\n  }\n\n  private async issue",
  },
  {
    id: "QR22-1-flow-asks-for-a-replace",
    file: "customer/memberQr.ts",
    search: "    const issued = await this.api.issue();",
    replace: "    const issued = await (this.api.issue as (replace: boolean) => Promise<QrIssue>)(true);",
  },
  {
    id: "QR21-3-no-retry-after-an-error",
    file: "customer/memberQr.ts",
    search: "    if (next.phase !== \"error\" && next.phase !== \"unavailable\") return;",
    replace: "    return;",
  },
  {
    id: "QR21-4-no-backoff",
    file: "customer/memberQr.ts",
    search: "    const step = QR_RETRY_DELAYS_MS[Math.min(this.failures, QR_RETRY_DELAYS_MS.length - 1)];",
    replace: "    const step = QR_RETRY_DELAYS_MS[0];",
  },
  {
    id: "QR21-5-no-request-cap",
    file: "customer/memberQr.ts",
    search: "    if (this.sent.length >= QR_MAX_REQUESTS_PER_MINUTE) return false;\n",
    replace: "",
  },
  {
    id: "QR21-6-no-post-cap",
    file: "customer/memberQr.ts",
    search: "    if (issue && this.sent.filter((r) => r.issue).length >= QR_MAX_ISSUES_PER_MINUTE) return false;\n",
    replace: "",
  },
  {
    id: "QR21-7-spent-budget-not-waited-for",
    file: "customer/memberQr.ts",
    search: "    }, Math.max(step, this.budgetWait()));",
    replace: "    }, step);",
  },
  {
    id: "QR21-8-wake-not-throttled",
    file: "customer/memberQr.ts",
    search: "    if (since >= wait) void this.open(this.account, true);",
    replace: "    void this.open(this.account, true);",
  },
  {
    id: "QR21-9-wake-hides-the-qr",
    file: "customer/memberQr.ts",
    search: "    if (!(quiet && this.showing())) {\n      this.set({ phase: \"loading\" });",
    replace: "    if (true) {\n      this.set({ phase: \"loading\" });",
  },
  {
    id: "QR21-10-no-visibility-listener",
    file: "customer/MemberQrPanel.tsx",
    search: "    doc.addEventListener(\"visibilitychange\", onVisible);\n",
    replace: "",
  },
  {
    id: "QR21-11-sign-out-keeps-the-retry",
    file: "customer/memberQr.ts",
    search: "    this.generation++;\n    this.cancelRetry();\n    this.account = null;",
    replace: "    this.generation++;\n    this.account = null;",
  },
  {
    id: "QR21-12-final-answers-retried",
    file: "customer/memberQr.ts",
    search: "    if (next.phase !== \"error\" && next.phase !== \"unavailable\") return;",
    replace: "    if (next.phase === \"off\") return;",
  },
  {
    id: "QR21-13-button-next-to-the-qr",
    file: "customer/MemberQrPanel.tsx",
    search: "            <QrSvg text={state.token} size={196} />\n          </div>\n          <p className=\"t-small mt-3 text-[var(--ink-2)]\">Ο κωδικός σας μένει",
    replace: "            <QrSvg text={state.token} size={196} />\n            <button type=\"button\" onClick={() => flow.retry()}>Νέο QR</button>\n          </div>\n          <p className=\"t-small mt-3 text-[var(--ink-2)]\">Ο κωδικός σας μένει",
  },
  // QR21-14-loading-hidden-during-the-post removed in STAGE-08 round 17: the re-render it guarded only served the old
  // sample-card rule (CustomerApp waited for seenRoute()); the card now shows «Φόρτωση…» from the first render, so the
  // line is gone and the mutant would be equivalent (CI run 45138545955, shard 3).
  {
    id: "QR21-15-retry-in-any-state",
    file: "customer/memberQr.ts",
    search: "    if (phase === \"error\" || phase === \"unavailable\") void this.open();\n  }\n\n  /** Takes one",
    replace: "    void this.open();\n  }\n\n  /** Takes one",
  },
  {
    id: "QR21-16-qr-exists-is-a-dead-end",
    file: "customer/memberQr.ts",
    search: "    if (issued.kind === \"qr_exists\" || issued.kind === \"concurrent_change\") {",
    replace: "    if (issued.kind === \"concurrent_change\") {",
  },
  // STAGE-08 round 6: review nits on restRoute.ts.
  {
    id: "PP25-tab-cr-lf-accepted",
    file: "lib/restRoute.ts",
    search: "  if (STRIPPED_BY_URL_PARSER.test(value)) return null;\n",
    replace: "",
  },
  {
    id: "PP26-pretty-base-outside-home-path",
    file: "lib/restRoute.ts",
    search: "    if (home === null || !path.startsWith(home)) return null;\n  }\n  url.pathname",
    replace: "    if (home === null) return null;\n  }\n  url.pathname",
  },
  {
    id: "PP27-relative-base-not-root-relative",
    file: "lib/restRoute.ts",
    search: "    if (!/^\\/(?![/\\\\])/.test(base)) throw new TypeError(\"REST base is neither absolute nor root-relative\");\n",
    replace: "",
  },
  {
    id: "PP28-url-builder-accepts-tab",
    file: "lib/restRoute.ts",
    search: "  if (STRIPPED_BY_URL_PARSER.test(base)) throw new TypeError(\"REST base with a tab or line break\");\n",
    replace: "",
  },
  // STAGE-08 round 7: owner decision D22 (one stable QR, never a replace from the client), MAJOR-1 (a shown QR
  // survives a failed check; the phone's copy while offline), LOW-3 (pause off the card), LOW-4, survived mutants.
  {
    id: "QR22-2-card-says-the-code-changes",
    file: "customer/MemberQrPanel.tsx",
    search: "Ο κωδικός σας μένει ίδιος σε όλες τις συσκευές σας και δεν αλλάζει όταν ανοίγετε την κάρτα.",
    replace: "Ο κωδικός ανανεώνεται αυτόματα· μόλις ανανεωθεί, ο παλιός και κάθε στιγμιότυπο οθόνης του δεν ισχύουν πια στο ταμείο.",
  },
  {
    id: "QR22-3-no-screenshot-line",
    file: "customer/MemberQrPanel.tsx",
    search: "          <p className=\"t-small mt-1 text-[var(--ink-2)]\">Στιγμιότυπο οθόνης ισχύει κανονικά στο ταμείο, από όποια συσκευή κι αν το δείξετε.</p>\n",
    replace: "",
  },
  {
    id: "R7-1-quiet-error-drops-the-qr",
    file: "customer/memberQr.ts",
    search: "    if (first && this.showing()) {",
    replace: "    if (false) {",
  },
  {
    id: "R7-2-quiet-retry-not-silent",
    file: "customer/memberQr.ts",
    search: "      this.unsure = true;\n      return this.schedule(mine, true);",
    replace: "      this.unsure = true;\n      return this.schedule(mine, false);",
  },
  {
    id: "R7-3-no-retry-after-a-quiet-failure",
    file: "customer/memberQr.ts",
    search: "      this.unsure = true;\n      return this.schedule(mine, true);",
    replace: "      this.unsure = true;\n      return;",
  },
  {
    id: "R7-4-offline-open-shows-nothing",
    file: "customer/memberQr.ts",
    search: "    const kept = first && this.keeper.peek ? await this.keeper.peek(account) : null;",
    replace: "    const kept: string | null = null;",
  },
  {
    id: "R7-5-peek-any-account",
    file: "customer/qrStore.ts",
    search: "          if (r !== null && r.a === a) found.push(r.t);",
    replace: "          if (r !== null) found.push(r.t);",
  },
  {
    id: "R7-6-stale-qr-kept-after-409",
    file: "customer/memberQr.ts",
    search: "    if (first && this.showing()) {",
    replace: "    if (this.showing()) {",
  },
  {
    id: "R7-7-wake-ignores-a-failed-check",
    file: "customer/memberQr.ts",
    search: "    const wait = this.unsure || phase === \"unchecked\" ? QR_RETRY_DELAYS_MS[0] : QR_WAKE_MIN_INTERVAL_MS;",
    replace: "    const wait = QR_WAKE_MIN_INTERVAL_MS;",
  },
  {
    id: "R7-8-pause-keeps-the-retry",
    file: "customer/memberQr.ts",
    search: "    this.paused = true;\n    this.cancelRetry();",
    replace: "    this.paused = true;",
  },
  {
    id: "R7-9-pause-lets-the-get-in-flight-post",
    file: "customer/memberQr.ts",
    search: "    this.generation++;\n    this.paused = true;",
    replace: "    this.paused = true;",
  },
  {
    id: "R7-10-wake-while-paused",
    file: "customer/memberQr.ts",
    search: "    if (this.account === null || this.paused) return;",
    replace: "    if (this.account === null) return;",
  },
  {
    id: "R7-11-retry-while-paused",
    file: "customer/memberQr.ts",
    search: "    if (this.paused) return;\n    const phase = this.state.phase;\n    if (phase === \"error\" || phase === \"unavailable\") void this.open();",
    replace: "    const phase = this.state.phase;\n    if (phase === \"error\" || phase === \"unavailable\") void this.open();",
  },
  {
    id: "R7-12-other-tab-change-while-paused",
    file: "customer/memberQr.ts",
    search: "      if (this.paused) return;\n      if (this.state.phase === \"shown\"",
    replace: "      if (this.state.phase === \"shown\"",
  },
  {
    id: "R7-13-app-never-pauses",
    file: "customer/CustomerApp.tsx",
    search: "    return () => qrFlow.pause();",
    replace: "    return;",
  },
  {
    id: "R7-14-panel-keeps-visibility-listener",
    file: "customer/MemberQrPanel.tsx",
    search: "      doc.removeEventListener(\"visibilitychange\", onVisible);\n",
    replace: "",
  },
  {
    id: "R7-15-panel-keeps-focus-listener",
    file: "customer/MemberQrPanel.tsx",
    search: "      globalThis.removeEventListener?.(\"focus\", onVisible);\n",
    replace: "",
  },
  {
    id: "R7-16-panel-keeps-online-listener",
    file: "customer/MemberQrPanel.tsx",
    search: "      globalThis.removeEventListener?.(\"online\", onVisible);\n",
    replace: "",
  },
  {
    id: "R7-17-no-online-listener",
    file: "customer/MemberQrPanel.tsx",
    search: "    globalThis.addEventListener?.(\"online\", onVisible);\n",
    replace: "",
  },
  {
    id: "R7-18-wake-while-loading",
    file: "customer/memberQr.ts",
    search: "    if (phase === \"loading\" || phase === \"checking\" || phase === \"off\") return;",
    replace: "    if (phase === \"checking\" || phase === \"off\") return;",
  },
  {
    id: "R7-19-two-re-reads-after-a-409",
    file: "customer/memberQr.ts",
    search: "      if (concurrentRetries >= 1) return this.settle(mine, { phase: \"error\" });",
    replace: "      if (concurrentRetries >= 2) return this.settle(mine, { phase: \"error\" });",
  },
  {
    id: "R7-20-error-wake-not-throttled",
    file: "customer/memberQr.ts",
    search: "      if (since >= QR_RETRY_DELAYS_MS[0]) void this.open();",
    replace: "      void this.open();",
  },
  {
    id: "R7-21-unchecked-shown-as-verified",
    file: "customer/memberQr.ts",
    search: "    this.set({ phase: \"unchecked\", token: kept });",
    replace: "    this.set({ phase: \"shown\", token: kept, issuedAt: \"\", fresh: false });",
  },
  {
    id: "PP29-invalid-home-path-ignored-for-a-pretty-base",
    file: "lib/restRoute.ts",
    search: "    if (home === null || !path.startsWith(home)) return null;\n  }\n  url.pathname",
    replace: "    if (home !== null && !path.startsWith(home)) return null;\n  }\n  url.pathname",
  },
  // STAGE-08 round 8, owner decision D23: the member card's real coffee figures (GET /me/coffees).
  {
    id: "D23-1-figures-of-another-day-shown",
    file: "customer/liveView.ts",
    search: "  const known = coffees !== null && coffees.today === today.date;",
    replace: "  const known = coffees !== null;",
  },
  {
    id: "D23-2-taken-today-ignored",
    file: "customer/liveView.ts",
    search: "    coffeeUsedToday: known ? coffees.takenToday : false,",
    replace: "    coffeeUsedToday: false,",
  },
  {
    id: "D23-3-month-count-ignored",
    file: "customer/liveView.ts",
    search: "    visitsThisMonth: known ? coffees.thisMonth : 0,",
    replace: "    visitsThisMonth: 0,",
  },
  {
    id: "D23-4-figures-always-unavailable",
    file: "customer/liveView.ts",
    search: "    ...(known ? {} : { clubData: \"unavailable\" as const }),",
    replace: "    clubData: \"unavailable\" as const,",
  },
  {
    id: "D23-5-history-claimed-by-the-live-card",
    file: "customer/liveView.ts",
    search: "    historyData: history === null ? \"unavailable\" : \"recent\",\n  };",
    replace: "  };",
  },
  {
    id: "D23-6-week-strip-without-history",
    file: "preview/CustomerPreview.tsx",
    search: "{!clubDataUnavailable && view.historyData === undefined && (<>",
    replace: "{!clubDataUnavailable && (<>",
  },
  {
    id: "D23-7-history-page-claims-no-coffees",
    file: "preview/CustomerPreview.tsx",
    search: "  return view.historyData === \"unavailable\" || (view.clubData === \"unavailable\" && view.historyData !== \"recent\");",
    replace: "  return view.clubData === \"unavailable\" && view.historyData !== \"recent\";",
  },
  {
    id: "D23-8-parse-accepts-extra-keys",
    file: "customer/coffeesApi.ts",
    search: "  if (c.state !== \"member\" || !keysAre(c, [\"state\", \"today\", \"taken_today\", \"this_month\"])) return null;",
    replace: "  if (c.state !== \"member\") return null;",
  },
  {
    id: "D23-9-parse-accepts-an-impossible-day",
    file: "customer/coffeesApi.ts",
    search: "  return d.toISOString().slice(0, 10) === v;",
    replace: "  return true;",
  },
  {
    id: "D23-10-month-above-31-accepted",
    file: "customer/coffeesApi.ts",
    search: "  if (month < 0 || month > 31 || (c.taken_today && month < 1)) return null;",
    replace: "  if (month < 0 || (c.taken_today && month < 1)) return null;",
  },
  {
    id: "D23-11-taken-today-with-a-zero-month",
    file: "customer/coffeesApi.ts",
    search: "  if (month < 0 || month > 31 || (c.taken_today && month < 1)) return null;",
    replace: "  if (month < 0 || month > 31) return null;",
  },
  {
    id: "D23-12-no-route-read-as-error",
    file: "customer/coffeesApi.ts",
    search: "        if (reply.status === 404) return { kind: \"off\" };\n",
    replace: "",
  },
  {
    id: "D23-13-wake-not-throttled",
    file: "customer/memberCoffees.ts",
    search: "    if (this.clock.now() - this.lastAsk < wait) return;\n",
    replace: "",
  },
  {
    id: "D23-14-failure-keeps-the-stale-figures",
    file: "customer/memberCoffees.ts",
    search: "    this.set(null);\n  }\n}\n",
    replace: "  }\n}\n",
  },
  {
    id: "D23-15-no-hard-cap",
    file: "customer/memberCoffees.ts",
    search: "    if (this.sent.length >= COFFEES_MAX_REQUESTS_PER_MINUTE) return false;\n",
    replace: "",
  },
  {
    id: "D23-16-no-route-asked-again",
    file: "customer/memberCoffees.ts",
    search: "    if (result.kind === \"off\" || result.kind === \"signed_out\" || result.kind === \"forbidden\") this.off = true;\n",
    replace: "",
  },
  {
    id: "D23-25-signed-out-asked-again",
    file: "customer/memberCoffees.ts",
    search: " || result.kind === \"signed_out\" || result.kind === \"forbidden\") this.off = true;",
    replace: ") this.off = true;",
  },
  {
    id: "D23-26-not-a-member-read-as-a-failure",
    file: "customer/memberCoffees.ts",
    search: "    this.failed = result.kind !== \"not_member\" && result.kind !== \"member_disabled\";",
    replace: "    this.failed = true;",
  },
  {
    id: "D23-17-two-requests-at-once",
    file: "customer/memberCoffees.ts",
    search: "    if (this.account === null || this.paused || this.off || this.inFlight) return;",
    replace: "    if (this.account === null || this.paused || this.off) return;",
  },
  {
    id: "D23-18-account-switch-keeps-the-figures",
    file: "customer/memberCoffees.ts",
    search: "      this.set(null);\n    }\n    this.paused = false;",
    replace: "    }\n    this.paused = false;",
  },
  {
    id: "D23-19-pause-ignored",
    file: "customer/memberCoffees.ts",
    search: "    this.paused = true;\n",
    replace: "",
  },
  {
    id: "D23-20-no-visibility-refresh",
    file: "customer/CustomerApp.tsx",
    search: "    doc?.addEventListener(\"visibilitychange\", onVisible);\n",
    replace: "",
  },
  {
    id: "D23-21-listener-left-after-unmount",
    file: "customer/CustomerApp.tsx",
    search: "      doc?.removeEventListener(\"visibilitychange\", onVisible);\n",
    replace: "",
  },
  {
    id: "D23-22-card-open-does-not-ask",
    file: "customer/CustomerApp.tsx",
    search: "    if (onCard) coffeesFlow?.wake();",
    replace: "    void onCard;",
  },
  {
    id: "D23-23-figures-not-passed-to-the-card",
    file: "customer/CustomerApp.tsx",
    search: "    const view = toLiveView(result.me, now(), coffees, history);",
    replace: "    const view = toLiveView(result.me, now(), null, history);",
  },
  {
    id: "D23-24-dashboard-plural-for-one",
    file: "preview/CustomerPreview.tsx",
    search: " : view.visitsThisMonth === 1 ? \"1 καφές\" : `${view.visitsThisMonth} καφέδες`]",
    replace: " : `${view.visitsThisMonth} καφέδες`]",
  },
  // ---- Round 9, owner decision D24 (+ round-8 LOW-1 / NIT-3): the till's step-by-step order, the prepared
  //      reply, the lookup history, the member card history and the Athens-midnight re-render.
  {
    id: "D24-P1-hidden-group-kept",
    file: "staff/member/preparedOrder.ts",
    search: "  for (let i = 0; i < 2; i++) {\n    const visible = visibleGroups(coffee, new Map(Object.entries(choices)));",
    replace: "  for (let i = 0; i < 0; i++) {\n    const visible = visibleGroups(coffee, new Map(Object.entries(choices)));",
  },
  {
    id: "D24-P2-exclusive-quick-notes-together",
    file: "staff/member/preparedOrder.ts",
    search: "    return set === undefined || !allowed.slice(i + 1).some((later) => catalogue.exclusive.get(later) === set);",
    replace: "    return true;",
  },
  {
    id: "D24-P3-quick-note-of-another-coffee",
    file: "staff/member/preparedOrder.ts",
    search: "  const allowed = ids.filter((id, i) => coffee.quickNotes.includes(id) && ids.indexOf(id) === i);",
    replace: "  const allowed = ids.filter((id, i) => ids.indexOf(id) === i);",
  },
  {
    id: "D24-P4-html-typed-into-the-note",
    file: "staff/member/preparedOrder.ts",
    search: "  const cleaned = raw.replace(/[<>]/g, \"\").replace(/[\\p{Cc}\\p{Cf}]/gu, \" \");",
    replace: "  const cleaned = raw.replace(/[\\p{Cc}\\p{Cf}]/gu, \" \");",
  },
  {
    id: "D24-P5-note-not-capped",
    file: "staff/member/preparedOrder.ts",
    search: "  return [...cleaned].slice(0, NOTE_MAX).join(\"\");",
    replace: "  return cleaned;",
  },
  {
    id: "D24-P6-incomplete-order-sent",
    file: "staff/member/preparedOrder.ts",
    search: "  if (!isComplete(catalogue, normal) || normal.coffee === null) return null;",
    replace: "  if (normal.coffee === null) return null;",
  },
  {
    id: "D24-P7-note-sent-as-typed",
    file: "staff/member/preparedOrder.ts",
    search: "      note: catalogue.freeTextNote ? noteToSend(normal.note) : null,",
    replace: "      note: catalogue.freeTextNote ? normal.note : null,",
  },
  {
    id: "D24-P8-required-step-cleared",
    file: "staff/member/preparedOrder.ts",
    search: "  if (!g || g.required || order.choices[group] === undefined) return order;",
    replace: "  if (!g || order.choices[group] === undefined) return order;",
  },
  {
    id: "D24-P9-retired-option-pre-filled",
    file: "staff/member/preparedOrder.ts",
    search: "    if (v !== undefined && g.options.some((o) => o.id === v)) choices[g.id] = v;",
    replace: "    if (v !== undefined) choices[g.id] = v;",
  },
  {
    id: "D24-P10-note-kept-when-the-catalogue-forbids-it",
    file: "staff/member/preparedOrder.ts",
    search: "note: catalogue.freeTextNote ? sanitizeNote(order.note) : \"\" };",
    replace: "note: sanitizeNote(order.note) };",
  },
  {
    id: "D24-R1-replay-instruction-not-checked",
    file: "staff/member/preparedReply.ts",
    search: "    return instruction === expected ? { kind: \"replayed\"",
    replace: "    return instruction !== \"\" ? { kind: \"replayed\"",
  },
  {
    id: "D24-R2-any-retry-id-recovers",
    file: "staff/member/preparedReply.ts",
    search: "raw.retry_request_id === sent.requestId ? { kind: \"unresolved\" }",
    replace: "true ? { kind: \"unresolved\" }",
  },
  {
    id: "D24-R3-another-members-record",
    file: "staff/member/preparedReply.ts",
    search: " || v.member_id !== memberId",
    replace: "",
  },
  {
    id: "D24-R4-time-off-the-athens-day",
    file: "staff/member/preparedReply.ts",
    search: "athensDayOfStamp(v.redeemed_at_utc) !== v.business_date",
    replace: "false",
  },
  {
    id: "D24-R5-extra-keys-accepted",
    file: "staff/member/preparedReply.ts",
    search: "  return KEYS.every((k) => keys.includes(k)) && keys.every((k) => KEYS.includes(k) || optional.includes(k));",
    replace: "  return KEYS.every((k) => keys.includes(k));",
  },
  {
    id: "D24-M1-history-item-extra-keys",
    file: "staff/member/memberApi.ts",
    search: "    if (!isRecord(item) || !keysAre(item, [\"business_date\", \"coffee_label\", \"details\", \"note\", \"prefill\", \"prefill_partial\"])) return null;",
    replace: "    if (!isRecord(item)) return null;",
  },
  {
    id: "D24-M2-history-note-unbounded",
    file: "staff/member/memberApi.ts",
    search: "    if (note !== null && !isText(note, 80)) return null;\n    const prefill",
    replace: "    const prefill",
  },
  {
    id: "D24-M3-prepared-not-boolean",
    file: "staff/member/memberApi.ts",
    search: "  if (typeof body.prepared !== \"boolean\") return null;\n",
    replace: "",
  },
  {
    id: "D24-M4-catalogue-not-approved",
    file: "staff/member/memberApi.ts",
    search: "    return catalogue.status === \"approved\" && catalogue.version === body.catalogue_version ? catalogue : null;",
    replace: "    return catalogue.version === body.catalogue_version ? catalogue : null;",
  },
  {
    id: "D24-M5-prepared-unavailable-ignored",
    file: "staff/member/memberApi.ts",
    search: "      if (reply.status === 409 && envelopeCode(reply.body) === \"prepared_unavailable\") return { kind: \"prepared_unavailable\" };\n",
    replace: "",
  },
  {
    id: "D24-M6-lookup-without-history",
    file: "staff/member/memberApi.ts",
    search: "          body: JSON.stringify({ method: \"qr\", qr_token: scanned, history: true }),",
    replace: "          body: JSON.stringify({ method: \"qr\", qr_token: scanned }),",
  },
  {
    id: "D24-F1-new-id-on-retry",
    file: "staff/member/counterFlow.ts",
    search: "    if (this.preparedIntent === null || this.preparedIntent.key !== key) this.preparedIntent = { key, requestId: this.makeId() };",
    replace: "    this.preparedIntent = { key, requestId: this.makeId() };",
  },
  {
    id: "D24-F2-order-changeable-while-unresolved",
    file: "staff/member/counterFlow.ts",
    search: " && s.status === \"active\" && s.redeem === \"idle\" && this.catalogue !== null ?",
    replace: " && s.status === \"active\" && this.catalogue !== null ?",
  },
  {
    id: "D24-F3-pre-fill-recorded-without-review",
    file: "staff/member/counterFlow.ts",
    search: "      this.patch({ ...s, order: fromPrefill(this.catalogue, prefill), editing: null, message: null });\n      return;",
    replace: "      this.patch({ ...s, order: fromPrefill(this.catalogue, prefill), editing: null, message: null });\n      void this.redeem();\n      return;",
  },
  {
    id: "D24-F4-replay-says-nothing",
    file: "staff/member/counterFlow.ts",
    search: "reply.instruction === \"do_not_prepare_for_today\" ? EARLIER_DAY_MESSAGE : REPLAYED_MESSAGE });",
    replace: "reply.instruction === \"do_not_prepare_for_today\" ? EARLIER_DAY_MESSAGE : null });",
  },
  {
    id: "D24-F5-integrity-failure-still-active",
    file: "staff/member/counterFlow.ts",
    search: "        this.patch({ ...s, status: \"used_today\", redeem: \"idle\", message: INTEGRITY_MESSAGE });",
    replace: "        this.patch({ ...s, redeem: \"idle\", message: INTEGRITY_MESSAGE });",
  },
  {
    id: "D24-F6-no-v1-after-prepared-unavailable",
    file: "staff/member/counterFlow.ts",
    search: "        this.patch({ ...s, prepared: false, coffee:",
    replace: "        this.patch({ ...s, prepared: true, coffee:",
  },
  {
    id: "D24-F7-stale-catalogue-not-reloaded",
    file: "staff/member/counterFlow.ts",
    search: "          this.catalogue = null;\n",
    replace: "",
  },
  {
    id: "D24-F8-prepared-without-the-servers-word",
    file: "staff/member/counterFlow.ts",
    search: "          prepared: outcome.history?.prepared === true && this.catalogue !== null,",
    replace: "          prepared: this.catalogue !== null,",
  },
  {
    id: "D24-S1-same-as-last-when-locked",
    file: "staff/member/CounterScreens.tsx",
    search: "  const canRepeat = state.status === \"active\" && state.redeem === \"idle\" && last.prefill !== null;",
    replace: "  const canRepeat = last.prefill !== null;",
  },
  {
    id: "D24-S2-history-note-hidden",
    file: "staff/member/CounterScreens.tsx",
    search: "            {r.note !== null && <p className=\"text-[13.5px] text-espresso/70\">Σημείωση: {r.note}</p>}\n",
    replace: "",
  },
  {
    id: "D24-S4-small-option-buttons",
    file: "staff/member/CounterScreens.tsx",
    search: "const BTN_CHOICE = \"min-h-14 ",
    replace: "const BTN_CHOICE = \"min-h-10 ",
  },
  {
    id: "D24-H1-history-extra-keys",
    file: "customer/historyApi.ts",
    search: "    if (!isRecord(item) || !keysAre(item, [\"business_date\", \"coffee\", \"details\"])) return null;",
    replace: "    if (!isRecord(item)) return null;",
  },
  {
    id: "D24-H2-history-order-not-checked",
    file: "customer/historyApi.ts",
    search: "    if (previous !== null && day >= previous) return null;\n",
    replace: "",
  },
  {
    id: "D24-H3-history-origin-check-removed",
    file: "customer/historyApi.ts",
    search: "        if (new URL(url).origin !== new URL(config.restBase).origin) return { kind: \"error\" };\n",
    replace: "",
  },
  {
    id: "D24-H4-more-than-five",
    file: "customer/historyApi.ts",
    search: " || h.items.length > HISTORY_MAX_ITEMS",
    replace: "",
  },
  {
    id: "D24-HF1-failure-keeps-the-stale-list",
    file: "customer/memberHistory.ts",
    search: "    this.set(null);\n  }\n}\n",
    replace: "  }\n}\n",
  },
  {
    id: "D24-HF2-no-route-asked-again",
    file: "customer/memberHistory.ts",
    search: "    if (result.kind === \"off\" || result.kind === \"signed_out\" || result.kind === \"forbidden\") this.off = true;\n",
    replace: "",
  },
  {
    id: "D24-HF3-account-switch-keeps-the-list",
    file: "customer/memberHistory.ts",
    search: "      this.set(null);\n    }\n    this.paused = false;",
    replace: "    }\n    this.paused = false;",
  },
  {
    id: "D24-L1-history-not-passed-to-the-card",
    file: "customer/CustomerApp.tsx",
    search: "    const view = toLiveView(result.me, now(), coffees, history);",
    replace: "    const view = toLiveView(result.me, now(), coffees);",
  },
  {
    id: "D24-L2-no-midnight-re-render",
    file: "customer/CustomerApp.tsx",
    search: "      setDay((d) => d + 1);\n",
    replace: "",
  },
  {
    id: "D24-L3-midnight-timer-left-running",
    file: "customer/CustomerApp.tsx",
    search: "    return () => timers.clearTimeout(id);",
    replace: "    return () => {};",
  },
  {
    id: "D24-L4-midnight-assumes-winter-time",
    file: "customer/liveView.ts",
    search: "  return Math.max(1000, at - now);",
    replace: "  return 86_400_000 - ((now + 7_200_000) % 86_400_000);",
  },
  {
    id: "D24-L5-week-strip-from-a-short-list",
    file: "preview/CustomerPreview.tsx",
    search: "{!clubDataUnavailable && view.historyData === undefined && (<>",
    replace: "{!clubDataUnavailable && view.historyData !== \"unavailable\" && (<>",
  },
  {
    id: "D24-L6-month-count-from-a-short-list",
    file: "preview/CustomerPreview.tsx",
    search: "{view.historyData !== \"recent\" && <span className=\"t-small t-num text-[var(--ink-2)]\">{rows.length} καφέδες</span>}",
    replace: "{<span className=\"t-small t-num text-[var(--ink-2)]\">{rows.length} καφέδες</span>}",
  },
  {
    id: "D24-L7-recorded-label-ignored",
    file: "preview/CustomerPreview.tsx",
    search: "<span className=\"t-body block font-medium text-[var(--ink)]\">{r.label ?? coffeeName(r.coffee)}</span>",
    replace: "<span className=\"t-body block font-medium text-[var(--ink)]\">{coffeeName(r.coffee)}</span>",
  },
  {
    id: "D23-27-origin-check-removed",
    file: "customer/coffeesApi.ts",
    search: "        if (new URL(url).origin !== new URL(config.restBase).origin) return { kind: \"error\" };\n",
    replace: "",
  },
  {
    id: "D23-28-answer-of-the-previous-account-shown",
    file: "customer/memberCoffees.ts",
    search: "    if (mine !== this.generation) return;\n    this.inFlight = false;",
    replace: "    this.inFlight = false;",
  },  // ---- STAGE-08 round 10: «Γίνετε μέλος» on the no-membership state (A) and round-9 nits NIT-3 / NIT-4 (B) ----
  // D24-S3 (maxLength removed) is gone: round 10 removed maxLength on purpose; R10-N3-1 now re-adds it as the mutant.
  {
    id: "R10-J1-join-url-of-another-site",
    file: "customer/config.ts",
    search: "    const url = sameOriginUrl(d.joinUrl, origin);",
    replace: "    const url = typeof d.joinUrl === \"string\" && d.joinUrl !== \"\" ? new URL(d.joinUrl, origin) : null;",
  },
  {
    id: "R10-J2-join-url-credentials-or-fragment-kept",
    file: "customer/config.ts",
    search: "    joinUrl = url && url.username === \"\" && url.password === \"\" && url.hash === \"\" ? url.href : \"\";",
    replace: "    joinUrl = url ? url.href : \"\";",
  },
  {
    id: "R10-J3-join-url-dropped",
    file: "customer/config.ts",
    search: "url.hash === \"\" ? url.href : \"\";",
    replace: "url.hash === \"\" ? \"\" : \"\";",
  },
  {
    id: "R10-J4-join-offered-in-every-state",
    file: "preview/customerView.ts",
    search: "  if (view.state !== \"none\" || !actions?.join) return null;",
    replace: "  if (!actions?.join) return null;",
  },
  {
    id: "R10-J5-join-shown-without-the-join-flow",
    file: "preview/customerView.ts",
    search: "  if (view.state !== \"none\" || !actions?.join) return null;\n  return { label: \"Γίνετε μέλος\", run: actions.join };",
    replace: "  if (view.state !== \"none\") return null;\n  return { label: \"Γίνετε μέλος\", run: actions?.join ?? (() => {}) };",
  },
  {
    id: "R10-J6-no-join-on-the-dashboard",
    file: "preview/CustomerPreview.tsx",
    search: "            {join && (\n              <Btn tone=\"brass\" onClick={join.run} className=\"min-h-14",
    replace: "            {false && join && (\n              <Btn tone=\"brass\" onClick={join.run} className=\"min-h-14",
  },
  {
    id: "R10-J7-no-join-on-the-card",
    file: "preview/CustomerSignature.tsx",
    search: "          {join && (\n            <Btn tone=\"brass\" onClick={join.run} className=\"mt-8 w-full",
    replace: "          {false && join && (\n            <Btn tone=\"brass\" onClick={join.run} className=\"mt-8 w-full",
  },
  {
    id: "R10-J8-join-goes-to-another-page",
    file: "preview/customerView.ts",
    search: "{ signOut, join: () => navigate(joinUrl) }",
    replace: "{ signOut, join: () => navigate(\"/\") }",
  },
  {
    id: "R10-J9-join-action-without-a-join-url",
    file: "preview/customerView.ts",
    search: "  if (joinUrl === \"\") return { signOut };\n  if (state === \"none\")",
    replace: "  if (state === \"none\")",
  },
  {
    id: "R10-J10-join-a-small-button",
    file: "preview/CustomerPreview.tsx",
    search: "<Btn tone=\"brass\" onClick={join.run} className=\"min-h-14 px-8 text-[17px]",
    replace: "<Btn tone=\"brass\" onClick={join.run} className=\"px-8 text-[17px]",
  },
  {
    id: "R10-N3-1-note-field-cut-by-maxlength",
    file: "staff/member/CounterScreens.tsx",
    search: "        disabled={locked}\n        autoComplete=\"off\"\n        aria-describedby=\"evc-order-note-help\"",
    replace: "        disabled={locked}\n        maxLength={NOTE_MAX}\n        autoComplete=\"off\"\n        aria-describedby=\"evc-order-note-help\"",
  },
  {
    id: "R10-N3-2-note-cut-in-utf16-units",
    file: "staff/member/preparedOrder.ts",
    search: "  return [...cleaned].slice(0, NOTE_MAX).join(\"\");",
    replace: "  return cleaned.slice(0, NOTE_MAX);",
  },
  {
    id: "R10-N3-3-counter-in-utf16-units",
    file: "staff/member/CounterScreens.tsx",
    search: "{[...note].length}/{NOTE_MAX}",
    replace: "{note.length}/{NOTE_MAX}",
  },
  {
    id: "R10-X2-note-control-characters-kept",
    file: "staff/member/preparedOrder.ts",
    search: "  const cleaned = raw.replace(/[<>]/g, \"\").replace(/[\\p{Cc}\\p{Cf}]/gu, \" \");",
    replace: "  const cleaned = raw.replace(/[<>]/g, \"\");",
  },
  // STAGE-08 round 11 (prefix S8R11: an older R11-already-confirmed… exists): D27 renewal (S8R11-R*), C2 join URL
  // (S8R11-C2), C1 note (S8R11-N*), D26 worker rules (S8R11-W*; W10 dropped as equivalent: the hashed-name pattern
  // already refuses a query), registration (S8R11-S*) and install hint (S8R11-I*).
  {
    id: "S8R11-R1-renewal-offered-to-active",
    file: "preview/customerView.ts",
    search: "  if (state === \"expired\") return { signOut, renew: () => navigate(joinUrl) };",
    replace: "  if (state === \"expired\" || state === \"active\") return { signOut, renew: () => navigate(joinUrl) };",
  },
  {
    id: "S8R11-R2-profile-early-renewal-on-live",
    file: "preview/CustomerPreview.tsx",
    search: "  const renew = !view.live && state === \"active\" && !view.pendingRenewal ? actions?.renew : undefined;",
    replace: "  const renew = state === \"active\" && !view.pendingRenewal ? actions?.renew : undefined;",
  },
  {
    id: "S8R11-R3-renew-goes-elsewhere",
    file: "preview/customerView.ts",
    search: "renew: () => navigate(joinUrl) };",
    replace: "renew: () => navigate(\"/\") };",
  },
  {
    id: "S8R11-R4-pending-button-back-on-live",
    file: "preview/customerView.ts",
    search: "return view.live ? null : { kind: \"pay\", label: \"Ολοκλήρωση πληρωμής\", run: actions?.pay };",
    replace: "return { kind: \"pay\", label: \"Ολοκλήρωση πληρωμής\", run: actions?.pay };",
  },
  {
    id: "S8R11-R5-pending-note-missing",
    file: "preview/customerView.ts",
    search: "(view.state === \"expired\" && view.pendingRenewal)) return PENDING_PAYMENT_NOTE;",
    replace: "(view.state === \"expired\" && view.pendingRenewal)) return null;",
  },
  {
    id: "S8R11-R6-renew-in-store-note-missing",
    file: "preview/customerView.ts",
    search: "  if (view.state === \"expired\" && !actions?.renew) return RENEW_IN_STORE_NOTE;",
    replace: "  if (view.state === \"expired\" && !actions?.renew) return null;",
  },
  {
    id: "S8R11-R7-disabled-renew-on-live",
    file: "preview/customerView.ts",
    search: "return view.live && !actions?.renew ? null : { kind: \"renew\"",
    replace: "return { kind: \"renew\"",
  },
  {
    id: "S8R11-R8-preview-edit-button-on-live",
    file: "preview/CustomerPreview.tsx",
    search: "          {!view.live && (\n            <Btn tone=\"line\" disabled title={copy?.unavailable}>",
    replace: "          {(\n            <Btn tone=\"line\" disabled title={copy?.unavailable}>",
  },
  {
    id: "S8R11-R9-renew-a-small-button",
    file: "preview/CustomerPreview.tsx",
    search: "className={pay.run ? \"min-h-14 px-8 text-[17px]\" : undefined}",
    replace: "className={undefined}",
  },
  {
    id: "S8R11-R10-no-renew-on-the-card",
    file: "preview/CustomerSignature.tsx",
    search: "          {pay && (\n            <Btn tone=\"brass\" disabled={!pay.run}",
    replace: "          {false && pay && (\n            <Btn tone=\"brass\" disabled={!pay.run}",
  },
  {
    id: "S8R11-R11-cancelled-gets-renew",
    file: "preview/customerView.ts",
    search: "  if (state === \"expired\") return { signOut, renew",
    replace: "  if (state === \"expired\" || state === \"cancelled\") return { signOut, renew",
  },
  {
    id: "S8R11-R12-no-note-on-the-dashboard",
    file: "preview/CustomerPreview.tsx",
    search: "          {note && (\n            <p role=\"status\" className=\"t-body mt-6",
    replace: "          {false && note && (\n            <p role=\"status\" className=\"t-body mt-6",
  },
  {
    id: "S8R11-C2-bad-join-url-refuses-the-page",
    file: "customer/config.ts",
    search: "    joinUrl = url && url.username === \"\" && url.password === \"\" && url.hash === \"\" ? url.href : \"\";",
    replace: "    if (!url || url.username !== \"\" || url.password !== \"\" || url.hash !== \"\") return { ok: false, reason: \"join_url\" };\n    joinUrl = url.href;",
  },
  {
    id: "S8R11-N1-long-edit-cut",
    file: "staff/member/preparedOrder.ts",
    search: "  if ([...cleaned].length > NOTE_MAX) return { note: previous, refused: true };",
    replace: "  if ([...cleaned].length > NOTE_MAX) return { note: [...cleaned].slice(0, NOTE_MAX).join(\"\"), refused: true };",
  },
  {
    id: "S8R11-N2-limit-off-by-one",
    file: "staff/member/preparedOrder.ts",
    search: "  if ([...cleaned].length > NOTE_MAX) return",
    replace: "  if ([...cleaned].length >= NOTE_MAX) return",
  },
  {
    id: "S8R11-N3-no-notice",
    file: "staff/member/CounterScreens.tsx",
    search: "      {tooLong && (",
    replace: "      {false && tooLong && (",
  },
  {
    id: "S8R11-N4-composition-rewritten",
    file: "staff/member/CounterScreens.tsx",
    search: "          if (composing !== null || (e.nativeEvent as InputEvent).isComposing === true) {",
    replace: "          if (false) {",
  },
  {
    id: "S8R11-N5-composition-end-ignored",
    file: "staff/member/CounterScreens.tsx",
    search: "          setComposing(null);\n          commit(e.currentTarget.value);",
    replace: "          setComposing(null);",
  },
  {
    id: "S8R11-N6-flow-cuts-the-note",
    file: "staff/member/preparedOrder.ts",
    search: "  return { ...order, note: acceptNoteEdit(order.note, note).note };",
    replace: "  return { ...order, note: sanitizeNote(note) };",
  },
  {
    id: "S8R11-W1-rest-not-network-only",
    file: "customer/pwa/swRules.ts",
    search: "  if (isRest(url, cfg)) return \"network\";\n",
    replace: "",
  },
  {
    id: "S8R11-W2-wp-json-prefix-not-read",
    file: "customer/pwa/swRules.ts",
    search: "  return cfg.restPrefixes.some((p) => p !== \"\" && path.startsWith(p.toLowerCase()));",
    replace: "  return false;",
  },
  {
    id: "S8R11-W3-rest-prefix-letter-case",
    file: "customer/pwa/swRules.ts",
    search: "  const path = url.pathname.toLowerCase();",
    replace: "  const path = url.pathname;",
  },
  {
    id: "S8R11-W4-post-answered",
    file: "customer/pwa/swRules.ts",
    search: "  if (request.method !== \"GET\") return \"network\";\n",
    replace: "",
  },
  {
    id: "S8R11-W5-other-origin-answered",
    file: "customer/pwa/swRules.ts",
    search: "  if (url.origin !== origin) return \"network\";\n",
    replace: "",
  },
  {
    id: "S8R11-W6-nonce-url-answered",
    file: "customer/pwa/swRules.ts",
    search: "  if (hasNetworkParam(url)) return \"network\";\n",
    replace: "",
  },
  {
    id: "S8R11-W7-any-navigation-is-the-page",
    file: "customer/pwa/swRules.ts",
    search: "return url.pathname === cfg.scope && url.search === \"\" ? \"page\" : \"ignore\";",
    replace: "return \"page\";",
  },
  {
    id: "S8R11-W8-member-page-with-a-query",
    file: "customer/pwa/swRules.ts",
    search: "url.pathname === cfg.scope && url.search === \"\"",
    replace: "url.pathname === cfg.scope",
  },
  {
    id: "S8R11-W9-any-file-cached",
    file: "customer/pwa/swRules.ts",
    search: "HASHED_ASSET.test(url.href.slice(cfg.assetBase.length))) return \"asset\";",
    replace: "true) return \"asset\";",
  },

  {
    id: "S8R11-W11-no-store-stored",
    file: "customer/pwa/swRules.ts",
    search: "  return !control.includes(\"no-store\") && !control.includes(\"private\");",
    replace: "  return !control.includes(\"private\");",
  },
  {
    id: "S8R11-W12-opaque-stored",
    file: "customer/pwa/swRules.ts",
    search: " || response.type !== \"basic\" || response.redirected !== false) return false;",
    replace: " || response.redirected !== false) return false;",
  },
  {
    id: "S8R11-W13-old-caches-kept",
    file: "customer/pwa/swRules.ts",
    search: "  return names.filter((n) => n.startsWith(CACHE_PREFIX) && n !== current);",
    replace: "  return names.filter(() => false);",
  },
  {
    id: "S8R11-W14-other-caches-deleted",
    file: "customer/pwa/swRules.ts",
    search: "  return names.filter((n) => n.startsWith(CACHE_PREFIX) && n !== current);",
    replace: "  return names.filter((n) => n !== current);",
  },
  {
    id: "S8R11-W15-offline-page-is-the-member-mode",
    file: "customer/pwa/swRules.ts",
    search: "JSON.stringify({ mode: \"offline\", appVersion: cfg.offline.appVersion })",
    replace: "JSON.stringify({ appVersion: cfg.offline.appVersion })",
  },
  {
    id: "S8R11-W16-config-scope-not-checked",
    file: "customer/pwa/swRules.ts",
    search: " || !d.scope.endsWith(\"/club-member/\")) return null;",
    replace: ") return null;",
  },
  {
    id: "S8R11-W17-precache-outside-the-app",
    file: "customer/pwa/swRules.ts",
    search: "  if (!precache || precache.some((u) => !u.startsWith(d.assetBase as string))) return null;",
    replace: "  if (!precache) return null;",
  },
  {
    id: "S8R11-W18-member-page-stored",
    file: "customer/pwa/sw.ts",
    search: "    return await fetch(request);",
    replace: "    const r = await fetch(request);\n    await (await sw.caches.open(cacheName(c))).put(request.url, r.clone());\n    return r;",
  },
  {
    id: "S8R11-W19-rest-through-the-cache",
    file: "customer/pwa/sw.ts",
    search: "  if (decision === \"asset\") event.respondWith",
    replace: "  if (decision === \"asset\" || decision === \"network\") event.respondWith",
  },
  {
    id: "S8R11-W20-offline-page-without-csp",
    file: "customer/pwa/sw.ts",
    search: " \"Content-Security-Policy\": OFFLINE_CSP,",
    replace: "",
  },
  {
    id: "S8R11-W21-no-cleanup-on-activate",
    file: "customer/pwa/sw.ts",
    search: "event.waitUntil((cfg ? cleanUp(cfg) : Promise.resolve())",
    replace: "event.waitUntil((Promise.resolve())",
  },
  {
    id: "S8R11-W22-no-precache",
    file: "customer/pwa/sw.ts",
    search: "event.waitUntil((cfg ? precache(cfg) : Promise.resolve())",
    replace: "event.waitUntil((Promise.resolve())",
  },
  {
    id: "S8R11-S1-any-scope",
    file: "customer/pwa/register.ts",
    search: "!scope.endsWith(\"/club-member/\") || ",
    replace: "",
  },
  {
    id: "S8R11-S2-script-outside-its-scope",
    file: "customer/pwa/register.ts",
    search: "  if (u.pathname !== `${scope}sw.js`) return null;\n",
    replace: "",
  },
  {
    id: "S8R11-S3-registered-outside-the-scope",
    file: "customer/pwa/register.ts",
    search: " || !pathname.startsWith(setting.scope)) return false;",
    replace: ") return false;",
  },
  {
    id: "S8R11-S4-script-from-the-http-cache",
    file: "customer/pwa/register.ts",
    search: "{ scope: setting.scope, updateViaCache: \"none\" }",
    replace: "{ scope: setting.scope, updateViaCache: \"imports\" as \"none\" }",
  },
  {
    id: "S8R11-S5-registration-error-thrown",
    file: "customer/pwa/register.ts",
    search: "  try {\n    await nav.serviceWorker.register(setting.url, { scope: setting.scope, updateViaCache: \"none\" });\n    return true;\n  } catch {\n    return false;\n  }",
    replace: "  await nav.serviceWorker.register(setting.url, { scope: setting.scope, updateViaCache: \"none\" });\n  return true;",
  },
  {
    id: "S8R11-I1-hint-in-standalone",
    file: "customer/pwa/installHint.ts",
    search: "  if (env.standalone || env.installed || env.dismissed) return null;",
    replace: "  if (env.installed || env.dismissed) return null;",
  },
  {
    id: "S8R11-I2-hint-after-closing",
    file: "customer/pwa/installHint.ts",
    search: "  if (env.standalone || env.installed || env.dismissed) return null;",
    replace: "  if (env.standalone || env.installed) return null;",
  },
  {
    id: "S8R11-I3-browser-bar-kept",
    file: "customer/pwa/installHint.ts",
    search: "      event.preventDefault();\n",
    replace: "",
  },
  {
    id: "S8R11-I4-declined-asked-again",
    file: "customer/pwa/installHint.ts",
    search: "    else this.dismiss();",
    replace: "    else this.update();",
  },
  {
    id: "S8R11-I5-closing-not-remembered",
    file: "customer/pwa/installHint.ts",
    search: "      this.env.flag?.set();",
    replace: "      void this.env.flag;",
  },
  {
    id: "S8R11-I6-other-ios-browsers-get-safari-steps",
    file: "customer/pwa/installHint.ts",
    search: "  if (/\\b(CriOS|FxiOS|EdgiOS|OPiOS|GSA|YaBrowser|DuckDuckGo)\\b/.test(userAgent)) return false;\n",
    replace: "",
  },
  {
    id: "S8R11-I7-a-mac-read-as-an-ipad",
    file: "customer/pwa/installHint.ts",
    search: "maxTouchPoints > 1);\n  if (!apple) return false;",
    replace: "maxTouchPoints >= 0);\n  if (!apple) return false;",
  },
  {
    id: "S8R11-I8-hint-above-the-card",
    file: "customer/CustomerApp.tsx",
    // Round 18: «Μηνύματα» now sits between the card and the controls; the mutant puts a hint above the card.
    search: "      {body}\n      {result?.kind === \"ok\" && messagesFlow",
    replace: "      {result?.kind === \"ok\" && installHint && <InstallHint flow={installHint} />}\n      {body}\n      {result?.kind === \"ok\" && messagesFlow",
  },
  {
    id: "S8R11-I9-hint-on-error-pages",
    file: "customer/CustomerApp.tsx",
    search: "{result?.kind === \"ok\" && installHint && <InstallHint",
    replace: "{installHint && <InstallHint",
  },
  {
    id: "S8R11-I10-device-flag-throws",
    file: "customer/qrStore.ts",
    search: "      try {\n        return storage.getItem(INSTALL_HINT_KEY) === \"1\";\n      } catch {\n        return false;\n      }",
    replace: "      return storage.getItem(INSTALL_HINT_KEY) === \"1\";",
  },
  // STAGE-08 round 12 (owner decision D26 part 2, prefix S8R12): the opt-in flow (P*), the member app (A*), the page
  // key / registration / client (C*, R*, K*), the worker's push and click (W*), round-11 nits N1 / N5, iPhone rule (I1).
  // Not a mutant: a third 409 attempt (P7, dropped as equivalent: the `attempt === 1` bound stops the loop first).
  {
    id: "S8R12-P1-permission-asked-on-open",
    file: "customer/pwa/push.ts",
    search: "    if (first === \"hidden\") return this.set(\"hidden\");\n",
    replace: "    if (first === \"hidden\") return this.set(\"hidden\");\n    await this.env.notification?.requestPermission();\n",
  },
  {
    id: "S8R12-P2-declined-prompt-still-subscribes",
    file: "customer/pwa/push.ts",
    search: "      if (permission !== \"granted\") return this.set(permission === \"denied\" ? \"denied\" : \"idle\");\n",
    replace: "",
  },
  {
    id: "S8R12-P3-iphone-in-the-browser-gets-the-control",
    file: "customer/pwa/push.ts",
    search: "  if (env.ios && !env.standalone()) return \"ios_install\";\n",
    replace: "",
  },
  {
    id: "S8R12-P4-plain-permalinks-not-explained",
    file: "customer/pwa/push.ts",
    search: "  if (!env.worker) return \"plain\";\n",
    replace: "",
  },
  {
    id: "S8R12-P5-server-readiness-ignored",
    file: "customer/pwa/push.ts",
    search: "    if (status.kind !== \"ready\") return this.set(\"hidden\");\n",
    replace: "",
  },
  {
    id: "S8R12-P6-409-not-retried",
    file: "customer/pwa/push.ts",
    search: "      if (kind !== \"endpoint_in_use\" || attempt === 1) break;",
    replace: "      break;",
  },
  {
    id: "S8R12-P8-failed-tap-keeps-the-subscription",
    file: "customer/pwa/push.ts",
    search: "    if (dropOnPassingFailure || (kind !== \"error\" && kind !== \"unavailable\")) await",
    replace: "    if (kind !== \"error\" && kind !== \"unavailable\") await",
  },
  {
    id: "S8R12-P9-passing-failure-on-open-drops-it",
    file: "customer/pwa/push.ts",
    search: "    const outcome = await this.store(manager, current, false);",
    replace: "    const outcome = await this.store(manager, current, true);",
  },
  {
    id: "S8R12-P10-stop-not-sent-to-the-server",
    file: "customer/pwa/push.ts",
    search: "    if (json) await this.api.unsubscribe(json.endpoint);\n",
    replace: "",
  },
  {
    id: "S8R12-P11-stop-keeps-the-browser-subscription",
    file: "customer/pwa/push.ts",
    search: "    if (json) await this.api.unsubscribe(json.endpoint);\n    await sub.unsubscribe().catch(() => false);\n",
    replace: "    if (json) await this.api.unsubscribe(json.endpoint);\n",
  },
  {
    id: "S8R12-P12-sign-out-keeps-notifications",
    file: "customer/pwa/push.ts",
    search: "    if (sub) await this.drop(sub);\n    this.set(\"idle\");\n  }\n\n  private async manager",
    replace: "    this.set(\"idle\");\n  }\n\n  private async manager",
  },
  {
    id: "S8R12-P13-old-keys-kept",
    file: "customer/pwa/push.ts",
    search: "      current = sameKey(sub, this.key!) ? sub : await this.replace(manager, sub);",
    replace: "      current = sub;",
  },
  {
    id: "S8R12-P14-withdrawn-permission-keeps-it",
    file: "customer/pwa/push.ts",
    search: "      await this.drop(sub);\n      return this.set(\"idle\");",
    replace: "      return this.set(\"idle\");",
  },
  {
    id: "S8R12-P15-key-not-a-curve-point",
    file: "customer/pwa/push.ts",
    search: "  if (bin.length !== 65 || bin.charCodeAt(0) !== 4) return null;",
    replace: "  if (bin.length !== 65) return null;",
  },
  {
    id: "S8R12-P16-any-subscription-same-key",
    file: "customer/pwa/push.ts",
    search: "  return bytes.length === key.length && bytes.every((b, i) => b === key[i]);",
    replace: "  return true;",
  },
  {
    id: "S8R12-P17-http-subscription-sent",
    file: "customer/pwa/push.ts",
    search: "  if (typeof endpoint !== \"string\" || !endpoint.startsWith(\"https://\") ||",
    replace: "  if (typeof endpoint !== \"string\" ||",
  },
  {
    id: "S8R12-P18-enable-while-on-prompts-again",
    file: "customer/pwa/push.ts",
    search: "    if (this.busy || !this.key || (this.state.phase !== \"idle\" && this.state.phase !== \"error\")) return;",
    replace: "    if (this.busy || !this.key) return;",
  },
  {
    id: "S8R12-A1-signed-out-before-the-stop",
    file: "customer/CustomerApp.tsx",
    search: "      await pushFlow?.signOut();\n      navigate(config.logoutUrl);",
    replace: "      navigate(config.logoutUrl);\n      await pushFlow?.signOut();",
  },
  {
    id: "S8R12-A2-control-never-opened",
    file: "customer/CustomerApp.tsx",
    search: "    if (account !== null) void pushFlow?.open();",
    replace: "    void account;",
  },
  {
    id: "S8R12-A3-control-above-the-card",
    file: "customer/CustomerApp.tsx",
    // Round 18: the mutant puts a control above the card (the list «Μηνύματα» now follows the card).
    search: "    <div ref={root} className=\"evc-ds\" data-evc-customer=\"app\" data-evc-customer-state={result?.kind === \"ok\" ? result.me.state : (result?.kind ?? \"loading\")}>\n      {body}",
    replace: "    <div ref={root} className=\"evc-ds\" data-evc-customer=\"app\" data-evc-customer-state={result?.kind === \"ok\" ? result.me.state : (result?.kind ?? \"loading\")}>\n      {result?.kind === \"ok\" && pushFlow && <PushControl flow={pushFlow} />}\n      {body}",
  },
  {
    id: "S8R12-A4-enable-button-while-on",
    file: "customer/PushControl.tsx",
    search: "        {(phase === \"idle\" || phase === \"error\") && (",
    replace: "        {(phase === \"idle\" || phase === \"error\" || phase === \"on\") && (",
  },
  {
    id: "S8R12-A5-enable-button-on-the-iphone-hint",
    file: "customer/PushControl.tsx",
    search: "        {(phase === \"idle\" || phase === \"error\") && (",
    replace: "        {(phase === \"idle\" || phase === \"error\" || phase === \"ios_install\") && (",
  },
  {
    id: "S8R12-C1-any-public-key-accepted",
    file: "customer/config.ts",
    search: "      pushPublicKey: typeof d.pushPublicKey === \"string\" && keyBytes(d.pushPublicKey) !== null ? d.pushPublicKey : \"\",",
    replace: "      pushPublicKey: typeof d.pushPublicKey === \"string\" ? d.pushPublicKey : \"\",",
  },
  {
    id: "S8R12-R1-another-scopes-registration-used",
    file: "customer/pwa/register.ts",
    search: "(typeof r.scope !== \"string\" || new URL(r.scope).pathname === setting.scope ? r : undefined)",
    replace: "r",
  },
  {
    id: "S8R12-R2-first-visit-not-waited-for",
    file: "customer/pwa/register.ts",
    search: "    if (!registration && nav.serviceWorker.ready) {",
    replace: "    if (false) {",
  },
  {
    id: "S8R12-K1-consent-not-sent",
    file: "customer/pushApi.ts",
    search: ", consent: true });",
    replace: " });",
  },
  {
    id: "S8R12-K2-any-409-read-as-taken",
    file: "customer/pushApi.ts",
    search: "    if (reply.status === 409 && code === \"endpoint_in_use\") return { kind: \"endpoint_in_use\" };",
    replace: "    if (reply.status === 409) return { kind: \"endpoint_in_use\" };",
  },
  {
    id: "S8R12-K3-loose-state-parse",
    file: "customer/pushApi.ts",
    search: "  return keysAre(push, [\"state\"]) && typeof push.state === \"string\"",
    replace: "  return typeof push.state === \"string\"",
  },
  {
    id: "S8R12-K4-redirects-followed",
    file: "customer/pushApi.ts",
    search: "            redirect: \"error\",",
    replace: "            redirect: \"follow\",",
  },
  {
    id: "S8R12-W1-long-title-shown",
    file: "customer/pwa/swPush.ts",
    search: " || length(t) > MAX_TITLE ||",
    replace: " ||",
  },
  {
    id: "S8R12-W2-hidden-characters-shown",
    file: "customer/pwa/swPush.ts",
    search: " || CONTROL.test(t) || CONTROL.test(b)) return",
    replace: ") return",
  },
  {
    id: "S8R12-W3-window-of-another-origin-focused",
    file: "customer/pwa/swPush.ts",
    search: "      return url.origin === base.origin && url.pathname.startsWith(base.pathname);",
    replace: "      return url.pathname.startsWith(base.pathname);",
  },
  {
    id: "S8R12-W4-any-window-focused",
    file: "customer/pwa/swPush.ts",
    search: "      return url.origin === base.origin && url.pathname.startsWith(base.pathname);",
    replace: "      return url.origin === base.origin;",
  },
  {
    id: "S8R12-W5-no-icon",
    file: "customer/pwa/swPush.ts",
    search: "    options.icon = icon;\n",
    replace: "",
  },
  {
    id: "S8R12-W6-push-shows-nothing",
    file: "customer/pwa/sw.ts",
    search: "  event.waitUntil(sw.registration.showNotification(plan.title, plan.options));",
    replace: "  void plan;",
  },
  {
    id: "S8R12-W7-notification-left-open",
    file: "customer/pwa/sw.ts",
    search: "  event.notification.close();\n",
    replace: "",
  },
  {
    id: "S8R12-W8-click-target-not-the-registration",
    file: "customer/pwa/sw.ts",
    search: "        sw.registration.scope,\n",
    replace: "        cfg ? cfg.scope : \"/\",\n",
  },
  {
    id: "S8R12-W9-icon-of-another-site",
    file: "customer/pwa/swRules.ts",
    search: "  const icon = str(d.icon) && sameOrigin(d.icon, origin) &&",
    replace: "  const icon = str(d.icon) &&",
  },
  {
    id: "S8R12-N1a-redirected-answer-stored",
    file: "customer/pwa/swRules.ts",
    search: " || response.redirected !== false) return false;",
    replace: ") return false;",
  },
  {
    id: "S8R12-N1b-content-type-ignored",
    file: "customer/pwa/swRules.ts",
    search: "  if (!STORABLE_TYPES.includes(type)) return false;\n",
    replace: "",
  },
  {
    id: "S8R12-N1c-html-stored",
    file: "customer/pwa/swRules.ts",
    search: "\"image/svg+xml\", \"image/webp\"];",
    replace: "\"image/svg+xml\", \"image/webp\", \"text/html\"];",
  },
  {
    id: "S8R12-N5a-isrest-ignores-rest-route",
    file: "customer/pwa/swRules.ts",
    search: "  if (url.searchParams.has(\"rest_route\")) return true;\n",
    replace: "",
  },
  {
    id: "S8R12-N5b-network-params-lose-rest-route",
    file: "customer/pwa/swRules.ts",
    search: "const NETWORK_PARAMS = [\"rest_route\", \"_wpnonce\",",
    replace: "const NETWORK_PARAMS = [\"_wpnonce\",",
  },
  {
    id: "S8R12-I1-a-mac-read-as-an-iphone",
    file: "customer/pwa/installHint.ts",
    search: "maxTouchPoints > 1);\n}\n\n/** Running from the home screen",
    replace: "maxTouchPoints >= 0);\n}\n\n/** Running from the home screen",
  },
  // STAGE-08 round 17 (owner-found bug, staging 2026-11-23): an active member saw the design preview's SAMPLE QR for
  // about 2 seconds on a cold start of the home-screen app. The live card never shows a sample (customerSampleGuard /
  // customerBootPhases tests; scripts/sample-guard.mjs in the packager).
  {
    id: "S8R17-1-loading-draws-a-fake-pattern",
    file: "customer/MemberQrPanel.tsx",
    search: "        <p className=\"t-small text-[var(--ink-2)]\">Φόρτωση του κωδικού σας…</p>\n",
    replace: "        <QrSvg text=\"evc-placeholder\" size={150} />\n        <p className=\"t-small text-[var(--ink-2)]\">Φόρτωση του κωδικού σας…</p>\n",
  },
  {
    id: "S8R17-2-live-app-imports-the-sample-qr",
    file: "customer/CustomerApp.tsx",
    search: "import { MemberQrPanel, QrNotAvailable } from \"./MemberQrPanel\";\n",
    replace: "import { MemberQrPanel, QrNotAvailable } from \"./MemberQrPanel\";\nimport \"../preview/sampleQr\";\n",
  },
  {
    id: "S8R17-3-graph-guard-ignores-sample-modules",
    file: "../scripts/sample-guard.mjs",
    search: "    if (norm.some((p) => p === mod || p.endsWith(`/${mod}`))) problems.push(",
    replace: "    if (false) problems.push(",
  },
  {
    id: "S8R17-4-bundle-guard-misses-roster-names",
    file: "../scripts/sample-guard.mjs",
    search: "  for (const re of [/\\bname: \"([^\"]+)\"/g, ",
    replace: "  for (const re of [",
  },
  {
    id: "S8R17-5-off-renders-nothing",
    file: "customer/MemberQrPanel.tsx",
    search: "    case \"off\":\n      return <QrNotAvailable />;",
    replace: "    case \"off\":\n      return null;",
  },
  {
    id: "S8R17-6-live-pass-labelled-as-sample",
    file: "preview/CustomerSignature.tsx",
    search: "  label = \"Κάρτα μέλους Evangelou Club\",",
    replace: "  label = \"Κάρτα μέλους Evangelou Club (δείγμα)\",",
  },
  {
    id: "S8R17-7-not-available-note-while-loading",
    file: "customer/CustomerApp.tsx",
    search: "  const qrOff = !qrFlow || qrState.phase === \"off\";",
    replace: "  const qrOff = !qrFlow || qrState.phase !== \"shown\";",
  },
  {
    id: "S8R17-8-show-the-code-note-without-a-code",
    file: "customer/CustomerApp.tsx",
    search: "          qrNote={qrOff ? LIVE_QR_OFF_NOTE : LIVE_QR_NOTE}",
    replace: "          qrNote={LIVE_QR_NOTE}",
  },
  {
    id: "S8R17-9-preview-pass-loses-its-sample",
    file: "preview/customerSampleScreens.tsx",
    search: "      qr={<PassQr seed={11} size={188} muted={view.state !== \"active\"} />}",
    replace: "      qr={null}",
  },
  // STAGE-08 round 18: round-17 review Low 1 (R17X-4, the reviewer's name), owner decisions D30 (rich messages in the
  // app), D31 (Club links in the till), D32 (join form: password confirmation, show / hide, real buttons), the cold
  // start with this member's kept code (Q*), and the preview words / staff app in the sample guard (SG*, B1).
  {
    id: "R17X-4-loading-says-not-available",
    file: "customer/MemberQrPanel.tsx",
    search: "    case \"loading\":\n      return <QrLoading />;",
    replace: "    case \"loading\":\n      return <QrNotAvailable />;",
  },
  {
    id: "S8R18-M1-list-order-not-checked",
    file: "customer/messagesApi.ts",
    search: "    if (m.id >= previous) return null;\n",
    replace: "",
  },
  {
    id: "S8R18-M2-message-id-not-compared",
    file: "customer/messagesApi.ts",
    search: "keysAre(m, [\"id\", \"title\", \"summary\", \"sent_at\", \"html\"]) || m.id !== id ||",
    replace: "keysAre(m, [\"id\", \"title\", \"summary\", \"sent_at\", \"html\"]) ||",
  },
  {
    id: "S8R18-M3-hash-takes-any-digits",
    file: "customer/messagesApi.ts",
    search: "const m = /^#message=([1-9][0-9]{0,9})$/.exec(hash);",
    replace: "const m = /#message=(\\d+)/.exec(hash);",
  },
  {
    id: "S8R18-M4-script-text-drawn",
    file: "customer/richText.tsx",
    search: "  if (DROPPED.has(tag)) return null;\n",
    replace: "",
  },
  {
    id: "S8R18-M5-any-link-scheme",
    file: "customer/richText.tsx",
    search: "return (url.protocol === \"https:\" || url.protocol === \"http:\") && url.hostname !== \"\" ? url.href : null;",
    replace: "return url.href;",
  },
  {
    id: "S8R18-M6-image-of-another-origin",
    file: "customer/richText.tsx",
    search: "if (url.origin !== origin || (url.protocol !== \"https:\" && url.protocol !== \"http:\")) return null;",
    replace: "",
  },
  {
    id: "S8R18-M7-any-colour-value",
    file: "customer/richText.tsx",
    search: "    if (prop === \"color\" && (",
    replace: "    if (prop === \"color\" || (",
  },
  {
    id: "S8R18-M8-link-without-rel",
    file: "customer/richText.tsx",
    search: " target=\"_blank\" rel=\"noopener noreferrer nofollow\">",
    replace: " target=\"_blank\">",
  },
  {
    id: "S8R19-1-image-encoded-dot-slash-allowed",
    file: "customer/richText.tsx",
    search: " || ENCODED_PATH_TRICK.test(s)) return null;",
    replace: ") return null;",
  },
  {
    id: "S8R19-2-image-double-encoding-allowed",
    file: "customer/richText.tsx",
    search: "const ENCODED_PATH_TRICK = /%(?:25|2e|2f|5c|[01][0-9a-f]|7f)/i;",
    replace: "const ENCODED_PATH_TRICK = /%(?:2e|2f|5c|[01][0-9a-f]|7f)/i;",
  },
  {
    id: "S8R19-3-image-encoded-backslash-allowed",
    file: "customer/richText.tsx",
    search: "const ENCODED_PATH_TRICK = /%(?:25|2e|2f|5c|[01][0-9a-f]|7f)/i;",
    replace: "const ENCODED_PATH_TRICK = /%(?:25|2e|2f|[01][0-9a-f]|7f)/i;",
  },
  {
    id: "S8R19-4-image-outside-the-uploads-folder",
    file: "customer/richText.tsx",
    search: "return url.pathname.includes(UPLOADS_SEGMENT) ? url.href : null;",
    replace: "return url.href;",
  },
  {
    id: "S8R18-M9-push-message-any-number",
    file: "customer/pwa/swPush.ts",
    search: "  return typeof v === \"number\" && Number.isInteger(v) && v >= 1 && v <= MAX_MESSAGE_ID;",
    replace: "  return typeof v === \"number\";",
  },
  {
    id: "S8R18-M10-tap-ignores-the-message",
    file: "customer/pwa/swPush.ts",
    search: "(isPushMessageId(message) ? `#message=${message}` : \"\")",
    replace: "\"\"",
  },
  {
    id: "S8R18-M11-no-tag-for-the-message",
    file: "customer/pwa/swPush.ts",
    search: "  if (isPushMessageId(payload.message)) options.tag = TAG_PREFIX + String(payload.message);\n",
    replace: "",
  },
  {
    id: "S8R18-M12-any-tag-is-a-message",
    file: "customer/pwa/swPush.ts",
    search: "const m = /^evc-message-([1-9][0-9]{0,9})$/.exec(tag);",
    replace: "const m = /(\\d+)/.exec(tag);",
  },
  {
    id: "S8R18-M13-hash-stays-in-the-address",
    file: "customer/CustomerApp.tsx",
    search: "        win.history?.replaceState?.(null, \"\", loc.pathname + loc.search);\n",
    replace: "",
  },
  {
    id: "S8R18-M14-no-hashchange-listener",
    file: "customer/CustomerApp.tsx",
    search: "    win.addEventListener?.(\"hashchange\", fromHash);\n",
    replace: "",
  },
  {
    id: "S8R18-M15-open-message-stays-unread",
    file: "customer/memberMessages.ts",
    search: "      this.markRead(id);\n",
    replace: "",
  },
  {
    id: "S8R18-M16-failure-hides-the-list",
    file: "customer/memberMessages.ts",
    search: "      if (this.state.list.phase !== \"ready\") this.set({ list: { phase: \"error\" } });",
    replace: "      this.set({ list: { phase: \"error\" } });",
  },
  {
    id: "S8R18-M17-message-view-never-shown",
    file: "customer/CustomerApp.tsx",
    search: "      messagesFlow && messages.view.phase !== \"closed\" ? (",
    replace: "      false ? (",
  },
  {
    id: "S8R18-M18-truthy-messages-flag",
    file: "customer/config.ts",
    search: "      clubMessages: d.clubMessages === true,",
    replace: "      clubMessages: Boolean(d.clubMessages),",
  },
  {
    id: "S8R18-M19-any-id-is-asked",
    file: "customer/messagesApi.ts",
    search: "      if (!isMessageId(id)) return { kind: \"not_found\" };\n",
    replace: "",
  },
  {
    id: "S8R18-Q1-kept-code-not-shown-at-once",
    file: "customer/memberQr.ts",
    search: "      void this.showKept(mine, account);\n",
    replace: "",
  },
  {
    id: "S8R18-Q2-stale-kept-code-during-post",
    file: "customer/memberQr.ts",
    search: "    if (this.state.phase === \"checking\") this.set({ phase: \"loading\" });\n",
    replace: "",
  },
  {
    id: "S8R18-Q3-late-kept-code-over-an-answer",
    file: "customer/memberQr.ts",
    search: " || this.state.phase !== \"loading\" || account !== this.account) return;",
    replace: " || account !== this.account) return;",
  },
  {
    id: "S8R18-L1-link-of-another-site",
    file: "staff/config.ts",
    search: "    if (href === null) continue;\n",
    replace: "    if (href === null && false) continue;\n",
  },
  {
    id: "S8R18-L2-unknown-link-keys",
    file: "staff/config.ts",
    search: "    if (!(STAFF_LINK_KEYS as readonly unknown[]).includes(key) || out.some((l) => l.key === key)) continue;",
    replace: "    if (out.some((l) => l.key === key)) continue;",
  },
  {
    id: "S8R18-L3-copy-without-fallback",
    file: "staff/UsefulLinks.tsx",
    search: "  return env.fallback(text);\n}",
    replace: "  return false;\n}",
  },
  {
    id: "S8R18-L4-clipboard-outside-a-secure-page",
    file: "staff/UsefulLinks.tsx",
    search: "  if (env.clipboard && env.secure) {",
    replace: "  if (env.clipboard) {",
  },
  {
    id: "S8R18-J1-different-passwords-accepted",
    file: "customer/joinRules.ts",
    search: "  else if (form.confirm !== form.password) errors.confirm = JOIN_MESSAGES.confirmMismatch;\n",
    replace: "",
  },
  {
    id: "S8R18-J2-toggle-takes-the-focus",
    file: "customer/JoinApp.tsx",
    search: "          onMouseDown={keep}\n",
    replace: "",
  },
  {
    id: "S8R18-J3-caret-not-kept",
    file: "customer/JoinApp.tsx",
    search: "        input.setSelectionRange(kept.start, kept.end);\n",
    replace: "",
  },
  {
    id: "S8R18-J4-confirmation-not-sent",
    file: "customer/joinApi.ts",
    search: "password: form.password, password_confirm: form.confirm,",
    replace: "password: form.password,",
  },
  {
    id: "S8R18-J5-join-page-without-design-tokens",
    file: "customer/JoinApp.tsx",
    search: "className=\"evc-ds\" data-evc-customer=\"join\"",
    replace: "data-evc-customer=\"join\"",
  },
  {
    id: "S8R18-J6-toggle-label-never-changes",
    file: "customer/JoinApp.tsx",
    search: "          aria-label={visible ? hideLabel : showLabel}",
    replace: "          aria-label={showLabel}",
  },
  {
    id: "S8R18-SG1-preview-copy-not-preview-only",
    file: "../scripts/sample-guard.mjs",
    search: ", \"src/preview/previewCopy.ts\", \"src/preview/clubWelcome.tsx\"];",
    replace: ", \"src/preview/clubWelcome.tsx\"];",
  },
  {
    id: "S8R18-SG2-preview-words-not-markers",
    file: "../scripts/sample-guard.mjs",
    search: "  return [...SAMPLE_QR_MARKERS, ...PREVIEW_WORD_MARKERS, ...roster];",
    replace: "  return [...SAMPLE_QR_MARKERS, ...roster];",
  },
  {
    id: "S8R18-SG3-staff-graph-unchecked",
    file: "../scripts/sample-guard.mjs",
    search: "  return graphProblems(inputs, \"staff app\", \"src/staff/StaffApp.tsx\");",
    replace: "  return [];",
  },
  {
    id: "S8R18-B1-live-app-imports-preview-copy",
    file: "customer/CustomerApp.tsx",
    search: "import { MessagesSection, MessageView } from \"./MessagesPanel\";\n",
    replace: "import { MessagesSection, MessageView } from \"./MessagesPanel\";\nimport \"../preview/previewCopy\";\n",
  },
  {
    id: "CT-F1-not-ready-customer-can-be-chosen",
    file: "staff/cash/cashFlow.ts",
    search: "if (!picked || picked.state !== \"ready\") return;",
    replace: "if (!picked) return;",
  },
  {
    id: "CT-F2-final-confirmation-at-the-first-question",
    file: "staff/cash/cashFlow.ts",
    search: "if (s.screen !== \"confirm\" || s.stage !== 2 || this.working || !this.ready()) return;",
    replace: "if (s.screen !== \"confirm\" || this.working || !this.ready()) return;",
  },
  {
    id: "CT-F3-final-button-sends-twice",
    file: "staff/cash/cashFlow.ts",
    search: "if (s.screen !== \"confirm\" || s.stage !== 2 || this.working || !this.ready()) return;",
    replace: "if (s.screen !== \"confirm\" || s.stage !== 2 || !this.ready()) return;",
  },
  {
    id: "CT-F4-unknown-outcome-offers-a-resend",
    file: "staff/cash/cashFlow.ts",
    search: "if (v.kind === \"unknown\") return this.go({ screen: \"done\", status: \"unknown\" });",
    replace: "if (v.kind === \"unknown\") return this.patch({ ...s, busy: false, notice: \"error\" });",
  },
  {
    id: "CT-F5-first-question-sends-the-activation",
    file: "staff/cash/cashFlow.ts",
    search: "if (s.screen === \"confirm\" && s.stage === 1 && !s.busy) this.patch({ ...s, stage: 2, notice: null });",
    replace: "if (s.screen === \"confirm\" && s.stage === 1 && !s.busy) void this.finalConfirm();",
  },
  {
    id: "CT-F6-flow-opens-without-the-feature",
    file: "staff/cash/cashFlow.ts",
    search: "return s.phase === \"ready\" && s.session.features.cashTill === true;",
    replace: "return s.phase === \"ready\";",
  },
  {
    id: "CT-A1-any-amount-accepted",
    file: "staff/cash/cashApi.ts",
    search: "|| body.amount !== \"20,00\" ||",
    replace: "||",
  },
  {
    id: "CT-A2-more-than-five-results-accepted",
    file: "staff/cash/cashApi.ts",
    search: "|| body.results.length > 5) return null;",
    replace: ") return null;",
  },
  {
    id: "CT-A3-activate-error-is-a-failure-not-unknown",
    file: "staff/cash/cashApi.ts",
    search: "        return { kind: \"unknown\" };\n      }\n    },\n  };",
    replace: "        return { kind: \"done\", status: \"failed\" };\n      }\n    },\n  };",
  },
  {
    id: "CT-A4-extra-keys-in-a-result-accepted",
    file: "staff/cash/cashApi.ts",
    search: "if (!isRecord(r) || !keysAre(r, [\"ref\", \"name\", \"email\", \"state\"])) return null;",
    replace: "if (!isRecord(r)) return null;",
  },
  {
    id: "CT-A5-expired-confirmation-is-an-unknown-answer",
    file: "staff/cash/cashApi.ts",
    search: "  if (s === \"token_expired\") return { kind: \"expired\" };\n",
    replace: "",
  },
  {
    id: "CT-A6-manager-required-status-not-understood",
    file: "staff/cash/cashApi.ts",
    search: " || s === \"manager_required\"",
    replace: "",
  },
  {
    id: "CT-A7-prepare-without-the-masked-email-accepted",
    file: "staff/cash/cashApi.ts",
    search: "keysAre(body, [\"status\", \"name\", \"email\", \"amount\", \"token\"])",
    replace: "keysAre(body, [\"status\", \"name\", \"amount\", \"token\"])",
  },
  {
    id: "CT-F7-expired-confirmation-shows-no-expired-notice",
    file: "staff/cash/cashFlow.ts",
    search: "busy: false, notice: \"expired\" });",
    replace: "busy: false, notice: \"error\" });",
  },
  {
    id: "CT-J1-cash-flag-needs-no-exact-true",
    file: "customer/joinConfig.ts",
    search: "d.cash === true",
    replace: "d.cash",
  },
  {
    id: "CT-S1-cash-feature-by-truthy-value",
    file: "staff/staffApi.ts",
    search: "f.cash_till === true",
    replace: "f.cash_till",
  },
];

// ---- Driver ---------------------------------------------------------------
//
// Usage (from app/):
//   node scripts/run-club-mutations.mjs --shard K/N --expect-total T [--out report.json]
//   node scripts/run-club-mutations.mjs --list                 ids, one per line
//   node scripts/run-club-mutations.mjs --verify-partition N   proves N shards cover every mutant once
//   node scripts/run-club-mutations.mjs                        legacy: every mutant in one process (slow; CI shards it)
//
// A mutant counts as KILLED only when the test suite FAILED (exit 1) or the
// mutant hung until the runner's own time limit. A signal, a runner shutdown
// or any unexpected exit is INFRASTRUCTURE: it never counts as a kill, the
// shard reports complete=no and exits 3.
const argv = process.argv.slice(2);
const optionValue = (flag) => (argv.includes(flag) ? argv[argv.indexOf(flag) + 1] : undefined);

if (argv.includes("--list")) {
  assertUniqueIds(mutants);
  // STAGE-08 round 11: one write, and exit only once it has been flushed. console.log + process.exit(0) lost the
  // tail of the list when stdout is a pipe (check-mutation-coverage.mjs reads it through spawnSync): PR run
  // 44889829815 saw 463 of 573 ids; locally 7 of 30 runs were cut short.
  process.stdout.write(`${mutants.map((m) => m.id).join("\n")}\n`, () => process.exit(0));
  await new Promise(() => {}); // nothing below runs for --list
}
if (argv.includes("--verify-partition")) {
  const count = Number(optionValue("--verify-partition"));
  try {
    const sizes = verifyPartition(mutants, count);
    console.log(`partition OK: ${mutants.length} mutants in ${count} shards of ${sizes.join(" + ")}`);
    process.exit(0);
  } catch (err) {
    console.error(`PARTITION INVALID: ${err.message}`);
    process.exit(1);
  }
}

let shard;
let assigned;
const expectTotal = optionValue("--expect-total") === undefined ? undefined : Number(optionValue("--expect-total"));
try {
  shard = optionValue("--shard") === undefined ? undefined : parseShard(optionValue("--shard"));
  assigned = validatePlan(mutants, { expectTotal, shard });
} catch (err) {
  console.error(`ABORT: ${err.message}`);
  process.exit(1);
}
const shardLabel = shard ? `${shard.index + 1}/${shard.count}` : "all";
const outFile = optionValue("--out");

// The suite runs as an ASYNC child so that SIGINT/SIGTERM handlers run at once
// (a blocking spawnSync would delay them until the suite finished): on a signal the
// whole child tree is stopped and the mutated file restored.
let currentChild = null;
const killTree = (child) => {
  try {
    if (process.platform === "win32") spawnSync("taskkill", ["/pid", String(child.pid), "/T", "/F"], { stdio: "ignore" });
    else process.kill(-child.pid, "SIGKILL");
  } catch {
    // already gone
  }
};
const BASELINE_LIMIT_MS = 180_000;
let mutantLimitMs = BASELINE_LIMIT_MS; // tightened after the baseline: 3x its duration, at least 30 s
// A mutant can make the suite allocate without bound (a focus/re-render loop grew past 4 GB in
// about a minute and took a 7 GB CI runner down, which GitHub reports as a cancelled job).
// A heap cap makes the test process abort itself instead; the runner then reports a failing
// suite (exit 1) = killed by the tests, and the CI runner stays healthy.
const HEAP_CAP = "--max-old-space-size=1024";
const runSuite = (limitMs) =>
  new Promise((resolve) => {
    // detached: its own process group on POSIX, so the whole tree can be killed
    const child = spawn(process.execPath, [join(appDir, "scripts", "run-club-tests.mjs")], {
      env: { ...process.env, EVC_QUIET_TESTS: "1", NODE_OPTIONS: `${process.env.NODE_OPTIONS ?? ""} ${HEAP_CAP}`.trim() },
      stdio: "ignore",
      detached: process.platform !== "win32",
    });
    currentChild = child;
    let timedOut = false;
    // A mutant that hangs the suite (e.g. a removed timeout) counts as killed.
    const timer = setTimeout(() => {
      timedOut = true;
      killTree(child);
    }, limitMs);
    child.on("error", (error) => {
      clearTimeout(timer);
      currentChild = null;
      resolve({ status: null, signal: null, error });
    });
    child.on("close", (status, signal) => {
      clearTimeout(timer);
      currentChild = null;
      resolve(timedOut ? { status: null, signal, error: { code: "ETIMEDOUT" } } : { status, signal, error: null });
    });
  });

const sha = (path) => createHash("sha256").update(readFileSync(path)).digest("hex");
const touched = new Map([...new Set(mutants.map((m) => src(m.file)))].map((p) => [p, sha(p)]));

// Pre-flight over EVERY mutant (not only this shard's): each pattern must occur
// exactly once in the pristine source, so a drifted mutant fails both shards early.
for (const m of mutants) {
  const original = readFileSync(src(m.file), "utf8");
  const eol = original.includes("\r\n") ? "\r\n" : "\n";
  const count = original.split(m.search.replaceAll("\n", eol)).length - 1;
  if (count !== 1) {
    console.error(`ABORT: ${m.id} pattern found ${count} times in ${m.file} (expected 1).`);
    process.exit(1);
  }
}

console.log(`Shard ${shardLabel}: ${assigned.length} of ${mutants.length} mutants`);
console.log("Baseline (unmutated) run...");
const baselineStart = Date.now();
if ((await runSuite(BASELINE_LIMIT_MS)).status !== 0) {
  console.error("ABORT: baseline Club tests are not green; mutation results would be meaningless.");
  process.exit(1);
}
mutantLimitMs = Math.max(30_000, 3 * (Date.now() - baselineStart));
console.log(`Baseline: PASS (${Math.round((Date.now() - baselineStart) / 1000)} s; a mutant hanging past ${Math.round(mutantLimitMs / 1000)} s counts as killed)`);

const results = {};
const restoredNow = () => [...touched].every(([path, hash]) => sha(path) === hash);
const writeReport = (report) => {
  if (outFile) writeFileSync(outFile, `${JSON.stringify(report, null, 2)}\n`);
};

// A mutated file is written back even if this process is interrupted
// (Ctrl-C, SIGTERM from a CI runner shutdown, an uncaught error).
// SIGKILL cannot be handled; CI additionally ends with a git diff check.
let active = null;
const restoreActive = () => {
  if (!active) return;
  try {
    writeFileSync(active.path, active.original);
    active = null;
  } catch {
    // Leave `active` set so the exit handler retries.
  }
};
process.on("exit", restoreActive);
for (const [sig, code] of [["SIGINT", 130], ["SIGTERM", 143], ["SIGHUP", 129]]) {
  process.on(sig, () => {
    if (currentChild) killTree(currentChild);
    restoreActive();
    // An interrupted shard is INCOMPLETE: it reports no success and never counts the running mutant.
    const report = summarize({ shardLabel, expectTotal, total: mutants.length, assigned: assigned.length, results, sourcesRestored: restoredNow(), interrupted: sig });
    writeReport(report);
    console.log(evidenceLine(report));
    process.exit(code);
  });
}

for (const m of assigned) {
  const path = src(m.file);
  const original = readFileSync(path, "utf8");
  const eol = original.includes("\r\n") ? "\r\n" : "\n";
  const search = m.search.replaceAll("\n", eol);
  let outcome;
  let detail = "";
  try {
    active = { path, original };
    writeFileSync(path, original.replace(search, m.replace.replaceAll("\n", eol)));
    const run = await runSuite(mutantLimitMs);
    outcome = classifyRun(run);
    detail = run.error ? `error ${run.error.code}` : run.signal ? `signal ${run.signal}` : `exit ${run.status}`;
  } finally {
    writeFileSync(path, original);
    active = null;
  }
  results[m.id] = outcome;
  const label = { killed_tests: "KILLED", killed_timeout: "KILLED (timeout)", survived: "SURVIVED", infrastructure: "INFRASTRUCTURE" }[outcome];
  console.log(`${m.id.padEnd(44)} ${label} (${detail})`);
  if (outcome === "infrastructure") break; // the run is no longer trustworthy: stop instead of guessing
}

const report = summarize({ shardLabel, expectTotal, total: mutants.length, assigned: assigned.length, results, sourcesRestored: restoredNow() });
for (const path of [...touched.keys()].filter((p) => sha(p) !== touched.get(p))) console.error(`NOT RESTORED: ${path}`);
writeReport(report);
console.log(evidenceLine(report));
// The pre-sharding line, kept for readers and tools that grep it (only meaningful for an unsharded run).
if (!shard) console.log(`[evidence] club-frontend-mutation: total=${mutants.length} killed=${report.killed} survived=${report.survivors.length} sources_restored=${report.sourcesRestored ? "yes" : "NO"}`);
if (report.survivors.length) console.error(`Surviving mutants: ${report.survivors.join(", ")}`);
if (report.infrastructure.length || !report.complete) {
  console.error(`INCOMPLETE: infrastructure failure or interruption; this is not a mutation result (${report.completed}/${report.assigned} completed).`);
  process.exit(3);
}
process.exit(report.survivors.length || !report.sourcesRestored ? 1 : 0);
