import { useState, useRef, useCallback, useEffect } from 'react'
import {
  Upload, FolderPlus, Trash2, Pencil, Copy, Loader2,
  Image, Film, Music, FileText, FolderOpen, Folder, Lock, Globe, X,
  Check, ChevronDown, MoreVertical, FolderInput, CopyPlus,
} from 'lucide-react'
import api from '@/api/client'
import { useAppSelector, usePermission } from '@/store'
import { fmt } from '@/utils'
import toast from 'react-hot-toast'
import { useMediaGate } from '@/hooks/useMediaGate'
import FolderTree from './FolderTree'
import { buildTree, canHaveChildren, pathTo, moveTargets } from './folderTreeUtils'

// ── Types ──────────────────────────────────────────────────────────────────────

const ALL_ROLES = [
  { value: 'owner',      label: 'Owner' },
  { value: 'admin',      label: 'Admin' },
  { value: 'team_lead',  label: 'Team Lead' },
  { value: 'counsellor', label: 'Staff member' },
  { value: 'viewer',     label: 'Viewer' },
] as const

type Role = typeof ALL_ROLES[number]['value']

interface MediaFolder {
  id: number
  name: string
  slug: string
  permissions: Role[] | null
  is_system: boolean
  parent_id?: number | null      // a sub-folder of …  (Team chat → one folder per conversation)
  team_chat_id?: number | null
  file_count: number
  created_at: string
}

interface StorageInfo {
  used_mb: number; limit_mb: number; percent?: number; near_limit?: boolean; full?: boolean
  breakdown?: { library: { mb: number; files: number }; team_chat: { mb: number; count: number; photos: number; videos: number; voice: number; files: number } }
}

interface MediaFile {
  id: number
  folder_id: number | null
  display_name: string | null
  original_name: string
  url: string
  mime_type: string | null
  size: number
  created_at: string
  uploader?: { id: number; name: string } | null
}

// ── Helpers ───────────────────────────────────────────────────────────────────

const MIME_ICON: Record<string, { icon: string; color: string }> = {
  image:    { icon: '🖼️', color: '#818cf8' },
  video:    { icon: '🎬', color: '#f472b6' },
  audio:    { icon: '🎵', color: '#34d399' },
  document: { icon: '📄', color: '#fb923c' },
}

function mimeGroup(mime: string | null): keyof typeof MIME_ICON {
  if (!mime) return 'document'
  if (mime.startsWith('image/')) return 'image'
  if (mime.startsWith('video/')) return 'video'
  if (mime.startsWith('audio/')) return 'audio'
  return 'document'
}

function FolderIcon({ folder, active }: { folder: MediaFolder; active: boolean }) {
  const Icon = active ? FolderOpen : Folder
  return (
    <Icon size={16} style={{ color: active ? '#6366f1' : '#9ca3af', flexShrink: 0 }} />
  )
}

function SystemFolderIcon({ slug }: { slug: string }) {
  if (slug === 'images')    return <Image  size={15} style={{ color: '#818cf8' }} />
  if (slug === 'videos')    return <Film   size={15} style={{ color: '#f472b6' }} />
  if (slug === 'audio')     return <Music  size={15} style={{ color: '#34d399' }} />
  return                           <FileText size={15} style={{margin: '0 auto 12px ' , color: '#fb923c' }} />
}

function formatBytes(b: number): string {
  if (b < 1024)        return `${b} B`
  if (b < 1048576)     return `${(b / 1024).toFixed(1)} KB`
  if (b < 1073741824)  return `${(b / 1048576).toFixed(1)} MB`
  return `${(b / 1073741824).toFixed(2)} GB`
}

// ── Folder-create / edit modal ─────────────────────────────────────────────────

interface FolderModalProps {
  editing?: MediaFolder | null
  /** create the new folder INSIDE this one */
  parent?: { id: number; name: string } | null
  /** every folder — the Location list when editing offers the ones this folder can move into */
  allFolders?: MediaFolder[]
  onClose: () => void
  onSaved: () => void
}

function FolderModal({ editing, parent, allFolders = [], onClose, onSaved }: FolderModalProps) {
  const [name, setName]               = useState(editing?.name ?? '')
  const [permissions, setPermissions] = useState<Role[]>(editing?.permissions ?? [])
  const [saving, setSaving]           = useState(false)
  const [allAccess, setAllAccess]     = useState(!(editing?.permissions?.length))
  const [location, setLocation]       = useState<string>(editing?.parent_id ? String(editing.parent_id) : '')   // '' = top level
  const targets                       = editing ? moveTargets(allFolders, editing) : []

  const toggleRole = (r: Role) =>
    setPermissions(prev => prev.includes(r) ? prev.filter(x => x !== r) : [...prev, r])

  const handleSave = async () => {
    if (!name.trim()) return
    setSaving(true)
    try {
      const payload = {
        name: name.trim(),
        permissions: allAccess ? null : permissions.length ? permissions : null,
        ...(!editing && parent ? { parent_id: parent.id } : {}),
        // only sent when the folder was actually moved
        ...(editing && location !== (editing.parent_id ? String(editing.parent_id) : '') ? { parent_id: location ? Number(location) : null } : {}),
      }
      if (editing) {
        await api.patch(`/media-library/folders/${editing.id}`, payload)
        toast.success('Folder updated.')
      } else {
        await api.post('/media-library/folders', payload)
        toast.success('Folder created.')
      }
      onSaved()
      onClose()
    } catch (e: any) {
      toast.error(e?.response?.data?.message ?? 'Failed to save folder.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.4)', zIndex: 50, display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
      <div style={{ background: '#fff', borderRadius: 16, padding: 24, width: 400, boxShadow: '0 20px 60px rgba(0,0,0,0.15)' }}>
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 20 }}>
          <h3 style={{ fontWeight: 700, fontSize: 16, margin: 0 }}>{editing ? 'Edit Folder' : parent ? 'New folder inside' : 'New Folder'}{!editing && parent && <span style={{ color: '#6366f1' }}> “{parent.name}”</span>}</h3>
          <button onClick={onClose} style={{ background: 'none', border: 'none', cursor: 'pointer', color: '#9ca3af' }}><X size={18} /></button>
        </div>

        {/* Name */}
        <div style={{ marginBottom: 16 }}>
          <label style={{ fontSize: 13, fontWeight: 600, color: '#374151', display: 'block', marginBottom: 6 }}>Folder name *</label>
          <input
            value={name}
            onChange={e => setName(e.target.value)}
            placeholder="e.g. Product Brochures"
            autoFocus
            style={{ width: '100%', padding: '9px 12px', border: '1px solid #e5e7eb', borderRadius: 8, fontSize: 14, boxSizing: 'border-box' }}
          />
        </div>

        {/* Location — move this folder into another one */}
        {editing && !editing.is_system && (
          <div style={{ marginBottom: 16 }}>
            <label htmlFor="folder-location" style={{ fontSize: 13, fontWeight: 600, color: '#374151', display: 'block', marginBottom: 6 }}>Location</label>
            <select id="folder-location" value={location} onChange={e => setLocation(e.target.value)}
              style={{ width: '100%', padding: '9px 12px', border: '1px solid #e5e7eb', borderRadius: 8, fontSize: 14, boxSizing: 'border-box', background: '#fff' }}>
              <option value="">Top level</option>
              {targets.map(({ folder: f, depth }) => <option key={f.id} value={f.id}>{'\u00A0\u00A0'.repeat(depth - 1)}{f.name}</option>)}
            </select>
          </div>
        )}

        {/* Access permissions */}
        <div style={{ marginBottom: 20 }}>
          <label style={{ fontSize: 13, fontWeight: 600, color: '#374151', display: 'block', marginBottom: 8 }}>Access permissions</label>

          {/* All-access toggle */}
          <label style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '8px 0', cursor: 'pointer', marginBottom: 8 }}>
            <input
              type="radio"
              checked={allAccess}
              onChange={() => { setAllAccess(true); setPermissions([]) }}
            />
            <div style={{ display: 'flex', flexDirection: 'column' }}>
              <span style={{ fontSize: 13, fontWeight: 500, display: 'flex', alignItems: 'center', gap: 6 }}>
                <Globe size={13} color="#6b7280" /> All roles (public)
              </span>
              <span style={{ fontSize: 11, color: '#9ca3af' }}>Everyone in the company can see this folder</span>
            </div>
          </label>

          <label style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '8px 0', cursor: 'pointer', marginBottom: 10 }}>
            <input
              type="radio"
              checked={!allAccess}
              onChange={() => setAllAccess(false)}
            />
            <div style={{ display: 'flex', flexDirection: 'column' }}>
              <span style={{ fontSize: 13, fontWeight: 500, display: 'flex', alignItems: 'center', gap: 6 }}>
                <Lock size={13} color="#6366f1" /> Restricted access
              </span>
              <span style={{ fontSize: 11, color: '#9ca3af' }}>Only selected roles can see this folder</span>
            </div>
          </label>

          {/* Role checkboxes */}
          {!allAccess && (
            <div style={{ border: '1px solid #e5e7eb', borderRadius: 8, overflow: 'hidden' }}>
              {ALL_ROLES.map(r => (
                <label key={r.value} style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '9px 12px', cursor: 'pointer', borderBottom: '1px solid #f3f4f6', background: permissions.includes(r.value) ? '#eef2ff' : '#fff' }}>
                  <input
                    type="checkbox"
                    checked={permissions.includes(r.value)}
                    onChange={() => toggleRole(r.value)}
                    style={{ accentColor: '#6366f1' }}
                  />
                  <span style={{ fontSize: 13, color: permissions.includes(r.value) ? '#4338ca' : '#374151', fontWeight: permissions.includes(r.value) ? 500 : 400 }}>
                    {r.label}
                  </span>
                </label>
              ))}
            </div>
          )}
          {!allAccess && permissions.length === 0 && (
            <p style={{ fontSize: 12, color: '#ef4444', marginTop: 6 }}>Select at least one role.</p>
          )}
        </div>

        <div style={{ display: 'flex', gap: 10, justifyContent: 'flex-end' }}>
          <button onClick={onClose}
            style={{ padding: '8px 18px', border: '1px solid #e5e7eb', borderRadius: 8, background: '#fff', fontSize: 13, cursor: 'pointer', color: '#374151' }}>
            Cancel
          </button>
          <button onClick={handleSave} disabled={saving || !name.trim() || (!allAccess && permissions.length === 0)}
            style={{ padding: '8px 18px', background: '#6366f1', color: '#fff', borderRadius: 8, border: 'none', fontSize: 13, fontWeight: 600, cursor: 'pointer', display: 'flex', alignItems: 'center', gap: 6, opacity: (saving || !name.trim()) ? 0.6 : 1 }}>
            {saving ? <Loader2 size={14} className="animate-spin" /> : <Check size={14} />}
            {editing ? 'Save Changes' : 'Create Folder'}
          </button>
        </div>
      </div>
    </div>
  )
}

// ── Folder picker modal (copy / move) ─────────────────────────────────────────

interface FolderPickerModalProps {
  title: string
  folders: MediaFolder[]
  onClose: () => void
  onConfirm: (folderId: number | null) => Promise<void>
}

function FolderPickerModal({ title, folders, onClose, onConfirm }: FolderPickerModalProps) {
  const [selectedId, setSelectedId] = useState<number | null>(null)
  const [saving, setSaving]         = useState(false)

  const handleConfirm = async () => {
    setSaving(true)
    try {
      await onConfirm(selectedId)
      onClose()
    } finally {
      setSaving(false)
    }
  }

  return (
    <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.4)', zIndex: 60, display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
      <div style={{ background: '#fff', borderRadius: 16, padding: 24, width: 380, boxShadow: '0 20px 60px rgba(0,0,0,0.15)', maxHeight: '80vh', display: 'flex', flexDirection: 'column' }}>
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 16 }}>
          <h3 style={{ fontWeight: 700, fontSize: 15, margin: 0 }}>{title}</h3>
          <button onClick={onClose} style={{ background: 'none', border: 'none', cursor: 'pointer', color: '#9ca3af' }}><X size={18} /></button>
        </div>

        <div style={{ overflowY: 'auto', flex: 1, border: '1px solid #e5e7eb', borderRadius: 8 }}>
          {/* Uncategorised option */}
          <label style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '10px 12px', cursor: 'pointer', borderBottom: '1px solid #f3f4f6', background: selectedId === null ? '#eef2ff' : '#fff' }}>
            <input
              type="radio"
              name="folder-pick"
              checked={selectedId === null}
              onChange={() => setSelectedId(null)}
              style={{ accentColor: '#6366f1' }}
            />
            <FolderOpen size={15} style={{ color: '#9ca3af', flexShrink: 0 }} />
            <span style={{ fontSize: 13, color: selectedId === null ? '#4338ca' : '#374151', fontWeight: selectedId === null ? 600 : 400 }}>
              Uncategorised
            </span>
          </label>

          {folders.map(folder => (
            <label key={folder.id} style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '10px 12px', cursor: 'pointer', borderBottom: '1px solid #f3f4f6', background: selectedId === folder.id ? '#eef2ff' : '#fff' }}>
              <input
                type="radio"
                name="folder-pick"
                checked={selectedId === folder.id}
                onChange={() => setSelectedId(folder.id)}
                style={{ accentColor: '#6366f1' }}
              />
              <Folder size={15} style={{ color: '#9ca3af', flexShrink: 0 }} />
              <span style={{ fontSize: 13, color: selectedId === folder.id ? '#4338ca' : '#374151', fontWeight: selectedId === folder.id ? 600 : 400, flex: 1 }}>
                {folder.name}
              </span>
              {folder.permissions && folder.permissions.length > 0 && (
                <Lock size={10} style={{ color: '#6366f1' }} />
              )}
            </label>
          ))}

          {folders.length === 0 && (
            <div style={{ padding: '20px 12px', textAlign: 'center', fontSize: 13, color: '#9ca3af' }}>
              No folders found.
            </div>
          )}
        </div>

        <div style={{ display: 'flex', gap: 10, justifyContent: 'flex-end', marginTop: 16 }}>
          <button onClick={onClose}
            style={{ padding: '8px 18px', border: '1px solid #e5e7eb', borderRadius: 8, background: '#fff', fontSize: 13, cursor: 'pointer', color: '#374151' }}>
            Cancel
          </button>
          <button onClick={handleConfirm} disabled={saving}
            style={{ padding: '8px 18px', background: '#6366f1', color: '#fff', borderRadius: 8, border: 'none', fontSize: 13, fontWeight: 600, cursor: saving ? 'not-allowed' : 'pointer', display: 'flex', alignItems: 'center', gap: 6, opacity: saving ? 0.6 : 1 }}>
            {saving ? <Loader2 size={14} className="animate-spin" /> : <Check size={14} />}
            Confirm
          </button>
        </div>
      </div>
    </div>
  )
}

// ── Main page ─────────────────────────────────────────────────────────────────

export default function WaMediaLibrary({ scope }: { scope?: 'wa-chat' } = {}) {
  const { gate, cropModal } = useMediaGate()
  const user       = useAppSelector(s => s.auth.user)
  // Role names are stored capitalised ("Admin", "Manager") and superadmin is
  // platform-level — compare case-insensitively so folder management actually
  // shows for company admins.
  // const isAdmin    = ['owner', 'admin', 'manager', 'superadmin','super admin','company admin','company']
  //   .includes((user?.role?.name ?? user?.role?.label ?? '').toLowerCase())

  const [folders,        setFolders]        = useState<MediaFolder[]>([])
  const [files,          setFiles]          = useState<MediaFile[]>([])
  const [activeFolderId, setActiveFolderId] = useState<number | null>(null)
  const [loading,        setLoading]        = useState(true)
  const [filesLoading,   setFilesLoading]   = useState(false)
  const [uploading,      setUploading]      = useState(false)
  const [showFolderModal,setShowFolderModal]= useState(false)
  const [newFolderParent, setNewFolderParent] = useState<{ id: number; name: string } | null>(null)   // set → the folder being created goes inside this one
  const startedInScope = useRef(false)
  const [editingFolder,  setEditingFolder]  = useState<MediaFolder | null>(null)
  const [renaming,       setRenaming]       = useState<{ id: number; name: string } | null>(null)
  const [deleteConfirm,  setDeleteConfirm]  = useState<{ type: 'file' | 'folder'; id: number; name: string } | null>(null)
  const [contextMenu,    setContextMenu]    = useState<{ fileId: number } | null>(null)
  const [folderPicker,   setFolderPicker]   = useState<{ fileId: number; mode: 'copy' | 'move' } | null>(null)
  const [storage,        setStorage]        = useState<StorageInfo>({ used_mb: 0, limit_mb: 500 })
  // Multi-select: ids of files ticked for a bulk move / copy / delete.
  const [selected,       setSelected]       = useState<Set<number>>(new Set())
  const [bulkPicker,     setBulkPicker]     = useState<'copy' | 'move' | null>(null)
  const [bulkDeleteOpen, setBulkDeleteOpen] = useState(false)
  const [bulkBusy,       setBulkBusy]       = useState(false)

  const MAX_FILE_MB = 100

  const fileInputRef = useRef<HTMLInputElement>(null)

  const loadFolders = useCallback(async () => {
    try {
      const res = await api.get('/media-library/folders')
      const list: MediaFolder[] = res.data?.data ?? []
      setFolders(list)
      // the WA Chat version of the page opens on the WA Chat folder
      if (scope === 'wa-chat' && !startedInScope.current) {
        startedInScope.current = true
        const root = list.find(f => f.slug === 'wa-chat')
        if (root) setActiveFolderId(root.id)
      }
    } catch { /* silent */ }
  }, [])

  const loadFiles = useCallback(async (folderId: number | null) => {
    setFilesLoading(true)
    try {
      const url = folderId ? `/media-library?folder_id=${folderId}` : '/media-library'
      const res = await api.get(url)
      const raw = res.data?.data ?? {}
      // response is either array or object grouped by folder key
      const arr: MediaFile[] = Array.isArray(raw)
        ? raw
        : Object.values(raw as Record<string, MediaFile[]>).flat()
      setFiles(arr)
      if (res.data?.storage) setStorage(res.data.storage)
    } catch { setFiles([]) } finally { setFilesLoading(false) }
  }, [])

  useEffect(() => {
    setLoading(true)
    loadFolders().finally(() => setLoading(false))
  }, [loadFolders])

  useEffect(() => {
    loadFiles(activeFolderId)
  }, [activeFolderId, loadFiles])

  // Drop any selection when the folder changes — the ids no longer apply.
  useEffect(() => { setSelected(new Set()) }, [activeFolderId])

  const toggleSelect = (id: number) => setSelected(prev => {
    const next = new Set(prev)
    if (next.has(id)) next.delete(id)
    else next.add(id)
    return next
  })
  const clearSelection = () => setSelected(new Set())
  const allSelected = files.length > 0 && files.every(f => selected.has(f.id))
  const toggleSelectAll = () =>
    setSelected(allSelected ? new Set() : new Set(files.map(f => f.id)))

  const handleBulkDelete = async () => {
    const ids = [...selected]
    setBulkBusy(true)
    try {
      const res = await api.post('/media-library/bulk/delete', { ids })
      if (res.data?.storage) setStorage(res.data.storage)
      toast.success(res.data?.message ?? 'Files deleted.')
      setFiles(prev => prev.filter(f => !selected.has(f.id)))
      clearSelection()
      await loadFolders()
    } catch (e: any) {
      toast.error(e?.response?.data?.message ?? 'Delete failed.')
    } finally {
      setBulkBusy(false)
      setBulkDeleteOpen(false)
    }
  }

  const handleBulkCopy = async (folderId: number | null) => {
    try {
      const res = await api.post('/media-library/bulk/copy', { ids: [...selected], folder_id: folderId })
      if (res.data?.storage) setStorage(res.data.storage)
      toast.success(res.data?.message ?? 'Files copied.')
      clearSelection()
      await loadFiles(activeFolderId)
      await loadFolders()
    } catch (e: any) {
      toast.error(e?.response?.data?.message ?? 'Copy failed.')
      throw e
    }
  }

  const handleBulkMove = async (folderId: number | null) => {
    try {
      const res = await api.post('/media-library/bulk/move', { ids: [...selected], folder_id: folderId })
      toast.success(res.data?.message ?? 'Files moved.')
      clearSelection()
      await loadFiles(activeFolderId)
      await loadFolders()
    } catch (e: any) {
      toast.error(e?.response?.data?.message ?? 'Move failed.')
      throw e
    }
  }

  const handleUpload = async (e: React.ChangeEvent<HTMLInputElement>) => {
    const picked = e.target.files?.[0]
    if (!picked) return
    e.target.value = ''
    const file = await gate(picked, 'library')
    if (!file) return

    const fileMb    = file.size / 1048576
    const remaining = storage.limit_mb - storage.used_mb
    if (fileMb > MAX_FILE_MB) {
      toast.error(`"${file.name}" is ${fileMb.toFixed(1)} MB — over the ${MAX_FILE_MB} MB per-file limit.`)
      return
    }
    if (fileMb > remaining) {
      toast.error(`Not enough storage: ${remaining.toFixed(1)} MB free, file is ${fileMb.toFixed(1)} MB. Delete files or raise the limit.`)
      return
    }

    setUploading(true)
    try {
      const fd = new FormData()
      fd.append('file', file)
      if (activeFolderId) fd.append('folder_id', String(activeFolderId))
      const res = await api.post('/media-library/upload', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      if (res.data?.storage) setStorage(res.data.storage)
      toast.success('File uploaded.')
      await loadFiles(activeFolderId)
      await loadFolders()
    } catch (e: any) {
      toast.error(e?.response?.data?.message ?? 'Upload failed.')
    } finally { setUploading(false) }
  }

  const handleDeleteFile = async (id: number) => {
    try {
      const res = await api.delete(`/media-library/${id}`)
      if (res.data?.storage) setStorage(res.data.storage)
      toast.success('File deleted.')
      setFiles(prev => prev.filter(f => f.id !== id))
      await loadFolders()
    } catch { toast.error('Delete failed.') }
    setDeleteConfirm(null)
  }

  const handleDeleteFolder = async (id: number) => {
    try {
      await api.delete(`/media-library/folders/${id}`)
      toast.success('Folder deleted. Files moved to uncategorised.')
      if (activeFolderId === id) setActiveFolderId(null)
      await loadFolders()
      await loadFiles(null)
    } catch (e: any) {
      toast.error(e?.response?.data?.message ?? 'Delete failed.')
    }
    setDeleteConfirm(null)
  }

  const handleRename = async () => {
    if (!renaming || !renaming.name.trim()) return
    try {
      await api.patch(`/media-library/${renaming.id}/rename`, { name: renaming.name.trim() })
      toast.success('Renamed.')
      setFiles(prev => prev.map(f => f.id === renaming.id ? { ...f, display_name: renaming.name } : f))
    } catch { toast.error('Rename failed.') }
    setRenaming(null)
  }

  const copyUrl = (url: string) => {
    navigator.clipboard.writeText(url).then(() => toast.success('URL copied.'))
  }

  // Close context menu when clicking elsewhere
  useEffect(() => {
    if (!contextMenu) return
    const handler = () => setContextMenu(null)
    document.addEventListener('click', handler)
    return () => document.removeEventListener('click', handler)
  }, [contextMenu])

  const handleCopyToFolder = async (fileId: number, folderId: number | null) => {
    try {
      const res = await api.post(`/media-library/${fileId}/copy`, { folder_id: folderId })
      if (res.data?.storage) setStorage(res.data.storage)
      toast.success('File copied.')
      await loadFiles(activeFolderId)
      await loadFolders()
    } catch (e: any) {
      toast.error(e?.response?.data?.message ?? 'Copy failed.')
      throw e
    }
  }

  const handleMoveToFolder = async (fileId: number, folderId: number | null) => {
    try {
      await api.patch(`/media-library/${fileId}/move`, { folder_id: folderId })
      toast.success('File moved.')
      await loadFiles(activeFolderId)
      await loadFolders()
    } catch (e: any) {
      toast.error(e?.response?.data?.message ?? 'Move failed.')
      throw e
    }
  }

  const activeFolder = folders.find(f => f.id === activeFolderId)
  const usedMb       = storage.used_mb
  const limitMb      = storage.limit_mb
  const usagePct     = limitMb > 0 ? Math.min(100, Math.round((usedMb / limitMb) * 100)) : 0

  const tree          = buildTree(folders)
  const systemRoots   = tree.filter(n => n.folder.is_system)
  const customRoots   = tree.filter(n => !n.folder.is_system)
  const folderPath    = pathTo(folders, activeFolderId)
  const activeDepth    = folderPath.length
  const chatMb        = storage.breakdown?.team_chat.mb ?? 0

  if (loading) return (
    <div style={{ margin: '-24px', display: 'flex', justifyContent: 'center', alignItems: 'center', height: 'calc(100vh - 52px)' }}>
      <Loader2 className="animate-spin" size={32} color="#6366f1" />
    </div>
  )

  return (
    // -mx-6 -my-6 breaks out of DashboardLayout's p-6 so we get full-bleed two-panel layout
    <div style={{ margin: '-24px', display: 'flex', height: 'calc(100vh - 52px)', overflow: 'hidden' }}>
      {cropModal}

      {/* ── Left sidebar: Folder tree ────────────────────────────── */}
      <div style={{ width: 240, flexShrink: 0, borderRight: '1px solid #e5e7eb', display: 'flex', flexDirection: 'column', background: '#fafafa' }}>

        {/* Header */}
        <div style={{ padding: '16px 16px 8px', borderBottom: '1px solid #e5e7eb' }}>
          <div style={{ fontWeight: 700, fontSize: 14, color: '#111827', marginBottom: 4 }}>Media Library</div>
          <div style={{ fontSize: 11, color: '#9ca3af' }}>{files.length} file{files.length !== 1 ? 's' : ''} · {formatBytes(usedMb * 1048576)} used</div>
        </div>

        {/* Storage gauge */}
        <div style={{ padding: '10px 16px', borderBottom: '1px solid #e5e7eb' }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 11, color: '#6b7280', marginBottom: 4 }}>
            <span>Storage</span>
            <span>{usedMb.toFixed(1)} / {limitMb} MB</span>
          </div>
          <div style={{ height: 4, background: '#e5e7eb', borderRadius: 4, overflow: 'hidden' }}>
            <div style={{ height: '100%', background: usagePct > 90 ? '#ef4444' : usagePct > 70 ? '#f59e0b' : '#6366f1', width: `${usagePct}%`, borderRadius: 4 }} />
          </div>
          {usagePct >= 90 && <div style={{ fontSize: 10, color: '#dc2626', marginTop: 4 }}>{storage.full ? 'Storage is full — uploads and team chat files are blocked.' : 'Almost full — free up space or buy more storage.'}</div>}
          {storage.breakdown && (
            <div style={{ fontSize: 10, color: '#9ca3af', marginTop: 4, lineHeight: 1.5 }}>
              Library files {storage.breakdown.library.mb.toFixed(1)} MB
              {chatMb > 0 && <><br />Team chat {chatMb.toFixed(1)} MB <span title="photos / videos / voice notes / documents">({storage.breakdown.team_chat.photos.toFixed(1)} photos · {storage.breakdown.team_chat.videos.toFixed(1)} video · {storage.breakdown.team_chat.voice.toFixed(1)} voice · {storage.breakdown.team_chat.files.toFixed(1)} docs)</span></>}
            </div>
          )}
        </div>

        {/* All Files shortcut */}
        <button
          onClick={() => setActiveFolderId(null)}
          style={{ display: 'flex', alignItems: 'center', gap: 8, padding: '10px 16px', background: activeFolderId === null ? '#eef2ff' : 'none', border: 'none', cursor: 'pointer', textAlign: 'left', color: activeFolderId === null ? '#4338ca' : '#374151', fontWeight: activeFolderId === null ? 600 : 400, fontSize: 13 }}>
          <FolderOpen size={15} style={{ color: activeFolderId === null ? '#6366f1' : '#9ca3af' }} />
          All Files
        </button>

        {/* Folders — system ones first, then yours; folders can contain folders */}
        <div style={{ flex: 1, overflowY: 'auto' }}>
          {systemRoots.length > 0 && (
            <div>
              <div style={{ padding: '8px 16px 4px', fontSize: 10, fontWeight: 700, color: '#9ca3af', textTransform: 'uppercase', letterSpacing: '0.08em' }}>Auto-sorted</div>
              <FolderTree nodes={systemRoots} all={folders} activeId={activeFolderId} onSelect={setActiveFolderId}
                onEdit={f => { setEditingFolder(f); setNewFolderParent(null); setShowFolderModal(true) }}
                onDelete={f => setDeleteConfirm({ type: 'folder', id: f.id, name: f.name })}
                onAddInside={f => { setEditingFolder(null); setNewFolderParent({ id: f.id, name: f.name }); setShowFolderModal(true) }} />
            </div>
          )}
          {customRoots.length > 0 && (
            <div style={{ marginTop: 8 }}>
              <div style={{ padding: '8px 16px 4px', fontSize: 10, fontWeight: 700, color: '#9ca3af', textTransform: 'uppercase', letterSpacing: '0.08em' }}>My Folders</div>
              <FolderTree nodes={customRoots} all={folders} activeId={activeFolderId} onSelect={setActiveFolderId}
                onEdit={f => { setEditingFolder(f); setNewFolderParent(null); setShowFolderModal(true) }}
                onDelete={f => setDeleteConfirm({ type: 'folder', id: f.id, name: f.name })}
                onAddInside={f => { setEditingFolder(null); setNewFolderParent({ id: f.id, name: f.name }); setShowFolderModal(true) }} />
            </div>
          )}
        </div>

        {/* New Folder button */}
        {/* {isAdmin && ( */}
          <div style={{ padding: 12, borderTop: '1px solid #e5e7eb' }}>
            <button
              onClick={() => { setEditingFolder(null); setNewFolderParent(null); setShowFolderModal(true) }}
              style={{ width: '100%', display: 'flex', alignItems: 'center', justifyContent: 'center', gap: 6, padding: '8px', background: '#eef2ff', color: '#4338ca', border: '1px dashed #818cf8', borderRadius: 8, cursor: 'pointer', fontSize: 12, fontWeight: 600 }}>
              <FolderPlus size={14} /> New Folder
            </button>
          </div>
         {/* )} */}
      </div>

      {/* ── Main content ─────────────────────────────────────────── */}
      <div style={{ flex: 1, display: 'flex', flexDirection: 'column', overflow: 'hidden' }}>

        {/* Toolbar */}
        <div style={{ display: 'flex', alignItems: 'center', gap: 12, padding: '12px 20px', borderBottom: '1px solid #e5e7eb', background: '#fff' }}>
          <div style={{ flex: 1 }}>
            <h2 style={{ margin: 0, fontSize: 14, fontWeight: 700, color: '#111827' }}>
              <span style={{ display: 'flex', alignItems: 'center', gap: 6, flexWrap: 'wrap' }} aria-label="Folder path">
                {scope === 'wa-chat' && <span title="WA Chat media">💬</span>}
                <button type="button" onClick={() => setActiveFolderId(null)} style={{ background: 'none', border: 'none', padding: 0, cursor: 'pointer', font: 'inherit', color: activeFolder ? '#6b7280' : '#111827' }}>
                  {scope === 'wa-chat' ? 'WA Chat media' : 'All Files'}
                </button>
                {folderPath.map((f, i) => (
                  <span key={f.id} style={{ display: 'inline-flex', alignItems: 'center', gap: 6 }}>
                    <span style={{ color: '#d1d5db' }}>›</span>
                    <button type="button" onClick={() => setActiveFolderId(f.id)} style={{ background: 'none', border: 'none', padding: 0, cursor: i === folderPath.length - 1 ? 'default' : 'pointer', font: 'inherit', color: i === folderPath.length - 1 ? '#111827' : '#6b7280' }}>{f.name}</button>
                  </span>
                ))}
                {activeFolder?.permissions && activeFolder.permissions.length > 0 && (
                  <span style={{ display: 'inline-flex', alignItems: 'center', gap: 4, fontSize: 11, background: '#eef2ff', color: '#4338ca', borderRadius: 20, padding: '2px 8px' }}>
                    <Lock size={10} /> {activeFolder.permissions.join(', ')}
                  </span>
                )}
              </span>
            </h2>
            <div style={{ fontSize: 11, color: '#9ca3af', marginTop: 2 }}>{files.length} file{files.length !== 1 ? 's' : ''}</div>
          </div>

          {activeFolder && canHaveChildren(activeFolder, activeDepth) && (
            <button type="button" onClick={() => { setEditingFolder(null); setNewFolderParent({ id: activeFolder.id, name: activeFolder.name }); setShowFolderModal(true) }}
              style={{ display: 'flex', alignItems: 'center', gap: 6, padding: '8px 12px', background: '#fff', color: '#4338ca', border: '1px solid #c7d2fe', borderRadius: 8, cursor: 'pointer', fontSize: 13, fontWeight: 600 }}>
              <FolderPlus size={14} /> New folder here
            </button>
          )}
          <label style={{ display: 'flex', alignItems: 'center', gap: 6, padding: '8px 16px', background: uploading ? '#f3f4f6' : '#6366f1', color: uploading ? '#9ca3af' : '#fff', borderRadius: 8, cursor: uploading ? 'not-allowed' : 'pointer', fontSize: 13, fontWeight: 600 }}>
            {uploading ? <Loader2 size={14} className="animate-spin" /> : <Upload size={14} />}
            {uploading ? 'Uploading…' : 'Upload'}
            <input ref={fileInputRef} type="file" className="hidden" accept="image/*,video/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.zip" onChange={handleUpload} disabled={uploading} />
          </label>
        </div>

        {/* Bulk-action bar — shown while files are ticked */}
        {selected.size > 0 && (
          <div style={{ display: 'flex', alignItems: 'center', gap: 12, padding: '10px 20px', borderBottom: '1px solid #e5e7eb', background: '#eef2ff' }}>
            <span style={{ fontSize: 13, fontWeight: 600, color: '#4338ca' }}>{selected.size} selected</span>
            <button onClick={toggleSelectAll}
              style={{ background: 'none', border: 'none', cursor: 'pointer', fontSize: 12, color: '#6366f1', fontWeight: 600 }}>
              {allSelected ? 'Clear all' : 'Select all'}
            </button>
            <div style={{ flex: 1 }} />
            <button onClick={() => setBulkPicker('move')}
              style={{ display: 'flex', alignItems: 'center', gap: 5, padding: '6px 12px', background: '#fff', border: '1px solid #c7d2fe', borderRadius: 8, cursor: 'pointer', fontSize: 12, fontWeight: 600, color: '#4338ca' }}>
              <FolderInput size={13} /> Move to
            </button>
            <button onClick={() => setBulkPicker('copy')}
              style={{ display: 'flex', alignItems: 'center', gap: 5, padding: '6px 12px', background: '#fff', border: '1px solid #c7d2fe', borderRadius: 8, cursor: 'pointer', fontSize: 12, fontWeight: 600, color: '#4338ca' }}>
              <CopyPlus size={13} /> Copy to
            </button>
            <button onClick={() => setBulkDeleteOpen(true)}
              style={{ display: 'flex', alignItems: 'center', gap: 5, padding: '6px 12px', background: '#fff', border: '1px solid #fecaca', borderRadius: 8, cursor: 'pointer', fontSize: 12, fontWeight: 600, color: '#ef4444' }}>
              <Trash2 size={13} /> Delete
            </button>
            <button onClick={clearSelection}
              title="Clear selection" style={{ background: 'none', border: 'none', cursor: 'pointer', color: '#6b7280', display: 'flex' }}>
              <X size={16} />
            </button>
          </div>
        )}

        {/* Files grid */}
        <div style={{ flex: 1, overflowY: 'auto', padding: 20 }}>
          {filesLoading ? (
            <div style={{ display: 'flex', justifyContent: 'center', paddingTop: 60 }}>
              <Loader2 className="animate-spin" size={28} color="#6366f1" />
            </div>
          ) : files.length === 0 ? (
            <div style={{ textAlign: 'center', paddingTop: 80, color: '#9ca3af' }}>
              <div style={{ fontSize: 48, marginBottom: 12 }}>📂</div>
              <div style={{ fontWeight: 600, fontSize: 14, marginBottom: 6 }}>No files here</div>
              <div style={{ fontSize: 13 }}>Upload files to this folder using the Upload button.</div>
            </div>
          ) : (
            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(160px, 1fr))', gap: 12 }}>
              {files.map(file => {
                const group = mimeGroup(file.mime_type)
                const mi    = MIME_ICON[group]
                const isImg = group === 'image'
                const displayName = file.display_name || file.original_name
                const isRenaming  = renaming?.id === file.id

                const isMenuOpen = contextMenu?.fileId === file.id
                const isSelected = selected.has(file.id)

                return (
                  <div key={file.id}
                    style={{ border: `1px solid ${isSelected ? '#6366f1' : '#e5e7eb'}`, borderRadius: 12, overflow: 'hidden', background: '#fff', transition: 'box-shadow 0.15s', position: 'relative', boxShadow: isSelected ? '0 0 0 2px #c7d2fe' : 'none' }}
                    onMouseEnter={e => (e.currentTarget.style.boxShadow = '0 4px 12px rgba(0,0,0,0.1)')}
                    onMouseLeave={e => (e.currentTarget.style.boxShadow = isSelected ? '0 0 0 2px #c7d2fe' : 'none')}>

                    {/* Thumbnail */}
                    <div style={{ height: 110, background: isImg ? '#f8f8f8' : '#f3f4f6', display: 'flex', alignItems: 'center', justifyContent: 'center', position: 'relative' }}>

                      {/* Multi-select checkbox */}
                      <label
                        onClick={e => e.stopPropagation()}
                        title="Select"
                        style={{ position: 'absolute', top: 6, left: 6, zIndex: 5, display: 'flex', alignItems: 'center', justifyContent: 'center', width: 20, height: 20, background: 'rgba(255,255,255,0.9)', border: '1px solid #e5e7eb', borderRadius: 6, cursor: 'pointer', boxShadow: '0 1px 4px rgba(0,0,0,0.1)' }}>
                        <input
                          type="checkbox"
                          checked={isSelected}
                          onChange={() => toggleSelect(file.id)}
                          style={{ width: 13, height: 13, accentColor: '#6366f1', cursor: 'pointer', margin: 0 }}
                        />
                      </label>

                      {isImg
                        ? <img src={file.url} alt={displayName} style={{ width: '100%', height: '100%', objectFit: 'cover' }} onError={e => { (e.target as HTMLImageElement).style.display = 'none' }} />
                        : <span style={{ fontSize: 36 }}>{mi.icon}</span>}

                      {/* Three-dot context menu button — visible on hover */}
                      <button
                        title="More options"
                        onClick={e => { e.stopPropagation(); setContextMenu(isMenuOpen ? null : { fileId: file.id }) }}
                        style={{ position: 'absolute', top: 6, right: 6, background: 'rgba(255,255,255,0.9)', border: '1px solid #e5e7eb', borderRadius: 6, padding: '3px 5px', cursor: 'pointer', color: '#374151', display: 'flex', alignItems: 'center', boxShadow: '0 1px 4px rgba(0,0,0,0.1)', opacity: isMenuOpen ? 1 : undefined }}
                        className="file-card-menu-btn">
                        <MoreVertical size={13} />
                      </button>

                      {/* Context menu dropdown */}
                      {isMenuOpen && (
                        <div
                          onClick={e => e.stopPropagation()}
                          style={{ position: 'absolute', top: 32, right: 6, background: '#fff', border: '1px solid #e5e7eb', borderRadius: 10, boxShadow: '0 8px 24px rgba(0,0,0,0.12)', zIndex: 40, minWidth: 170, overflow: 'hidden' }}>
                          <button
                            onClick={() => { setRenaming({ id: file.id, name: displayName }); setContextMenu(null) }}
                            style={{ width: '100%', display: 'flex', alignItems: 'center', gap: 9, padding: '9px 14px', background: 'none', border: 'none', cursor: 'pointer', fontSize: 13, color: '#374151', textAlign: 'left' }}
                            onMouseEnter={e => (e.currentTarget.style.background = '#f3f4f6')}
                            onMouseLeave={e => (e.currentTarget.style.background = 'none')}>
                            <Pencil size={13} style={{ color: '#6b7280' }} /> Rename
                          </button>
                          <button
                            onClick={() => { setFolderPicker({ fileId: file.id, mode: 'copy' }); setContextMenu(null) }}
                            style={{ width: '100%', display: 'flex', alignItems: 'center', gap: 9, padding: '9px 14px', background: 'none', border: 'none', cursor: 'pointer', fontSize: 13, color: '#374151', textAlign: 'left' }}
                            onMouseEnter={e => (e.currentTarget.style.background = '#f3f4f6')}
                            onMouseLeave={e => (e.currentTarget.style.background = 'none')}>
                            <CopyPlus size={13} style={{ color: '#6b7280' }} /> Copy to folder
                          </button>
                          <button
                            onClick={() => { setFolderPicker({ fileId: file.id, mode: 'move' }); setContextMenu(null) }}
                            style={{ width: '100%', display: 'flex', alignItems: 'center', gap: 9, padding: '9px 14px', background: 'none', border: 'none', cursor: 'pointer', fontSize: 13, color: '#374151', textAlign: 'left' }}
                            onMouseEnter={e => (e.currentTarget.style.background = '#f3f4f6')}
                            onMouseLeave={e => (e.currentTarget.style.background = 'none')}>
                            <FolderInput size={13} style={{ color: '#6b7280' }} /> Move to folder
                          </button>
                          <div style={{ height: 1, background: '#f3f4f6', margin: '2px 0' }} />
                          <button
                            onClick={() => { setDeleteConfirm({ type: 'file', id: file.id, name: displayName }); setContextMenu(null) }}
                            style={{ width: '100%', display: 'flex', alignItems: 'center', gap: 9, padding: '9px 14px', background: 'none', border: 'none', cursor: 'pointer', fontSize: 13, color: '#ef4444', textAlign: 'left' }}
                            onMouseEnter={e => (e.currentTarget.style.background = '#fff0f0')}
                            onMouseLeave={e => (e.currentTarget.style.background = 'none')}>
                            <Trash2 size={13} /> Delete
                          </button>
                        </div>
                      )}
                    </div>

                    {/* Info */}
                    <div style={{ padding: '8px 10px' }}>
                      {isRenaming ? (
                        <div style={{ display: 'flex', gap: 4 }}>
                          <input
                            autoFocus
                            value={renaming.name}
                            onChange={e => setRenaming(r => r ? { ...r, name: e.target.value } : r)}
                            onKeyDown={e => { if (e.key === 'Enter') handleRename(); if (e.key === 'Escape') setRenaming(null) }}
                            style={{ flex: 1, fontSize: 12, border: '1px solid #6366f1', borderRadius: 4, padding: '3px 6px' }}
                          />
                          <button onClick={handleRename} style={{ background: '#6366f1', color: '#fff', border: 'none', borderRadius: 4, padding: '3px 6px', cursor: 'pointer', fontSize: 11 }}>✓</button>
                        </div>
                      ) : (
                        <p style={{ fontSize: 12, fontWeight: 500, color: '#374151', margin: '0 0 4px', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }} title={displayName}>
                          {displayName}
                        </p>
                      )}
                      <div style={{ fontSize: 11, color: '#9ca3af', marginBottom: 6 }}>
                        {formatBytes(file.size)}
                        {file.uploader && ` · ${file.uploader.name}`}
                      </div>
                      <div style={{ display: 'flex', gap: 6 }}>
                        <button onClick={() => copyUrl(file.url)}
                          title="Copy URL" style={{ flex: 1, display: 'flex', alignItems: 'center', justifyContent: 'center', gap: 4, padding: '5px', background: '#f9fafb', border: '1px solid #e5e7eb', borderRadius: 6, cursor: 'pointer', fontSize: 11, color: '#374151' }}>
                          <Copy size={11} /> URL
                        </button>
                        <button onClick={() => setRenaming({ id: file.id, name: displayName })}
                          title="Rename" style={{ padding: '5px 7px', background: '#f9fafb', border: '1px solid #e5e7eb', borderRadius: 6, cursor: 'pointer', color: '#6b7280' }}>
                          <Pencil size={11} />
                        </button>
                        <button onClick={() => setDeleteConfirm({ type: 'file', id: file.id, name: displayName })}
                          title="Delete" style={{ padding: '5px 7px', background: '#fff0f0', border: '1px solid #fecaca', borderRadius: 6, cursor: 'pointer', color: '#ef4444' }}>
                          <Trash2 size={11} />
                        </button>
                      </div>
                    </div>
                  </div>
                )
              })}
            </div>
          )}
        </div>
      </div>

      {/* ── Folder modal ─────────────────────────────────────────── */}
      {showFolderModal && (
        <FolderModal
          editing={editingFolder}
          parent={newFolderParent}
          allFolders={folders}
          onClose={() => { setShowFolderModal(false); setEditingFolder(null); setNewFolderParent(null) }}
          onSaved={() => { loadFolders(); loadFiles(activeFolderId) }}
        />
      )}

      {/* ── Folder picker modal (copy / move) ────────────────────── */}
      {folderPicker && (
        <FolderPickerModal
          title={folderPicker.mode === 'copy' ? 'Copy to folder' : 'Move to folder'}
          folders={folders}
          onClose={() => setFolderPicker(null)}
          onConfirm={async (folderId) => {
            if (folderPicker.mode === 'copy') {
              await handleCopyToFolder(folderPicker.fileId, folderId)
            } else {
              await handleMoveToFolder(folderPicker.fileId, folderId)
            }
          }}
        />
      )}

      {/* ── Bulk folder picker (copy / move selected) ────────────── */}
      {bulkPicker && (
        <FolderPickerModal
          title={bulkPicker === 'copy' ? `Copy ${selected.size} file(s) to folder` : `Move ${selected.size} file(s) to folder`}
          folders={folders}
          onClose={() => setBulkPicker(null)}
          onConfirm={async (folderId) => {
            if (bulkPicker === 'copy') await handleBulkCopy(folderId)
            else await handleBulkMove(folderId)
          }}
        />
      )}

      {/* ── Bulk delete confirmation ─────────────────────────────── */}
      {bulkDeleteOpen && (
        <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.4)', zIndex: 50, display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
          <div style={{ background: '#fff', borderRadius: 14, padding: 24, width: 360, boxShadow: '0 20px 60px rgba(0,0,0,0.15)' }}>
            <h3 style={{ margin: '0 0 8px', fontWeight: 700, fontSize: 15 }}>Delete {selected.size} file(s)?</h3>
            <p style={{ fontSize: 13, color: '#6b7280', margin: '0 0 20px' }}>
              The selected files will be permanently deleted.
            </p>
            <div style={{ display: 'flex', gap: 10, justifyContent: 'flex-end' }}>
              <button onClick={() => setBulkDeleteOpen(false)} disabled={bulkBusy}
                style={{ padding: '8px 16px', border: '1px solid #e5e7eb', borderRadius: 8, background: '#fff', cursor: 'pointer', fontSize: 13 }}>
                Cancel
              </button>
              <button onClick={handleBulkDelete} disabled={bulkBusy}
                style={{ padding: '8px 16px', background: '#ef4444', color: '#fff', border: 'none', borderRadius: 8, cursor: bulkBusy ? 'not-allowed' : 'pointer', fontSize: 13, fontWeight: 600, display: 'flex', alignItems: 'center', gap: 6, opacity: bulkBusy ? 0.6 : 1 }}>
                {bulkBusy ? <Loader2 size={14} className="animate-spin" /> : <Trash2 size={14} />}
                Delete
              </button>
            </div>
          </div>
        </div>
      )}

      {/* ── Delete confirmation ───────────────────────────────────── */}
      {deleteConfirm && (
        <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.4)', zIndex: 50, display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
          <div style={{ background: '#fff', borderRadius: 14, padding: 24, width: 360, boxShadow: '0 20px 60px rgba(0,0,0,0.15)' }}>
            <h3 style={{ margin: '0 0 8px', fontWeight: 700, fontSize: 15 }}>Delete {deleteConfirm.type}?</h3>
            <p style={{ fontSize: 13, color: '#6b7280', margin: '0 0 20px' }}>
              {deleteConfirm.type === 'folder'
                ? `"${deleteConfirm.name}" will be deleted. Files inside will be moved to uncategorised.`
                : `"${deleteConfirm.name}" will be permanently deleted.`}
            </p>
            <div style={{ display: 'flex', gap: 10, justifyContent: 'flex-end' }}>
              <button onClick={() => setDeleteConfirm(null)}
                style={{ padding: '8px 16px', border: '1px solid #e5e7eb', borderRadius: 8, background: '#fff', cursor: 'pointer', fontSize: 13 }}>
                Cancel
              </button>
              <button
                onClick={() => deleteConfirm.type === 'file' ? handleDeleteFile(deleteConfirm.id) : handleDeleteFolder(deleteConfirm.id)}
                style={{ padding: '8px 16px', background: '#ef4444', color: '#fff', border: 'none', borderRadius: 8, cursor: 'pointer', fontSize: 13, fontWeight: 600 }}>
                Delete
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
