import { useState } from 'react';
import type { Json } from './api';
import { useAsk } from './ask';
import { Show, useAction, useGet } from './query';
import { Badge, Button, Card, Check, Dialog, ErrorNote, Field, Note, Page, Table, Tabs, Time, fieldError, useToast } from './ui';
import { right, word } from './words';

/** Staff, their roles and their rights. Used by companies and by Lala Pay itself. */
export function PeopleRoles({ fixedRoles }: { fixedRoles?: boolean }) {
  const q = useGet<Json>('/people');
  const ask = useAsk();
  const [tab, setTab] = useState('people');
  const [roles, setRoles] = useState<Json | null>(null);
  const [role, setRole] = useState<Json | null>(null);
  return (
    <Page title="Staff and rights" sub="Everyone signs in with a password and a code from an app." actions={<Button onClick={() => (tab === 'people' ? setRoles({ id: 0, roles: [] }) : setRole({ id: 0, name: '', permissions: [], active: true }))} className={tab === 'roles' && fixedRoles ? 'hidden' : ''}>{tab === 'people' ? 'Invite somebody' : 'New role'}</Button>}>
      <Tabs items={[['people', 'Staff'], ['roles', 'Roles']]} value={tab} onChange={setTab} />
      <Show q={q}>{(d) => (
        <>
          {tab === 'people' && <Card flush><Table rows={d.people as Json[]} id={(p) => p.id} empty="Nobody yet." cols={[
            { head: 'Name', cell: (p) => <>{p.name}<span className="block text-sm text-soft">{p.email}</span></> }, { head: 'Status', cell: (p) => <><Badge code={p.status} />{p.locked && <> <Badge kind="warn">Locked</Badge></>}</> },
            { head: 'Roles', cell: (p) => <>{p.roles.map((r: Json) => r.name).join(', ') || '–'}{p.exceptions.map((x: Json) => <span key={x.permission} className="block text-sm text-soft">{x.effect === 'ALLOW' ? 'Also' : 'Not'}: {x.permission}</span>)}</> }, { head: 'Code app', cell: (p) => (p.mfa ? 'On' : <span className="text-soft">Not yet</span>) }, { head: 'Since', cell: (p) => <Time at={p.created_at} style="day" /> },
            { head: '', cell: (p) => <div className="flex flex-wrap gap-2 justify-end"><Button small kind="plain" onClick={() => setRoles(p)}>Roles</Button>
              {!fixedRoles && <Button small kind="quiet" onClick={() => ask({ title: `One right more or less for ${p.name}`, text: 'This counts more than the roles.', fields: [{ name: 'permission', label: 'Right', type: 'select', required: true, options: [['', 'Choose'], ...d.permissions.filter((x: Json) => x.available).map((x: Json) => [x.key, x.key] as [string, string])] }, { name: 'effect', label: 'What?', type: 'select', value: 'ALLOW', options: [['ALLOW', 'Give it'], ['DENY', 'Take it away'], ['', 'Back to what the roles say']] }], reason: true, button: 'Save', path: `/people/${p.id}/exceptions` })}>Single right</Button>}
              {p.mfa && <Button small kind="quiet" onClick={() => ask({ title: 'Remove the code app', text: `Do this when ${p.name} lost the phone. Be sure who is asking.`, reason: true, danger: true, button: 'Remove', path: `/people/${p.id}/reset-mfa` })}>Lost phone</Button>}
              <Button small kind="quiet" onClick={() => { const off = p.status !== 'DISABLED'; ask({ title: off ? `Switch off ${p.name}` : `Switch on ${p.name}`, text: off ? 'This person is signed out at once.' : undefined, body: () => ({ active: !off }), reason: true, danger: off, button: off ? 'Switch off' : 'Switch on', path: `/people/${p.id}/status` }); }}>{p.status === 'DISABLED' ? 'Switch on' : 'Switch off'}</Button></div> }]} /></Card>}
          {tab === 'roles' && <Card flush><Table rows={d.roles as Json[]} id={(r) => r.id} empty="No roles." cols={[{ head: 'Role', cell: (r) => r.name }, { head: 'Kind', cell: (r) => (r.ready_made ? 'Ready-made' : 'Own') }, { head: 'Rights', r: true, cell: (r) => r.permissions.length }, { head: 'Staff', r: true, cell: (r) => d.people.filter((p: Json) => p.roles.some((x: Json) => x.id === r.id)).length }, { head: 'Status', cell: (r) => <Badge kind={r.active ? 'good' : 'plain'}>{r.active ? 'Active' : 'Off'}</Badge> }, { head: '', cell: (r) => <Button small kind="plain" onClick={() => setRole(r)}>{r.ready_made ? 'Look' : 'Change'}</Button> }]} /></Card>}
          {roles && <Roles person={roles} all={d.roles.filter((r: Json) => r.active)} close={() => setRoles(null)} />}
          {role && <Role role={role} rights={d.permissions} close={() => setRole(null)} />}
        </>
      )}</Show>
    </Page>
  );
}

function Roles({ person, all, close }: { person: Json; all: Json[]; close: () => void }) {
  const act = useAction();
  const toast = useToast();
  const [f, setF] = useState({ name: '', email: '' });
  const [on, setOn] = useState<number[]>(person.roles.map((r: Json) => r.id));
  return (
    <Dialog open onClose={close} title={person.id ? `Roles of ${person.name}` : 'Invite somebody'}>
      <form className="space-y-4" onSubmit={async (e) => { e.preventDefault(); if (await act.run('POST', person.id ? `/people/${person.id}/roles` : '/people', person.id ? { roles: on } : { ...f, roles: on })) { toast(person.id ? 'Saved.' : 'An email with a link was sent.'); close(); } }}>
        {!person.id && <><Field label="Name" error={fieldError(act.error, 'name')}><input className="field" value={f.name} onChange={(e) => setF({ ...f, name: e.target.value })} required /></Field><Field label="Email" error={fieldError(act.error, 'email')}><input className="field" type="email" value={f.email} onChange={(e) => setF({ ...f, email: e.target.value })} required /></Field></>}
        <fieldset><legend className="text-sm font-medium mb-1">Roles</legend>{all.map((r) => <Check key={r.id} label={r.name} checked={on.includes(r.id)} onChange={(x) => setOn(x ? [...on, r.id] : on.filter((i) => i !== r.id))} />)}</fieldset>
        <ErrorNote error={act.error} /><Button type="submit" wide busy={act.busy} disabled={on.length === 0}>{person.id ? 'Save' : 'Send invitation'}</Button>
      </form>
    </Dialog>
  );
}

function Role({ role, rights, close }: { role: Json; rights: Json[]; close: () => void }) {
  const act = useAction();
  const toast = useToast();
  const look = role.ready_made;
  const [name, setName] = useState(role.name);
  const [on, setOn] = useState<Set<string>>(new Set(role.permissions));
  const [active, setActive] = useState(role.active);
  const groups = [...new Set(rights.map((r) => r.group))];
  return (
    <Dialog open onClose={close} title={role.id ? role.name : 'New role'} wide>
      <form className="space-y-5" onSubmit={async (e) => { e.preventDefault(); if (await act.run('POST', '/roles' + (role.id ? '/' + role.id : ''), { name, permissions: [...on], active })) { toast('Saved.'); close(); } }}>
        {look ? <Note>A ready-made role cannot be changed. Make your own role if you need other rights.</Note> : <Field label="Name" error={fieldError(act.error, 'name')}><input className="field" value={name} onChange={(e) => setName(e.target.value)} required /></Field>}
        {groups.map((g) => { const list = rights.filter((r) => r.group === g && (!look || on.has(r.key))); return list.length > 0 && <fieldset key={g}><legend className="font-semibold">{word(g.toUpperCase())}</legend><div className="sm:grid grid-cols-2 gap-x-6">{list.map((r) => <Check key={r.key} checked={on.has(r.key)} disabled={look || !r.available} onChange={(x) => { const n = new Set(on); x ? n.add(r.key) : n.delete(r.key); setOn(n); }} label={<span className="text-sm">{right(r.key)}{r.dangerous && <span className="text-warn"> (asks for code)</span>}</span>} help={r.available ? undefined : 'Lala Pay has not opened this right'} />)}</div></fieldset>; })}
        {!look && role.id > 0 && <Check label="Role is active" checked={active} onChange={setActive} />}
        <ErrorNote error={act.error} />{!look && <Button type="submit" wide busy={act.busy}>Save role</Button>}
      </form>
    </Dialog>
  );
}
