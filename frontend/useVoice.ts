import { useCallback, useEffect, useRef, useState } from 'react';
import type { GameState, Send, Signal } from './types';
import { appPath } from './paths';

type VoiceMessage = { from: string; signal: Signal };

export function useVoice(state: GameState | null, send: Send) {
  const [joined, setJoined] = useState(false);
  const [muted, setMuted] = useState(true);
  const [canSpeak, setCanSpeak] = useState(false);
  const [error, setError] = useState('');
  const [streams, setStreams] = useState<Record<string, MediaStream>>({});
  const peers = useRef(new Map<string, RTCPeerConnection>());
  const pending = useRef(new Map<string, RTCIceCandidateInit[]>());
  const local = useRef<MediaStream | null>(null);
  const ice = useRef<RTCIceServer | null>(null);
  const stateRef = useRef(state);
  stateRef.current = state;
  const joinedRef = useRef(joined);
  joinedRef.current = joined;

  const closePeer = useCallback((id: string) => {
    peers.current.get(id)?.close();
    peers.current.delete(id);
    pending.current.delete(id);
    setStreams(previous => {
      const next = { ...previous };
      delete next[id];
      return next;
    });
  }, []);

  const stop = useCallback((notify = true) => {
    if (notify && joinedRef.current) send('voice_leave');
    for (const id of [...peers.current.keys()]) closePeer(id);
    local.current?.getTracks().forEach(track => track.stop());
    local.current = null;
    joinedRef.current = false;
    setJoined(false);
    setMuted(true);
    setCanSpeak(false);
  }, [closePeer, send]);

  const createPeer = useCallback((id: string) => {
    const existing = peers.current.get(id);
    if (existing) return existing;
    if (!ice.current) throw new Error('Voice service is not ready.');
    const pc = new RTCPeerConnection({ iceServers: [ice.current], iceTransportPolicy: 'relay' });
    peers.current.set(id, pc);
    const track = local.current?.getAudioTracks()[0];
    if (track) pc.addTrack(track, local.current!);
    else pc.addTransceiver('audio', { direction: 'recvonly' });
    pc.onicecandidate = event => {
      if (event.candidate && event.candidate.type === 'relay') {
        send('signal', { target: id, signal: { type: 'candidate', candidate: event.candidate.toJSON() } });
      }
    };
    pc.ontrack = event => {
      if (event.streams[0]) setStreams(previous => ({ ...previous, [id]: event.streams[0] }));
    };
    pc.onconnectionstatechange = () => {
      if (pc.connectionState === 'failed') {
        setError('Voice connection failed. Check your TURN configuration.');
      }
    };
    return pc;
  }, [send]);

  const join = useCallback(async () => {
    setError('');
    try {
      if (!stateRef.current || ['lord_discard', 'minister_enact', 'veto'].includes(stateRef.current.phase)) {
        throw new Error('Voice is unavailable during legislation.');
      }
      const response = await fetch(appPath('api/voice'));
      const config = await response.json();
      if (!response.ok) throw new Error(config.error || 'Could not connect to voice.');
      ice.current = config;
      const me = stateRef.current.players.find(player => player.id === stateRef.current?.me);
      if (me?.alive || ['lobby', 'game_over'].includes(stateRef.current.phase)) {
        local.current = await navigator.mediaDevices.getUserMedia({ audio: true });
        local.current.getAudioTracks().forEach(track => { track.enabled = false; });
      }
      setCanSpeak(Boolean(local.current?.getAudioTracks().length));
      joinedRef.current = true;
      setJoined(true);
      setMuted(true);
      send('voice_join');
    } catch (reason) {
      stop(false);
      setError(reason instanceof Error ? reason.message : 'Could not join voice.');
    }
  }, [send, stop]);

  const onSignal = useCallback(async ({ from, signal }: VoiceMessage) => {
    if (!joinedRef.current) return;
    try {
      const pc = createPeer(from);
      if (signal.type === 'candidate' && signal.candidate) {
        if (!pc.remoteDescription) {
          pending.current.set(from, [...(pending.current.get(from) ?? []), signal.candidate]);
        } else {
          await pc.addIceCandidate(signal.candidate);
        }
      } else if ((signal.type === 'offer' || signal.type === 'answer') && signal.sdp) {
        await pc.setRemoteDescription({ type: signal.type, sdp: signal.sdp });
        for (const candidate of pending.current.get(from) ?? []) await pc.addIceCandidate(candidate);
        pending.current.delete(from);
        if (signal.type === 'offer') {
          await pc.setLocalDescription(await pc.createAnswer());
          send('signal', { target: from, signal: { type: 'answer', sdp: pc.localDescription?.sdp } });
        }
      }
    } catch {
      setError('Voice negotiation failed. Try leaving and rejoining.');
    }
  }, [createPeer, send]);

  useEffect(() => {
    if (!state || !joined) return;
    const me = state.players.find(player => player.id === state.me);
    if (['lord_discard', 'minister_enact', 'veto'].includes(state.phase)) {
      stop();
      setError('Voice was disconnected during legislation. Rejoin afterward.');
      return;
    }
    if (me && !me.alive && !['lobby', 'game_over'].includes(state.phase)) {
      local.current?.getAudioTracks().forEach(track => { track.enabled = false; track.stop(); });
      local.current = null;
      setMuted(true);
      setCanSpeak(false);
      for (const peer of peers.current.values()) {
        for (const sender of peer.getSenders()) if (sender.track) void sender.replaceTrack(null);
      }
    }
    const others = state.voice.filter(id => id !== state.me);
    for (const id of [...peers.current.keys()]) if (!others.includes(id)) closePeer(id);
    for (const id of others) {
      if (state.me < id && !peers.current.has(id)) {
        const pc = createPeer(id);
        void pc.createOffer().then(offer => pc.setLocalDescription(offer)).then(() => {
          send('signal', { target: id, signal: { type: 'offer', sdp: pc.localDescription?.sdp } });
        }).catch(() => setError('Voice negotiation failed. Try leaving and rejoining.'));
      }
    }
  }, [state, joined, closePeer, createPeer, send, stop]);

  useEffect(() => () => {
    for (const pc of peers.current.values()) pc.close();
    local.current?.getTracks().forEach(track => track.stop());
  }, []);

  useEffect(() => {
    if (!joined) return;
    const timer = setInterval(() => {
      void (async () => {
        try {
          const response = await fetch(appPath('api/voice'));
          const config = await response.json();
          if (!response.ok) throw new Error(config.error || 'Could not renew voice credentials.');
          if (!joinedRef.current) return;
          ice.current = config;
          for (const [id, pc] of peers.current) {
            pc.setConfiguration({ iceServers: [config], iceTransportPolicy: 'relay' });
            if (stateRef.current && stateRef.current.me < id) {
              await pc.setLocalDescription(await pc.createOffer({ iceRestart: true }));
              send('signal', { target: id, signal: { type: 'offer', sdp: pc.localDescription?.sdp } });
            }
          }
        } catch {
          setError('Voice credentials could not be renewed. Leave and rejoin voice.');
        }
      })();
    }, 45 * 60 * 1000);
    return () => clearInterval(timer);
  }, [joined, send]);

  const toggleMute = useCallback(() => {
    const track = local.current?.getAudioTracks()[0];
    if (!track) return;
    track.enabled = !track.enabled;
    setMuted(!track.enabled);
  }, []);

  return { joined, muted, canSpeak, error, streams, join, leave: stop, toggleMute, onSignal };
}
