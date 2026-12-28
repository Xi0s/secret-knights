import { useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import type { GameState, Player, Role, Send, Signal } from './types';
import { useVoice } from './useVoice';
import { appPath } from './paths';
import { polling } from './transport';
import './style.css';

async function post(url: string, data: object): Promise<{ room: string }> {
  const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) });
  const body = await response.json();
  if (!response.ok) throw new Error(body.error || 'The request failed.');
  return body;
}

function nameOf(state: GameState, id?: string | null): string {
  return state.players.find(player => player.id === id)?.name ?? 'Unknown';
}

function Audio({ stream }: { stream: MediaStream }) {
  const ref = useRef<HTMLAudioElement>(null);
  useEffect(() => { if (ref.current) ref.current.srcObject = stream; }, [stream]);
  return <audio ref={ref} autoPlay />;
}

function CursorLight() {
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const light = ref.current;
    if (!light) return;
    const preference = window.matchMedia('(hover: hover) and (pointer: fine) and (prefers-reduced-motion: no-preference)');
    let frame = 0;
    let x = 0;
    let y = 0;
    const hide = () => { light.classList.remove('visible'); };
    const move = (event: PointerEvent) => {
      if (!preference.matches || event.pointerType !== 'mouse') return;
      x = event.clientX;
      y = event.clientY;
      if (!frame) frame = requestAnimationFrame(() => {
        light.style.transform = `translate3d(${x}px, ${y}px, 0)`;
        light.classList.add('visible');
        frame = 0;
      });
    };
    const disable = () => {
      if (frame) cancelAnimationFrame(frame);
      frame = 0;
      hide();
    };
    window.addEventListener('pointermove', move, { passive: true });
    document.addEventListener('pointerleave', disable);
    window.addEventListener('blur', disable);
    preference.addEventListener('change', disable);
    return () => {
      disable();
      window.removeEventListener('pointermove', move);
      document.removeEventListener('pointerleave', disable);
      window.removeEventListener('blur', disable);
      preference.removeEventListener('change', disable);
    };
  }, []);
  return <div ref={ref} className="cursor-light" aria-hidden="true"><div /></div>;
}

function Crest({ role }: { role: Role | null }) {
  return <span className={`crest ${role ?? ''}`} aria-hidden="true">{role === 'peasant' ? '✦' : role === 'knight' ? '⚔' : role === 'king' ? '♛' : '♜'}</span>;
}

function Heraldry({ design }: { design: number }) {
  const symbols = [
    <path d="M25 14l4 9 10 1-7 6 2 10-9-5-9 5 2-10-7-6 10-1z" />,
    <path d="M22 13h6v10h10v6H28v11h-6V29H12v-6h10z" />,
    <path d="M12 14h6l20 24h-6zM32 14h6L18 38h-6z" />,
    <path d="M25 12l12 13-12 15-12-15z M25 19l-5 6 5 7 5-7z" fillRule="evenodd" />,
    <path d="M14 15h22v5H14zm0 9h22v5H14zm0 9h22v5H14z" />,
    <path d="M13 14h7v7h-7zm10 0h7v7h-7zm10 0h5v7h-5zM18 22h7v7h-7zm10 0h7v7h-7zM13 30h7v7h-7zm10 0h7v7h-7zm10 0h5v7h-5z" />,
    <path d="M25 12c-7 8-11 13-11 18a11 11 0 0022 0c0-5-4-10-11-18z M25 20c-4 5-6 8-6 10a6 6 0 0012 0c0-2-2-5-6-10z" fillRule="evenodd" />,
    <path d="M12 15h26v6H12zm4 9h18v6H16zm4 9h10v6H20z" />,
    <path d="M25 12l4 8 9-4-4 9 5 8-10-1-4 9-4-9-10 1 5-8-4-9 9 4z" />,
    <path d="M14 13h6v22h-6zm9 7h6v19h-6zm9-7h6v22h-6z" />,
  ];
  return <svg className={`heraldry heraldry-${design}`} viewBox="0 0 50 58" aria-hidden="true">
    <path className="shield-rim" d="M3 3h44v30c0 12-10 18-22 23C13 51 3 45 3 33z" />
    <path className="shield-field" d="M6 6h38v27c0 10-8 15-19 20C14 48 6 43 6 33z" />
    <g className="shield-symbol">{symbols[design % symbols.length] ?? symbols[0]}</g>
  </svg>;
}

function RoleMark({ role }: { role: 'knight' | 'king' }) {
  return <span className={`role-mark ${role}`} role="img" aria-label={role === 'king' ? 'Known King' : 'Known knight'} title={role === 'king' ? 'Known King' : 'Known knight'}>
    {role === 'king' ? <svg viewBox="0 0 32 32" aria-hidden="true"><path d="M3 9l7 5 6-9 6 9 7-5-3 15H6L3 9zm4 18h18" /></svg>
      : <svg viewBox="0 0 32 32" aria-hidden="true"><path d="M7 25V14a9 9 0 0118 0v11l-9 4-9-4zm0-8h18M16 17v10M11 21h2m6 0h2M16 5V2m-5 1h10" /></svg>}
  </span>;
}

function policyName(role: Role) {
  return role === 'peasant' ? 'Parliamentarian' : 'Royalist';
}

function RulesButton({ className }: { className: string }) {
  const dialog = useRef<HTMLDialogElement>(null);
  return <>
    <button type="button" className={className} onClick={() => dialog.current?.showModal()}>Rules</button>
    <dialog ref={dialog} className="rules-dialog" aria-labelledby="rules-title">
      <div className="rules-content">
        <p className="eyebrow">A GAME OF TRUST AND TREACHERY</p>
        <h2 id="rules-title" tabIndex={-1} autoFocus>How to play Secret Knights</h2>
        <h3>Secret allegiances</h3>
        <p>Play with 5–20 players. One player is the King; the other royalists are knights. Everyone else is a Parliamentarian. Roles are dealt randomly and remain secret until the game ends.</p>
        <table>
          <caption>Roles by player count</caption>
          <thead><tr><th scope="col">Players</th><th scope="col">King</th><th scope="col">Knights</th><th scope="col">Parliamentarians</th></tr></thead>
          <tbody>{Array.from({ length: 16 }, (_, i) => i + 5).map(players => {
            const knights = Math.floor((players - 3) / 2);
            return <tr key={players}><th scope="row">{players}</th><td>1</td><td>{knights}</td><td>{players - knights - 1}</td></tr>;
          })}</tbody>
        </table>
        <p>Knights know each other and the King. The King does not know the knights, even with 5 or 6 players. Parliamentarians know no other roles. Shields are unrelated to allegiance.</p>
        <h3>Winning</h3>
        <p>Parliamentarians win by enacting five Parliamentarian policies or executing the King. With 5–10 players, Royalists win by enacting six Royalist policies or electing the King as Minister after three Royalist policies. With 11–20 players, those thresholds are seven and four respectively.</p>
        <h3>Elections</h3>
        <p>A randomly chosen player starts as Lord. The Lord nominates another living player as Minister; all living players vote. A majority of living players must vote Aye, so a tie fails. Votes are revealed together. Lordship normally passes to the next living player after each round.</p>
        <p>The last elected Minister cannot be nominated. The last elected Lord is also ineligible unless five or fewer players remain. After three failed elections, the top policy is enacted automatically, term limits are cleared, and no executive power or King's beheading is granted.</p>
        <h3>Legislation and veto</h3>
        <p>For 5–10 players, the deck starts with six Parliamentarian and eleven Royalist policies. For 11–20 players, each count is multiplied by the number of players divided by ten and rounded to the nearest whole card. The elected Lord privately discards one of three drawn policies; the Minister privately enacts one of the remaining two. Chat and voice are unavailable during legislation.</p>
        <p>After five Royalist policies (six with 11–20 players), the Minister may request a veto. If the Lord agrees, both policies are discarded and the failed-election tracker advances. If the Lord refuses, the Minister must enact a policy.</p>
        <h3>Royalist executive powers</h3>
        <p>When a Royalist policy is enacted by a government, its position on the Royalist track may grant the Lord a power. A power must be used before play continues.</p>
        <ul>
          <li><strong>5–6 players:</strong> inspect the next three policies after the third Royalist policy; execute a player after the fourth and fifth.</li>
          <li><strong>7–8 players:</strong> investigate loyalty after the second; call a special election after the third; execute after the fourth and fifth.</li>
          <li><strong>9–10 players:</strong> investigate loyalty after the first and second; call a special election after the third; execute after the fourth and fifth.</li>
          <li><strong>11–20 players:</strong> investigate loyalty after the first three; call a special election after the fourth; execute after the fifth and sixth.</li>
        </ul>
        <p>Investigations reveal only Royalist or Parliamentarian loyalty, not a role, and a player cannot be investigated twice. A special election chooses the next Lord for one round, then the ordinary order resumes. Executed players cannot vote or act; only the King’s execution reveals a role immediately and ends the game.</p>
        <h3>The King's secret beheading</h3>
        <p>With 9–14 players, after the third Parliamentarian policy, the King secretly chooses another living player to behead. With 15–20 players, this also happens after the fourth Parliamentarian policy. Policies enacted after failed elections count on the track but do not trigger beheadings. The victim is announced, but the King's identity remains secret. Beheaded players are eliminated without revealing their role.</p>
        <p>Based on <a href="https://www.secrethitler.com/" target="_blank" rel="noreferrer">Secret Hitler</a> by Mike Boxleiter, Tommy Maranges, and Mac Schubert, adapted under <a href="https://creativecommons.org/licenses/by-nc-sa/4.0/" target="_blank" rel="noreferrer">CC BY-NC-SA 4.0</a>.</p>
      </div>
      <div className="rules-footer"><button type="button" className="primary" onClick={() => dialog.current?.close()}>Close rules</button></div>
    </dialog>
  </>;
}

function Setup({ room, onReady }: { room: string | null; onReady: (room: string) => void }) {
  const [name, setName] = useState('');
  const [roomCode, setRoomCode] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    setBusy(true);
    setError('');
    try {
      const code = room ?? roomCode.trim().toLowerCase();
      const result = await post(appPath(code ? `api/rooms/${encodeURIComponent(code)}/join` : 'api/rooms'), { name });
      onReady(result.room);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Something went wrong.');
    } finally {
      setBusy(false);
    }
  }

  return <main className="welcome">
    <div className="welcome-inner">
      <div className="wordmark"><span>♜</span> THE KINGDOM AWAITS</div>
      <div className="hero-crest"><Crest role="king" /></div>
      <p className="eyebrow">A game of trust and treachery</p>
      <h1>Secret <em>Knights</em></h1>
      <p className="intro">A hidden King. Secret knights. Parliament must decide whom to trust.</p>
      <div className="divider"><span>✦</span></div>
      <section className="setup-card">
        <p className="eyebrow">{room ? 'YOU HAVE BEEN SUMMONED' : 'GATHER YOUR COURT'}</p>
        <h2>{room ? 'Join the room' : 'Create a room'}</h2>
        <p>For 5–20 players. Share the invitation with your fellow players.</p>
        <form onSubmit={submit}>
          <label htmlFor="name">Your name</label>
          <input id="name" autoComplete="nickname" maxLength={24} value={name} onChange={event => setName(event.target.value)} placeholder="Enter your name" required />
          {!room && <>
            <label htmlFor="room-code">Room code (leave blank to create a room)</label>
            <input id="room-code" autoCapitalize="none" autoComplete="off" maxLength={25} value={roomCode} onChange={event => setRoomCode(event.target.value)} placeholder="e.g. silver-knight" pattern="(?:[a-fA-F0-9]{32}|[a-zA-Z]{3,12}-[a-zA-Z]{3,12})" title="Enter the two-word room code." />
          </>}
          {error && <p className="error" role="alert">{error}</p>}
          <button className="primary full" disabled={busy}>{busy ? 'Please wait…' : room ? 'Enter the court →' : roomCode.trim() ? 'Join the court →' : 'Create the court →'}</button>
        </form>
      </section>
      <RulesButton className="secondary" />
      <p className="footnote">Based on Secret Hitler · A noncommercial fan adaptation</p>
    </div>
  </main>;
}

function Track({ title, count, max, kind, players }: { title: string; count: number; max: number; kind: 'peasant' | 'knight'; players?: number }) {
  const royalistEffects = players !== undefined && players >= 5
    ? [
      players >= 9 ? 'Investigate' : 'No power',
      players >= 7 ? 'Investigate' : 'No power',
      players <= 6 ? 'Inspect policies' : 'Special election',
      'Execute',
      'Execute + veto',
      'Royalists win',
    ]
    : ['Depends on players', 'Depends on players', 'Depends on players', 'Execute', 'Execute + veto', 'Royalists win'];
  return <div className={`track ${kind}`}>
    <div className="track-heading"><span>{title}</span><strong>{count} <small>/ {max}</small></strong></div>
    <div className="track-slots" role={kind === 'knight' ? 'list' : undefined} aria-label={`${count} of ${max} ${title} policies enacted`}>{Array.from({ length: max }, (_, i) => kind === 'knight'
      ? <div key={i} role="listitem" className={`slot royalist-slot ${i >= 2 ? 'danger' : ''} ${i < count ? 'filled' : ''}`} aria-label={`Policy ${i + 1}: ${royalistEffects[i]}${i < count ? ', enacted' : ''}`}>
        <span className="slot-number" aria-hidden="true">{i < count ? '♛' : i + 1}</span><span>{royalistEffects[i]}</span>
      </div>
      : <div key={i} className={`slot ${i < count ? 'filled' : ''}`} aria-hidden="true"><span>{i < count ? '⚖' : i + 1}</span></div>)}</div>
    {kind === 'knight' && <p className="track-note">From 3 policies, electing the King as Minister wins for royalists. Chaos grants no executive power.</p>}
  </div>;
}

function ActionPanel({ state, send }: { state: GameState; send: Send }) {
  const me = state.players.find(p => p.id === state.me)!;
  const isLord = state.me === state.lord;
  const isMinister = state.me === state.minister;
  const alive = state.players.filter(player => player.alive);
  const selectable = alive.filter(player => player.id !== state.me);
  const [target, setTarget] = useState('');
  useEffect(() => setTarget(''), [state.phase, state.lord, state.power]);
  const choice = (players: Player[], action: string, label: string) => <div className="action-choice">
    <label htmlFor="target">{label}</label>
    <select id="target" value={target} onChange={event => setTarget(event.target.value)}>
      <option value="">Select a player</option>
      {players.map(player => <option key={player.id} value={player.id}>{player.name}</option>)}
    </select>
    <button className="primary" disabled={!target} onClick={() => send(action, { target })}>Confirm selection</button>
  </div>;
  if (state.phase === 'lobby') return <div><h3>The court is gathering</h3><p>Invite at least five players. The host can begin when everyone is ready.</p>{state.me === state.host && <button className="primary" disabled={state.players.length < 5} onClick={() => send('start')}>Begin the game</button>}</div>;
  if (state.phase === 'game_over') return <div><p className="eyebrow">THE VERDICT</p><h3>{state.winner === 'peasant' ? 'Parliament prevails' : 'The royalists prevail'}</h3><p>The game is over. All secret roles are now revealed.</p>{state.me === state.host && <button className="primary" onClick={() => send('rematch')}>Return to lobby</button>}</div>;
  if (!me.alive) return <div><h3>You have been eliminated</h3><p>You may follow the game and listen to voice, but cannot vote or speak.</p></div>;
  if (state.phase === 'nominate') {
    const eligible = selectable.filter(p => p.id !== state.lastMinister && (alive.length <= 5 || p.id !== state.lastLord));
    return <div><p className="eyebrow">ELECTION</p><h3>{isLord ? 'Choose your Minister' : `${nameOf(state, state.lord)} is choosing a Minister`}</h3><p>The proposed government must win a majority of living players.</p>{isLord && choice(eligible, 'nominate', 'Eligible player')}</div>;
  }
  if (state.phase === 'vote') return <div><p className="eyebrow">THE BALLOT</p><h3>Cast your vote</h3><p><strong>{nameOf(state, state.lord)}</strong> for Lord and <strong>{nameOf(state, state.minister)}</strong> for Minister.</p>
    {state.voted?.includes(state.me) ? <p className="status">Your vote is sealed. Waiting for the court.</p> : <div className="button-row"><button className="primary" onClick={() => send('vote', { yes: true })}>Aye</button><button className="secondary" onClick={() => send('vote', { yes: false })}>Nay</button></div>}
    <p className="muted">{state.voted?.length ?? 0} / {alive.length} votes cast. Ballots are revealed together.</p></div>;
  if (state.phase === 'lord_discard' || state.phase === 'minister_enact') {
    const canChoose = (state.phase === 'lord_discard' && isLord) || (state.phase === 'minister_enact' && isMinister);
    const title = state.phase === 'lord_discard' ? 'The Lord is reviewing policies' : 'The Minister is enacting a policy';
    return <div><p className="eyebrow">LEGISLATIVE SESSION</p><h3>{canChoose ? (isLord ? 'Discard one policy' : 'Enact one policy') : title}</h3><p>Chat and voice are unavailable until legislation ends.</p>
      {canChoose && <div className="policy-choices">{state.hand?.map((policy, index) => <button key={index} className={`policy ${policy}`} onClick={() => send(isLord ? 'discard' : 'enact', { index })}><span aria-hidden="true">{policy === 'peasant' ? '⚖' : '♛'}</span><strong>{policyName(policy)}</strong><small>{isLord ? 'Discard' : 'Enact'}</small></button>)}</div>}
      {isMinister && state.phase === 'minister_enact' && (state.knight ?? 0) >= (state.players.length > 10 ? 6 : 5) && !state.vetoDenied && <button className="secondary" onClick={() => send('request_veto')}>Request a veto</button>}
    </div>;
  }
  if (state.phase === 'veto') return <div><p className="eyebrow">VETO REQUESTED</p><h3>{isLord ? 'Respond to the veto' : 'The Lord is considering a veto'}</h3>{isLord && <div className="button-row"><button className="primary" onClick={() => send('veto', { yes: true })}>Agree</button><button className="secondary" onClick={() => send('veto', { yes: false })}>Refuse</button></div>}</div>;
  if (state.phase === 'beheading') return <div><p className="eyebrow">SECRET BEHEADING</p><h3>{state.role === 'king' ? 'Choose a player to behead' : 'The King is choosing a player'}</h3>{state.role === 'king' && choice(selectable, 'behead', 'Living player')}</div>;
  if (state.phase === 'executive') {
    const labels = { peek: 'Inspect the next three policies', investigate: 'Investigate loyalty', special: 'Call a special election', execute: 'Execute a player' };
    const power = state.power!;
    const eligible = selectable.filter(p => power !== 'investigate' || !p.investigated);
    return <div><p className="eyebrow">EXECUTIVE POWER</p><h3>{isLord ? labels[power] : `${nameOf(state, state.lord)} must use an executive power`}</h3>{isLord && (power === 'peek' ? <button className="primary" onClick={() => send('power')}>Inspect policies</button> : choice(eligible, 'power', labels[power]))}</div>;
  }
  return null;
}

function App() {
  const [room, setRoom] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [state, setState] = useState<GameState | null>(null);
  const [connection, setConnection] = useState('Connecting');
  const [error, setError] = useState('');
  const [chat, setChat] = useState('');
  const [chatMessages, setChatMessages] = useState<GameState['chat']>([]);
  const [hasOlderChat, setHasOlderChat] = useState(false);
  const loadedOlderChat = useRef(false);
  const [transfer, setTransfer] = useState('');
  const [hostControls, setHostControls] = useState(false);
  const [inviteOpen, setInviteOpen] = useState(false);
  const [copied, setCopied] = useState('');
  const [leaving, setLeaving] = useState(false);
  const socket = useRef<WebSocket | null>(null);
  const pendingAction = useRef<AbortController | null>(null);
  const signalHandler = useRef<(message: { from: string; signal: Signal }) => void>(() => {});
  const stopVoice = useRef<(notify?: boolean) => void>(() => {});
  const acceptState = useCallback((next: GameState) => {
    setState(previous => !previous || previous.me !== next.me || previous.version <= next.version ? next : previous);
  }, []);
  const send: Send = useCallback((action, data = {}) => {
    if (polling) {
      if (pendingAction.current) {
        setError('Please wait for the previous action to finish.');
        return;
      }
      const controller = new AbortController();
      pendingAction.current = controller;
      void (async () => {
        try {
          const response = await fetch(appPath('api/action'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ ...data, action }),
            signal: AbortSignal.any([controller.signal, AbortSignal.timeout(15000)]),
          });
          const message = await response.json();
          if (controller.signal.aborted) return;
          if (!response.ok) throw new Error(message.error || 'The action could not be completed.');
          if (message.type === 'state') {
            acceptState(message.state);
          } else if (message.type === 'transfer') {
            setTransfer(`${location.origin}${appPath(`#claim=${message.claim}`)}`);
          } else throw new Error('An invalid update was received.');
        } catch (reason) {
          if (!controller.signal.aborted) setError(reason instanceof TypeError ? 'Could not confirm the action. Check the updated game before trying again.' : reason instanceof Error ? reason.message : 'The action could not be completed.');
        } finally {
          if (pendingAction.current === controller) pendingAction.current = null;
        }
      })();
      return;
    }
    if (socket.current?.readyState === WebSocket.OPEN) socket.current.send(JSON.stringify({ action, ...data }));
    else setError('Connection lost. Please wait for reconnection.');
  }, [acceptState]);
  const voice = useVoice(state, send);
  signalHandler.current = voice.onSignal;
  stopVoice.current = voice.leave;

  useEffect(() => {
    setChatMessages([]);
    setHasOlderChat(false);
    loadedOlderChat.current = false;
  }, [room]);

  useEffect(() => {
    if (!state) return;
    setChatMessages(previous => {
      const merged = new Map(previous.map(message => [message.id, message]));
      for (const message of state.chat) merged.set(message.id, message);
      return [...merged.values()].sort((a, b) => BigInt(a.id) < BigInt(b.id) ? -1 : BigInt(a.id) > BigInt(b.id) ? 1 : 0);
    });
    if (!loadedOlderChat.current) setHasOlderChat(state.hasOlderChat);
  }, [state]);

  const enter = useCallback((newRoom: string) => {
    history.replaceState(null, '', appPath(`?room=${newRoom}`));
    setRoom(newRoom);
  }, []);

  useEffect(() => {
    let active = true;
    async function init() {
      const params = new URLSearchParams(location.search);
      const invite = params.get('room');
      const claim = new URLSearchParams(location.hash.slice(1)).get('claim');
      if (claim) history.replaceState(null, '', appPath());
      try {
        if (claim) {
          const result = await post(appPath('api/recover'), { claim });
          if (active) enter(result.room);
        } else {
          const response = await fetch(appPath('api/session'));
          const body = await response.json();
          if (active) {
            if (body.room && (!invite || invite === body.room)) enter(body.room);
            else if (invite && /^(?:[a-f0-9]{32}|[a-z]{3,12}-[a-z]{3,12})$/.test(invite)) setRoom(invite);
          }
        }
      } catch (reason) {
        if (active) setError(reason instanceof Error ? reason.message : 'Could not connect to the server.');
      } finally {
        if (active) setLoading(false);
      }
    }
    void init();
    return () => { active = false; };
  }, [enter]);

  const [authenticated, setAuthenticated] = useState(false);
  useEffect(() => {
    if (!room) return;
    let active = true;
    fetch(appPath('api/session')).then(response => response.json()).then(body => {
      if (active) setAuthenticated(body.room === room);
    }).catch(() => { if (active) setError('Could not check your session.'); });
    return () => { active = false; };
  }, [room]);

  useEffect(() => {
    if (!room || !authenticated) return;
    if (polling) {
      let stopped = false;
      let retry: ReturnType<typeof setTimeout>;
      const controller = new AbortController();
      let delay = 2000;
      async function poll() {
        try {
          const response = await fetch(appPath('api/state'), {
            cache: 'no-store',
            signal: AbortSignal.any([controller.signal, AbortSignal.timeout(15000)]),
          });
          const message = await response.json();
          if (stopped) return;
          if (response.status === 401) {
            setAuthenticated(false);
            setState(null);
            setError('Your seat is no longer available. Ask the host for a transfer link.');
            return;
          }
          if (!response.ok) throw new Error(message.error || 'Could not update the court.');
          if (message.type !== 'state') throw new Error('An invalid update was received.');
          acceptState(message.state);
          setConnection('Connected');
          delay = 2000;
        } catch (reason) {
          if (stopped) return;
          setConnection('Reconnecting');
          setError(reason instanceof Error ? reason.message : 'Could not update the court.');
          delay = Math.min(delay * 2, 10000);
        }
        if (!stopped) retry = setTimeout(() => void poll(), delay);
      }
      void poll();
      return () => {
        stopped = true;
        clearTimeout(retry);
        controller.abort();
        pendingAction.current?.abort();
        pendingAction.current = null;
      };
    }
    let stopped = false;
    let retry: ReturnType<typeof setTimeout>;
    let delay = 1000;
    function connect() {
      const protocol = location.protocol === 'https:' ? 'wss:' : 'ws:';
      const ws = new WebSocket(`${protocol}//${location.host}${appPath('socket')}`);
      let replaced = false;
      let revoked = false;
      socket.current = ws;
      ws.onopen = () => { setConnection('Connected'); delay = 1000; };
      ws.onmessage = event => {
        try {
          const message = JSON.parse(event.data);
          if (message.type === 'state') setState(message.state);
          else if (message.type === 'error') setError(message.message);
          else if (message.type === 'transfer') setTransfer(`${location.origin}${appPath(`#claim=${message.claim}`)}`);
          else if (message.type === 'signal') void signalHandler.current(message);
          else if (message.type === 'replaced') replaced = true;
          else if (message.type === 'revoked') revoked = true;
        } catch { setError('An invalid update was received.'); }
      };
      ws.onclose = () => {
        if (socket.current === ws) socket.current = null;
        stopVoice.current(false);
        if (!stopped && revoked) {
          setAuthenticated(false);
          setState(null);
          setError('Your seat is no longer available. Ask the host for a transfer link.');
        } else if (!stopped && replaced) {
          setConnection('Disconnected');
          setError('This seat was opened in another tab. Refresh to reconnect here.');
        } else if (!stopped) {
          setConnection('Reconnecting');
          void fetch(appPath('api/session')).then(response => response.json()).then(body => {
            if (stopped) return;
            if (body.room !== room) {
              setAuthenticated(false);
              setState(null);
              setError('Your seat is no longer available. Ask the host for a transfer link.');
            } else {
              retry = setTimeout(connect, delay);
              delay = Math.min(delay * 2, 10000);
            }
          }).catch(() => {
            if (!stopped) {
              retry = setTimeout(connect, delay);
              delay = Math.min(delay * 2, 10000);
            }
          });
        }
      };
      ws.onerror = () => ws.close();
    }
    connect();
    return () => { stopped = true; clearTimeout(retry); socket.current?.close(); socket.current = null; };
  }, [room, authenticated, acceptState]);

  async function copy(value: string, type: string) {
    try { await navigator.clipboard.writeText(value); setCopied(type); }
    catch { setError('Could not copy. Select it manually.'); }
  }

  async function loadOlderChat() {
    const first = chatMessages[0];
    if (!first) return;
    try {
      const response = await fetch(appPath(`api/chat?before=${encodeURIComponent(first.id)}`));
      const page = await response.json();
      if (!response.ok) throw new Error(page.error || 'Could not load earlier messages.');
      loadedOlderChat.current = true;
      setChatMessages(previous => {
        const merged = new Map([...page.messages, ...previous].map(message => [message.id, message]));
        return [...merged.values()].sort((a, b) => BigInt(a.id) < BigInt(b.id) ? -1 : BigInt(a.id) > BigInt(b.id) ? 1 : 0);
      });
      setHasOlderChat(page.hasMore);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Could not load earlier messages.');
    }
  }

  function ready(newRoom: string) {
    enter(newRoom);
    setAuthenticated(true);
  }

  async function leaveRoom() {
    setLeaving(true);
    setError('');
    try {
      const response = await fetch(appPath('api/leave'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({}),
      });
      const body = await response.json();
      if (!response.ok) throw new Error(body.error || 'Could not leave the room.');
      stopVoice.current(false);
      history.replaceState(null, '', appPath());
      setAuthenticated(false);
      setState(null);
      setRoom(null);
      setChat('');
      setChatMessages([]);
      setHasOlderChat(false);
      setTransfer('');
      setHostControls(false);
      setInviteOpen(false);
      setCopied('');
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : 'Could not leave the room.');
    } finally {
      setLeaving(false);
    }
  }
  if (loading) return <main className="centered">Opening the gates…</main>;
  if (!authenticated || !room) return <><Setup room={room} onReady={ready} />{error && <div className="toast" role="alert">{error}<button onClick={() => setError('')}>×</button></div>}</>;
  if (!state) return <main className="centered">{error || 'Connecting to the court…'}</main>;
  const me = state.players.find(player => player.id === state.me)!;
  const legislative = ['lord_discard', 'minister_enact', 'veto'].includes(state.phase);
  const canChat = !legislative && (me.alive || ['lobby', 'game_over'].includes(state.phase));
  const invite = `${location.origin}${appPath(`?room=${room}`)}`;
  const topCount = Math.ceil(state.players.length / 2);
  const columns: Record<number, number[]> = { 1: [3], 2: [2, 4], 3: [1, 3, 5], 4: [1, 2, 4, 5], 5: [1, 2, 3, 4, 5] };
  return <div className="game-screen">
    <header className="game-header">
      <a className="game-brand" href={appPath()}><span>♜</span><strong>SECRET KNIGHTS</strong><small>THE CROWN &amp; THE COMMONS</small></a>
      <div className="header-center">A GAME OF TRUST <span>✦</span> AND TREACHERY</div>
      <div className="header-actions">
        <span className={`connection ${connection === 'Connected' ? 'online' : ''}`}><i />{connection}</span>
        <RulesButton className="header-button" />
        <button className="header-button" onClick={() => setInviteOpen(true)}>Invite players</button>
        {state.me === state.host && <button className="header-button" onClick={() => setHostControls(true)}>Host controls</button>}
        {state.phase === 'lobby' && <button className="header-button" disabled={leaving} onClick={() => void leaveRoom()}>{leaving ? 'Leaving…' : 'Leave room'}</button>}
      </div>
    </header>
    <main className="game-layout">
      <section className="table-stage" aria-label="Game table">
        <div className="candle candle-left" aria-hidden="true"><i /><b /></div><div className="candle candle-right" aria-hidden="true"><i /><b /></div>
        <div className={`seats seats-top ${state.players.length > 10 ? 'seats-large' : ''}`} aria-label="Players around the table">
          {state.players.slice(0, topCount).map((player, index) => {
            const role = player.role ?? player.knownRole ?? (player.id === state.me ? state.role : null);
            return <div className={`seat ${topCount <= 5 ? `seat-col-${columns[topCount][index]}` : ''} ${player.alive ? '' : 'eliminated'} ${player.id === state.me ? 'own-seat' : ''}`} key={player.id}>
              <div className="seat-emblem"><Heraldry design={player.heraldry} />{(role === 'knight' || role === 'king') && <RoleMark role={role} />}</div>
              <div className="seat-name" title={player.name}>{player.name}{player.id === state.me && ' (you)'}</div>
              <div className="seat-status">{!player.alive ? 'Eliminated' : player.id === state.lord && state.phase !== 'lobby' ? 'Lord' : player.id === state.minister ? 'Minister' : player.id === state.host ? 'Host' : 'At the table'}</div>
              {state.lastVotes && player.id in state.lastVotes && <span className={`vote-token ${state.lastVotes[player.id] ? 'aye' : 'nay'}`}>{state.lastVotes[player.id] ? 'Aye' : 'Nay'}</span>}
            </div>;
          })}
        </div>
        <div className="table-surface">
          <div className="table-inlay">
            <div className="board-heading"><span>✦</span><div><h1>The council table</h1><p>THE FATE OF THE REALM IS IN YOUR HANDS</p></div><span>✦</span></div>
            <div className="tracks">
              <Track title="PARLIAMENTARIAN" count={state.peasant ?? 0} max={5} kind="peasant" />
              <Track title="ROYALIST" count={state.knight ?? 0} max={state.players.length > 10 ? 7 : 6} kind="knight" players={state.players.length} />
            </div>
            {state.phase !== 'lobby' && <div className="policy-counts" aria-label="Policy deck">
              <span><strong>{state.deckRemaining}</strong> remaining in deck</span>
              <span><strong>{state.burntCount}</strong> burnt</span>
            </div>}
            <div className="tracker"><span>FAILED ELECTIONS</span><div>{[1, 2, 3].map(n => <i key={n} className={n <= (state.tracker ?? 0) ? 'active' : ''} />)}</div><small>Three bring chaos</small></div>
            <section className="action-panel" aria-live="polite"><ActionPanel state={state} send={send} /></section>
          </div>
        </div>
        <div className={`seats seats-bottom ${state.players.length > 10 ? 'seats-large' : ''}`}>
          {state.players.slice(topCount).map((player, index) => {
            const bottomCount = state.players.length - topCount;
            const role = player.role ?? player.knownRole ?? (player.id === state.me ? state.role : null);
            return <div className={`seat ${bottomCount <= 5 ? `seat-col-${columns[bottomCount][bottomCount - index - 1]}` : ''} ${player.alive ? '' : 'eliminated'} ${player.id === state.me ? 'own-seat' : ''}`} key={player.id}>
              <div className="seat-emblem"><Heraldry design={player.heraldry} />{(role === 'knight' || role === 'king') && <RoleMark role={role} />}</div>
              <div className="seat-name" title={player.name}>{player.name}{player.id === state.me && ' (you)'}</div>
              <div className="seat-status">{!player.alive ? 'Eliminated' : player.id === state.lord && state.phase !== 'lobby' ? 'Lord' : player.id === state.minister ? 'Minister' : player.id === state.host ? 'Host' : 'At the table'}</div>
              {state.lastVotes && player.id in state.lastVotes && <span className={`vote-token ${state.lastVotes[player.id] ? 'aye' : 'nay'}`}>{state.lastVotes[player.id] ? 'Aye' : 'Nay'}</span>}
            </div>;
          })}
        </div>
      </section>
      <aside className="game-sidebar">
        <section className="identity-card"><span className="identity-icon" aria-hidden="true">{state.role === 'king' ? '♛' : state.role === 'knight' ? '♞' : '⚖'}</span><div><p className="eyebrow">YOUR SECRET IDENTITY</p><h2>{state.role === 'peasant' ? 'Parliamentarian' : state.role === 'knight' ? 'Knight' : state.role === 'king' ? 'The King' : 'Sealed identity'}</h2><p>{state.role === 'peasant' ? 'Protect Parliament from the crown.' : state.role === 'knight' ? 'You know your fellow knights and the King.' : state.role === 'king' ? 'Your knights know you, but you do not know them.' : 'Your role is dealt when the game begins.'}</p></div></section>
        <section className="chronicle"><div className="side-heading"><span>✧</span><h2>The chronicle</h2></div>{state.private.length > 0 && <div className="private-notes"><strong>PRIVATE KNOWLEDGE</strong><p>{state.private[state.private.length - 1]}</p></div>}<ol aria-live="polite">{[...state.events].reverse().slice(0, 1).map((event, index) => <li key={`${index}-${event}`}>{event}</li>)}</ol>{state.private.length > 1 && <div className="private-notes"><strong>EARLIER KNOWLEDGE</strong>{state.private.slice(0, -1).reverse().map((note, i) => <p key={i}>{note}</p>)}</div>}<ol>{[...state.events].reverse().slice(1, 4).map((event, index) => <li key={`${index}-${event}`}>{event}</li>)}</ol></section>
        <section className="table-chat"><div className="side-heading"><span>✉</span><h2>Table talk</h2><small>THE COURT</small></div><div className="chat-log" aria-live="polite">{hasOlderChat && <button className="secondary" onClick={() => void loadOlderChat()}>Load earlier messages</button>}{chatMessages.length === 0 && <p className="muted">The hall is quiet. Start the conversation.</p>}{chatMessages.map(message => <div key={message.id}><strong>{message.name}</strong><p>{message.text}</p></div>)}</div><form onSubmit={event => { event.preventDefault(); if (chat.trim()) { send('chat', { text: chat }); setChat(''); } }}><label className="sr-only" htmlFor="chat">Message</label><input id="chat" value={chat} onChange={event => setChat(event.target.value)} maxLength={500} placeholder={canChat ? 'Address the table…' : 'Chat unavailable'} disabled={!canChat} /><button className="primary" disabled={!canChat || !chat.trim()} aria-label="Send message">➤</button></form></section>
        {polling ? <section className="voice-dock"><div><strong>Voice unavailable</strong><small>Shared hosting uses HTTP updates and text chat.</small></div></section> : <section className="voice-dock"><div><strong>♪ &nbsp;Voice chamber</strong><small>{voice.joined ? `${state.voice.length} connected` : 'Microphone off'}</small></div>{voice.joined ? <div className="button-row"><button className="header-button" onClick={voice.toggleMute} disabled={!voice.canSpeak}>{voice.muted ? 'Unmute' : 'Mute'}</button><button className="header-button" onClick={() => voice.leave()}>Leave</button></div> : <button className="header-button" onClick={() => void voice.join()} disabled={legislative}>Join voice</button>}{voice.error && <p className="error">{voice.error}</p>}{Object.entries(voice.streams).map(([id, stream]) => <Audio key={id} stream={stream} />)}</section>}
      </aside>
    </main>
    <footer className="game-footer">A noncommercial adaptation of <a href="https://www.secrethitler.com/" target="_blank" rel="noreferrer">Secret Hitler</a> by Mike Boxleiter, Tommy Maranges, and Mac Schubert · <a href="https://creativecommons.org/licenses/by-nc-sa/4.0/" target="_blank" rel="noreferrer">CC BY-NC-SA 4.0</a></footer>
    {inviteOpen && <div className="modal-backdrop" role="presentation"><div className="modal" role="dialog" aria-modal="true" aria-labelledby="invite-title"><h2 id="invite-title">Invite players</h2><label htmlFor="room-code-invite">Room code</label><input id="room-code-invite" readOnly value={room} onFocus={event => event.currentTarget.select()} /><div className="button-row"><button className="secondary" onClick={() => void copy(room, 'room')}>{copied === 'room' ? 'Copied code' : 'Copy room code'}</button></div><label htmlFor="room-invite">Room invitation</label><input id="room-invite" readOnly value={invite} onFocus={event => event.currentTarget.select()} /><div className="button-row"><button className="primary" onClick={() => void copy(invite, 'invite')}>{copied === 'invite' ? 'Copied' : 'Copy invite link'}</button><button className="secondary" onClick={() => setInviteOpen(false)}>Close</button></div></div></div>}
    {hostControls && <div className="modal-backdrop" role="presentation"><div className="modal host-modal" role="dialog" aria-modal="true" aria-labelledby="host-title"><p className="eyebrow">THE HOST'S PRIVILEGE</p><h2 id="host-title">Host controls</h2><p>Invite players or manage seats. A transfer gives its recipient access to that player's secret role.</p><label htmlFor="room-code-host">Room code</label><input id="room-code-host" readOnly value={room} onFocus={event => event.currentTarget.select()} /><button className="secondary" onClick={() => void copy(room, 'room')}>{copied === 'room' ? 'Copied code' : 'Copy room code'}</button><label htmlFor="invite-link">Room invitation</label><input id="invite-link" readOnly value={invite} onFocus={event => event.currentTarget.select()} /><button className="secondary" onClick={() => void copy(invite, 'invite')}>{copied === 'invite' ? 'Copied' : 'Copy invite link'}</button><div className="host-players">{state.players.map(player => <div key={player.id}><span>{player.name}</span>{state.phase === 'lobby' && player.id !== state.me && <button className="secondary" onClick={() => send('remove', { target: player.id })}>Remove</button>}<button className="secondary" onClick={() => { send('transfer', { target: player.id }); setHostControls(false); }}>Transfer seat</button></div>)}</div><button className="primary" onClick={() => setHostControls(false)}>Close</button></div></div>}
    {transfer && <div className="modal-backdrop" role="presentation"><div className="modal" role="dialog" aria-modal="true" aria-labelledby="transfer-title"><p className="eyebrow">PRIVATE SEAT TRANSFER</p><h2 id="transfer-title">Share with care</h2><p>Anyone with this one-use link can take the seat and see its secret role. It expires in 15 minutes. The previous session is revoked when used.</p><input readOnly aria-label="Seat transfer link" value={transfer} onFocus={event => event.currentTarget.select()} /><div className="button-row"><button className="primary" onClick={() => void copy(transfer, 'transfer')}>{copied === 'transfer' ? 'Copied ✓' : 'Copy private link'}</button><button className="secondary" onClick={() => setTransfer('')}>Close</button></div></div></div>}
    {error && <div className="toast" role="alert">{error}<button onClick={() => setError('')}>×</button></div>}
  </div>;
}

createRoot(document.getElementById('root')!).render(<><CursorLight /><App /></>);
