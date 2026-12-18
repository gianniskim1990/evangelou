import { useEffect, useRef, useState, useSyncExternalStore, type FormEvent } from "react";
import { CASH_COPY } from "./cashCopy";
import type { CashFlow, CashNotice, CashScreen } from "./cashFlow";

/*
 * STAGE-09: the till's cash screens (Greek). Shown by StaffApp ONLY while the session is ready and GET /session
 * reports features.cash_till. The tablet shows the first name, the first letter of the surname and a masked e-mail:
 * never a full e-mail, phone or address. Two explicit questions before anything is activated; no undo here.
 */

const BTN_PRIMARY = "min-h-12 rounded-xl border-none bg-bronze-dark px-6 py-3.5 text-sm font-semibold text-white disabled:opacity-50";
const BTN_SECONDARY = "min-h-12 rounded-xl border border-espresso/20 bg-surface px-5 py-3 text-sm font-semibold";

function Heading({ children, k }: { children: string; k: string }) {
  const ref = useRef<HTMLHeadingElement>(null);
  useEffect(() => {
    ref.current?.focus();
  }, [k]);
  return (
    <h1 ref={ref} tabIndex={-1} className="font-literata mb-3 text-[22px] font-semibold outline-none">
      {children}
    </h1>
  );
}

function Notice({ notice }: { notice: CashNotice | null }) {
  if (notice === null) return null;
  return (
    <p role="alert" className="mt-4 rounded-xl border border-maroon/30 bg-maroon/5 px-4 py-3 text-[13.5px] text-maroon" data-evc-cash="notice">
      {CASH_COPY.notices[notice]}
    </p>
  );
}

function Search({ flow, state }: { flow: CashFlow; state: Extract<CashScreen, { screen: "search" }> }) {
  const [query, setQuery] = useState("");
  const submit = (e: FormEvent) => {
    e.preventDefault();
    void flow.search(query);
  };
  const c = CASH_COPY.search;
  return (
    <form onSubmit={submit} noValidate aria-busy={state.busy || undefined}>
      <Heading k="search">{c.title}</Heading>
      <label htmlFor="evc-cash-query" className="block text-sm font-semibold">
        {c.label}
      </label>
      <input
        id="evc-cash-query"
        name="query"
        type="text"
        autoComplete="off"
        autoCapitalize="none"
        spellCheck={false}
        value={query}
        onChange={(e) => setQuery(e.target.value)}
        aria-describedby="evc-cash-hint"
        className="mt-2 min-h-12 w-full rounded-xl border border-espresso/25 bg-surface px-4 text-[16px]"
      />
      <p id="evc-cash-hint" className="mt-1.5 text-[12.5px] text-espresso/60">
        {c.hint}
      </p>
      <Notice notice={state.notice} />
      <div className="mt-6 flex flex-col gap-2.5 sm:flex-row">
        <button type="submit" disabled={state.busy || query.trim() === ""} className={BTN_PRIMARY} data-evc-action="cash-search">
          {state.busy ? c.busy : c.submit}
        </button>
        <button type="button" onClick={() => flow.home()} className={BTN_SECONDARY} data-evc-action="cash-back">
          {c.back}
        </button>
      </div>
    </form>
  );
}

function Results({ flow, state }: { flow: CashFlow; state: Extract<CashScreen, { screen: "results" }> }) {
  const c = CASH_COPY.results;
  return (
    <section aria-busy={state.busy || undefined}>
      <Heading k="results">{c.title}</Heading>
      {state.results.length === 0 ? (
        <p className="mt-2 text-[14px] text-espresso/75" data-evc-cash="empty">
          {c.empty}
        </p>
      ) : (
        <ul className="mt-3 grid list-none gap-3 p-0">
          {state.results.map((r) => (
            <li key={r.ref} className="rounded-2xl border border-espresso/15 bg-surface p-4">
              <p className="text-[16px] font-semibold">{r.name}</p>
              <p className="text-[13px] text-espresso/65">{r.email}</p>
              <p className="mt-1 text-[13px]">{c[r.state]}</p>
              {r.state === "ready" && (
                <button type="button" disabled={state.busy} onClick={() => void flow.choose(r.ref)} className={`${BTN_PRIMARY} mt-3`} data-evc-action="cash-choose">
                  {c.choose}
                </button>
              )}
            </li>
          ))}
        </ul>
      )}
      <Notice notice={state.notice} />
      <div className="mt-6">
        <button type="button" onClick={() => flow.backToSearch()} className={BTN_SECONDARY} data-evc-action="cash-again">
          {c.again}
        </button>
      </div>
    </section>
  );
}

function Confirm({ flow, state }: { flow: CashFlow; state: Extract<CashScreen, { screen: "confirm" }> }) {
  const c = CASH_COPY.confirm;
  const first = state.stage === 1;
  return (
    <section aria-busy={state.busy || undefined}>
      <Heading k={`confirm-${state.stage}`}>{first ? c.firstTitle : c.secondTitle}</Heading>
      <p className="mt-2 text-[15px]" data-evc-cash="confirm-body">
        {first ? c.firstBody(state.name, state.amount, state.email) : c.secondBody(state.name, state.amount, state.email)}
      </p>
      <Notice notice={state.notice} />
      <div className="mt-6 flex flex-col gap-2.5 sm:flex-row">
        {first ? (
          <button type="button" onClick={() => flow.firstConfirm()} className={BTN_PRIMARY} data-evc-action="cash-first">
            {c.firstYes}
          </button>
        ) : (
          <button type="button" disabled={state.busy} onClick={() => void flow.finalConfirm()} className={BTN_PRIMARY} data-evc-action="cash-final">
            {state.busy ? c.busy : c.secondYes}
          </button>
        )}
        <button type="button" disabled={state.busy} onClick={() => flow.backToSearch()} className={BTN_SECONDARY} data-evc-action="cash-no">
          {c.no}
        </button>
      </div>
    </section>
  );
}

function Done({ flow, state }: { flow: CashFlow; state: Extract<CashScreen, { screen: "done" }> }) {
  const c = CASH_COPY.done;
  const text = c[state.status];
  return (
    <section>
      <Heading k={`done-${state.status}`}>{text.title}</Heading>
      <p className="mt-2 text-[15px]" role={state.status === "activated" ? "status" : "alert"} data-evc-cash="done-body">
        {text.body}
      </p>
      <div className="mt-6 flex flex-col gap-2.5 sm:flex-row">
        <button type="button" onClick={() => flow.backToSearch()} className={BTN_PRIMARY} data-evc-action="cash-again">
          {c.again}
        </button>
        <button type="button" onClick={() => flow.home()} className={BTN_SECONDARY} data-evc-action="cash-home">
          {c.home}
        </button>
      </div>
    </section>
  );
}

export function CashScreens({ flow }: { flow: CashFlow }) {
  const state = useSyncExternalStore(flow.subscribe, flow.getState, flow.getState);
  return (
    <main className="mx-auto max-w-[560px] px-5 pt-8 pb-12" data-evc-cash-screen={state.screen}>
      {state.screen === "search" && <Search flow={flow} state={state} />}
      {state.screen === "results" && <Results flow={flow} state={state} />}
      {state.screen === "confirm" && <Confirm flow={flow} state={state} />}
      {state.screen === "done" && <Done flow={flow} state={state} />}
    </main>
  );
}
