import { StaffApiError, type StaffApi } from "../staffApi";
import { restRouteUrl } from "../../lib/restRoute";

/*
 * STAGE-09: the till's three cash requests over the staff transport (same origin, cookie session, in-memory
 * X-WP-Nonce). Replies are parsed strictly: exactly these keys, nothing else is ever shown. 401 / 403 throw
 * (the controller ends the session); everything else is an answer.
 *
 *   POST /till/cash/search    {query}      -> 200 {results:[{ref,name,email,state}]} | 422 | 429 | 503
 *   POST /till/cash/prepare   {ref}        -> 200 {status:"ready",name,email,amount,token} | {status: already_active|open_order|not_eligible}
 *   POST /till/cash/activate  {ref,token}  -> 200 {status: activated|already_active|open_order|not_eligible|pending|manager_required|failed|token_expired} | 429 | 503
 */

export const CASH_TIMEOUT_MS = 15_000;

export type CashState = "ready" | "already_active" | "open_order";
export interface CashCustomer {
  ref: string;
  name: string;
  email: string;
  state: CashState;
}
export type SearchOutcome = { kind: "found"; results: CashCustomer[] } | { kind: "invalid" | "rate_limited" | "unavailable" };
export type PrepareOutcome =
  | { kind: "ready"; name: string; email: string; amount: string; token: string }
  | { kind: "already_active" | "open_order" | "not_eligible" | "unavailable" };
export type ActivateStatus = "activated" | "already_active" | "open_order" | "not_eligible" | "pending" | "manager_required" | "failed";
export type ActivateOutcome = { kind: "done"; status: ActivateStatus } | { kind: "rate_limited" | "unavailable" | "expired" } | { kind: "unknown" };

export interface CashApi {
  search(query: string, signal: AbortSignal): Promise<SearchOutcome>;
  prepare(ref: string, signal: AbortSignal): Promise<PrepareOutcome>;
  activate(ref: string, token: string, signal: AbortSignal): Promise<ActivateOutcome>;
}

const REF_RE = /^[1-9]\d{0,17}\.[0-9a-f]{32}$/;
const TOKEN_RE = /^\d{9,12}\.[0-9a-f]{32}$/;
const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === "object" && v !== null && !Array.isArray(v);
const keysAre = (o: Record<string, unknown>, keys: string[]) => Object.keys(o).sort().join(",") === [...keys].sort().join(",");
const text = (v: unknown, max: number): v is string => typeof v === "string" && v.length > 0 && v.length <= max;
const isEnvelope = (body: unknown, code: string) => isRecord(body) && isRecord(body.error) && body.error.code === code;

export function parseSearch(status: number, body: unknown): SearchOutcome | null {
  if (status === 422 && isEnvelope(body, "invalid_request")) return { kind: "invalid" };
  if (status === 429 && isEnvelope(body, "rate_limited")) return { kind: "rate_limited" };
  if (status === 503 && isEnvelope(body, "cash_unavailable")) return { kind: "unavailable" };
  if (status !== 200 || !isRecord(body) || !keysAre(body, ["results"]) || !Array.isArray(body.results) || body.results.length > 5) return null;
  const results: CashCustomer[] = [];
  for (const r of body.results) {
    if (!isRecord(r) || !keysAre(r, ["ref", "name", "email", "state"])) return null;
    if (typeof r.ref !== "string" || !REF_RE.test(r.ref) || !text(r.name, 120) || !text(r.email, 120)) return null;
    if (r.state !== "ready" && r.state !== "already_active" && r.state !== "open_order") return null;
    results.push({ ref: r.ref, name: r.name, email: r.email, state: r.state });
  }
  return { kind: "found", results };
}

export function parsePrepare(status: number, body: unknown): PrepareOutcome | null {
  if (status === 503 && isEnvelope(body, "cash_unavailable")) return { kind: "unavailable" };
  if (status !== 200 || !isRecord(body)) return null;
  if (body.status === "ready") {
    if (!keysAre(body, ["status", "name", "email", "amount", "token"]) || !text(body.name, 120) || !text(body.email, 120) || body.amount !== "20,00" || typeof body.token !== "string" || !TOKEN_RE.test(body.token)) return null;
    return { kind: "ready", name: body.name, email: body.email, amount: body.amount, token: body.token };
  }
  if ((body.status === "already_active" || body.status === "open_order" || body.status === "not_eligible") && keysAre(body, ["status"])) return { kind: body.status };
  return null;
}

export function parseActivate(status: number, body: unknown): ActivateOutcome | null {
  if (status === 429 && isEnvelope(body, "rate_limited")) return { kind: "rate_limited" };
  if (status === 503 && isEnvelope(body, "cash_unavailable")) return { kind: "unavailable" };
  if (status !== 200 || !isRecord(body) || !keysAre(body, ["status"])) return null;
  const s = body.status;
  if (s === "token_expired") return { kind: "expired" };
  if (s === "activated" || s === "already_active" || s === "open_order" || s === "not_eligible" || s === "pending" || s === "manager_required" || s === "failed") return { kind: "done", status: s };
  return null;
}

async function post(api: StaffApi, url: string, body: unknown, signal: AbortSignal, timeoutMs: number): Promise<{ status: number; body: unknown }> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  const onAbort = () => controller.abort();
  if (signal.aborted) controller.abort();
  else signal.addEventListener("abort", onAbort, { once: true });
  try {
    const res = await api.staffFetch(url, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(body), signal: controller.signal });
    const raw = await res.text();
    let parsed: unknown = null;
    try {
      parsed = raw === "" ? null : (JSON.parse(raw) as unknown);
    } catch {
      parsed = null;
    }
    if (res.status === 401) throw new StaffApiError("unauthorized", 401);
    if (res.status === 403) throw new StaffApiError("forbidden", 403);
    return { status: res.status, body: parsed };
  } catch (err) {
    if (err instanceof StaffApiError) throw err;
    throw new StaffApiError(signal.aborted ? "aborted" : controller.signal.aborted ? "timeout" : "network");
  } finally {
    clearTimeout(timer);
    signal.removeEventListener("abort", onAbort);
  }
}

export function createCashApi(api: StaffApi, restBase: string, timeoutMs = CASH_TIMEOUT_MS): CashApi {
  const base = restBase.replace(/\/+$/, "");
  const url = (path: string) => restRouteUrl(base, path);
  return {
    async search(query, signal) {
      const r = await post(api, url("/till/cash/search"), { query }, signal, timeoutMs);
      const out = parseSearch(r.status, r.body);
      if (out === null) throw new StaffApiError("invalid_response", r.status);
      return out;
    },
    async prepare(ref, signal) {
      const r = await post(api, url("/till/cash/prepare"), { ref }, signal, timeoutMs);
      const out = parsePrepare(r.status, r.body);
      if (out === null) throw new StaffApiError("invalid_response", r.status);
      return out;
    },
    async activate(ref, token, signal) {
      try {
        const r = await post(api, url("/till/cash/activate"), { ref, token }, signal, timeoutMs);
        return parseActivate(r.status, r.body) ?? { kind: "unknown" };
      } catch (err) {
        // 401 / 403 end the session (the controller sees them); anything else leaves the outcome UNKNOWN.
        if (err instanceof StaffApiError && (err.kind === "unauthorized" || err.kind === "forbidden")) throw err;
        if (err instanceof StaffApiError && err.kind === "aborted") throw err;
        return { kind: "unknown" };
      }
    },
  };
}
