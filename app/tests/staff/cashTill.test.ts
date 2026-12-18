// STAGE-09 fix round: till cash flow, parsers and words (expired confirmation, manager follow-up, masked e-mail on the confirm screen, newest-first search).
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { describe, it } from "node:test";
import { renderToStaticMarkup } from "react-dom/server";
import { createElement } from "react";
import { createCashApi, parseActivate, parsePrepare, parseSearch } from "../../src/staff/cash/cashApi";
import { CASH_COPY } from "../../src/staff/cash/cashCopy";
import { CashFlow, type CashScreen } from "../../src/staff/cash/cashFlow";
import { CashScreens } from "../../src/staff/cash/CashScreens";
import { StaffApiError, createStaffApi, type StaffApi } from "../../src/staff/staffApi";
import type { StaffConfig } from "../../src/staff/config";
import { fakeFetch, json } from "../club/helpers";
import { JOIN_COPY } from "../../src/customer/joinCopy";
import { parseCash } from "../../src/customer/joinApi";
import { parseJoinConfig } from "../../src/customer/joinConfig";

/*
 * STAGE-09 (D35 / D36 / D37) — the till's cash flow: strict reply parsers, the transport, the flow's rules
 * (one request at a time, two explicit confirmations, an unknown outcome never offers a resend, a lock clears
 * everything) and the screens' words (also equal to docs/cash-till.md).
 * Equivalent mutants (marker check, completion_context) are not kept on the server side: the old actor refusal comes first.
 */

const REF = `12.${"a".repeat(32)}`;
const TOKEN = `1790000000.${"b".repeat(32)}`;
const envelope = (code: string) => ({ error: { code, message: "x" } });

describe("STAGE-09 till: strict reply parsers", () => {
  it("search: exactly the five keys, at most five customers, the three states", () => {
    const one = { ref: REF, name: "Μαρία Κ.", email: "m***@g***.com", state: "ready" };
    assert.deepEqual(parseSearch(200, { results: [one] }), { kind: "found", results: [one] });
    assert.deepEqual(parseSearch(200, { results: [] }), { kind: "found", results: [] });
    for (const state of ["already_active", "open_order"]) assert.equal((parseSearch(200, { results: [{ ...one, state }] }) as { kind: string }).kind, "found");
    assert.equal(parseSearch(200, { results: [{ ...one, state: "other" }] }), null);
    assert.equal(parseSearch(200, { results: [{ ...one, phone: "6900000000" }] }), null, "an extra key (a phone) is never accepted");
    assert.equal(parseSearch(200, { results: [{ ...one, ref: "12" }] }), null);
    assert.equal(parseSearch(200, { results: Array.from({ length: 6 }, () => one) }), null);
    assert.equal(parseSearch(200, { results: [], extra: 1 }), null);
    assert.equal(parseSearch(200, null), null);
    assert.deepEqual(parseSearch(422, envelope("invalid_request")), { kind: "invalid" });
    assert.deepEqual(parseSearch(429, envelope("rate_limited")), { kind: "rate_limited" });
    assert.deepEqual(parseSearch(503, envelope("cash_unavailable")), { kind: "unavailable" });
    assert.equal(parseSearch(429, envelope("other")), null);
    assert.equal(parseSearch(500, null), null);
  });

  it("prepare: ready needs the name, the amount 20,00 and a well-formed token", () => {
    assert.deepEqual(parsePrepare(200, { status: "ready", name: "Μαρία Κ.", email: "m***@g***.com", amount: "20,00", token: TOKEN }), { kind: "ready", name: "Μαρία Κ.", email: "m***@g***.com", amount: "20,00", token: TOKEN });
    assert.equal(parsePrepare(200, { status: "ready", name: "Μαρία Κ.", email: "m***@g***.com", amount: "25,00", token: TOKEN }), null, "the amount is fixed");
    assert.equal(parsePrepare(200, { status: "ready", name: "Μαρία Κ.", email: "m***@g***.com", amount: "20,00", token: "x" }), null);
    assert.equal(parsePrepare(200, { status: "ready", name: "Μαρία Κ.", email: "m***@g***.com", amount: "20,00" }), null);
    for (const status of ["already_active", "open_order", "not_eligible"]) assert.deepEqual(parsePrepare(200, { status }), { kind: status });
    assert.equal(parsePrepare(200, { status: "already_active", token: TOKEN }), null);
    assert.deepEqual(parsePrepare(503, envelope("cash_unavailable")), { kind: "unavailable" });
    assert.equal(parsePrepare(200, { status: "activated" }), null);
  });

  it("activate: the seven statuses only, and an expired confirmation is its own answer", () => {
    assert.deepEqual(parseActivate(200, { status: "token_expired" }), { kind: "expired" });
    assert.equal(parseActivate(200, { status: "token_expired", extra: 1 }), null);
    for (const status of ["activated", "already_active", "open_order", "not_eligible", "pending", "manager_required", "failed"]) assert.deepEqual(parseActivate(200, { status }), { kind: "done", status });
    assert.equal(parseActivate(200, { status: "ready" }), null);
    assert.equal(parseActivate(200, { status: "activated", order: 5 }), null);
    assert.deepEqual(parseActivate(429, envelope("rate_limited")), { kind: "rate_limited" });
    assert.deepEqual(parseActivate(503, envelope("cash_unavailable")), { kind: "unavailable" });
    assert.equal(parseActivate(500, null), null);
  });

  it("join: the cash answer; nothing but «ok / cash» or the member area counts", () => {
    const origin = "https://shop.example";
    assert.deepEqual(parseCash(200, { result: "ok", next: "cash" }, origin), { kind: "cash" });
    assert.deepEqual(parseCash(200, { result: "ok", next: "member", url: `${origin}/club-member/` }, origin), { kind: "member", url: `${origin}/club-member/` });
    assert.equal(parseCash(200, { result: "ok", next: "member", url: "https://evil.example/" }, origin).kind, "error");
    assert.equal(parseCash(200, { result: "ok", next: "cash", url: `${origin}/x` }, origin).kind, "error");
    assert.equal(parseCash(200, { result: "ok", next: "checkout", url: `${origin}/x` }, origin).kind, "error");
    assert.deepEqual(parseCash(200, { result: "terms_required" }, origin), { kind: "terms_required" });
    assert.deepEqual(parseCash(401, null, origin), { kind: "signed_out" });
    assert.deepEqual(parseCash(503, { result: "unavailable" }, origin), { kind: "unavailable" });
    assert.equal(parseCash(500, null, origin).kind, "error");
  });

  it("the join page reports the cash flag only for an exact true", () => {
    const base = { mode: "join", restBase: "https://shop.example/?rest_route=/evangelou-club-customer/v1", homePath: "/", nonce: "0123456789", step: "offer", joinUrl: "https://shop.example/j", memberUrl: "https://shop.example/m", loginUrl: "https://shop.example/l", logoutUrl: "https://shop.example/o", lostPasswordUrl: "https://shop.example/p", privacyUrl: "", termsUrl: "", appVersion: "1" };
    const flag = (cash: unknown) => {
      const r = parseJoinConfig(JSON.stringify({ ...base, cash }), "https://shop.example");
      assert.ok(r.ok);
      return r.ok ? r.config.cash : undefined;
    };
    assert.equal(flag(true), true);
    for (const v of ["true", 1, null, "yes"]) assert.equal(flag(v), false);
    const none = parseJoinConfig(JSON.stringify(base), "https://shop.example");
    assert.ok(none.ok && none.config.cash === false);
    const cashStep = parseJoinConfig(JSON.stringify({ ...base, step: "cash" }), "https://shop.example");
    assert.ok(cashStep.ok);
  });
});

describe("STAGE-09 till: the session status", () => {
  const CONFIG: StaffConfig = {
    restBase: "https://shop.example/wp-json/evangelou-club/v1",
    nonce: "0a1b2c3d4e",
    loginUrl: "https://shop.example/wp-login.php?reauth=1",
    shellUrl: "https://shop.example/club-admin/",
    idleLockSeconds: 300,
    sessionRef: "0123456789abcdef0123456789abcdef",
    appVersion: "test",
    features: { qrLookup: false, phoneLookup: false, coffeeRedemption: false, history: false },
  };
  const status = (features: Record<string, unknown>) =>
    createStaffApi(CONFIG, fakeFetch(() => json(200, { authenticated: true, session: { expires_at: "2026-10-10T22:00:00+03:00", idle_timeout_seconds: 1800 }, features }))).getSession();

  it("the cash feature is on only for the exact boolean true", async () => {
    assert.equal((await status({ cash_till: true })).features.cashTill, true);
    for (const v of ["true", "yes", 1, "1", null, false, [true], {}]) {
      assert.ok((await status({ cash_till: v })).features.cashTill === undefined, JSON.stringify(v));
    }
    assert.ok((await status({})).features.cashTill === undefined);
  });
});

describe("STAGE-09 till: the transport", () => {
  function api(handler: (url: string, init: RequestInit) => { status: number; body: unknown } | Error) {
    const calls: { url: string; body: unknown }[] = [];
    const staffApi = {
      staffFetch: async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input);
        calls.push({ url, body: init?.body ? JSON.parse(String(init.body)) : null });
        const r = handler(url, init ?? {});
        if (r instanceof Error) throw r;
        return new Response(JSON.stringify(r.body), { status: r.status });
      },
    } as unknown as StaffApi;
    return { cash: createCashApi(staffApi, "https://shop.example/?rest_route=/evangelou-club/v1", 500), calls };
  }
  const sig = () => new AbortController().signal;

  it("posts only what the route reads and parses strictly", async () => {
    const { cash, calls } = api((url) => (url.includes("search") ? { status: 200, body: { results: [] } } : url.includes("prepare") ? { status: 200, body: { status: "not_eligible" } } : { status: 200, body: { status: "activated" } }));
    assert.deepEqual(await cash.search("maria", sig()), { kind: "found", results: [] });
    assert.deepEqual(await cash.prepare(REF, sig()), { kind: "not_eligible" });
    assert.deepEqual(await cash.activate(REF, TOKEN, sig()), { kind: "done", status: "activated" });
    assert.deepEqual(calls.map((c) => c.body), [{ query: "maria" }, { ref: REF }, { ref: REF, token: TOKEN }]);
    assert.ok(calls.every((c) => decodeURIComponent(c.url).includes("/till/cash/")));
  });

  it("401 / 403 throw (the controller ends the session); a bad body of search / prepare throws; activate stays UNKNOWN", async () => {
    const a = api(() => ({ status: 401, body: null }));
    await assert.rejects(a.cash.search("maria", sig()), (e: unknown) => e instanceof StaffApiError && e.kind === "unauthorized");
    await assert.rejects(a.cash.activate(REF, TOKEN, sig()), (e: unknown) => e instanceof StaffApiError && e.kind === "unauthorized");
    const f = api(() => ({ status: 403, body: null }));
    await assert.rejects(f.cash.prepare(REF, sig()), (e: unknown) => e instanceof StaffApiError && e.kind === "forbidden");
    const bad = api(() => ({ status: 200, body: { nonsense: true } }));
    await assert.rejects(bad.cash.search("maria", sig()), (e: unknown) => e instanceof StaffApiError && e.kind === "invalid_response");
    await assert.rejects(bad.cash.prepare(REF, sig()), (e: unknown) => e instanceof StaffApiError && e.kind === "invalid_response");
    assert.deepEqual(await bad.cash.activate(REF, TOKEN, sig()), { kind: "unknown" });
    const down = api(() => new Error("offline"));
    assert.deepEqual(await down.cash.activate(REF, TOKEN, sig()), { kind: "unknown" });
    await assert.rejects(down.cash.search("maria", sig()), (e: unknown) => e instanceof StaffApiError && e.kind === "network");
  });
});

// ---- the flow -----------------------------------------------------------------------------------------

type Features = { qrLookup: boolean; phoneLookup: boolean; coffeeRedemption: boolean; history: boolean; cashTill?: boolean };

function harness(features: Features = { qrLookup: false, phoneLookup: false, coffeeRedemption: false, history: false, cashTill: true }) {
  const listeners = new Set<() => void>();
  let state: { phase: string; session?: { features: Features } } = { phase: "ready", session: { features } };
  const controller = {
    getState: () => state,
    subscribe: (l: () => void) => {
      listeners.add(l);
      return () => listeners.delete(l);
    },
    runProtected: async <T,>(fn: (signal: AbortSignal) => Promise<T>) => {
      if (state.phase !== "ready") return { status: "stale" as const };
      try {
        return { status: "ok" as const, value: await fn(new AbortController().signal) };
      } catch (error) {
        if (error instanceof StaffApiError && (error.kind === "unauthorized" || error.kind === "forbidden")) return { status: "auth_lost" as const, reason: error.kind };
        return { status: "error" as const, error };
      }
    },
  };
  const log: string[] = [];
  const answers = {
    search: [] as unknown[],
    prepare: [] as unknown[],
    activate: [] as unknown[],
  };
  let release: (() => void) | null = null;
  const api = {
    search: async (q: string) => {
      log.push(`search:${q}`);
      return answers.search.shift() as never;
    },
    prepare: async (ref: string) => {
      log.push(`prepare:${ref}`);
      return answers.prepare.shift() as never;
    },
    activate: async (ref: string, token: string) => {
      log.push(`activate:${ref}:${token}`);
      if (release === null && answers.activate.length === 0) return new Promise<never>((resolve) => (release = () => resolve({ kind: "done", status: "activated" } as never)));
      return answers.activate.shift() as never;
    },
  };
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const flow = new CashFlow({ controller: controller as any, api });
  return {
    flow,
    log,
    answers,
    release: () => release?.(),
    setPhase: (p: string) => {
      state = { phase: p, session: state.session };
      for (const l of listeners) l();
    },
    setFeatures: (f: Features) => {
      state = { phase: "ready", session: { features: f } };
      for (const l of listeners) l();
    },
  };
}

const ready = { kind: "found", results: [{ ref: REF, name: "Μαρία Κ.", email: "m***@g***.com", state: "ready" }] };
const screen = (h: ReturnType<typeof harness>): CashScreen => h.flow.getState();

async function toFinalQuestion(h: ReturnType<typeof harness>) {
  h.flow.open();
  h.answers.search.push(ready);
  h.answers.prepare.push({ kind: "ready", name: "Μαρία Κ.", email: "m***@g***.com", amount: "20,00", token: TOKEN });
  await h.flow.search("maria");
  await h.flow.choose(REF);
  h.flow.firstConfirm();
}

describe("STAGE-09 till: the flow", () => {
  it("opens only while the server reports the cash feature", () => {
    const off = harness({ qrLookup: true, phoneLookup: false, coffeeRedemption: true, history: false });
    off.flow.open();
    assert.equal(screen(off).screen, "home");
    const on = harness();
    on.flow.open();
    assert.equal(screen(on).screen, "search");
  });

  it("search -> pick -> first question -> SECOND question -> activation; nothing is sent before the second", async () => {
    const h = harness();
    h.flow.open();
    h.answers.search.push(ready);
    await h.flow.search("maria");
    assert.equal(screen(h).screen, "results");
    h.answers.prepare.push({ kind: "ready", name: "Μαρία Κ.", email: "m***@g***.com", amount: "20,00", token: TOKEN });
    await h.flow.choose(REF);
    const first = screen(h);
    assert.ok(first.screen === "confirm" && first.stage === 1);
    await h.flow.finalConfirm();
    assert.deepEqual(h.log.filter((l) => l.startsWith("activate")), [], "the first question alone never activates");
    h.flow.firstConfirm();
    const second = screen(h);
    assert.ok(second.screen === "confirm" && second.stage === 2);
    h.answers.activate.push({ kind: "done", status: "activated" });
    await h.flow.finalConfirm();
    assert.deepEqual(screen(h), { screen: "done", status: "activated" });
    assert.deepEqual(h.log.filter((l) => l.startsWith("activate")), [`activate:${REF}:${TOKEN}`]);
  });

  it("a double tap on the final button sends ONE activation", async () => {
    const h = harness();
    await toFinalQuestion(h);
    const a = h.flow.finalConfirm();
    const b = h.flow.finalConfirm();
    await Promise.resolve();
    h.release();
    await Promise.all([a, b]);
    assert.equal(h.log.filter((l) => l.startsWith("activate")).length, 1);
    assert.deepEqual(screen(h), { screen: "done", status: "activated" });
  });

  it("only a ready customer can be chosen; the others end on their own message", async () => {
    const h = harness();
    h.flow.open();
    h.answers.search.push({ kind: "found", results: [{ ref: REF, name: "Μαρία Κ.", email: "m***@g***.com", state: "already_active" }] });
    await h.flow.search("maria");
    await h.flow.choose(REF);
    assert.deepEqual(h.log, ["search:maria"], "an already active customer is never even prepared");
    const h2 = harness();
    h2.flow.open();
    h2.answers.search.push(ready);
    h2.answers.prepare.push({ kind: "open_order" });
    await h2.flow.search("maria");
    await h2.flow.choose(REF);
    assert.deepEqual(screen(h2), { screen: "done", status: "open_order" });
  });

  it("an unknown activation outcome is shown as unknown and never offers a resend", async () => {
    const h = harness();
    await toFinalQuestion(h);
    h.answers.activate.push({ kind: "unknown" });
    await h.flow.finalConfirm();
    assert.deepEqual(screen(h), { screen: "done", status: "unknown" });
    await h.flow.finalConfirm();
    assert.equal(h.log.filter((l) => l.startsWith("activate")).length, 1, "no second activation from the done screen");
  });

  it("the server's refusals and limits stay on a screen with a notice", async () => {
    const h = harness();
    h.flow.open();
    h.answers.search.push({ kind: "rate_limited" });
    await h.flow.search("maria");
    assert.deepEqual(screen(h), { screen: "search", busy: false, notice: "rate_limited" });
    h.answers.search.push({ kind: "invalid" });
    await h.flow.search("ma");
    assert.deepEqual(screen(h), { screen: "search", busy: false, notice: "invalid" });
    const g = harness();
    await toFinalQuestion(g);
    g.answers.activate.push({ kind: "rate_limited" });
    await g.flow.finalConfirm();
    const s = screen(g);
    assert.ok(s.screen === "confirm" && s.notice === "rate_limited" && !s.busy);
    for (const status of ["already_active", "open_order", "not_eligible", "pending", "manager_required", "failed"] as const) {
      const x = harness();
      await toFinalQuestion(x);
      x.answers.activate.push({ kind: "done", status });
      await x.flow.finalConfirm();
      assert.deepEqual(screen(x), { screen: "done", status });
    }
  });

  it("a lock, expiry or a status without the feature clears everything", async () => {
    const h = harness();
    await toFinalQuestion(h);
    h.setPhase("locked");
    assert.deepEqual(screen(h), { screen: "home" });
    const g = harness();
    await toFinalQuestion(g);
    g.setFeatures({ qrLookup: false, phoneLookup: false, coffeeRedemption: false, history: false });
    assert.deepEqual(screen(g), { screen: "home" });
  });

  it("a reply that arrives after the screen changed is dropped", async () => {
    const h = harness();
    h.flow.open();
    h.answers.search.push(ready);
    const pending = h.flow.search("maria");
    h.flow.home();
    await pending;
    assert.deepEqual(screen(h), { screen: "home" });
  });
});

describe("STAGE-09 till: the screens and their words", () => {
  const render = (h: ReturnType<typeof harness>) => renderToStaticMarkup(createElement(CashScreens, { flow: h.flow }));

  it("shows the masked customer and the amount, never a full e-mail or phone", async () => {
    const h = harness();
    h.flow.open();
    h.answers.search.push(ready);
    await h.flow.search("maria");
    const html = render(h);
    assert.match(html, /Μαρία Κ\./);
    assert.match(html, /m\*\*\*@g\*\*\*\.com/);
    assert.match(html, /Έτοιμος για ενεργοποίηση/);
    h.answers.prepare.push({ kind: "ready", name: "Μαρία Κ.", email: "m***@g***.com", amount: "20,00", token: TOKEN });
    await h.flow.choose(REF);
    assert.match(render(h), /Εισπράξατε τα μετρητά;/);
    assert.match(render(h), /Εισπράχθηκαν 20 €/);
    assert.doesNotMatch(render(h), /Ναι, εισπράχθηκαν/);
    h.flow.firstConfirm();
    assert.match(render(h), /Τελική επιβεβαίωση/);
    assert.match(render(h), /Ναι, εισπράχθηκαν: ενεργοποίηση/);
    assert.match(render(h), /Από το ταμείο δεν γίνεται αναίρεση/);
  });

  it("an expired confirmation goes back to the chosen list with its own notice, and a fresh choice works", async () => {
    const h = harness();
    h.flow.open();
    h.answers.search.push({ kind: "found", results: [{ ref: REF, name: "Μαρία Κ.", email: "m***@g***.com", state: "ready" }] });
    await h.flow.search("maria");
    h.answers.prepare.push({ kind: "ready", name: "Μαρία Κ.", email: "m***@g***.com", amount: "20,00", token: TOKEN });
    await h.flow.choose(REF);
    h.flow.firstConfirm();
    h.answers.activate.push({ kind: "expired" });
    await h.flow.finalConfirm();
    const s = screen(h);
    assert.ok(s.screen === "results" && s.notice === "expired" && s.results.length === 1 && !s.busy);
    assert.match(render(h), /Η επιβεβαίωση έληξε/);
    assert.doesNotMatch(render(h), /πρέπει να έχει λογαριασμό/);
    h.answers.prepare.push({ kind: "ready", name: "Μαρία Κ.", email: "m***@g***.com", amount: "20,00", token: TOKEN });
    await h.flow.choose(REF);
    const again = screen(h);
    assert.ok(again.screen === "confirm" && again.stage === 1, "a new first question, never a silent activation");
  });

  it("the confirm screens show the masked e-mail of the chosen customer", async () => {
    const h = harness();
    await toFinalQuestion(h);
    assert.match(render(h), /m\*\*\*@g\*\*\*\.com/);
  });

  it("a manager follow-up is told apart from a pending one and never says it will start by itself", async () => {
    const h = harness();
    await toFinalQuestion(h);
    h.answers.activate.push({ kind: "done", status: "manager_required" });
    await h.flow.finalConfirm();
    const html = render(h);
    assert.match(html, /Χρειάζεται έλεγχο από τον υπεύθυνο/);
    assert.match(html, /δεν ξεκίνησε/);
    assert.doesNotMatch(html, /θα ξεκινήσει μέσα στα επόμενα λεπτά/);
  });

  it("an empty result tells staff the customer must register first from the phone", async () => {
    const h = harness();
    h.flow.open();
    h.answers.search.push({ kind: "found", results: [] });
    await h.flow.search("maria");
    assert.match(render(h), /πρέπει πρώτα να φτιάξει λογαριασμό από το κινητό του/);
  });

  it("no English word and no emoji in any text; every text is in docs/cash-till.md", () => {
    const strings: string[] = [];
    const walk = (v: unknown) => {
      if (typeof v === "string") strings.push(v);
      else if (typeof v === "function") strings.push((v as (a: string, b: string, c: string) => string)("{ΟΝΟΜΑ}", "{ΠΟΣΟ}", "{E-MAIL}"));
      else if (Array.isArray(v)) v.forEach(walk);
      else if (v && typeof v === "object") Object.values(v).forEach(walk);
    };
    walk(CASH_COPY);
    walk(JOIN_COPY.cash);
    walk([JOIN_COPY.offer.noteBoth, JOIN_COPY.offer.cashButton]);
    const appDir = process.env.EVC_APP_DIR;
    assert.ok(appDir, "EVC_APP_DIR is set by the test runner");
    const docs = readFileSync(join(appDir, "..", "wordpress", "evangelou-club", "docs", "cash-till.md"), "utf8");
    for (const t of strings) {
      assert.doesNotMatch(t, /\p{Extended_Pictographic}/u, t);
      const withoutAllowed = t.replace(/e-mail/gi, "").replace(/QR/g, "");
      assert.doesNotMatch(withoutAllowed, /[A-Za-z]{3,}/, `no English word in «${t}»`);
      const fixed = t.replace("{ΟΝΟΜΑ}", "").replace("{ΠΟΣΟ}", "").replace("{E-MAIL}", "");
      for (const piece of fixed.split(/Πελάτης: |Θα ξεκινήσει η συνδρομή του πελάτη | για | €\.| €|\. Ποσό: /).filter((x) => x.trim().length > 12)) {
        assert.ok(docs.includes(piece.trim()), `docs/cash-till.md carries «${piece.trim()}»`);
      }
    }
  });
});
