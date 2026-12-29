import { createContext, useContext } from 'react';
import type { Json } from '../shared/api';

/** What this person may do. The server checks again; this only hides what would be refused. */
export const Me = createContext<Json>({ permissions: {} });
export const useMe = () => useContext(Me);
export const useCan = () => { const p = useMe().permissions; return (...keys: string[]) => keys.some((k) => !!p[k]); };
