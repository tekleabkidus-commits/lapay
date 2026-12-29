import { useEffect, useState, type ReactNode } from 'react';
import { digits, home, type Json } from '../shared/api';
import { Fields, pack, ready, start, useAsk, type AskField } from '../shared/ask';
import { reloadMe } from '../shared/account';
import { Bank } from '../shared/bank';
import { Upload } from '../shared/parts';
import { Show, useAction, useGet } from '../shared/query';
import { Badge, Button, Card, Check, Empty, ErrorNote, Field, Note, Page, Table, Time, useToast } from '../shared/ui';
import { word } from '../shared/words';
import { LIMIT } from './agents';
import { useCan } from './can';
import { AgentLink } from './work';

/** A form for a group of settings: only what changed is sent. */
function Group({ title, sub, fields, off, save, always, button = 'Save' }: { title: ReactNode; sub?: ReactNode; fields: AskField[]; off?: boolean; save: (changed: Json, all: Json, act: ReturnType<typeof useAction>) => Promise<unknown>; always?: boolean; button?: string }) {
  const act = useAction();
  const toast = useToast();
  const [v, setV] = useState<Json>(() => start(fields));
  const base = JSON.stringify(start(fields));
  useEffect(() => setV(JSON.parse(base)), [base]);
  const dirty = JSON.stringify(v) !== base;
  return (
    <Card title={title} sub={sub}>
      <form className="space-y-4" onSubmit={async (e) => {
        e.preventDefault();
        const a = pack(fields, start(fields)), b = pack(fields, v);
        const changed = Object.fromEntries(Object.entries(b).filter(([k, x]) => JSON.stringify(x) !== JSON.stringify(a[k])));
        if ((await save(changed, b, act)) !== undefined) toast('Saved.');
      }}>
        <div className="grid sm:grid-cols-2 gap-x-6 gap-y-4 items-start"><Fields fields={fields} v={v} set={setV} error={act.error} off={off} /></div>
        <ErrorNote error={act.error} />
        {off ? <p className="text-sm text-soft">You may look, but not change this.</p> : <Button type="submit" busy={act.busy} disabled={(!dirty && !always) || !ready(fields, v)}>{button}</Button>}
      </form>
    </Card>
  );
}

// ----- limits --------------------------------------------------------------------------------------------------------

/** Used in the pop-up before the start and on the page. Empty always means: no limit. */
export function LimitsForm({ first, done }: { first?: boolean; done?: () => void }) {
  const q = useGet<Json>('/limits');
  const can = useCan();
  return (
    <Show q={q}>{(d) => {
      const f = (keys: string[]): AskField[] => keys.map((k) => ({ name: k, label: LIMIT[k][0], type: LIMIT[k][1] as any, value: d.limits[k].value === null ? '' : LIMIT[k][1] === 'amount' ? digits(d.limits[k].value) : d.limits[k].value, placeholder: 'No limit' }));
      const main = ['deposit_min', 'deposit_max', 'withdrawal_min', 'withdrawal_max'];
      const all = [...main, ...Object.keys(LIMIT).filter((k) => !main.includes(k))];
      return <Group title={first ? 'Smallest and largest amounts, and other limits' : 'Limits of the company'} sub={`Empty means no limit. All amounts in ${d.currency}.${first ? ' You can change them later at any time.' : ''}`} fields={f(all)} off={!can('settings.limits.edit')} always={first || d.confirmed_at === null} button={first || d.confirmed_at === null ? 'Save and confirm limits' : 'Save'}
        save={async (_, limits, act) => { const r = await act.run('POST', '/limits', { limits, confirm: d.confirmed_at === null }); if (r) { reloadMe(); done?.(); } return r; }} />;
    }}</Show>
  );
}
export function Limits() {
  const q = useGet<Json>('/limits');
  const m = useGet<Json[]>('/methods');
  const set = useGet<Json>('/settings');
  const ask = useAsk();
  const can = useCan();
  const act = useAction();
  const one = Object.entries(LIMIT).filter(([k]) => /^(deposit|withdrawal)_(min|max)$/.test(k));
  return (
    <Page title="Limits" sub="A single agent can have own limits: open the agent.">
      <LimitsForm />
      <Card title="Other limits for one method" flush actions={can('settings.limits.edit') && <Button small kind="plain" onClick={() => ask({ title: 'Limit for one method', fields: [{ name: 'method', label: 'Method', type: 'select', required: true, options: [['', 'Choose'], ...(m.data ?? []).map((x) => [x.code, x.name] as [string, string])] }, { name: 'key', label: 'Which limit?', type: 'select', value: 'deposit_max', options: one.map(([k, [l]]) => [k, l]) }, { name: 'value', label: 'Amount', type: 'amount', required: true }], body: (v) => ({ method: v.method, limits: { [v.key]: v.value } }), button: 'Save', path: '/limits' })}>Add</Button>}>
        <Table rows={(q.data?.by_method ?? []) as Json[]} id={(r) => r.key + r.method} empty="None. The company limits count for every method." cols={[{ head: 'Method', cell: (r) => m.data?.find((x) => x.code === r.method)?.name ?? r.method }, { head: 'Limit', cell: (r) => LIMIT[r.key]?.[0] ?? r.key }, { head: 'Value', r: true, cell: (r) => (LIMIT[r.key]?.[1] === 'amount' ? `${digits(r.value)} ${home.currency}` : r.value) }, { head: '', cell: (r) => can('settings.limits.edit') && <Button small kind="quiet" onClick={() => void act.run('POST', '/limits', { method: r.method, limits: { [r.key]: null } })}>Remove</Button> }]} />
      </Card>
      {set.data && <SettingsGroup name="limits" d={set.data} />}
    </Page>
  );
}

// ----- rules and times -------------------------------------------------------------------------------------------------

type G = [string, string, Record<string, [string, Partial<AskField>]>];
const n = (help?: string): Partial<AskField> => ({ type: 'number', required: true, help });
const sec = n('Seconds');
const opt = (help = 'Empty: no limit'): Partial<AskField> => ({ type: 'number', help });
const GROUPS: Record<string, G> = {
  financial: ['Money', 'Times and approvals for deposits and balances.', {
    deposit_code_required: ['The player must send the transaction code', { type: 'check', help: 'Off: the agent types the code from the screenshot' }], deposit_picture_required: ['The player must send a screenshot', { type: 'check', help: 'At least one of these two must be on' }],
    deposit_expiry_seconds: ['Time for the player to pay', sec], agent_action_sla_seconds: ['Warn when the agent has not answered after', sec], payout_proof_threshold: ['Agent must add a receipt from this amount', { type: 'amount', help: 'Empty: never needed' }], upward_customization_max_pct: ['How much more than asked may be confirmed', { type: 'number', help: 'Percent. Empty: no limit' }],
    on_behalf_max: ['Largest deposit that staff may confirm for an agent', { type: 'amount', help: 'Empty: staff cannot confirm for agents' }], on_behalf_daily_amount: ['Together in one day', { type: 'amount', help: 'Empty: no limit' }], dual_credit_threshold: ['Adding balance needs two people from this amount', { type: 'amount', help: 'Empty: one person is enough. Taking away always needs two.' }],
    funding_request_review_sla_seconds: ['Top-up and cash-out must be answered in', sec], funding_full_cashout_only: ['Agents can only cash out the whole balance', { type: 'check' }] }],
  routing: ['Withdrawals', 'Times for agents who pay out.', {
    withdrawal_accept_sla_seconds: ['Agent must start in', sec], withdrawal_processing_sla_seconds: ['Agent must pay in', sec], max_reassignments: ['How often another agent may be chosen', n()], withdrawal_routing_retry_seconds: ['Look for an agent again every', sec], withdrawal_routing_max_window_seconds: ['Stop looking and cancel after', sec], min_hold_headroom_seconds: ['Betting site must keep the balance at least', sec],
    frozen_escalation_seconds: ['Warn when a frozen withdrawal is not decided after', sec], obligation_escalation_seconds: ['Warn when the betting site gives no clear answer after', sec], route_to_idle_agents: ['Agents who are idle also get work', { type: 'check', help: 'Off: only agents who are really active on the screen' }] }],
  presence: ['Online and offline', 'When does an agent count as idle, away or offline?', { presence_idle_seconds: ['Idle after', sec], presence_away_seconds: ['Away after', sec], presence_offline_seconds: ['Offline after', sec], presence_heartbeat_loss_seconds: ['No sign from the phone for', sec], presence_processing_grace_seconds: ['Time in the bank app does not count, up to', sec] }],
  agents: ['Agents', '', { payment_account_approval_mode: ['New payment accounts', { type: 'select', options: [['ADMIN_APPROVAL_REQUIRED', 'Staff must approve'], ['AUTO_APPROVE', 'Work at once']] }], agent_mfa_required: ['Agents must use a code app to sign in', { type: 'check' }], leaderboard_visibility: ['Agents see in the ranking', { type: 'select', options: [['OWN', 'Only their own place'], ['ALL', 'Everybody']] }], telegram_max_identities: ['Telegram accounts for one agent', n()] }],
  limits: ['Limits for one player', 'And for agent accounts.', { player_max_concurrent_unpaid_deposits: ['Unpaid deposits at the same time', opt()], player_unpaid_deposits_per_hour: ['Unpaid deposits in one hour', opt()], player_unpaid_deposits_per_day: ['Unpaid deposits in one day', opt()], player_max_concurrent_withdrawals: ['Withdrawals at the same time', opt()], player_withdrawal_cancels_per_day: ['Cancelled withdrawals in one day', opt()], max_active_accounts: ['Active payment accounts for one agent', n()], max_stored_accounts_per_method: ['Accounts for one agent and method', n()], hierarchy_max_depth: ['Levels of agents under agents', n()] }],
};
function SettingsGroup({ name, d }: { name: string; d: Json }) {
  const [title, sub, f] = GROUPS[name];
  const g = d.groups[name];
  const fields: AskField[] = Object.entries(f).map(([k, [label, o]]) => ({ name: k, label, ...o, value: o.type === 'check' ? !!g.values[k] : g.values[k] === null ? '' : o.type === 'amount' ? digits(g.values[k]) : o.type === 'number' ? String(Number(g.values[k])) : g.values[k] }));
  return <Group title={title} sub={sub} fields={fields} off={!g.can_edit} save={(values, _, act) => act.run('POST', '/settings/groups/' + name, { version: d.version, values })} />;
}
export function Settings() {
  const q = useGet<Json>('/settings');
  const ask = useAsk();
  return (
    <Page title="Rules and times" sub={q.data && `${q.data.company.name}, ${q.data.company.currency}, ${q.data.company.timezone}`}>
      <Show q={q}>{(d) => {
        const reasons: Json[] = d.groups.financial.values.manual_deposit_reasons;
        const save = (list: Json[]) => ({ version: d.version, values: { manual_deposit_reasons: list } });
        const off = !d.groups.financial.can_edit;
        return (
          <>
            {['financial', 'routing', 'presence', 'agents'].map((g) => <SettingsGroup key={g} name={g} d={d} />)}
            <Card title="Reasons for manual deposits" flush actions={!off && <Button small kind="plain" onClick={() => ask({ title: 'New reason', fields: [{ name: 'label', label: 'Text', required: true }, { name: 'rel', label: 'The agent must choose the earlier deposit', type: 'check' }], body: (v) => save([...reasons, { code: v.label.toUpperCase().replace(/[^A-Z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 40), label: v.label, requires_related: v.rel }]), button: 'Add', path: '/settings/groups/financial' })}>Add</Button>}>
              <Table rows={reasons} id={(r) => r.code} empty="" cols={[{ head: 'Reason', cell: (r) => r.label }, { head: 'Needs the earlier deposit', cell: (r) => (r.requires_related ? 'Yes' : 'No') }, { head: '', cell: (r) => !off && r.code !== 'LATE_PAYMENT' && <Button small kind="quiet" onClick={() => ask({ title: `Remove "${r.label}"?`, body: () => save(reasons.filter((x) => x.code !== r.code)), danger: true, button: 'Remove', path: '/settings/groups/financial' })}>Remove</Button> }]} />
            </Card>
          </>
        );
      }}</Show>
    </Page>
  );
}

export function Methods() {
  const q = useGet<Json[]>('/methods');
  const can = useCan();
  const ask = useAsk();
  const edit = (m: Json) => ask({ title: m.name, fields: [{ name: 'name', label: 'Own name (empty: normal name)', value: m.own_name ?? '' }, { name: 'active', label: 'In use', type: 'check', value: m.active }, { name: 'deposits', label: 'For deposits', type: 'check', value: m.deposits }, { name: 'withdrawals', label: 'For withdrawals', type: 'check', value: m.withdrawals }, { name: 'maintenance', label: 'Closed for a short time', type: 'check', value: m.maintenance }, { name: 'min', label: 'Smallest amount', type: 'amount', value: m.min ? digits(m.min) : '', help: 'Empty: company limit' }, { name: 'max', label: 'Largest amount', type: 'amount', value: m.max ? digits(m.max) : '', help: 'Empty: company limit' }, { name: 'instructions', label: 'Help text for players', type: 'area', value: m.instructions ?? '' }, { name: 'checks_name', label: 'The bank shows the name of the receiver before sending', type: 'check', value: m.checks_name }, { name: 'order', label: 'Place in the list', type: 'number', value: m.order }], button: 'Save', path: '/methods/' + m.code });
  return (
    <Page title="Payment methods" sub="For deposits, players only see a method when an agent has an approved account for it.">
      <Show q={q}>{(r) => <Card flush><Table rows={r} id={(m) => m.code} empty="Lala Pay has not opened a method for you." cols={[{ head: 'Method', cell: (m) => <Bank m={m} /> }, { head: 'Deposits', cell: (m) => <Badge kind={m.usable.deposits ? 'good' : 'plain'}>{m.usable.deposits ? 'On' : 'Off'}</Badge> }, { head: 'Withdrawals', cell: (m) => <Badge kind={m.usable.withdrawals ? 'good' : 'plain'}>{m.usable.withdrawals ? 'On' : 'Off'}</Badge> }, { head: 'Amounts', cell: (m) => (m.min || m.max ? `${m.min ? digits(m.min) : '0'} to ${m.max ? digits(m.max) : 'no limit'}` : 'Company limits') }, { head: 'Note', cell: (m) => (m.platform_off ? <Badge kind="warn">Closed by Lala Pay</Badge> : m.maintenance ? <Badge kind="warn">Closed for a short time</Badge> : '–') }, { head: '', cell: (m) => can('settings.financial.edit') && <Button small kind="plain" onClick={() => edit(m)}>Change</Button> }]} /></Card>}</Show>
    </Page>
  );
}

export function Reasons() {
  const q = useGet<Json[]>('/reasons');
  const can = useCan();
  const ask = useAsk();
  const edit = (r?: Json) => ask({ title: r ? 'Change this reason' : 'New reason', text: r?.protected ? 'Lala Pay protects this reason. Only its text can change.' : undefined, fields: [{ name: 'label', label: 'Text for agents', value: r?.label, required: true }, { name: 'category', label: 'Group', type: 'select', value: r?.category ?? 'OTHER', options: ['PLAYER_DETAILS', 'AGENT', 'NETWORK', 'OTHER'].map((x) => [x, word(x)]) }, { name: 'action', label: 'What happens?', type: 'select', value: r?.action ?? 'REDIRECT', options: [['REDIRECT', word('REDIRECT')], ['CANCEL', word('CANCEL')]] }, { name: 'impact', label: 'Effect on the ranking of the agent', type: 'select', value: r?.impact ?? 'NONE', options: [['NONE', word('NONE')], ['NEGATIVE', word('NEGATIVE')]] }, { name: 'active', label: 'In use', type: 'check', value: r?.active ?? true }, { name: 'description', label: 'Help for the agent', value: r?.description ?? '' }, { name: 'order', label: 'Place in the list', type: 'number', value: r?.order ?? 100 }], body: (v) => ({ ...v, version: r?.version }), button: 'Save', path: '/reasons' + (r ? '/' + r.id : '') });
  return (
    <Page title="Withdrawal reasons" sub="An agent who cannot pay must choose one of these." actions={can('withdrawal_reasons.create') && <Button onClick={() => edit()}>New reason</Button>}>
      <Show q={q}>{(r) => <Card flush><Table rows={r} id={(x) => x.id} empty="No reasons." cols={[{ head: 'Reason', cell: (x) => <>{x.label}{x.protected && <span className="text-sm text-soft block">Protected by Lala Pay</span>}</> }, { head: 'What happens', cell: (x) => word(x.action) }, { head: 'Group', cell: (x) => word(x.category) }, { head: 'Ranking', cell: (x) => word(x.impact) }, { head: 'Used by', cell: (x) => (x.system ? 'System' : 'Agents') }, { head: 'Status', cell: (x) => <Badge kind={x.active ? 'good' : 'plain'}>{x.active ? 'On' : 'Off'}</Badge> }, { head: '', cell: (x) => can('withdrawal_reasons.edit') && <Button small kind="plain" onClick={() => edit(x)}>Change</Button> }]} /></Card>}</Show>
    </Page>
  );
}

const FEATURE: Record<string, [string, string]> = {
  manual_deposits: ['Manual deposits', 'Agents can enter a deposit without a request. Allow it for each agent too.'], deposit_proof_upload: ['Picture from players', 'Players can add a picture of the bank receipt.'], outbound_webhooks: ['Messages to the betting site', 'We tell the betting site when a payment changes.'], telegram_notifications: ['Telegram messages', 'Needs your own bot.'],
  psp_callback_deposits: ['Automatic confirmation by a payment company', 'Not available yet.'], withdrawal_payout_proof_required: ['Receipt always needed', 'Agents must add a picture of the receipt for every withdrawal.'], player_withdrawal_cancel: ['Players may cancel', 'A player can cancel a withdrawal as long as no agent has started.'], agent_topup_requests: ['Top-up requests', 'Agents can ask for more balance.'], agent_cashout_requests: ['Cash-out requests', 'Agents can ask to be paid out.'], tenant_reconciliation_feed: ['Daily statement for the betting site', 'The betting site can fetch a list of all payments and compare.'],
};
export function Features() {
  const q = useGet<Json[]>('/features');
  const can = useCan();
  const act = useAction();
  return (
    <Page title="Features">
      <ErrorNote error={act.error} />
      <Show q={q}>{(r) => <Card flush><ul className="divide-y divide-line">{r.map((f) => <li key={f.key} className="px-5 py-3"><Check on label={<b className="font-medium">{FEATURE[f.key]?.[0] ?? word(f.key.toUpperCase())}</b>} help={[FEATURE[f.key]?.[1], !f.boundary && 'Lala Pay has not opened this for your company.', f.blocked_by && `Does not work yet, missing: ${word(f.blocked_by.toUpperCase())}.`, f.per_agent && !/each agent/.test(FEATURE[f.key]?.[1] ?? '') && 'Allow it for each agent too.'].filter(Boolean).join(' ')} checked={f.enabled && f.boundary} disabled={!f.boundary || !can('settings.features.edit') || act.busy} onChange={async (on) => { if (await act.run('POST', '/features/' + f.key, { on })) reloadMe(); }} /></li>)}</ul></Card>}</Show>
    </Page>
  );
}

const TEXT: Record<string, string> = { brand_name: 'Name of the company', short_name: 'Short name', login_title: 'Title when signing in', login_subtitle: 'Line under it', backoffice_display_name: 'Name of this office', agent_portal_display_name: 'Name of the agent app', support_phone: 'Phone for help', support_email: 'Email for help', support_telegram_link: 'Telegram for help (https://t.me/...)' };
const COLOR: Record<string, string> = { primary_color: 'Main colour', secondary_color: 'Second colour', accent_color: 'Accent', background_color: 'Background', text_color: 'Text' };
const PICTURE: Record<string, string> = { primary_logo: 'Logo', app_icon: 'App icon (square)', favicon: 'Small browser icon', login_background: 'Picture behind sign-in' };
export function Branding() {
  const q = useGet<Json>('/branding');
  const off = !useCan()('settings.branding.edit');
  const act = useAction();
  return (
    <Page title="Name and colours" sub="Players, agents and staff see this.">
      <Show q={q}>{(b) => (
        <>
          <Group title="Texts" off={off} fields={Object.entries(TEXT).map(([k, label]) => ({ name: k, label, value: b[k] ?? '', required: k === 'brand_name' }))} save={async (v, _, a) => { const r = await a.run('POST', '/branding', v); if (r) reloadMe(); return r; }} />
          <Card title="Colours" sub="Text on the main colour becomes light or dark by itself, so it can always be read.">
            <div className="grid sm:grid-cols-3 gap-4">{Object.entries(COLOR).map(([k, l]) => <Field key={k} label={l}><Picker value={b[k]} off={off} save={async (x) => { if (await act.run('POST', '/branding', { [k]: x })) reloadMe(); }} /></Field>)}</div>
          </Card>
          <Card title="Pictures" sub="JPG, PNG or WEBP. They are public.">
            <div className="grid sm:grid-cols-2 gap-6">{Object.entries(PICTURE).map(([k, l]) => <div key={k} className="space-y-2"><p className="font-medium">{l}</p>{b[k + '_url'] ? <img src={b[k + '_url']} alt="" className="max-h-20 max-w-full bg-raise rounded" /> : <p className="text-soft">None</p>}{!off && <div className="flex gap-2 flex-wrap"><Upload purpose="BRANDING" label="Choose picture" value={null} onChange={async (f) => { if (f && await act.run('POST', '/branding', { [k + '_ref']: f.ref })) reloadMe(); }} />{b[k + '_url'] && <Button kind="quiet" onClick={async () => { if (await act.run('POST', '/branding', { [k + '_ref']: null })) reloadMe(); }}>Remove</Button>}</div>}</div>)}</div>
            <div className="mt-3"><ErrorNote error={act.error} /></div>
          </Card>
        </>
      )}</Show>
    </Page>
  );
}
function Picker({ value, save, off, ...p }: { value: string | null; save: (v: string | null) => void; off: boolean }) {
  const [v, setV] = useState(value ?? '#1f4d3a');
  useEffect(() => setV(value ?? '#1f4d3a'), [value]);
  return <span className="flex gap-2 items-center"><input type="color" className="h-11 w-16 rounded-lg border border-line bg-card" {...p} value={v} disabled={off} onChange={(e) => setV(e.target.value)} /><span className="num text-sm">{value ?? 'Normal'}</span>{!off && v !== (value ?? '#1f4d3a') && <Button small onClick={() => save(v)}>Save</Button>}{!off && value && <Button small kind="quiet" onClick={() => save(null)}>Normal</Button>}</span>;
}

export function Routing() {
  const q = useGet<Json>('/routing');
  const can = useCan();
  const ask = useAsk();
  const L: Record<string, string> = { rank_weight: 'A good place in the ranking', load_weight: 'Little open work', fairness_weight: 'Waiting long for work', max_attempts: 'Agents to try' };
  return (
    <Page title="Giving out work" sub="The system looks for agents who are online, have enough balance and an account for the method. Among them it draws one by chance; better values give a better chance." actions={q.data?.mode === 'CUSTOM' && can('routing.restore_defaults') && <Button kind="plain" onClick={() => ask({ title: 'Back to the normal values?', body: () => ({ version: q.data!.version, policy: null }), button: 'Use normal values', path: '/routing' })}>Normal values</Button>}>
      <Show q={q}>{(d) => <>{(['deposit', 'withdrawal'] as const).map((side) => <Group key={side} title={word(side.toUpperCase()) + 's'} sub="Higher number: more important. 0: not used." off={!can('routing.configure_' + side)} fields={Object.entries(L).map(([k, label]) => ({ name: k, label, type: 'number', required: true, min: k === 'max_attempts' ? 1 : 0, max: k === 'max_attempts' ? 50 : 100, value: d.policy[side][k], help: 'Normal: ' + d.defaults[side][k] }))} save={(_, all, act) => act.run('POST', '/routing', { version: d.version, policy: { ...(d.mode === 'CUSTOM' ? pick(d.policy, side === 'deposit' ? 'withdrawal' : 'deposit') : {}), [side]: all } })} />)}</>}</Show>
    </Page>
  );
}
const pick = (o: Json, k: string) => ({ [k]: Object.fromEntries(['rank_weight', 'load_weight', 'fairness_weight', 'max_attempts'].map((x) => [x, o[k][x]])) });

export function Emergency() {
  const q = useGet<Json[]>('/emergency', { every: 20_000 });
  const m = useGet<Json[]>('/methods');
  const can = useCan();
  const ask = useAsk();
  const toast = useToast();
  const on = (q.data ?? []).filter((e) => e.status === 'ACTIVE');
  const old = (q.data ?? []).filter((e) => e.status !== 'ACTIVE');
  const what = (e: Json) => [word(e.scope === 'TENANT' ? 'EVERYTHING' : e.scope), e.direction !== 'BOTH' && word(e.direction), e.method && (m.data?.find((x) => x.code === e.method)?.name ?? e.method), e.agent?.name, e.above && `above ${digits(e.above)}`, e.below && `below ${digits(e.below)}`].filter(Boolean).join(', ');
  return (
    <Page title="Emergency stop" sub="Stops new payments at once. Money that is already moving is finished safely." actions={can('emergency.activate') && <><Button kind="danger" onClick={() => ask({ title: 'Stop payments', fields: [
      { name: 'scope', label: 'What?', type: 'select', value: 'TENANT', options: [['TENANT', 'Everything'], ['DIRECTION', 'Only deposits or only withdrawals'], ['METHOD', 'One payment method'], ['AGENT', 'One agent'], ['THRESHOLD', 'Large or small amounts']] }, { name: 'direction', label: 'Deposits or withdrawals?', type: 'select', value: 'DEPOSITS', options: [['DEPOSITS', 'Deposits'], ['WITHDRAWALS', 'Withdrawals'], ['BOTH', 'Both']], show: (v) => v.scope !== 'TENANT' },
      { name: 'method', label: 'Method', type: 'select', required: true, options: [['', 'Choose'], ...(m.data ?? []).map((x) => [x.code, x.name] as [string, string])], show: (v) => v.scope === 'METHOD' }, { name: 'agent', label: 'Agent number', placeholder: 'AG-', required: true, show: (v) => v.scope === 'AGENT' }, { name: 'above', label: 'Stop amounts above', type: 'amount', show: (v) => v.scope === 'THRESHOLD' }, { name: 'below', label: 'Stop amounts below', type: 'amount', show: (v) => v.scope === 'THRESHOLD' }, { name: 'minutes', label: 'End by itself after (minutes)', type: 'number', min: 5, help: 'Empty: until somebody ends it' }],
      reason: true, repeat: 'STOP', danger: true, button: 'Stop now', path: '/emergency', done: 'Stopped.' })}>Stop payments</Button></>}>
      <Card title="Active now" flush>{on.length === 0 ? <Empty>Nothing is stopped.</Empty> : <Table rows={on} id={(e) => e.id} empty="" cols={[{ head: 'What', cell: (e) => <b>{what(e)}</b> }, { head: 'Reason', cell: (e) => e.reason }, { head: 'Since', cell: (e) => <Time at={e.since} /> }, { head: 'Ends', cell: (e) => (e.ends_at ? <Time at={e.ends_at} /> : 'When somebody ends it') }, { head: '', cell: (e) => (e.by_platform ? <span className="text-soft">By Lala Pay</span> : can('emergency.deactivate') && <Button small onClick={() => ask({ title: 'End this stop', text: 'New payments can start again.', reason: true, button: 'End stop', path: `/emergency/${e.id}/release` })}>End</Button>) }]} />}</Card>
      {can('emergency.activate') && <Card title="Withdrawals that are already open" sub="A stop does not touch them. Use this only when agents must not pay anything more."><Button kind="plain" onClick={() => ask({ title: 'Take open withdrawals back', text: 'Withdrawals that no agent has started are cancelled and the players get the balance back. Withdrawals in progress are frozen, and staff must decide each one.', reason: true, repeat: 'STOP', danger: true, button: 'Cancel and freeze', path: '/emergency/stop-withdrawals', done: (r) => toast(`${r.cancelled} cancelled, ${r.frozen} frozen.`) })}>Cancel or freeze open withdrawals</Button></Card>}
      {old.length > 0 && <Card title="Earlier" flush><Table rows={old} id={(e) => e.id} empty="" cols={[{ head: 'What', cell: what }, { head: 'Reason', cell: (e) => e.reason }, { head: 'From', cell: (e) => <Time at={e.since} /> }, { head: 'To', cell: (e) => <Time at={e.ended_at} /> }]} /></Card>}
    </Page>
  );
}

export function TelegramSettings() {
  const q = useGet<Json>('/telegram');
  const can = useCan();
  const ask = useAsk();
  const act = useAction();
  return (
    <Page title="Telegram" sub="Agents get messages from your own bot." actions={can('telegram.edit_bot') && <Button onClick={() => ask({ title: q.data?.bot ? 'Use another bot' : 'Connect a bot', text: <ol className="list-decimal ps-5 space-y-1"><li>Open Telegram and write to @BotFather.</li><li>Send /newbot and choose a name.</li><li>Copy the token it gives you into the field.</li></ol>, fields: [{ name: 'token', label: 'Token from BotFather', type: 'password', required: true }], button: 'Connect', path: '/telegram/bot', done: 'The bot is connected.' })}>{q.data?.bot ? 'Change bot' : 'Connect a bot'}</Button>}>
      <ErrorNote error={act.error} />
      <Show q={q}>{(d) => (
        <>
          {d.bot ? <Note kind="good" title={'@' + d.bot}>Agents connect in their app under "Telegram".</Note> : <Note>No bot yet. Everything else works without it.</Note>}
          <Card title="Connected agents" flush><Table rows={d.connections as Json[]} id={(c) => c.id} empty="No agent has connected yet." cols={[{ head: 'Agent', cell: (c) => <AgentLink a={c.agent} /> }, { head: 'Telegram', cell: (c) => <>{c.account} {c.primary && <Badge kind="good">Main</Badge>}</> }, { head: 'Since', cell: (c) => <Time at={c.since} /> }, { head: '', cell: (c) => can('telegram.disconnect_agent') && <Button small kind="quiet" onClick={() => void act.run('DELETE', '/telegram/connections/' + c.id)}>Disconnect</Button> }]} /></Card>
          <Card title="What agents are told" sub="Start values for all agents. Each agent can change them.">
            <div className="space-y-3">{d.defaults.map((t: Json) => <fieldset key={t.type}><legend>{t.label}</legend><div className="flex flex-wrap gap-x-5">{Object.entries<Json>(t.channels).map(([c, x]) => <Check key={c} label={({ IN_APP: 'In the app', PUSH: 'On the phone', TELEGRAM: 'Telegram', SOUND: 'Sound' } as Json)[c]} checked={x.on} disabled={x.locked || act.busy || !can('notifications.configure')} onChange={(on) => void act.run('POST', '/telegram/defaults', { type: t.type, channel: c, on })} />)}</div></fieldset>)}</div>
          </Card>
          {d.log.length > 0 && <Card title="Last messages" flush><Table rows={d.log as Json[]} id={(_, i) => i} empty="" cols={[{ head: 'Message', cell: (l) => word(l.type.toUpperCase()) }, { head: 'Result', cell: (l) => <Badge kind={l.status === 'SENT' || l.status === 'DELIVERED' ? 'good' : l.status === 'FAILED' ? 'bad' : 'plain'}>{word(l.status)}</Badge> }, { head: 'When', cell: (l) => <Time at={l.at} /> }]} /></Card>}
        </>
      )}</Show>
    </Page>
  );
}
export { Group };
