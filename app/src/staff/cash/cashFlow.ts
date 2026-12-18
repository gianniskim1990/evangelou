import { StaffApiError } from "../staffApi";
import type { StaffController } from "../staffController";
import type { ActivateStatus, CashApi, CashCustomer } from "./cashApi";

/*
 * STAGE-09: the till's cash flow (search -> pick -> «Εισπράχθηκαν 20 €» -> second explicit confirmation -> done).
 * Runs only while the staff session is verified ready AND GET /session says features.cash_till (StaffApp shows
 * nothing of it otherwise). Every request goes through StaffController.runProtected (a 401 / 403 ends the session;
 * a late reply after a lock is dropped). One request at a time: a double tap never sends twice. An unknown outcome
 * of the activation never offers a resend: the safe next step is a new search (the server activates once).
 */

export type CashNotice = "rate_limited" | "invalid" | "unavailable" | "offline" | "error" | "expired";
export type CashScreen =
  | { screen: "home" }
  | { screen: "search"; busy: boolean; notice: CashNotice | null }
  | { screen: "results"; results: CashCustomer[]; busy: boolean; notice: CashNotice | null }
  | { screen: "confirm"; stage: 1 | 2; name: string; email: string; amount: string; ref: string; token: string; busy: boolean; notice: CashNotice | null }
  | { screen: "done"; status: ActivateStatus | "unknown" };

export interface CashFlowDeps {
  controller: Pick<StaffController, "runProtected" | "subscribe" | "getState">;
  api: CashApi;
}

export class CashFlow {
  private state: CashScreen = { screen: "home" };
  private readonly listeners = new Set<() => void>();
  private generation = 0;
  private lastResults: CashCustomer[] = [];
  private working = false;
  private readonly unsubscribe: () => void;
  private readonly deps: CashFlowDeps;

  constructor(deps: CashFlowDeps) {
    this.deps = deps;
    this.unsubscribe = deps.controller.subscribe(() => {
      if (!this.ready() && this.state.screen !== "home") this.go({ screen: "home" });
    });
  }

  dispose(): void {
    this.unsubscribe();
  }

  getState = (): CashScreen => this.state;

  subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener);
    return () => this.listeners.delete(listener);
  };

  private go(next: CashScreen): void {
    this.generation++;
    this.working = false;
    this.state = next;
    this.emit();
  }

  private patch(next: CashScreen): void {
    this.state = next;
    this.emit();
  }

  private emit(): void {
    for (const l of this.listeners) l();
  }

  private ready(): boolean {
    const s = this.deps.controller.getState();
    return s.phase === "ready" && s.session.features.cashTill === true;
  }

  open(): void {
    if (!this.ready()) return;
    this.go({ screen: "search", busy: false, notice: null });
  }

  home(): void {
    this.go({ screen: "home" });
  }

  private static noticeOf(err: unknown): CashNotice {
    return err instanceof StaffApiError && (err.kind === "network" || err.kind === "timeout") ? "offline" : "error";
  }

  async search(query: string): Promise<void> {
    const s = this.state;
    if ((s.screen !== "search" && s.screen !== "results") || this.working || !this.ready()) return;
    this.working = true;
    const mine = this.generation;
    this.patch(s.screen === "search" ? { screen: "search", busy: true, notice: null } : { ...s, busy: true, notice: null });
    const r = await this.deps.controller.runProtected((signal) => this.deps.api.search(query, signal));
    if (mine !== this.generation) return;
    this.working = false;
    if (r.status === "stale" || r.status === "auth_lost") return;
    if (r.status === "error") return this.patch({ screen: "search", busy: false, notice: CashFlow.noticeOf(r.error) });
    if (r.value.kind === "found") return this.patch({ screen: "results", results: r.value.results, busy: false, notice: null });
    this.patch({ screen: "search", busy: false, notice: r.value.kind });
  }

  backToSearch(): void {
    if (this.state.screen === "results" || this.state.screen === "confirm" || this.state.screen === "done") this.go({ screen: "search", busy: false, notice: null });
  }

  async choose(ref: string): Promise<void> {
    const s = this.state;
    if (s.screen !== "results" || this.working || !this.ready()) return;
    this.lastResults = s.results;
    const picked = s.results.find((c) => c.ref === ref);
    if (!picked || picked.state !== "ready") return;
    this.working = true;
    const mine = this.generation;
    this.patch({ ...s, busy: true, notice: null });
    const r = await this.deps.controller.runProtected((signal) => this.deps.api.prepare(ref, signal));
    if (mine !== this.generation) return;
    this.working = false;
    if (r.status === "stale" || r.status === "auth_lost") return;
    if (r.status === "error") return this.patch({ ...s, busy: false, notice: CashFlow.noticeOf(r.error) });
    if (r.value.kind === "ready") return this.go({ screen: "confirm", stage: 1, name: r.value.name, email: r.value.email, amount: r.value.amount, ref, token: r.value.token, busy: false, notice: null });
    if (r.value.kind === "unavailable") return this.patch({ ...s, busy: false, notice: "unavailable" });
    this.go({ screen: "done", status: r.value.kind });
  }

  /** «Εισπράχθηκαν 20 €»: only moves to the second, final question. Nothing is sent. */
  firstConfirm(): void {
    const s = this.state;
    if (s.screen === "confirm" && s.stage === 1 && !s.busy) this.patch({ ...s, stage: 2, notice: null });
  }

  /** The second explicit confirmation: the ONLY request that activates anything. */
  async finalConfirm(): Promise<void> {
    const s = this.state;
    if (s.screen !== "confirm" || s.stage !== 2 || this.working || !this.ready()) return;
    this.working = true;
    const mine = this.generation;
    this.patch({ ...s, busy: true, notice: null });
    const r = await this.deps.controller.runProtected((signal) => this.deps.api.activate(s.ref, s.token, signal));
    if (mine !== this.generation) return;
    this.working = false;
    if (r.status === "stale" || r.status === "auth_lost") return;
    if (r.status === "error") return this.go({ screen: "done", status: "unknown" });
    const v = r.value;
    if (v.kind === "done") return this.go({ screen: "done", status: v.status });
    if (v.kind === "expired") return this.go({ screen: "results", results: this.lastResults, busy: false, notice: "expired" });
    if (v.kind === "unknown") return this.go({ screen: "done", status: "unknown" });
    this.patch({ ...s, busy: false, notice: v.kind });
  }
}
