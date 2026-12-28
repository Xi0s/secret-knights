export type Phase = 'lobby' | 'nominate' | 'vote' | 'lord_discard' | 'minister_enact' | 'veto' | 'executive' | 'beheading' | 'game_over';
export type Role = 'peasant' | 'knight' | 'king';
export interface Player {
  id: string;
  name: string;
  heraldry: number;
  alive: boolean;
  investigated: boolean;
  role?: Role;
  knownRole?: Role;
}
export interface GameState {
  phase: Phase;
  host: string;
  me: string;
  players: Player[];
  role: Role | null;
  private: string[];
  events: string[];
  chat: { id: string; name: string; text: string }[];
  hasOlderChat: boolean;
  version: number;
  deckRemaining: number;
  burntCount: number;
  peasant?: number;
  knight?: number;
  tracker?: number;
  lord?: string;
  minister?: string;
  lastLord?: string | null;
  lastMinister?: string | null;
  lastVotes?: Record<string, boolean>;
  voted?: string[];
  winner?: Role | null;
  power?: 'peek' | 'execute' | 'special' | 'investigate' | null;
  hand?: Role[];
  vetoDenied?: boolean;
  voice: string[];
}
export type Send = (action: string, data?: Record<string, unknown>) => void;
export interface Signal {
  type: 'offer' | 'answer' | 'candidate';
  sdp?: string;
  candidate?: RTCIceCandidateInit;
}
