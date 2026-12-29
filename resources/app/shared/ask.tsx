import { createContext, useCallback, useContext, useState, type ReactNode } from 'react';
import { home, typed, type Json } from './api';
import { Confirm, Upload } from './parts';
import { useAction } from './query';
import { AmountInput, Check, Field, Note, Select, fieldError, useToast } from './ui';

export type AskField = {
  name: string; label: string; type?: 'text' | 'amount' | 'number' | 'select' | 'check' | 'area' | 'email' | 'date' | 'password'; options?: [string, string][];
  value?: any; required?: boolean; help?: string; show?: (v: Json) => boolean; min?: number; max?: number; step?: string; placeholder?: string;
};
export type AskSpec = {
  title: string; text?: ReactNode; warn?: ReactNode; facts?: [ReactNode, ReactNode][]; fields?: AskField[];
  /** true: a reason is needed and written into the history */
  reason?: boolean | string; evidence?: boolean;
  /** Has to be typed before the button works: for what cannot be undone. */
  repeat?: string;
  button: string; danger?: boolean; wide?: boolean;
  method?: string; path: string | ((v: Json) => string); body?: (v: Json) => Json; done?: string | ((answer: any) => void);
};

const Ctx = createContext<(s: AskSpec) => void>(() => {});
/** One window for every change by staff: what happens, the needed fields, the reason, the proof, then one button. */
export const useAsk = () => useContext(Ctx);

export function AskProvider({ children }: { children: ReactNode }) {
  const [spec, setSpec] = useState<{ s: AskSpec; n: number } | null>(null);
  const [n, setN] = useState(0);
  const ask = useCallback((s: AskSpec) => { setN((x) => x + 1); setSpec({ s, n: Date.now() }); }, []);
  return <Ctx.Provider value={ask}>{children}{spec && <Window key={n} s={spec.s} close={() => setSpec(null)} />}</Ctx.Provider>;
}

export function start(fields: AskField[]): Json {
  return Object.fromEntries(fields.map((f) => [f.name, f.value ?? (f.type === 'check' ? false : '')]));
}

/** What the server expects: amounts as money, numbers as numbers, empty as null. */
export function pack(fields: AskField[], v: Json): Json {
  return Object.fromEntries(fields.filter((f) => !f.show || f.show(v)).map((f) => {
    const x = v[f.name];
    if (f.type === 'check') return [f.name, !!x];
    if (x === '' || x == null) return [f.name, null];
    return [f.name, f.type === 'amount' ? typed(String(x), home.currency) : f.type === 'number' ? Number(x) : typeof x === 'string' ? x.trim() : x];
  }));
}
export const ready = (fields: AskField[], v: Json) => fields.every((f) => (f.show && !f.show(v)) || ((!f.required || (f.type === 'check' ? v[f.name] : String(v[f.name] ?? '').trim() !== '')) && (f.type !== 'amount' || !v[f.name] || typed(String(v[f.name]), home.currency))));

export function Fields({ fields, v, set, error, off }: { fields: AskField[]; v: Json; set: (v: Json) => void; error?: any; off?: boolean }) {
  return (
    <>{fields.filter((f) => !f.show || f.show(v)).map((f) => {
      const on = (e: { target: { value: string } }) => set({ ...v, [f.name]: e.target.value });
      const wrong = error && (fieldError(error, f.name) ?? Object.entries<string>(error.fields ?? {}).filter(([k]) => k.endsWith('.' + f.name)).map(([k]) => fieldError(error, k))[0]);
      if (f.type === 'check') return <Check key={f.name} label={f.label} help={f.help} checked={!!v[f.name]} disabled={off} onChange={(x) => set({ ...v, [f.name]: x })} />;
      const p = { value: v[f.name] ?? '', onChange: on, required: f.required, disabled: off };
      return (
        <Field key={f.name} label={f.label} help={f.help} error={wrong || undefined}>
          {f.type === 'select' ? <Select options={f.options!} {...p} /> : f.type === 'amount' ? <AmountInput currency={home.currency} placeholder={f.placeholder} {...p} /> : f.type === 'area' ? <textarea className="field" placeholder={f.placeholder} {...p} /> : <input className="field" type={f.type ?? 'text'} min={f.min} max={f.max} step={f.step} autoComplete="off" placeholder={f.placeholder} {...p} />}
        </Field>
      );
    })}</>
  );
}

function Window({ s, close }: { s: AskSpec; close: () => void }) {
  const act = useAction();
  const toast = useToast();
  const fields = s.fields ?? [];
  const [v, setV] = useState<Json>(() => start(fields));
  const [reason, setReason] = useState('');
  const [proof, setProof] = useState<Json | null>(null);
  const [again, setAgain] = useState('');
  const send = async () => {
    const packed = pack(fields, v);
    const body = { ...(s.body ? s.body(packed) : packed), ...(s.reason ? { reason: reason.trim() } : {}), ...(s.evidence ? { evidence: proof ? [proof.ref] : [] } : {}) };
    const r = await act.run<any>(s.method ?? 'POST', typeof s.path === 'string' ? s.path : s.path(packed), body);
    if (r === undefined) return;
    close();
    if (r?.approval) toast('Sent. A second person must approve it now.');
    else if (typeof s.done === 'function') s.done(r);
    else toast(s.done ?? 'Saved.');
  };
  return (
    <Confirm open onClose={close} title={s.title} facts={s.facts} button={s.button} danger={s.danger} act={act} onYes={() => void send()} blocked={!ready(fields, v) || (!!s.reason && reason.trim().length < 5) || (!!s.repeat && again.trim().toUpperCase() !== s.repeat.toUpperCase())}>
      {s.text && <div>{s.text}</div>}
      {s.warn && <Note kind="warn">{s.warn}</Note>}
      <Fields fields={fields} v={v} set={setV} error={act.error} />
      {s.reason && <Field label={typeof s.reason === 'string' ? s.reason : 'Reason'} help="At least 5 letters. It stays in the history." error={fieldError(act.error, 'reason')}><textarea className="field" maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} required /></Field>}
      {s.evidence && <Upload purpose="EVIDENCE" label="Add proof (picture or PDF)" value={proof} onChange={setProof} />}
      {s.repeat && <Field label={`To be sure, type ${s.repeat}`}><input className="field" value={again} onChange={(e) => setAgain(e.target.value)} autoComplete="off" /></Field>}
    </Confirm>
  );
}
