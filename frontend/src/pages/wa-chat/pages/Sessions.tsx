import { useLimit } from '@/lib/planUsage'
import { confirmDialog } from '@/lib/confirmDialog'
import LimitBadge from '@/components/plan/LimitBadge'
import { useState, useEffect, useCallback, useRef } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { Trans, useTranslation } from 'react-i18next';
import {
  Plus,
  QrCode,
  RefreshCw,
  Trash2,
  Eye,
  Loader2,
  Play,
  Square,
  Search,
  Filter,
  Skull,
  Unlink,
  Users,
  Clock,
} from 'lucide-react';
import { sessionApi, type Session, type SessionConfig, type AccountRestriction } from '../api/api';
import { AiScheduleSection } from '@/components/ai/AiScheduleSection';
// The main Laravel backend's client — NOT waChatApi. Syncing session contacts into CRM
// contacts/labels reads/writes tables that only exist on that backend (see
// WahaContactController::syncAllContacts), so this one call must bypass the WA Chat
// module's own isolated client. Established pattern: ContactInfoPanel.tsx does the same.
import api from '@/api/client';
import { queryKeys } from '../hooks/queries';
import { useDocumentTitle } from '../hooks/useDocumentTitle';
import {
  canForceKillSession,
  canUnlinkSession,
  classifyUnlinkError,
  isSessionStarted,
  replaceSession,
} from '../utils/sessionActions';
import { invalidateSessionQueries, reconcileSessionCache } from '../utils/sessionMutation';
import { canCreateSession, filterSessions, isValidPairingPhone, sessionNameIssues } from '../utils/sessionForm';
import { useToast } from '../hooks/useToast';
import { useRole } from '../hooks/useRole';
import { useSessionPairing } from '../hooks/useSessionPairing';
import type { TFunction } from 'i18next';
import { useSessionFeed } from '../hooks/useSessionFeed';
import { useSessionCreateForm } from '../hooks/useSessionCreateForm';
import { PageHeader } from '../components/PageHeader';
import { CustomSelect } from '../components/CustomSelect';
import { Modal } from '../components/Modal';
import './Sessions.css';

/**
 * The hover title for a restriction: the engine's own cause token, plus when enforcement ends if
 * WhatsApp said. The visible label stays the translated kind — `code` is a raw upstream token
 * (`TOS_BLOCK`, `BIZ_QUALITY`) that is searchable but not readable, so it belongs in the tooltip.
 */
function restrictionTitle(restriction: AccountRestriction, t: TFunction): string {
  const parts = [t(`sessions.restriction.${restriction.kind}`), restriction.code];
  if (restriction.expiresAt) {
    parts.push(t('sessions.restriction.until', { date: new Date(restriction.expiresAt).toLocaleString() }));
  }
  return parts.join(' · ');
}

export function Sessions() {
  const planLim = useLimit('wa_sessions')
  const { t } = useTranslation();
  useDocumentTitle(t('sessions.title'));
  const toast = useToast();
  const { canWrite } = useRole();
  const queryClient = useQueryClient();
  const [sessions, setSessions] = useState<Session[]>([]);
  const [limits, setLimits] = useState<{ used: number; max: number | null; remaining: number | null; plan?: string | null } | null>(null);
  const [loading, setLoading] = useState(true);
  // The full-page spinner belongs to the FIRST load only (see fetchSessions).
  const initialLoadDone = useRef(false);
  const [error, setError] = useState<string | null>(null);
  const [searchQuery, setSearchQuery] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const [selectedSession, setSelectedSession] = useState<Session | null>(null);
  const [deleteConfirmId, setDeleteConfirmId] = useState<string | null>(null);
  const [killConfirmId, setKillConfirmId] = useState<string | null>(null);
  const [unlinkConfirmId, setUnlinkConfirmId] = useState<string | null>(null);
  const [unlinkingId, setUnlinkingId] = useState<string | null>(null);
  // Session config is not on the list payload — the API never returns the config column, so it is
  // fetched per session when the detail modal opens rather than N times to render the list.
  const [sessionConfig, setSessionConfig] = useState<SessionConfig | null>(null);
  const [savingConfig, setSavingConfig] = useState(false);
  // The gateway's own session record has no concept of a friendly name — `session.name` is the
  // raw `co{companyId}-{random}` id. The name the user actually set lives only in Laravel's
  // waha_sessions.display_name, looked up here by session_name (same join `handleSyncContacts`
  // already does) so the details modal shows it instead of the raw id.
  const [selectedSessionDisplayName, setSelectedSessionDisplayName] = useState<string | null>(null);

  // ── Sync contacts to CRM ────────────────────────────────────────────────────
  const [syncSessionId, setSyncSessionId] = useState<string | null>(null);
  const [scheduleSessionId, setScheduleSessionId] = useState<string | null>(null);
  const [crmLabels, setCrmLabels] = useState<{ id: number; name: string }[]>([]);
  const [syncLabelMode, setSyncLabelMode] = useState<'none' | 'existing' | 'new'>('none');
  const [syncLabelId, setSyncLabelId] = useState('');
  const [syncNewLabelName, setSyncNewLabelName] = useState('');
  const [syncing, setSyncing] = useState(false);

  const openSyncModal = (id: string) => {
    setSyncSessionId(id);
    setSyncLabelMode('none');
    setSyncLabelId('');
    setSyncNewLabelName('');
    // LabelController::index() returns `{ labels: [...] }` — not the `{ data: [...] }` shape most
    // of this app's other list endpoints use. Reading `.data` here previously set crmLabels to that
    // whole response object on success, and `crmLabels.map(...)` below would throw
    // "crmLabels.map is not a function" the moment "Tag with an existing label" was selected.
    api
      .get('/labels')
      .then(r => setCrmLabels(Array.isArray(r.data?.labels) ? r.data.labels : []))
      .catch(() => setCrmLabels([]));
  };

  const handleSyncContacts = async () => {
    if (!syncSessionId) return;
    const session = sessions.find(s => s.id === syncSessionId);
    if (!session) return;

    setSyncing(true);
    try {
      // The CRM-sync endpoint lives on the main Laravel backend and is keyed by ITS OWN numeric
      // waha_sessions.id, matched here by session_name. waha_sessions.session_name stores the
      // GATEWAY's `id` (a UUID — see WahaSessionController::store()'s $gatewaySessionId), not the
      // gateway's own `name` field (a separate human-chosen slug, e.g. "co123-xyzabc12ab" — the
      // requested_name passed at creation, entirely different from the id). Matching against
      // session.name here always missed, since a session's name is never equal to its id — every
      // sync attempt failed with "not yet linked" regardless of how the session was created.
      const list = await api.get('/waha/sessions');
      const rows: Array<{ id: number; session_name: string }> = list.data?.data ?? list.data ?? [];
      const match = rows.find(r => r.session_name === session.id);
      if (!match) {
        toast.error(t('sessions.syncContacts.errorTitle'), t('sessions.syncContacts.notLinked'));
        return;
      }

      const payload: Record<string, string | number> = {};
      if (syncLabelMode === 'existing' && syncLabelId) payload.label_id = Number(syncLabelId);
      if (syncLabelMode === 'new' && syncNewLabelName.trim()) payload.label_name = syncNewLabelName.trim();

      const res = await api.post(`/waha/sessions/${match.id}/contacts/sync`, payload);
      toast.success(t('sessions.syncContacts.successTitle'), res.data?.message ?? t('sessions.syncContacts.successDefault'));
      setSyncSessionId(null);
    } catch (err) {
      const msg = (err as { response?: { data?: { message?: string } } })?.response?.data?.message
        || t('sessions.syncContacts.errorDefault');
      toast.error(t('sessions.syncContacts.errorTitle'), msg);
    } finally {
      setSyncing(false);
    }
  };

  const fetchSessions = useCallback(async (): Promise<Session[]> => {
    try {
      // Background refetches — a websocket push, a mutation reloading the list — would otherwise
      // replace the whole page with a spinner for the length of a round-trip, so a restriction
      // arriving on a live page reads as a full reload.
      if (!initialLoadDone.current) setLoading(true);
      const data = await sessionApi.list();
      setSessions(data);
      api.get('/waha/sessions/limits').then(r => setLimits(r.data)).catch(() => setLimits(null)); // Laravel (plan data), not the Node gateway // best-effort; the banner just hides on failure
      // Keep the shared React Query cache (read by the Dashboard via useSessionsQuery /
      // useSessionStatsQuery) in sync after this page's mutations reload local state — otherwise the
      // Dashboard shows stale session counts/status. This runs on every reload (mount / WS-failed /
      // mutation), which is harmless: the Sessions page holds no active observer on a ['sessions', …]
      // query, so invalidation only marks the shared cache stale (no refetch here, no loop) and the
      // Dashboard/other views refetch lazily on next mount. Prefix-matches every session-scoped key
      // (sessions, sessionStats, per-session groups/chats/templates).
      void invalidateSessionQueries(queryClient, queryKeys.sessions);
      return data;
    } catch (err) {
      setError(err instanceof Error ? err.message : t('sessions.create.errorDefault'));
      return [];
    } finally {
      initialLoadDone.current = true;
      setLoading(false);
    }
  }, [t, queryClient]);

  // Mirror the latest sessions in a ref so the WS handler can compare against the current status without
  // depending on `sessions` (which would churn the callback identity and re-subscribe the socket). Kept
  // in sync with every state update (fetch / create / delete / WS) via the effect below.
  const sessionsRef = useRef<Session[]>([]);
  useEffect(() => {
    sessionsRef.current = sessions;
  }, [sessions]);

  const {
    qrData,
    pairingMode,
    phoneNumber,
    pairingCode,
    requestingPairing,
    pairingError,
    setPhoneNumber,
    selectPairingTab,
    handleChangeNumber,
    handleGeneratePairingCode,
    handleShowQR,
    handleCloseQRModal,
    applyQrPush,
    dismissQrForSession,
  } = useSessionPairing({ sessions, sessionsRef, reloadSessions: fetchSessions });

  const {
    showCreateModal, setShowCreateModal,
    newSessionName, setNewSessionName,
    newDisplayName, setNewDisplayName,
    newPhone, setNewPhone,
    creating, handleCreate,
  } = useSessionCreateForm({
      onCreated: newSession => {
        // Functional append: never capture a stale `sessions` (a WS or fetch between the await and the
        // setState would otherwise drop a row). Then invalidate the prefix so stats/groups/chats refresh.
        setSessions(current => [...current, newSession]);
        void invalidateSessionQueries(queryClient, queryKeys.sessions);
      },
      onFailed: msg => setError(msg),
    });

  // Reconcile the LOCAL view with an authoritative Session response. The previous handlers discarded
  // the response and fabricated `{ status: 'disconnected' }`, losing phone:null, timestamps, and other
  // server-owned fields; this keeps the card and the selected-session modal byte-for-byte with the
  // server. Functional updates (no captured stale `sessions`) feed both the list and the selected row,
  // and the shared cache is reconciled + invalidated so sibling views refetch. The QR modal is cleared
  // (via the pairing hook's dismisser) when the session that owned it stops, so it never hangs on a
  // disconnected session's stale code.
  const applySessionResponse = useCallback(
    async (updated: Session) => {
      sessionsRef.current = replaceSession(sessionsRef.current, updated);
      setSessions(sessionsRef.current);
      setSelectedSession(current => (current?.id === updated.id ? updated : current));
      dismissQrForSession(updated.id);
      await reconcileSessionCache(queryClient, queryKeys.sessions, updated);
    },
    [queryClient, dismissQrForSession],
  );

  useSessionFeed({
    sessions,
    sessionsRef,
    onQRCode: applyQrPush,
    // The badge renders from the server projection (`session.restriction`), and a restriction can
    // arrive with no status transition at all (the Baileys reachout timelock rides a connect
    // probe) — so the push is purely a refetch signal.
    onSessionRestriction: useCallback(() => {
      void fetchSessions();
    }, [fetchSessions]),
    onSessionStatus: useCallback(
      (event: { sessionId: string; status: string }) => {
        const prev = sessionsRef.current.find(s => s.id === event.sessionId);
        // Some engines double-signal one transition; only react to an ACTUAL status change so the toast
        // and the failed-refresh don't fire on every redundant envelope. Update the ref synchronously so
        // a duplicate arriving in the same tick (before the sync effect runs) is also caught.
        if (prev && prev.status === event.status) return;
        // Drop `engineLoaded` alongside the status patch: it is server-owned live state the status
        // envelope does not carry, so keeping the previous value would pair a fresh status with a
        // stale engine answer and the card could offer Start to a running session (or Unlink to one
        // with no engine). Clearing it makes isSessionStarted fall back to the status set until an
        // authoritative response arrives — and for `disconnected`, where that fallback is knowingly
        // wrong, the branch below refetches.
        sessionsRef.current = sessionsRef.current.map(s =>
          s.id === event.sessionId ? { ...s, status: event.status as Session['status'], engineLoaded: undefined } : s,
        );
        setSessions(sessionsRef.current);
        // Mark the shared session queries stale so sibling views refetch — but ONLY on a real
        // transition (the dedup guard above already swallows the redundant double-signals, so this
        // does not re-invalidate on duplicate envelopes).
        void invalidateSessionQueries(queryClient, queryKeys.sessions);
        if (event.status === 'ready') {
          toast.success(t('sessions.toasts.readyTitle'), t('sessions.toasts.readyDesc'));
        } else if (event.status === 'disconnected') {
          // Refresh so the card picks up `engineLoaded` from the API. `disconnected` is the one status
          // that means two different things — an engine still registered through its automatic
          // reconnect backoff, or a session stopped with no engine at all — and only the server can
          // say which, so the offered actions must not be guessed from the status here.
          void fetchSessions();
          toast.warning(t('sessions.toasts.disconnectedTitle'), t('sessions.toasts.disconnectedDesc'));
        } else if (event.status === 'action_required') {
          // Refresh so the card picks up the lastError reason (what the operator must do) from the API.
          void fetchSessions();
          toast.warning(t('sessions.toasts.actionRequiredTitle'), t('sessions.toasts.actionRequiredDesc'));
        } else if (event.status === 'failed') {
          // Refresh so the card picks up the lastError reason from the API.
          void fetchSessions();
          toast.error(t('sessions.toasts.failedTitle'), t('sessions.toasts.failedDesc'));
        }
      },
      [toast, t, fetchSessions, queryClient],
    ),
  });

  useEffect(() => {
    fetchSessions();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const handleDelete = async (id: string, force = false) => {
    const session = sessions.find(s => s.id === id);
    try {
      // One call that does everything: Laravel deletes it on the chat gateway (admin key), checks the gateway really did, and only then
      // removes the local record. (The old flow deleted straight on the gateway with the company key, then tried a best-effort local
      // cleanup that swallowed its errors — so a refused delete still looked successful and the session came back from the gateway.)
      const list = await api.get('/waha/sessions');
      const rows: Array<{ id: number; session_name: string }> = list.data?.data ?? list.data ?? [];
      const match = rows.find(r => r.session_name === id);
      if (match) {
        await api.delete(`/waha/sessions/${match.id}`, { params: force ? { force: 1 } : undefined });
      } else {
        await sessionApi.delete(id)   // created on the gateway directly — no local record to clean up
      }
      // Functional removal (no stale `sessions` capture), then invalidate the prefix.
      setSessions(current => current.filter(s => s.id !== id));
      await invalidateSessionQueries(queryClient, queryKeys.sessions);
      toast.success(
        t('sessions.delete.successTitle'),
        session
          ? t('sessions.delete.successDescNamed', { name: session.name })
          : t('sessions.delete.successDescGeneric'),
      );
    } catch (err) {
      const data = (err as { response?: { data?: { message?: string; can_force?: boolean } } })?.response?.data
      const msg = data?.message ?? (err instanceof Error ? err.message : t('sessions.delete.errorDefault'));
      console.error('Failed to delete:', err);
      toast.error(t('sessions.delete.errorTitle'), msg);
      // the gateway refused: offer to remove just the local record (the session may then come back from the gateway)
      if (data?.can_force && !force && (await confirmDialog(`${msg}\n\nRemove only the local record anyway?`))) {
        await handleDelete(id, true);
        return;
      }
    } finally {
      setDeleteConfirmId(null);
    }
  };

  const handleStart = async (id: string) => {
    const session = sessions.find(s => s.id === id);
    if (session && ['initializing', 'qr_ready'].includes(session.status)) {
      handleShowQR(id);
      return;
    }

    try {
      // Use the authoritative response instead of fabricating a status. The old code wrote a local
      // `status: 'connecting'` — a value the gateway never emits — while keeping every other field
      // from before the start, which now includes `engineLoaded` and would leave the card offering
      // Start for a session that just acquired an engine.
      const started = await sessionApi.start(id);
      setSessions(current => replaceSession(current, started));
      await fetchSessions();
      handleShowQR(id);
    } catch (err) {
      console.error('Failed to start:', err);
      // A credential teardown for this name is still settling — the backend fails closed with 409 +
      // SESSION_NAME_TEARDOWN_PENDING. It is retryable, so warn with the server message and do NOT
      // open a QR modal (there is no engine to scan yet). Any other start error keeps the existing
      // authoritative reload + QR fallback behavior.
      const code = (err as { code?: string } | null | undefined)?.code;
      if (code === 'SESSION_NAME_TEARDOWN_PENDING') {
        const msg = err instanceof Error && err.message ? err.message : t('sessions.start.teardownPending');
        toast.warning(t('sessions.start.teardownPendingTitle'), msg);
        await fetchSessions();
        return;
      }
      const fresh = await fetchSessions();
      const current = fresh.find(s => s.id === id);
      if (current?.status !== 'ready') handleShowQR(id);
    }
  };

  // Load the config when the detail modal opens and drop it when it closes, so a value fetched for
  // one session can never render against another.
  const selectedSessionId = selectedSession?.id ?? null;
  useEffect(() => {
    setSessionConfig(null);
    if (!selectedSessionId) return;
    let cancelled = false;
    sessionApi
      .getConfig(selectedSessionId)
      .then(cfg => {
        if (!cancelled) setSessionConfig(cfg);
      })
      .catch(() => {
        // Leave the row absent rather than defaulting the toggle to off: rendering it off would
        // assert that auto-reject is disabled for a session we failed to ask about.
      });
    return () => {
      cancelled = true;
    };
  }, [selectedSessionId]);

  // waha_sessions.session_name stores the gateway's `id` (a UUID), not its `name` (a separate
  // human-chosen slug that never equals the id — see handleSyncContacts above) — matching against
  // selectedSession.name here always missed, so this never actually resolved anything and silently
  // fell through to the same raw id it was meant to replace.
  const selectedSessionGatewayId = selectedSession?.id ?? null;
  useEffect(() => {
    setSelectedSessionDisplayName(null);
    if (!selectedSessionGatewayId) return;
    let cancelled = false;
    api
      .get('/waha/sessions')
      .then(res => {
        if (cancelled) return;
        const rows: Array<{ session_name: string; display_name: string | null }> = res.data?.data ?? [];
        const match = rows.find(row => row.session_name === selectedSessionGatewayId);
        if (match?.display_name) setSelectedSessionDisplayName(match.display_name);
      })
      .catch(() => {
        // Leave it absent — the raw session name is still a valid (if unfriendly) fallback below.
      });
    return () => {
      cancelled = true;
    };
  }, [selectedSessionGatewayId]);

  const handleAutoRejectToggle = async (next: boolean) => {
    if (!selectedSessionId || !sessionConfig) return;
    const previous = sessionConfig;
    setSessionConfig({ ...sessionConfig, autoRejectCalls: next });
    setSavingConfig(true);
    try {
      setSessionConfig(await sessionApi.updateConfig(selectedSessionId, { autoRejectCalls: next }));
    } catch (err) {
      // Revert: an optimistic toggle left flipped would tell the operator calls are being rejected
      // when the gateway never accepted the change.
      setSessionConfig(previous);
      toast.error(t('sessions.details.autoRejectCalls'), err instanceof Error ? err.message : t('common.unknownError'));
    } finally {
      setSavingConfig(false);
    }
  };

  const handleStop = async (id: string) => {
    try {
      const updated = await sessionApi.stop(id);
      await applySessionResponse(updated);
    } catch (err) {
      console.error('Failed to stop:', err);
      // The error response carries no Session body, so re-fetch the authoritative state — phone:null
      // and the real status come from the list endpoint, not the error envelope.
      await fetchSessions();
    }
  };

  const handleForceKill = async (id: string) => {
    try {
      const updated = await sessionApi.forceKill(id);
      await applySessionResponse(updated);
      toast.success(t('sessions.forceKill.successTitle'), t('sessions.forceKill.success'));
    } catch (err) {
      console.error('Failed to force-kill:', err);
      toast.error(t('sessions.forceKill.failedTitle'), t('sessions.forceKill.failed'));
      await fetchSessions();
    } finally {
      setKillConfirmId(null);
    }
  };

  const handleUnlink = async (id: string) => {
    // Guard against a second concurrent request: the button is disabled while in flight, but a
    // rapid double-click would otherwise fire overlapping logouts and race the teardown tracking.
    if (unlinkingId) return;
    setUnlinkingId(id);
    try {
      const updated = await sessionApi.logout(id);
      await applySessionResponse(updated);
      toast.success(t('sessions.unlink.successTitle'), t('sessions.unlink.success'));
    } catch (err) {
      console.error('Failed to unlink:', err);
      // The error response carries no Session body, so re-fetch authoritative state regardless of
      // how we classify the toast — phone:null/status come from the list endpoint.
      await fetchSessions();
      if (classifyUnlinkError(err) === 'incomplete') {
        // 502 + SESSION_LOGOUT_INCOMPLETE — the session stopped locally but the unlink operation is
        // incomplete. Surface the server's specific message/retry guidance as a warning, not an error.
        const msg = err instanceof Error && err.message ? err.message : t('sessions.unlink.incomplete');
        toast.warning(t('sessions.unlink.incompleteTitle'), msg);
      } else {
        // A reverse-proxy 502 (bare or JSON without the exact code) may never have reached the
        // gateway, so nothing was stopped — generic failure, not retry guidance.
        toast.error(t('sessions.unlink.failedTitle'), t('sessions.unlink.failed'));
      }
    } finally {
      setUnlinkConfirmId(null);
      setUnlinkingId(null);
    }
  };

  const formatLastActive = (date?: string | null) => {
    if (!date) return t('common.never');
    const diff = Date.now() - new Date(date).getTime();
    if (diff < 60000) return t('common.justNow');
    if (diff < 3600000) return t('common.minAgo', { count: Math.floor(diff / 60000) });
    return new Date(date).toLocaleDateString();
  };

  const formatStatus = (status: string) => t(`sessionStatus.${status}`, { defaultValue: status });

  const filteredSessions = filterSessions(sessions, searchQuery, statusFilter);
  const existingSessionNames = sessions.map(s => s.name);
  // Empty is a disabled button, not a message: the form stays quiet until the user types something.
  const nameIssues = newSessionName ? sessionNameIssues(newSessionName, existingSessionNames) : [];

  if (loading) {
    return (
      <div
        className="sessions-page"
        style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', minHeight: '400px' }}
      >
        <Loader2 className="animate-spin" size={32} />
      </div>
    );
  }

  return (
    <div className="sessions-page">
      <PageHeader
        title={t('sessions.title')}
        subtitle={t('sessions.subtitle')}
        actions={
          canWrite && (
            <span className="inline-flex items-center gap-3"><LimitBadge resource="wa_sessions" /><button className="btn-primary" onClick={() => planLim.guard() && setShowCreateModal(true)}>
              <Plus size={18} />
              {t('sessions.newSession')}
            </button></span>
          )
        }
      />

      {limits && (
        <div className={`rounded-xl px-5 py-3 text-sm border ${limits.remaining === 0 ? 'bg-amber-50 border-amber-200 text-amber-700' : 'bg-blue-50 border-blue-200 text-blue-700'}`}>
          {limits.max === null ? (
            <>💡 Each session is a separate WhatsApp number, linked by scanning a QR code. Your plan has <b>no limit</b> on sessions — you have <b>{limits.used}</b> so far.</>
          ) : limits.remaining === 0 ? (
            <>⚠️ You've used all <b>{limits.max}</b> session{limits.max !== 1 ? 's' : ''} your {limits.plan ? <b>{limits.plan}</b> : 'current'} plan allows. Delete an unused session or upgrade your plan to add another.</>
          ) : (
            <>💡 Each session is a separate WhatsApp number, linked by scanning a QR code. Your {limits.plan ? <b>{limits.plan}</b> : 'current'} plan allows up to <b>{limits.max}</b> session{limits.max !== 1 ? 's' : ''} — you've used <b>{limits.used}</b>, so <b>{limits.remaining}</b> more can be added.</>
          )}
        </div>
      )}

      <div className="filters-bar">
        <div className="search-input">
          <Search size={18} />
          <input className='form-control'
            type="text"
            placeholder={t('sessions.searchPlaceholder')}
            value={searchQuery}
            onChange={e => setSearchQuery(e.target.value)}
          />
        </div>

        <div className="filter-group">
          <Filter size={16} />
          <CustomSelect 
            value={statusFilter}
            onChange={setStatusFilter}
            options={[
              { value: 'all', label: t('sessions.filter.all') },
              { value: 'active', label: t('sessions.filter.active') },
              { value: 'inactive', label: t('sessions.filter.inactive') },
              { value: 'connecting', label: t('sessions.filter.connecting') },
            ]}
          />
        </div>
      </div>

      {error && (
        <div
          style={{
            background: 'rgba(239, 68, 68, 0.12)',
            padding: '1rem',
            borderRadius: '8px',
            color: 'var(--error)',
            marginBottom: '1rem',
          }}
        >
          {error}
        </div>
      )}

      {showCreateModal && (
        <Modal
          open
          onClose={() => setShowCreateModal(false)}
          title={t('sessions.create.title')}
          closeLabel={t('common.close')}
          footer={
            <>
              <button className="btn-secondary" onClick={() => setShowCreateModal(false)}>
                {t('common.cancel')}
              </button>
              <button
                className="btn-primary"
                onClick={handleCreate}
                disabled={creating || !canCreateSession(newSessionName, existingSessionNames)}
              >
                {creating ? <Loader2 className="animate-spin" size={16} /> : t('common.create')}
              </button>
            </>
          }
        >
          <label htmlFor="sess-1">{t('sessions.create.label')}</label>
          <input
            id="sess-1"
            type="text"
            placeholder={t('sessions.create.placeholder')}
            value={newSessionName}
            onChange={e => {
              const value = e.target.value.toLowerCase().replace(/\s+/g, '-');
              setNewSessionName(value);
            }}
            onKeyDown={e => e.key === 'Enter' && handleCreate()}
          />
          <p className="input-hint">
            <Trans i18nKey="sessions.create.hint" components={{ code: <code /> }} />
          </p>
          {nameIssues.includes('format') && <p className="input-error">{t('sessions.create.invalidChars')}</p>}
          {nameIssues.includes('too-long') && (
            <p className="input-error">{t('sessions.create.tooLong', { length: newSessionName.length })}</p>
          )}
          {nameIssues.includes('duplicate') && <p className="input-error">{t('sessions.create.duplicate')}</p>}

          <label htmlFor="sess-display" style={{ marginTop: '1rem', display: 'block' }}>
            Display Name <span style={{ fontWeight: 400, color: 'var(--text-muted, #6b7280)' }}>(optional)</span>
          </label>
          <input
            id="sess-display"
            type="text"
            placeholder="e.g. Customer Support"
            value={newDisplayName}
            onChange={e => setNewDisplayName(e.target.value)}
          />
          <p className="input-hint">Friendly label shown in the sidebar and session picker.</p>

          <label htmlFor="sess-phone" style={{ marginTop: '0.75rem', display: 'block' }}>
            Phone Number <span style={{ fontWeight: 400, color: 'var(--text-muted, #6b7280)' }}>(optional)</span>
          </label>
          <input
            id="sess-phone"
            type="tel"
            placeholder="e.g. 919876543210"
            value={newPhone}
            onChange={e => setNewPhone(e.target.value.replace(/[^0-9+]/g, ''))}
          />
          <p className="input-hint">Pre-fill if known; auto-populated when WhatsApp connects.</p>
        </Modal>
      )}

      {qrData && (
        <Modal
          open
          onClose={handleCloseQRModal}
          className="qr-modal"
          closeLabel={t('common.close')}
          title={
            <span className="modal-title">
              {pairingMode ? t('sessions.pairing.tabPhone') : t('sessions.qr.title')}
              <span className="session-name">{qrData.sessionName}</span>
            </span>
          }
        >
          <div style={{ textAlign: 'center' }}>
            {!pairingCode && (
              <div className="pairing-tabs" role="tablist">
                <button
                  role="tab"
                  aria-selected={!pairingMode}
                  className={`pairing-tab-btn ${!pairingMode ? 'active' : ''}`}
                  onClick={() => selectPairingTab(false)}
                >
                  {t('sessions.pairing.tabQr')}
                </button>
                <button
                  role="tab"
                  aria-selected={pairingMode}
                  className={`pairing-tab-btn ${pairingMode ? 'active' : ''}`}
                  onClick={() => selectPairingTab(true)}
                >
                  {t('sessions.pairing.tabPhone')}
                </button>
              </div>
            )}

            {!pairingMode ? (
              // QR Code Content
              qrData.qrCode ? (
                <>
                  <img src={qrData.qrCode} alt="QR" style={{ maxWidth: '280px', borderRadius: '12px' }} />
                  <div className="qr-instructions">
                    <p className="qr-step">
                      <Trans i18nKey="sessions.qr.step1" components={{ strong: <strong /> }} />
                    </p>
                    <p className="qr-step">
                      <Trans i18nKey="sessions.qr.step2" components={{ strong: <strong /> }} />
                    </p>
                    <p className="qr-step">
                      <Trans i18nKey="sessions.qr.step3" components={{ strong: <strong /> }} />
                    </p>
                  </div>
                  <p className="qr-auto-refresh">
                    <RefreshCw size={14} className="spin-slow" /> {t('sessions.qr.autoRefresh')}
                  </p>
                </>
              ) : (
                <div style={{ padding: '2rem' }}>
                  <Loader2 className="animate-spin" size={48} />
                  <p>{t('sessions.qr.generating')}</p>
                </div>
              )
            ) : (
              // Pairing Code Content
              <div className="pairing-container" role="tabpanel">
                {pairingError && <div className="pairing-error">{pairingError}</div>}

                {!pairingCode ? (
                  <div className="pairing-form">
                    <label htmlFor="pairing-phone" className="pairing-label">
                      {t('sessions.pairing.phoneLabel')}
                    </label>
                    <input
                      id="pairing-phone"
                      className="pairing-input"
                      type="tel"
                      inputMode="numeric"
                      maxLength={15}
                      placeholder={t('sessions.pairing.phonePlaceholder')}
                      value={phoneNumber}
                      onChange={e => setPhoneNumber(e.target.value.replace(/\D/g, ''))}
                      onKeyDown={e => e.key === 'Enter' && handleGeneratePairingCode()}
                    />
                    <p className="input-hint" style={{ marginBottom: '1.5rem' }}>
                      {t('sessions.pairing.phoneHint')}
                    </p>
                    <button
                      className="btn-primary"
                      onClick={handleGeneratePairingCode}
                      disabled={requestingPairing || !isValidPairingPhone(phoneNumber)}
                      style={{ width: '100%', justifyContent: 'center' }}
                    >
                      {requestingPairing ? (
                        <>
                          <Loader2 className="animate-spin" size={16} />
                          <span style={{ marginLeft: '0.5rem' }}>{t('sessions.pairing.generating')}</span>
                        </>
                      ) : (
                        t('sessions.pairing.generateButton')
                      )}
                    </button>
                  </div>
                ) : (
                  <>
                    <label style={{ display: 'block', fontWeight: 600, color: 'var(--text-secondary)' }}>
                      {t('sessions.pairing.codeLabel')}
                    </label>
                    <div className="pairing-code-display">
                      {pairingCode.substring(0, 4)} - {pairingCode.substring(4)}
                    </div>

                    <div className="qr-instructions">
                      <p className="pairing-instructions-title">{t('sessions.pairing.instructions')}</p>
                      <p className="qr-step">
                        <Trans i18nKey="sessions.pairing.step1" components={{ strong: <strong /> }} />
                      </p>
                      <p className="qr-step">
                        <Trans i18nKey="sessions.pairing.step2" components={{ strong: <strong /> }} />
                      </p>
                      <p className="qr-step">
                        <Trans i18nKey="sessions.pairing.step3" components={{ strong: <strong /> }} />
                      </p>
                      <p className="qr-step">
                        <Trans i18nKey="sessions.pairing.step4" components={{ strong: <strong /> }} />
                      </p>
                    </div>

                    <div style={{ marginTop: '1.5rem' }}>
                      <button className="btn-secondary" onClick={handleChangeNumber} style={{ width: '100%' }}>
                        {t('sessions.pairing.changeNumber')}
                      </button>
                    </div>

                    <p className="qr-auto-refresh">
                      <RefreshCw size={14} className="spin-slow" /> {t('sessions.pairing.waitingConnection')}
                    </p>
                  </>
                )}
              </div>
            )}
          </div>
        </Modal>
      )}

      {selectedSession && (
        <Modal
          open
          onClose={() => setSelectedSession(null)}
          title={t('sessions.details.title')}
          closeLabel={t('common.close')}
          footer={
            <button className="btn-secondary" onClick={() => setSelectedSession(null)}>
              {t('common.close')}
            </button>
          }
        >
          <div className="detail-grid">
            <div className="detail-item">
              <span className="detail-label">{t('sessions.details.name')}</span>
              <span className="detail-value">{selectedSessionDisplayName || selectedSession.name}</span>
            </div>
            <div className="detail-item">
              <span className="detail-label">{t('sessions.details.status')}</span>
              <span className={`status-badge ${selectedSession.status}`}>{formatStatus(selectedSession.status)}</span>
            </div>
            <div className="detail-item">
              <span className="detail-label">{t('sessions.details.sessionId')}</span>
              <span className="detail-value mono">{selectedSession.id}</span>
            </div>
            <div className="detail-item">
              <span className="detail-label">{t('sessions.details.phone')}</span>
              <span className="detail-value">{selectedSession.phone || t('sessions.details.phoneNone')}</span>
            </div>
            <div className="detail-item">
              <span className="detail-label">{t('sessions.details.created')}</span>
              <span className="detail-value">{new Date(selectedSession.createdAt).toLocaleString()}</span>
            </div>
            <div className="detail-item">
              <span className="detail-label">{t('sessions.details.lastActive')}</span>
              <span className="detail-value">
                {selectedSession.lastActive ? new Date(selectedSession.lastActive).toLocaleString() : t('common.never')}
              </span>
            </div>
            {sessionConfig && (
              <div className="detail-item detail-item-toggle">
                <div className="detail-toggle-row">
                  <span className="detail-label" id="auto-reject-calls-label">
                    {t('sessions.details.autoRejectCalls')}
                  </span>
                  <label className="toggle-switch">
                    <input
                      type="checkbox"
                      aria-labelledby="auto-reject-calls-label"
                      checked={sessionConfig.autoRejectCalls}
                      disabled={!canWrite || savingConfig}
                      onChange={e => void handleAutoRejectToggle(e.target.checked)}
                    />
                    <span className="toggle-slider"></span>
                  </label>
                </div>
                <small className="detail-hint">{t('sessions.details.autoRejectCallsHint')}</small>
              </div>
            )}
          </div>
        </Modal>
      )}

      {deleteConfirmId && (
        <Modal
          open
          onClose={() => setDeleteConfirmId(null)}
          title={t('sessions.delete.title')}
          className="confirm-modal"
          closeLabel={t('common.close')}
          footer={
            <>
              <button className="btn-secondary" onClick={() => setDeleteConfirmId(null)}>
                {t('common.cancel')}
              </button>
              <button className="btn-danger" onClick={() => handleDelete(deleteConfirmId)}>
                {t('common.delete')}
              </button>
            </>
          }
        >
          <p>
            <Trans
              i18nKey="sessions.delete.message"
              values={{ name: sessions.find(s => s.id === deleteConfirmId)?.name }}
              components={{ strong: <strong /> }}
            />
          </p>
          <p className="text-muted">{t('sessions.delete.warning')}</p>
        </Modal>
      )}

      {killConfirmId && (
        <Modal
          open
          onClose={() => setKillConfirmId(null)}
          title={t('sessions.forceKill.title')}
          className="confirm-modal"
          closeLabel={t('common.close')}
          footer={
            <>
              <button className="btn-secondary" onClick={() => setKillConfirmId(null)}>
                {t('common.cancel')}
              </button>
              <button className="btn-danger" onClick={() => handleForceKill(killConfirmId)}>
                {t('sessions.forceKill.confirm')}
              </button>
            </>
          }
        >
          <p>
            <Trans
              i18nKey="sessions.forceKill.message"
              values={{ name: sessions.find(s => s.id === killConfirmId)?.name }}
              components={{ strong: <strong /> }}
            />
          </p>
          <p className="text-muted">{t('sessions.forceKill.warning')}</p>
        </Modal>
      )}

      {unlinkConfirmId && (
        <Modal
          open
          onClose={() => setUnlinkConfirmId(null)}
          title={t('sessions.unlink.title')}
          className="confirm-modal"
          closeLabel={t('common.close')}
          footer={
            <>
              <button className="btn-secondary" onClick={() => setUnlinkConfirmId(null)}>
                {t('common.cancel')}
              </button>
              <button
                className="btn-danger"
                onClick={() => handleUnlink(unlinkConfirmId)}
                disabled={unlinkingId !== null}
              >
                {t('sessions.unlink.confirm')}
              </button>
            </>
          }
        >
          <p>
            <Trans
              i18nKey="sessions.unlink.message"
              values={{ name: sessions.find(s => s.id === unlinkConfirmId)?.name }}
              components={{ strong: <strong /> }}
            />
          </p>
          <p className="text-muted">{t('sessions.unlink.warning')}</p>
        </Modal>
      )}

      {syncSessionId && (
        <Modal
          open
          onClose={() => setSyncSessionId(null)}
          title={t('sessions.syncContacts.title')}
          closeLabel={t('common.close')}
          footer={
            <>
              <button className="btn-secondary" onClick={() => setSyncSessionId(null)} disabled={syncing}>
                {t('common.cancel')}
              </button>
              <button
                className="btn-primary"
                onClick={handleSyncContacts}
                disabled={
                  syncing ||
                  (syncLabelMode === 'existing' && !syncLabelId) ||
                  (syncLabelMode === 'new' && !syncNewLabelName.trim())
                }
              >
                {syncing ? <Loader2 className="animate-spin" size={16} /> : t('sessions.syncContacts.confirm')}
              </button>
            </>
          }
        >
          <p>
            <Trans
              i18nKey="sessions.syncContacts.message"
              values={{ name: sessions.find(s => s.id === syncSessionId)?.name }}
              components={{ strong: <strong /> }}
            />
          </p>

          <div className="sync-label-choice">
            <label>
              <input type="radio" name="sync-label-mode" checked={syncLabelMode === 'none'} onChange={() => setSyncLabelMode('none')} />
              {t('sessions.syncContacts.noLabel')}
            </label>
            <label>
              <input type="radio" name="sync-label-mode" checked={syncLabelMode === 'existing'} onChange={() => setSyncLabelMode('existing')} />
              {t('sessions.syncContacts.existingLabel')}
            </label>
            {syncLabelMode === 'existing' && (
              <div className="sync-label-detail">
                <CustomSelect
                  value={syncLabelId}
                  onChange={setSyncLabelId}
                  ariaLabel={t('sessions.syncContacts.existingLabel')}
                  options={crmLabels.map(l => ({ value: String(l.id), label: l.name }))}
                />
                {crmLabels.length === 0 && <p className="input-hint">{t('sessions.syncContacts.noLabelsYet')}</p>}
              </div>
            )}
            <label>
              <input type="radio" name="sync-label-mode" checked={syncLabelMode === 'new'} onChange={() => setSyncLabelMode('new')} />
              {t('sessions.syncContacts.newLabel')}
            </label>
            {syncLabelMode === 'new' && (
              <input
                type="text"
                className="sync-label-detail"
                placeholder={t('sessions.syncContacts.newLabelPlaceholder')}
                value={syncNewLabelName}
                onChange={e => setSyncNewLabelName(e.target.value)}
                maxLength={60}
              />
            )}
          </div>
        </Modal>
      )}

      {scheduleSessionId && (
        <Modal
          open
          onClose={() => setScheduleSessionId(null)}
          title={t('sessions.aiSchedule.title', { name: sessions.find(s => s.id === scheduleSessionId)?.name })}
          closeLabel={t('common.close')}
          footer={
            <button className="btn-secondary" onClick={() => setScheduleSessionId(null)}>
              {t('common.close')}
            </button>
          }
        >
          <p className="text-muted" style={{ marginBottom: '1rem' }}>{t('sessions.aiSchedule.description')}</p>
          <AiScheduleSection
            channel="wa_chat"
            only={sessions.find(s => s.id === scheduleSessionId)?.name ?? null}
            emptyText={t('sessions.aiSchedule.emptyText')}
          />
        </Modal>
      )}

      <div className="sessions-grid">
        {filteredSessions.length === 0 ? (
          <div className="empty-state">
            <QrCode size={48} />
            <h3>{t('sessions.empty.title')}</h3>
            <p>{t('sessions.empty.description')}</p>
          </div>
        ) : (
          filteredSessions.map(session => (
            <div key={session.id} className="session-card">
              <div className="card-header">
                <h3 title={session.name}>{session.name}</h3>
                <span className={`status-pill ${session.status}`}>{formatStatus(session.status)}</span>
              </div>

              {session.status === 'initializing' || session.status === 'qr_ready' ? (
                <div className="qr-placeholder">
                  <QrCode size={80} className="qr-icon" />
                  <p>{session.status === 'qr_ready' ? t('sessions.qr.scanToConnect') : t('sessions.qr.preparing')}</p>
                  <button
                    className="btn-sm"
                    onClick={() => handleShowQR(session.id)}
                    disabled={session.status !== 'qr_ready'}
                  >
                    {session.status === 'qr_ready' ? t('sessions.qr.showQr') : t('sessions.qr.loading')}
                  </button>
                </div>
              ) : (
                <div className="session-info">
                  <div className="info-row">
                    <span className="info-label">{t('sessions.card.phone')}</span>
                    <span className="info-value">{session.phone || '—'}</span>
                  </div>
                  <div className="info-row">
                    <span className="info-label">{t('sessions.card.sessionId')}</span>
                    <span className="info-value mono">{session.id.substring(0, 12)}</span>
                  </div>
                  <div className="info-row">
                    <span className="info-label">{t('sessions.card.lastActive')}</span>
                    <span className="info-value">{formatLastActive(session.lastActive)}</span>
                  </div>
                  {(session.status === 'failed' || session.status === 'action_required') && session.lastError ? (
                    <div className="info-row session-error">
                      <span className="info-label">{t('sessions.card.error')}</span>
                      <span className="info-value error-text" title={session.lastError}>
                        {session.lastError}
                      </span>
                    </div>
                  ) : null}
                  {/* Not gated on status, unlike the error above: a reachout timelock applies to a
                      session that is perfectly `ready`, and hiding it behind a status would make it
                      invisible exactly when the operator needs it. */}
                  {session.restriction ? (
                    <div className="info-row session-restriction">
                      <span className="info-label">{t('sessions.card.restriction')}</span>
                      <span className="info-value restriction-text" title={restrictionTitle(session.restriction, t)}>
                        {t(`sessions.restriction.${session.restriction.kind}`)}
                      </span>
                    </div>
                  ) : null}
                </div>
              )}

              <div className="card-actions">
                <button className="btn-action" onClick={() => setSelectedSession(session)}>
                  <Eye size={16} />
                  {t('sessions.actions.view')}
                </button>
                {canWrite && (
                  <button className="btn-action" onClick={() => openSyncModal(session.id)}>
                    <Users size={16} />
                    {t('sessions.actions.syncContacts')}
                  </button>
                )}
                {canWrite && (
                  <button className="btn-action" onClick={() => setScheduleSessionId(session.id)}>
                    <Clock size={16} />
                    {t('sessions.actions.aiSchedule')}
                  </button>
                )}
                {canWrite && isSessionStarted(session) ? (
                  <button className="btn-action" onClick={() => handleStop(session.id)}>
                    <Square size={16} />
                    {t('sessions.actions.stop')}
                  </button>
                ) : canWrite && (session.status === 'created' || session.status === 'disconnected') ? (
                  <button className="btn-action" onClick={() => handleStart(session.id)}>
                    <Play size={16} />
                    {t('sessions.actions.start')}
                  </button>
                ) : canWrite ? (
                  <button className="btn-action" onClick={() => handleStart(session.id)}>
                    <RefreshCw size={16} />
                    {t('sessions.actions.reconnect')}
                  </button>
                ) : null}
                {canUnlinkSession(session, canWrite) && (
                  <button className="btn-action danger" onClick={() => setUnlinkConfirmId(session.id)}>
                    <Unlink size={16} />
                    {t('sessions.actions.unlink')}
                  </button>
                )}
                {canWrite && (
                  <button className="btn-action danger" onClick={() => setDeleteConfirmId(session.id)}>
                    <Trash2 size={16} />
                    {t('sessions.actions.delete')}
                  </button>
                )}
                {canForceKillSession(session, canWrite) && (
                  <button className="btn-action danger" onClick={() => setKillConfirmId(session.id)}>
                    <Skull size={16} />
                    {t('sessions.actions.killStuck')}
                  </button>
                )}
              </div>
            </div>
          ))
        )}
      </div>
    </div>
  );
}
