// src/store/slices/auth.slice.ts
import { createAsyncThunk, createSlice, PayloadAction } from '@reduxjs/toolkit'
import { authApi } from '@/api'
import type { AuthState, User, Wallet } from '@/types'
import { WA_CHAT_API_KEY_STORAGE } from '@/pages/wa-chat/api/client'
import { setPidKey } from '@/lib/publicId'
import { forgetPushToken } from '@/lib/pushToken'

// ── WA Chat session bootstrap ─────────────────────────────────────────────────
// Maps Project A's user role to the WA Chat RBAC role so RequireWaAdmin gates
// correctly (API Keys page) without a separate WA login flow.
export function resolveWaChatRole(user: User | null): 'admin' | 'operator' | 'viewer' {
  const name = user?.role?.name
  if (name === 'superadmin' || name === 'owner' || name === 'admin') return 'admin'
  if (name === 'team_lead' || name === 'counsellor') return 'operator'
  return 'viewer'
}

// Called after every successful user load (login + page-refresh via fetchMeThunk).
// Writes the company-scoped WA Chat API key into sessionStorage so the ported
// WA Chat pages can authenticate against unichatwa.univexa.in without a second
// login flow. Also persists the resolved RBAC role.
function syncWaChatSession(user: User | null) {
  setPidKey(user?.public_id_key)   // the key for the random-looking record codes in addresses — set before any page reads one
  const token = user?.company?.wa_chat_token
  if (token) {
    sessionStorage.setItem(WA_CHAT_API_KEY_STORAGE, token)
    localStorage.setItem('openwa_user_role', resolveWaChatRole(user))
  } else {
    clearWaChatSession()
  }
}

// Called on logout — clears both keys so the WA Chat module is fully de-authed.
function clearWaChatSession() {
  sessionStorage.removeItem(WA_CHAT_API_KEY_STORAGE)
  localStorage.removeItem('openwa_user_role')
}

const initialAuth: AuthState = {
    user: null,
    token: localStorage.getItem('wa_token'),
    isAuthenticated: !!localStorage.getItem('wa_token'),
    loading: false,
    error: null,
}

export const DEVICE_LIMIT_ERROR = 'device_limit'

export const loginThunk = createAsyncThunk(
    'auth/login',
    async (
        creds: { email: string; password: string; captcha_id: string; captcha: string },
        { rejectWithValue }: any
    ) => {
        try {
            const { data } = await authApi.login(creds.email, creds.password, creds.captcha_id, creds.captcha);

            return {
                user: data.data.user,
                token: data.data.access_token,
                tokenType: data.data.token_type,
                expiresIn: data.data.expires_in,
            };
        } catch (e: any) {
            // Too many browsers signed in: the login page shows the "registered browsers" list instead of an error.
            if (e.response?.status === 409 && e.response?.data?.error === 'device_limit') {
                return rejectWithValue(DEVICE_LIMIT_ERROR, e.response.data);
            }
            return rejectWithValue(
                e.response?.data?.message || 'Login failed'
            );
        }
    }
);

export const fetchMeThunk = createAsyncThunk('auth/me',
    async (_, { rejectWithValue }) => {
        try { const { data } = await authApi.me(); return data.user }
        catch (e: any) {
            return rejectWithValue({ message: e.response?.data?.message, status: e.response?.status })
        }
    })

/** "Login as" keeps the Super Admin's own token in the browser so they can switch back. Any logout or new sign-in must wipe it, or the next person on this browser inherits the banner (and the way back into Super Admin). */
const endImpersonation = () => {
    try { localStorage.removeItem('wa_original_token'); localStorage.removeItem('wa_impersonation') } catch { /* storage blocked */ }
}

export const logoutThunk = createAsyncThunk('auth/logout', async () => {
    try { await authApi.logout(forgetPushToken()) } catch { /* ignore */ }
})

export const authSlice = createSlice({
    name: 'auth',
    initialState: initialAuth,
    reducers: {
        setToken: (s, a: PayloadAction<string>) => {
            s.token = a.payload
            localStorage.setItem('wa_token', a.payload)
        },
        setUser: (s, a: PayloadAction<AuthState['user']>) => {
            s.user = a.payload
        },
        logout: (s) => {
            s.user = null; s.token = null; s.isAuthenticated = false
            localStorage.removeItem('wa_token')
            endImpersonation()
            clearWaChatSession()
        },
        clearError: (s) => { s.error = null },
        updateWallet: (s, a: PayloadAction<Wallet>) => {
            if (s.user?.company) s.user.company.wallet = a.payload
        },
    },
    extraReducers: (b) => {
        b

            .addCase(loginThunk.pending, (s) => { s.loading = true; s.error = null })
            .addCase(loginThunk.fulfilled, (state, action) => {
                state.loading = false
                state.user = action.payload.user
                state.token = action.payload.token
                state.isAuthenticated = true
                state.error = null

                endImpersonation()   // a fresh sign-in is never a "login as" session
                localStorage.setItem('wa_token', action.payload.token)
                syncWaChatSession(action.payload.user)
            })
            .addCase(loginThunk.rejected, (s, a) => { s.loading = false; s.error = a.payload === DEVICE_LIMIT_ERROR ? null : (a.payload as string) })
            .addCase(fetchMeThunk.pending, (s) => { s.loading = true })
            .addCase(fetchMeThunk.fulfilled, (s, a) => {
                s.user = a.payload; s.isAuthenticated = true; s.error = null; s.loading = false
                syncWaChatSession(a.payload)
            })
            .addCase(fetchMeThunk.rejected, (s, a) => {
                s.loading = false
                // Only a genuine auth failure (401) invalidates the session — a
                // network blip or server error while restoring it on app load
                // must not silently force a logout.
                const status = (a.payload as { status?: number } | undefined)?.status
                if (status === 401) {
                    // token must be nulled too, not just localStorage — ProtectedRoute's
                    // `!isAuthenticated && !token` redirect only fires once both are falsy,
                    // and on a page reload it's the only mounted component that can redirect
                    // (DashboardLayout is unmounted while this request is in flight).
                    s.user = null; s.isAuthenticated = false; s.token = null
                    localStorage.removeItem('wa_token')
                    endImpersonation()
                    clearWaChatSession()
                }
            })
            .addCase(logoutThunk.fulfilled, (s) => {
                s.user = null; s.token = null; s.isAuthenticated = false; localStorage.removeItem('wa_token')
                endImpersonation()
                clearWaChatSession()
            })
    },
})
export const { setToken,setUser, logout, clearError: clearAuthError, updateWallet } = authSlice.actions
export default authSlice.reducer