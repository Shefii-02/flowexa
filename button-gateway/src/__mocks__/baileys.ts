// Jest stub: tests inject fake sockets; the real library is only loaded by main.ts.
export default function makeWASocket(): never { throw new Error('baileys is mocked in tests') }
export const useMultiFileAuthState = async () => ({ state: {}, saveCreds: async () => {} })
export const DisconnectReason = { loggedOut: 401 }
