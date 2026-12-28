declare const __APP_TRANSPORT__: 'websocket' | 'polling';

export const polling = __APP_TRANSPORT__ === 'polling';
