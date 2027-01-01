import { createContext, useContext } from 'react';
import type { AppConfig, SmsNumber, User } from './api';

export interface ComposePreset {
  to?: string;
  fromId?: number;
  body?: string;
}

export interface AppContextValue {
  user: User;
  config: AppConfig;
  numbers: SmsNumber[];
  refreshTick: number;
  bumpRefresh: () => void;
  go: (hash: string) => void;
  openConversation: (id: number) => void;
  composeNew: (preset?: ComposePreset) => void;
  logout: () => void;
  theme: string;
  toggleTheme: () => void;
  setUser: (u: User) => void;
  refreshNumbers: () => Promise<void>;
  timeFormat: string;
  hourCycle: 'h12' | 'h23';
}

export const AppCtx = createContext<AppContextValue | null>(null);

export function useApp(): AppContextValue {
  const c = useContext(AppCtx);
  if (!c) throw new Error('useApp outside provider');
  return c;
}
