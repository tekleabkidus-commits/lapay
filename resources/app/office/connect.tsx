import { useState } from 'react';
import { Link } from 'wouter';
import type { Json } from '../shared/api';
import { useAsk } from '../shared/ask';
import { Show, useAction, useGet, useList } from '../shared/query';
import { long } from '../shared/time';
import { Badge, Button, Card, Copy, Dialog, Empty, ErrorNote, Facts, Note, Page, Select, Table, Tabs, Time } from '../shared/ui';
import { word } from '../shared/words';
import { useCan } from './can';
import { Filters, ListCard, useFilters } from './work';

/** A secret is shown one single time. */
function Secret({ v, close }: { v: Json; close: () => void }) {
  return (
    <Dialog open stay onClose={close} title="Copy this now">
      <div className="space-y-4"><Note kind="warn">The secret is shown only this one time. Keep it in a safe place on your server. Never put it into a web page or an app.</Note>
        {Object.entries<string>(v).map(([k, x]) => <div key={k}><p className="text-sm text-soft">{({ key_id: 'Key number', secret: 'Secret', public_ref: 'Number in the address for your messages' } as Json)[k] ?? k}</p><p className="flex gap-3 items-start"><code className="break-all bg-raise rounded p-2 flex-1 text-sm">{x}</code><Copy text={x} /></p></div>)}
        <Button wide onClick={close}>I have saved it</Button></div>
    </Dialog>
  );
}

export function Integration({ dev }: { dev?: boolean }) {
  const q = useGet<Json>('/integrations');
  const can = useCan();
  const ask = useAsk();
  const [secret, setSecret] = useState<Json | null>(null);
  return (
    <Page title={dev ? 'Keys and webhooks' : 'Betting site connection'} sub={dev ? undefined : 'For the technical person of the betting site.'} actions={!dev && <><Link href="/integration/webhooks" className="inline-flex items-center rounded-[11px] border border-line bg-card shadow-xs hover:bg-raise px-4 min-h-10 font-semibold text-sm">Webhook log</Link><Link href="/integration/log" className="inline-flex items-center rounded-[11px] border border-line bg-card shadow-xs hover:bg-raise px-4 min-h-10 font-semibold text-sm">API log</Link><a href="/developers" className="inline-flex items-center rounded-[11px] border border-line bg-card shadow-xs hover:bg-raise px-4 min-h-10 font-semibold text-sm">Developer pages</a></>}>
      <Show q={q}>{(d) => (
        <>
          {d.test_company && <Note title="This is a test company">No real money. The wallet of the betting site is simulated.</Note>}
          <Card title="Addresses"><Facts items={[['API address', <span className="flex gap-2 items-center flex-wrap"><code className="break-all">{d.api_url}</code><Copy text={d.api_url} /></span>], ['Company name in the API', <code>{d.slug}</code>], ['Allowed websites', d.origins.length ? d.origins.map((o: string) => <code key={o} className="block break-all">{o}</code>) : <span className="text-bad">None. Lala Pay must save the address of the betting site.</span>]]} /></Card>
          {d.integrations.length === 0 && <Card><Empty>No connection yet. Lala Pay makes it for you.</Empty></Card>}
          {d.integrations.map((i: Json) => {
            const live = i.keys.find((k: Json) => k.status === 'ACTIVE');
            return (
              <div key={i.id} className="space-y-5">
                <Card title={i.provider.name} sub={i.environment === 'PRODUCTION' ? 'Live' : 'Test'} actions={<><Badge code={i.status} />{i.circuit !== 'CLOSED' && <Badge kind="bad">Not reachable</Badge>}{!dev && can(i.status === 'ENABLED' ? 'integrations.disable' : 'integrations.edit') && <Button small kind="plain" onClick={() => { const on = i.status !== 'ENABLED'; ask({ title: on ? 'Switch the connection on' : 'Switch the connection off', text: on ? undefined : 'No new payments can start. Open ones are finished.', body: () => ({ on }), reason: true, danger: !on, button: on ? 'Switch on' : 'Switch off', path: `/integrations/${i.id}/status` }); }}>{i.status === 'ENABLED' ? 'Switch off' : 'Switch on'}</Button>}</>}>
                  {i.results ? <p className="text-soft">Your site changes the balance itself. We tell you the result of every order, and repeat it until you answer.</p> : <Facts items={[['Player balance is held for', long(i.capabilities.hold_seconds)], ['Can answer "what happened?"', i.capabilities.status_lookup ? 'Yes' : 'No'], ['Tells us when it takes money back', i.capabilities.reports_reversals ? 'Yes' : 'No']]} />}
                  {i.callback_url && <div className="mt-3"><Facts items={[['Address for messages from the betting site', <span className="flex gap-2 items-center flex-wrap"><code className="break-all">{i.callback_url}</code><Copy text={i.callback_url} /></span>]]} /></div>}
                  {i.callback_url && can('integrations.credentials.rotate') && <Button className="mt-3" small kind="plain" onClick={() => ask({ title: 'New secret for these messages', text: i.has_callback_secret ? 'The old secret stops working at once.' : 'The betting site signs its messages with it.', button: 'Make secret', path: `/integrations/${i.id}/callback-secret`, done: setSecret })}>{i.has_callback_secret ? 'Replace callback secret' : 'Make callback secret'}</Button>}
                </Card>
                {i.results && (
                  <Card title="Result messages" sub="One message for every order: paid, failed, cancelled or time over." actions={can('integrations.logs.view') && <Link href={dev ? `/c/${d.slug}/results/${i.id}` : `/integration/results/${i.id}`} className="underline underline-offset-4">See all messages</Link>}>
                    <Facts items={[['Address on your server', i.results.url ? <code className="break-all">{i.results.url}</code> : i.environment === 'SANDBOX' ? 'None. The built-in test site answers.' : <span className="text-bad">None yet. Without it no payment can start.</span>], ['Waiting for your answer', i.results.trying === 0 ? 'None' : <span className="text-bad font-semibold">{i.results.trying}</span>]]} />
                    <div className="mt-3 flex flex-wrap gap-2">
                      {can('integrations.edit') && <Button small onClick={() => ask({ title: 'Address for result messages', text: 'We send two test messages first. Your server must answer OK to the good one, and refuse the one with a wrong signature. Only then the address is saved.', fields: [{ name: 'url', label: 'Address (https)', value: i.results.url ?? '', required: i.environment !== 'SANDBOX', placeholder: 'https://', help: i.environment === 'SANDBOX' ? 'Empty: the built-in test site answers.' : undefined }], button: 'Test and save', path: `/integrations/${i.id}/result-address`, done: 'Saved. Your server answered both test messages correctly.' })}>{i.results.url ? 'Change address' : 'Set address'}</Button>}
                      {can('integrations.credentials.rotate') && <Button small kind="plain" onClick={() => ask({ title: 'New secret for result messages', text: 'For 24 hours we sign every message with both, the old and the new secret, so nothing is lost while you change it.', button: 'Make secret', path: `/integrations/${i.id}/result-secret`, done: setSecret })}>New secret</Button>}
                    </div>
                  </Card>
                )}
                <Card title="Keys" sub="The betting site signs every request with a key." flush actions={can('integrations.credentials.rotate') && <Button small onClick={() => ask({ title: live ? 'Replace the key' : 'Make a key', text: live ? 'The old key works for 15 more minutes. Put the new one on your server in this time.' : undefined, body: () => ({ replaces: live?.id ?? null }), button: live ? 'Replace' : 'Make key', path: `/integrations/${i.id}/keys`, done: setSecret })}>{live ? 'Replace key' : 'Make a key'}</Button>}>
                  <Table rows={i.keys as Json[]} id={(k) => k.id} empty="No key yet." cols={[{ head: 'Key number', cell: (k) => <code className="break-all">{k.key_id}</code> }, { head: 'Status', cell: (k) => <Badge kind={k.status === 'ACTIVE' ? 'good' : k.status === 'ENDING' ? 'warn' : 'plain'}>{({ ACTIVE: 'Active', ENDING: 'Ends soon', REPLACED: 'Replaced', REVOKED: 'Stopped' } as Json)[k.status] ?? k.status}</Badge> }, { head: 'Made', cell: (k) => <Time at={k.created_at} /> }, { head: 'Works until', cell: (k) => <Time at={k.revoked_at ?? k.works_until} /> }, { head: '', cell: (k) => ['ACTIVE', 'ENDING'].includes(k.status) && can('integrations.credentials.revoke') && <Button small kind="quiet" onClick={() => ask({ title: 'Stop this key now?', warn: 'Requests with this key are refused at once. Do this when somebody else may know the secret.', repeat: 'STOP', danger: true, button: 'Stop key', path: `/keys/${k.id}/revoke`, done: 'The key is stopped.' })}>Stop</Button> }]} />
                </Card>
                <Card title="Webhooks" sub="We tell the betting site when something changes." flush actions={can('integrations.webhooks.edit') && <Button small onClick={() => ask({ title: 'Add an address', fields: [{ name: 'url', label: 'Address (https)', required: true, placeholder: 'https://' }], body: (v) => ({ ...v, event_types: [] }), button: 'Add', path: `/integrations/${i.id}/webhooks`, done: setSecret })}>Add address</Button>}>
                  <Table rows={i.webhooks as Json[]} id={(w) => w.id} empty="No address yet." cols={[{ head: 'Address', cell: (w) => <code className="break-all">{w.url}</code> }, { head: 'Tells about', cell: (w) => (w.event_types.length === 0 ? 'Everything' : w.event_types.join(', ')) }, { head: 'Status', cell: (w) => <><Badge kind={w.active ? 'good' : 'bad'}>{w.active ? 'On' : 'Off'}</Badge>{w.failures > 0 && <span className="block text-sm text-soft">{w.failures} failed in a row</span>}{w.disabled_reason && <span className="block text-sm text-soft">Switched off after too many errors</span>}</> }, { head: '', cell: (w) => can('integrations.webhooks.edit') && <div className="flex gap-2 flex-wrap"><Button small kind="quiet" onClick={() => ask({ title: w.active ? 'Switch off' : 'Switch on', body: () => ({ on: !w.active }), button: w.active ? 'Switch off' : 'Switch on', path: `/webhooks/${w.id}/status` })}>{w.active ? 'Switch off' : 'Switch on'}</Button><Button small kind="quiet" onClick={() => ask({ title: 'New secret', text: 'The old secret stops working at once.', button: 'Make secret', path: `/webhooks/${w.id}/secret`, done: setSecret })}>New secret</Button></div> }]} />
                </Card>
              </div>
            );
          })}
        </>
      )}</Show>
      {secret && <Secret v={secret} close={() => setSecret(null)} />}
    </Page>
  );
}
const Json_ = ({ v }: { v: any }) => <pre className="bg-raise rounded-lg p-3 text-sm overflow-x-auto max-h-80">{JSON.stringify(v, null, 2)}</pre>;
const backTo = (dev?: boolean) => !dev && <Link href="/integration" className="text-soft hover:underline">‹ Betting site connection</Link>;

/** What the betting site was told about each order, and what it answered. */
export function Results({ id, dev }: { id: string; dev?: boolean }) {
  const [v, set, s] = useFilters(['q', 'state']);
  const q = useList<Json>(`/integrations/${id}/results` + (s ? '?' + s : ''), { every: 10_000 });
  const [one, setOne] = useState<Json | null>(null);
  const act = useAction();
  const can = useCan();
  const state = (r: Json) => <Badge kind={r.delivery.state === 'ACCEPTED' ? 'good' : r.delivery.state === 'REFUSED' ? 'bad' : 'warn'}>{({ ACCEPTED: 'Answered OK', REFUSED: 'Refused', TRYING: 'Trying again' } as Json)[r.delivery.state]}</Badge>;
  return (
    <Page title="Result messages" back={dev ? undefined : backTo()} sub="We repeat a message until the betting site answers OK or refuses it.">
      <Filters v={v} set={set} text={[['q', 'Number (DP, WD, MD, CS, PS)']]} extra={<Select aria-label="Answer" options={[['', 'Every answer'], ['TRYING', 'No answer yet'], ['REFUSED', 'Refused'], ['ACCEPTED', 'Answered OK']]} value={v.state} onChange={(e) => set('state', e.target.value)} />} />
      <ListCard q={q} id={(r) => r.id} open={setOne} empty="No result messages yet." cols={[{ head: 'Order number', cell: (r) => <span className="any">{r.message.provider_intent_reference ?? r.reference}</span> }, { head: 'Kind', cell: (r) => word(r.message.type.replace('.', '_').toUpperCase()) }, { head: 'Result', cell: (r) => <>{word('RESULT_' + r.message.result)}{r.message.reason && <span className="block text-sm text-soft">{word('WHY_' + r.message.reason)}</span>}</> }, { head: 'Answer', cell: state }, { head: 'Tries', r: true, cell: (r) => r.delivery.attempts }, { head: 'When', cell: (r) => <Time at={r.at} style="full" /> }]} />
      {one && <Dialog open wide onClose={() => { act.clear(); setOne(null); }} title={one.reference}><div className="space-y-4"><Facts items={[['Answer', state(one)], ['Tries', one.delivery.attempts], ['Last try', <Time at={one.delivery.last_attempt_at} style="full" />], one.delivery.state === 'TRYING' && ['Next try', <Time at={one.next_try_at} style="full" />], one.delivery.answer && ['What came back', one.delivery.answer]]} /><Json_ v={one.message} /><ErrorNote error={act.error} />{one.can_send_again && can('integrations.webhooks.edit') && <Button busy={act.busy} onClick={async () => { if (await act.run('POST', `/integrations/${id}/results/${one.id}/again`)) setOne(null); }}>Send again now</Button>}</div></Dialog>}
    </Page>
  );
}

export function WebhookLog({ dev }: { dev?: boolean }) {
  const [v, set, s] = useFilters(['q', 'result']);
  const q = useList<Json>('/webhook-log' + (s ? '?' + s : ''), { every: 10_000 });
  const [one, setOne] = useState<Json | null>(null);
  const act = useAction();
  const can = useCan();
  return (
    <Page title="Webhook log" back={backTo(dev)} sub="Every message we sent, with the answer.">
      <Filters v={v} set={set} text={[['q', 'DP or WD number, or event']]} tabs={undefined} extra={<Select aria-label="Result" options={[['', 'Every result'], ['PENDING', 'Waiting'], ['DELIVERED', 'Delivered'], ['EXHAUSTED', 'Failed']]} value={v.result} onChange={(e) => set('result', e.target.value)} />} /><ErrorNote error={act.error} />
      <ListCard q={q} id={(r) => r.id} open={setOne} empty="Nothing sent yet." cols={[{ head: 'Event', cell: (r) => r.event_type }, { head: 'For', cell: (r) => r.resource_ref }, { head: 'Result', cell: (r) => <><Badge kind={r.result === 'DELIVERED' ? 'good' : r.result === 'FAILED' ? 'bad' : 'warn'}>{({ DELIVERED: 'Delivered', FAILED: 'Failed', PENDING: 'Waiting' } as Json)[r.result] ?? r.result}</Badge> {r.http_status && <span className="text-soft">HTTP {r.http_status}</span>}</> }, { head: 'Try', r: true, cell: (r) => r.attempt }, { head: 'Took', r: true, cell: (r) => (r.took_ms === null ? '–' : `${r.took_ms} ms`) }, { head: 'When', cell: (r) => <Time at={r.at} style="full" /> }]} />
      {one && <Dialog open wide onClose={() => setOne(null)} title={one.event_type}><div className="space-y-4"><Facts items={[['Address', <code className="break-all">{one.url}</code>], ['Event number', <code className="break-all">{one.event_id}</code>], ['Answer', one.http_status ? `HTTP ${one.http_status}` : one.error ?? '–'], one.next_try_at && ['Next try', <Time at={one.next_try_at} style="full" />]]} /><Json_ v={one.body} />{can('integrations.webhooks.edit') && <Button busy={act.busy} onClick={async () => { if (await act.run('POST', '/webhook-log/redeliver', { event_id: one.event_id })) setOne(null); }}>Send again</Button>}</div></Dialog>}
    </Page>
  );
}
export function ApiLog({ dev }: { dev?: boolean }) {
  const [v, set, s] = useFilters(['q', 'direction', 'only_errors']);
  const q = useList<Json>('/api-log' + (s ? '?' + s : ''), { every: 10_000 });
  const [one, setOne] = useState<Json | null>(null);
  return (
    <Page title="API log" back={backTo(dev)} sub="Requests from the betting site to us, and from us to the betting site. Secrets are removed.">
      <Tabs items={[['', 'All'], ['INBOUND', 'To Lala Pay'], ['OUTBOUND', 'To the betting site']]} value={v.direction} onChange={(x) => set('direction', x)} />
      <Filters v={v} set={set} text={[['q', 'Address or request number']]} extra={<Select aria-label="Errors" options={[['', 'All answers'], ['1', 'Only errors']]} value={v.only_errors} onChange={(e) => set('only_errors', e.target.value)} />} />
      <ListCard q={q} id={(r) => r.id} open={setOne} empty="No requests yet." cols={[{ head: 'Request', cell: (r) => r.call }, { head: 'Answer', cell: (r) => <Badge kind={!r.http_status ? 'warn' : r.http_status >= 400 ? 'bad' : 'good'}>{r.http_status ?? 'No answer'}</Badge> }, { head: 'Took', r: true, cell: (r) => (r.took_ms === null ? '–' : `${r.took_ms} ms`) }, { head: 'When', cell: (r) => <Time at={r.at} style="full" /> }]} />
      {one && <Dialog open wide onClose={() => setOne(null)} title={one.call}><div className="space-y-3"><Facts items={[['Request number', <code className="break-all">{one.correlation_id}</code>], ['When', <Time at={one.at} style="full" />]]} /><p className="font-medium">Sent</p><Json_ v={one.request} /><p className="font-medium">Answer</p><Json_ v={one.response} /></div></Dialog>}
    </Page>
  );
}
