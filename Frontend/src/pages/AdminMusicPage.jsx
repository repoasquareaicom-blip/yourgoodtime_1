import { loadYouTubeIframeApi } from '../utils/youtubePlayer'
import { useEffect, useMemo, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router-dom'
import { getAdminUser, removeAdminToken, removeAdminUser } from '../utils/auth'
import {
  confirmMusicImport,
  createMusicDirector,
  createMusicRaga,
  downloadMusicTemplate,
  getMusicAnalytics,
  getMusicDashboard,
  getMusicDirectors,
  getMusicFilters,
  getMusicImportHistory,
  getMusicRagas,
  getMusicRasis,
  getMusicSong,
  getMusicSongs,
  updateMusicDirector,
  updateMusicRaga,
  updateMusicRasi,
  updateMusicSong,
  validateMusicImport,
} from '../services/adminMusicService'
import './AdminMusicPage.css'

const TABS = [
  { id: 'dashboard', label: 'Music Dashboard' },
  { id: 'songs', label: 'Manage Songs' },
  { id: 'import', label: 'Import Songs' },
  { id: 'history', label: 'Import History' },
  { id: 'masters', label: 'Rasi & Raga Master' },
  { id: 'directors', label: 'Music Directors' },
  { id: 'embed-tester', label: 'YouTube Embed Tester' },
]

const emptySong = {
  song_name_en: '', song_name_ta: '', movie_name_en: '', movie_name_ta: '',
  music_director_id: '', composer: '', lyricist: '', singer: '', release_year: '',
  description_en: '', description_ta: '', youtube_url: '', status: 'PUBLISH',
  is_cinema: false, is_carnatic: false, is_lyricist: false, is_raaga_shades: false,
  rasi_assignments: [], raga_associations: [],
}

function displayName(en, ta) {
  const e = (en || '').trim(); const t = (ta || '').trim()
  if (t && e) return `${t} / ${e}`
  return t || e || '-'
}

function ytThumb(url, id) {
  const vid = id || (url || '').match(/(?:v=|youtu\.be\/|embed\/|shorts\/|live\/)([A-Za-z0-9_-]{11})/)?.[1]
  return vid ? `https://img.youtube.com/vi/${vid}/mqdefault.jpg` : ''
}

export default function AdminMusicPage() {
  const user = useMemo(() => getAdminUser(), [])
  const [searchParams, setSearchParams] = useSearchParams()
  const activeTab = TABS.some(t => t.id === searchParams.get('tab')) ? searchParams.get('tab') : 'dashboard'
  const [status, setStatus] = useState({ type: '', message: '' })
  const [loading, setLoading] = useState(false)

  const [dashboard, setDashboard] = useState(null)
  const [filters, setFilters] = useState({ rasis: [], directors: [], ragas: [] })
  const [songs, setSongs] = useState([])
  const [songsMeta, setSongsMeta] = useState({ current_page: 1, last_page: 1, total: 0, per_page: 20 })
  const [songFilters, setSongFilters] = useState({ rasi_id: '', category: 'all', status: 'all', director_id: '', raaga_shades: 'all', youtube: 'all', search: '', page: 1, per_page: 20 })
  const [editingSong, setEditingSong] = useState(null)
  const [songForm, setSongForm] = useState(emptySong)
  const [savingSong, setSavingSong] = useState(false)

  const [history, setHistory] = useState([])
  const [_historyMeta, setHistoryMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [historyFilters, setHistoryFilters] = useState({ rasi_id: '', status: '', date_from: '', date_to: '', page: 1 })

  const [importRasiId, setImportRasiId] = useState('')
  const [importFile, setImportFile] = useState(null)
  const [importPreview, setImportPreview] = useState(null)
  const [importBusy, setImportBusy] = useState(false)
  const [publishStatus, setPublishStatus] = useState('PUBLISH')
  const [confirmWarnings, setConfirmWarnings] = useState(false)

  const [rasis, setRasis] = useState([])
  const [ragas, setRagas] = useState([])
  const [directors, setDirectors] = useState([])

  const setTab = (tab) => {
    const next = new URLSearchParams(searchParams)
    next.set('tab', tab)
    setSearchParams(next)
    setStatus({ type: '', message: '' })
  }

  const logout = () => {
    removeAdminToken(); removeAdminUser(); window.location.href = '/admin-login'
  }

  async function loadDashboard() {
    setLoading(true)
    try {
      const res = await getMusicDashboard()
      setDashboard(res.data)
    } catch (e) {
      setStatus({ type: 'error', message: e?.response?.data?.message || 'Unable to load music dashboard.' })
    } finally { setLoading(false) }
  }

  async function loadFilters() {
    try {
      const res = await getMusicFilters()
      setFilters(res.data || { rasis: [], directors: [], ragas: [] })
    } catch { /* ignore */ }
  }

  async function loadSongs(overrides = {}) {
    setLoading(true)
    try {
      const params = { ...songFilters, ...overrides }
      Object.keys(params).forEach(k => { if (params[k] === '' || params[k] === null || params[k] === undefined) delete params[k] })
      const res = await getMusicSongs(params)
      setSongs(res.data || [])
      setSongsMeta(res.meta || { current_page: 1, last_page: 1, total: 0, per_page: 20 })
    } catch (e) {
      setStatus({ type: 'error', message: e?.response?.data?.message || 'Unable to load songs.' })
    } finally { setLoading(false) }
  }

  async function openSong(songId) {
    setStatus({ type: '', message: '' })
    try {
      const res = await getMusicSong(songId)
      const s = res.data
      setEditingSong(s)
      setSongForm({
        song_name_en: s.song_name_en || '', song_name_ta: s.song_name_ta || '',
        movie_name_en: s.movie_name_en || '', movie_name_ta: s.movie_name_ta || '',
        music_director_id: s.music_director?.id || '', composer: s.composer || '', lyricist: s.lyricist || '', singer: s.singer || '',
        release_year: s.release_year || '', description_en: s.description_en || '', description_ta: s.description_ta || '',
        youtube_url: s.youtube_url || '', status: s.status || 'PUBLISH',
        is_cinema: !!s.categories?.cinema, is_carnatic: !!s.categories?.carnatic, is_lyricist: !!s.categories?.lyricist, is_raaga_shades: !!s.categories?.raaga_shades,
        rasi_assignments: (s.rasi_assignments || []).map(r => ({ rasi_id: r.rasi_id, status: r.status || 'PUBLISH', display_order: r.display_order ?? 0, label: displayName(r.rasi_name_en, r.rasi_name_ta) })),
        raga_associations: (s.raga_associations || []).map(r => ({ raga_id: r.raga_id, association_type: r.association_type || 'RECOMMENDED', status: r.status || 'PUBLISH', display_order: r.display_order ?? 0, label: displayName(r.raga_name_en, r.raga_name_ta) })),
      })
    } catch (e) {
      setStatus({ type: 'error', message: e?.response?.data?.message || 'Unable to load song details.' })
    }
  }

  async function saveSong(e) {
    e.preventDefault()
    if (!editingSong) return
    const payload = {
      ...songForm,
      music_director_id: songForm.music_director_id ? Number(songForm.music_director_id) : null,
      release_year: songForm.release_year ? Number(songForm.release_year) : null,
      rasi_assignments: songForm.rasi_assignments.map(r => ({ rasi_id: Number(r.rasi_id), status: r.status, display_order: Number(r.display_order || 0) })),
      raga_associations: songForm.raga_associations.map(r => ({ raga_id: Number(r.raga_id), association_type: r.association_type, status: r.status, display_order: Number(r.display_order || 0) })),
    }
    const globalImpact = (editingSong.rasi_assignments || []).length > 1
    if (globalImpact) {
      const names = (editingSong.rasi_assignments || []).map(r => displayName(r.rasi_name_en, r.rasi_name_ta)).join(', ')
      if (!window.confirm(`This song is linked to multiple Rasis (${names}). Saving will update the shared song record. Continue?`)) return
      payload.confirm_global_impact = true
    }
    setSavingSong(true)
    try {
      await updateMusicSong(editingSong.id, payload)
      setStatus({ type: 'success', message: 'Song updated successfully.' })
      setEditingSong(null)
      await loadSongs()
      await loadDashboard()
    } catch (err) {
      const msg = err?.response?.data?.message || 'Unable to save song.'
      if (err?.response?.status === 409 && err?.response?.data?.requires_confirmation) {
        if (window.confirm(`${msg}\n\nAffected Rasis: ${(err.response.data.affected_rasis||[]).map(r=>r.name_en).join(', ')}\n\nSave anyway?`)) {
          try {
            await updateMusicSong(editingSong.id, { ...payload, confirm_global_impact: true })
            setStatus({ type: 'success', message: 'Song updated successfully.' })
            setEditingSong(null); await loadSongs(); await loadDashboard()
          } catch (e2) { setStatus({ type: 'error', message: e2?.response?.data?.message || 'Unable to save song.' }) }
        }
      } else {
        setStatus({ type: 'error', message: msg })
      }
    } finally { setSavingSong(false) }
  }

  async function loadHistory(overrides = {}) {
    setLoading(true)
    try {
      const params = { ...historyFilters, ...overrides }
      Object.keys(params).forEach(k => { if (!params[k]) delete params[k] })
      const res = await getMusicImportHistory(params)
      setHistory(res.data || [])
      setHistoryMeta(res.meta || { current_page: 1, last_page: 1, total: 0 })
    } catch (e) {
      setStatus({ type: 'error', message: e?.response?.data?.message || 'Unable to load import history.' })
    } finally { setLoading(false) }
  }

  async function loadMasters() {
    setLoading(true)
    try {
      const [rasiRes, ragaRes, directorRes] = await Promise.all([getMusicRasis(), getMusicRagas(), getMusicDirectors()])
      setRasis(rasiRes.data || [])
      setRagas(ragaRes.data || [])
      setDirectors(directorRes.data || [])
    } catch (e) {
      setStatus({ type: 'error', message: e?.response?.data?.message || 'Unable to load master data.' })
    } finally { setLoading(false) }
  }

  useEffect(() => { loadFilters() }, [])
  useEffect(() => {
    if (activeTab === 'dashboard') loadDashboard()
    if (activeTab === 'songs') loadSongs({ page: 1 })
    if (activeTab === 'history') loadHistory({ page: 1 })
    if (activeTab === 'masters' || activeTab === 'directors' || activeTab === 'import') loadMasters()
  }, [activeTab]) // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    const rasi = searchParams.get('rasi_id')
    if (rasi && activeTab === 'songs') setSongFilters(f => ({ ...f, rasi_id: rasi }))
    if (rasi && activeTab === 'import') setImportRasiId(rasi)
  }, [activeTab, searchParams])

  async function doDownloadTemplate() {
    if (!importRasiId) return setStatus({ type: 'error', message: 'Select a Rasi before downloading the template.' })
    setImportBusy(true); setStatus({ type: '', message: '' })
    try {
      const res = await downloadMusicTemplate(Number(importRasiId))
      const blob = new Blob([res.data], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' })
      const url = window.URL.createObjectURL(blob)
      const a = document.createElement('a')
      const cd = res.headers?.['content-disposition'] || ''
      const match = cd.match(/filename="?([^";]+)"?/)
      a.href = url; a.download = match?.[1] || 'YGT_Music_Template.xlsx'
      document.body.appendChild(a); a.click(); a.remove(); window.URL.revokeObjectURL(url)
      setStatus({ type: 'success', message: 'Template downloaded.' })
    } catch (e) { setStatus({ type: 'error', message: e?.response?.data?.message || 'Unable to download template.' }) }
    finally { setImportBusy(false) }
  }

  async function doValidateImport() {
    if (!importRasiId) return setStatus({ type: 'error', message: 'Select a Rasi before uploading.' })
    if (!importFile) return setStatus({ type: 'error', message: 'Choose an XLSX file to validate.' })
    setImportBusy(true); setStatus({ type: '', message: '' }); setImportPreview(null)
    try {
      const fd = new FormData()
      fd.append('rasi_id', importRasiId)
      fd.append('file', importFile)
      const res = await validateMusicImport(fd)
      setImportPreview(res.data)
      setStatus({ type: 'success', message: 'Workbook validated. Review the preview before confirming import.' })
    } catch (e) {
      setStatus({ type: 'error', message: e?.response?.data?.message || 'Workbook validation failed.' })
    } finally { setImportBusy(false) }
  }

  async function doConfirmImport() {
    if (!importPreview?.token) return
    if (!window.confirm(`Confirm APPEND import for ${importPreview.rasi?.name_en || 'selected Rasi'}? This will write to the live database.`)) return
    setImportBusy(true); setStatus({ type: '', message: '' })
    try {
      const res = await confirmMusicImport({ token: importPreview.token, rasi_id: importPreview.rasi?.id, publish_status: publishStatus, confirm_warnings: confirmWarnings })
      setStatus({ type: 'success', message: res.message || 'Import completed.' })
      setImportPreview(null); setImportFile(null); setConfirmWarnings(false)
      await loadHistory({ page: 1 }); await loadDashboard()
    } catch (e) {
      setStatus({ type: 'error', message: e?.response?.data?.message || 'Import failed.' })
    } finally { setImportBusy(false) }
  }

  const summaryCards = dashboard?.summary || {}
  const rasiRows = dashboard?.rasis || []

  return (
    <div className="admin-shell">
      <aside className="admin-sidebar">
        <div className="admin-sidebar-header">
          <div className="admin-brand"><span>Your Good Time</span><strong>Admin</strong></div>
        </div>
        <div className="admin-sidebar-menu" data-open="true">
          <nav className="admin-tabs" aria-label="Music admin sections">
            <Link to="/admin" className="admin-sidebar-link">← Admin Home</Link>
            <Link to="/admin/raga-recommendations" className="admin-sidebar-link">Raga Recommendation Lab</Link>
            {TABS.map(t => (
              <button key={t.id} type="button" className={activeTab === t.id ? 'is-active' : ''} onClick={() => setTab(t.id)}>{t.label}</button>
            ))}
          </nav>
          <button type="button" className="admin-sidebar-logout" onClick={logout}>Logout</button>
        </div>
      </aside>

      <section className="admin-main">
        <header className="admin-header">
          <div><p>Admin workspace</p><h1>Music Management</h1></div>
          <div className="admin-user-chip">
            <span>{user?.name?.charAt(0)?.toUpperCase() || 'A'}</span>
            <div><strong>{user?.name || 'Admin'}</strong><small>{user?.email}</small></div>
            <button type="button" onClick={logout}>Logout</button>
          </div>
        </header>

        {status.message ? <div className={`admin-music-status is-${status.type}`}>{status.message}</div> : null}
        {loading ? <div className="admin-music-status">Loading...</div> : null}

        {activeTab === 'dashboard' && (
          <>
            <section className="admin-metrics admin-music-metrics" aria-label="Music summary">
              {[
                ['Total unique songs', summaryCards.total_unique_songs], ['Cinema', summaryCards.cinema_songs], ['Carnatic', summaryCards.carnatic_songs],
                ['Lyricist', summaryCards.lyricist_songs], ['Published', summaryCards.published_songs], ['Unpublished', summaryCards.unpublished_songs],
                ['Raaga Shades', summaryCards.raaga_shades_songs], ['No YouTube link', summaryCards.songs_without_youtube_links],
              ].map(([label, value]) => (
                <article key={label} className="admin-metric-card"><div className="admin-metric-copy"><span>{label}</span><strong>{value ?? '-'}</strong></div></article>
              ))}
            </section>


            <section className="admin-panel">
              <div className="admin-panel-head"><div><p>Rasi-wise collection</p><h2>All 12 Rasis</h2></div></div>
              <div className="admin-table-wrap admin-music-table-wrap">
                <table className="admin-table">
                  <thead><tr><th>Rasi</th><th>Ruling Planet</th><th>Swaram</th><th>Total</th><th>Cinema</th><th>Carnatic</th><th>Lyricist</th><th>Published</th><th>Unpublished</th><th>Status</th><th>Actions</th></tr></thead>
                  <tbody>
                    {rasiRows.map(r => (
                      <tr key={r.id}>
                        <td><strong>{r.zodiac_symbol} {displayName(r.name_en, r.name_ta)}</strong></td>
                        <td>{r.ruling_planet_en || '-'}</td>
                        <td>{displayName(r.swaram_en, r.swaram_ta)}</td>
                        <td>{r.total_songs}</td><td>{r.cinema}</td><td>{r.carnatic}</td><td>{r.lyricist}</td><td>{r.published}</td><td>{r.unpublished}</td>
                        <td>{r.collection_status}</td>
                        <td className="admin-music-actions">
                          <button type="button" className="admin-row-action" onClick={() => { setSongFilters(f => ({...f, rasi_id: String(r.id), page:1})); setTab('songs'); }}>Manage Songs</button>
                          <button type="button" className="admin-row-action" onClick={() => { setImportRasiId(String(r.id)); setTab('import'); }}>Import Songs</button>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </section>
            <MusicAnalyticsPanel />
          </>
        )}
        {activeTab === 'embed-tester' && <MusicEmbedTester />}
        {activeTab === 'songs' && (
          <SongsTab
            filters={filters} songs={songs} meta={songsMeta} songFilters={songFilters} setSongFilters={setSongFilters}
            loadSongs={loadSongs} openSong={openSong}
          />
        )}

        {activeTab === 'songs' && editingSong && (
          <SongEditor
            song={editingSong} form={songForm} setForm={setSongForm} filters={filters}
            onClose={() => setEditingSong(null)} onSave={saveSong} saving={savingSong}
          />
        )}

        {activeTab === 'import' && (
          <section className="admin-panel">
            <div className="admin-panel-head"><div><p>Guided Excel import</p><h2>Import Songs</h2></div></div>
            <div className="admin-music-import-grid">
              <label className="admin-music-field"><span>1. Select Rasi</span>
                <select value={importRasiId} onChange={e => setImportRasiId(e.target.value)}>
                  <option value="">Select Rasi</option>
                  {rasis.map(r => <option key={r.id} value={r.id}>{r.zodiac_symbol} {r.rasi_name_en}</option>)}
                </select>
              </label>
              <div className="admin-music-field"><span>2. Download template</span><button type="button" className="admin-action-btn" onClick={doDownloadTemplate} disabled={importBusy}>Download Excel Template</button></div>
              <label className="admin-music-field"><span>3. Upload completed workbook (.xlsx)</span><input type="file" accept=".xlsx" onChange={e => setImportFile(e.target.files?.[0] || null)} /></label>
              <div className="admin-music-field"><span>4. Validate & preview</span><button type="button" className="admin-action-btn" onClick={doValidateImport} disabled={importBusy}>Validate Workbook</button></div>
            </div>

            {importPreview && (
              <div className="admin-music-preview">
                <h3>Validation preview</h3>
                <div className="admin-metrics admin-music-metrics">
                  {Object.entries(importPreview.summary || {}).map(([k,v]) => (
                    <article key={k} className="admin-metric-card"><div className="admin-metric-copy"><span>{k.replaceAll('_',' ')}</span><strong>{String(v)}</strong></div></article>
                  ))}
                </div>
                {(importPreview.new_directors?.length || 0) > 0 && <p><strong>New directors:</strong> {importPreview.new_directors.map(d=>d.director_name_en).join(', ')}</p>}
                {(importPreview.new_ragas?.length || 0) > 0 && <p><strong>New ragas:</strong> {importPreview.new_ragas.map(d=>d.raga_name_en).join(', ')}</p>}
                {importPreview.rasi_details?.conflicts?.length > 0 && <p className="admin-music-error"><strong>Rasi details conflicts:</strong> {importPreview.rasi_details.conflicts.join(' ')}</p>}
                <div className="admin-table-wrap admin-music-table-wrap">
                  <table className="admin-table">
                    <thead><tr><th>Worksheet</th><th>Row</th><th>Song</th><th>Category</th><th>Action</th><th>Status</th><th>Message</th></tr></thead>
                    <tbody>
                      {(importPreview.rows || []).map((r, i) => (
                        <tr key={i}><td>{r.worksheet}</td><td>{r.row_number}</td><td>{displayName(r.song_name_en, r.song_name_ta)}</td><td>{r.category_key}</td><td>{r.action}</td><td>{r.status}</td><td>{r.message}</td></tr>
                      ))}
                    </tbody>
                  </table>
                </div>
                <div className="admin-music-confirm">
                  <label className="admin-music-field"><span>Publish status for newly imported songs</span>
                    <select value={publishStatus} onChange={e=>setPublishStatus(e.target.value)}><option value="PUBLISH">PUBLISH</option><option value="UNPUBLISH">UNPUBLISH</option></select>
                  </label>
                  {importPreview.rows?.some(r=>r.status==='Warning') && (
                    <label className="admin-music-check"><input type="checkbox" checked={confirmWarnings} onChange={e=>setConfirmWarnings(e.target.checked)} /> I have reviewed warnings (including missing YouTube links).</label>
                  )}
                  <button type="button" className="admin-action-btn" disabled={importBusy || !importPreview.can_confirm} onClick={doConfirmImport}>Confirm APPEND Import</button>
                  {!importPreview.can_confirm && <p className="admin-music-error">Import cannot be confirmed while blocking errors/conflicts exist or there are no importable rows.</p>}
                </div>
              </div>
            )}
          </section>
        )}

        {activeTab === 'history' && (
          <section className="admin-panel">
            <div className="admin-panel-head"><div><p>Excel import log</p><h2>Import History</h2></div></div>
            <div className="admin-music-filters">
              <select value={historyFilters.rasi_id} onChange={e=>setHistoryFilters(f=>({...f,rasi_id:e.target.value}))}><option value="">All Rasis</option>{rasis.map(r=><option key={r.id} value={r.id}>{r.rasi_name_en}</option>)}</select>
              <select value={historyFilters.status} onChange={e=>setHistoryFilters(f=>({...f,status:e.target.value}))}><option value="">All statuses</option>{['PENDING','VALIDATED','PROCESSING','COMPLETED','FAILED','CANCELLED'].map(s=><option key={s} value={s}>{s}</option>)}</select>
              <input type="date" value={historyFilters.date_from} onChange={e=>setHistoryFilters(f=>({...f,date_from:e.target.value}))} />
              <input type="date" value={historyFilters.date_to} onChange={e=>setHistoryFilters(f=>({...f,date_to:e.target.value}))} />
              <button type="button" className="admin-action-btn" onClick={()=>loadHistory({page:1})}>Filter</button>
            </div>
            <div className="admin-table-wrap admin-music-table-wrap">
              <table className="admin-table">
                <thead><tr><th>Date</th><th>Rasi</th><th>File</th><th>Uploaded by</th><th>Mode</th><th>Cinema</th><th>Carnatic</th><th>Lyricist</th><th>Total</th><th>Inserted</th><th>Updated</th><th>Duplicates</th><th>Rejected</th><th>Status</th></tr></thead>
                <tbody>
                  {history.map(h => (
                    <tr key={h.id}>
                      <td>{h.created_at ? new Date(h.created_at).toLocaleString() : '-'}</td>
                      <td>{h.rasi?.name_en || h.rasi_id}</td><td>{h.file_name}</td><td>{h.uploaded_by || '-'}</td><td>{h.import_mode}</td>
                      <td>{h.cinema_records}</td><td>{h.carnatic_records}</td><td>{h.lyricist_records}</td><td>{h.total_records}</td>
                      <td>{h.inserted_records}</td><td>{h.updated_records}</td><td>{h.duplicate_records}</td><td>{h.rejected_records}</td><td>{h.import_status}</td>
                    </tr>
                  ))}
                  {!history.length && <tr><td colSpan="14">No import history found.</td></tr>}
                </tbody>
              </table>
            </div>
          </section>
        )}

        {activeTab === 'masters' && <MastersTab rasis={rasis} ragas={ragas} onSaved={loadMasters} setStatus={setStatus} />}
        {activeTab === 'directors' && <DirectorsTab directors={directors} onSaved={loadMasters} setStatus={setStatus} />}
      </section>
    </div>
  )
}


function SongsTab({ filters, songs, meta, songFilters, setSongFilters, loadSongs, openSong }) {
  return (
    <section className="admin-panel">
      <div className="admin-panel-head"><div><p>Compact data grid</p><h2>Manage Songs</h2></div></div>
      <div className="admin-music-filters">
        <select value={songFilters.rasi_id} onChange={e=>setSongFilters(f=>({...f,rasi_id:e.target.value,page:1}))}><option value="">All Rasis</option>{filters.rasis.map(r=><option key={r.id} value={r.id}>{r.rasi_name_en}</option>)}</select>
        <select value={songFilters.category} onChange={e=>setSongFilters(f=>({...f,category:e.target.value,page:1}))}><option value="all">All Categories</option><option value="cinema">Cinema</option><option value="carnatic">Carnatic</option><option value="lyricist">Lyricist</option></select>
        <select value={songFilters.status} onChange={e=>setSongFilters(f=>({...f,status:e.target.value,page:1}))}><option value="all">All Status</option><option value="PUBLISH">Published</option><option value="UNPUBLISH">Unpublished</option></select>
        <select value={songFilters.director_id} onChange={e=>setSongFilters(f=>({...f,director_id:e.target.value,page:1}))}><option value="">All Directors</option>{filters.directors.map(d=><option key={d.id} value={d.id}>{displayName(d.director_name_en,d.director_name_ta)}</option>)}</select>
        <select value={songFilters.raaga_shades} onChange={e=>setSongFilters(f=>({...f,raaga_shades:e.target.value,page:1}))}><option value="all">Raaga Shades: All</option><option value="yes">Raaga Shades: Yes</option><option value="no">Raaga Shades: No</option></select>
        <select value={songFilters.youtube} onChange={e=>setSongFilters(f=>({...f,youtube:e.target.value,page:1}))}><option value="all">YouTube: All</option><option value="with">With link</option><option value="without">Without link</option></select>
        <input type="search" placeholder="Search song, movie, director, composer, lyricist, vidwan, raga..." value={songFilters.search} onChange={e=>setSongFilters(f=>({...f,search:e.target.value}))} />
        <button type="button" className="admin-action-btn" onClick={()=>loadSongs({ ...songFilters, page:1 })}>Apply</button>
      </div>
      <div className="admin-table-wrap admin-music-table-wrap">
        <table className="admin-table admin-music-table">
          <thead><tr><th>#</th><th>Thumbnail</th><th>Song</th><th>Movie</th><th>Director / Composer</th><th>Lyricist / Vidwan</th><th>Categories</th><th>Rasis</th><th>YouTube</th><th>Status</th><th>Edit</th></tr></thead>
          <tbody>
            {songs.map((s, idx) => {
              const thumb = ytThumb(s.youtube_url, s.youtube_video_id)
              return (
                <tr key={s.id}>
                  <td>{(meta.current_page - 1) * meta.per_page + idx + 1}</td>
                  <td>{thumb ? <a href={s.youtube_url || '#'} target="_blank" rel="noopener noreferrer"><img className="admin-music-thumb" src={thumb} alt="" loading="lazy" /></a> : <span className="admin-music-muted">No image</span>}</td>
                  <td><strong>{displayName(s.song_name_en, s.song_name_ta)}</strong></td>
                  <td>{displayName(s.movie_name_en, s.movie_name_ta)}</td>
                  <td>{s.music_director ? displayName(s.music_director.name_en, s.music_director.name_ta) : (s.composer || '-')}</td>
                  <td>{s.lyricist || s.singer || '-'}</td>
                  <td>
                    <div className="admin-music-badges">
                      {s.categories?.cinema && <span className="admin-music-badge">Cinema</span>}
                      {s.categories?.carnatic && <span className="admin-music-badge">Carnatic</span>}
                      {s.categories?.lyricist && <span className="admin-music-badge">Lyricist</span>}
                      {s.categories?.raaga_shades && <span className="admin-music-badge is-gold">Raaga Shades</span>}
                    </div>
                  </td>
                  <td>{(s.rasis || []).map(r => r.name_en).join(', ') || '-'}</td>
                  <td>{s.has_youtube_link ? <a href={s.youtube_url} target="_blank" rel="noopener noreferrer" className="admin-row-action">Open</a> : <span className="admin-music-muted">Missing</span>}</td>
                  <td>{s.status}</td>
                  <td><button type="button" className="admin-row-action" onClick={()=>openSong(s.id)}>Edit</button></td>
                </tr>
              )
            })}
            {!songs.length && <tr><td colSpan="11">No songs found.</td></tr>}
          </tbody>
        </table>
      </div>
      <div className="admin-music-pagination">
        <button type="button" disabled={meta.current_page <= 1} onClick={()=>{ const p=meta.current_page-1; setSongFilters(f=>({...f,page:p})); loadSongs({...songFilters,page:p}); }}>Prev</button>
        <span>Page {meta.current_page} of {meta.last_page} ({meta.total} songs)</span>
        <button type="button" disabled={meta.current_page >= meta.last_page} onClick={()=>{ const p=meta.current_page+1; setSongFilters(f=>({...f,page:p})); loadSongs({...songFilters,page:p}); }}>Next</button>
      </div>
    </section>
  )
}

function SongEditor({ song, form, setForm, filters, onClose, onSave, saving }) {
  const update = (key, value) => setForm(f => ({ ...f, [key]: value }))
  const toggleRasi = (rasiId) => {
    setForm(f => {
      const exists = f.rasi_assignments.find(r => Number(r.rasi_id) === Number(rasiId))
      if (exists) {
        if (!window.confirm('Remove/unpublish this Rasi association from the song? This will remove the mapping for that Rasi.')) return f
        return { ...f, rasi_assignments: f.rasi_assignments.filter(r => Number(r.rasi_id) !== Number(rasiId)) }
      }
      const r = filters.rasis.find(x => Number(x.id) === Number(rasiId))
      return { ...f, rasi_assignments: [...f.rasi_assignments, { rasi_id: Number(rasiId), status: 'PUBLISH', display_order: 0, label: r ? displayName(r.rasi_name_en, r.rasi_name_ta) : String(rasiId) }] }
    })
  }
  const addRaga = () => setForm(f => ({ ...f, raga_associations: [...f.raga_associations, { raga_id: '', association_type: 'RECOMMENDED', status: 'PUBLISH', display_order: 0 }] }))
  const updateRaga = (i, key, value) => setForm(f => ({ ...f, raga_associations: f.raga_associations.map((r, idx) => idx === i ? { ...r, [key]: value } : r) }))
  const removeRaga = (i) => setForm(f => ({ ...f, raga_associations: f.raga_associations.filter((_, idx) => idx !== i) }))

  const thumb = ytThumb(form.youtube_url)
  return (
    <div className="admin-music-modal" role="dialog" aria-modal="true">
      <div className="admin-music-modal-card">
        <div className="admin-panel-head"><div><p>Edit song #{song.id}</p><h2>{displayName(form.song_name_en, form.song_name_ta)}</h2></div><button type="button" className="admin-row-action" onClick={onClose}>Close</button></div>
        <form onSubmit={onSave} className="admin-music-form">
          <div className="admin-music-form-grid">
            <label><span>Song Name English</span><input value={form.song_name_en} onChange={e=>update('song_name_en',e.target.value)} /></label>
            <label><span>Song Name Tamil</span><input value={form.song_name_ta} onChange={e=>update('song_name_ta',e.target.value)} /></label>
            <label><span>Movie Name English</span><input value={form.movie_name_en} onChange={e=>update('movie_name_en',e.target.value)} /></label>
            <label><span>Movie Name Tamil</span><input value={form.movie_name_ta} onChange={e=>update('movie_name_ta',e.target.value)} /></label>
            <label><span>Music Director</span><select value={form.music_director_id} onChange={e=>update('music_director_id',e.target.value)}><option value="">None</option>{filters.directors.map(d=><option key={d.id} value={d.id}>{displayName(d.director_name_en,d.director_name_ta)}</option>)}</select></label>
            <label><span>Composer</span><input value={form.composer} onChange={e=>update('composer',e.target.value)} /></label>
            <label><span>Lyricist</span><input value={form.lyricist} onChange={e=>update('lyricist',e.target.value)} /></label>
            <label><span>Singer / Carnatic Vidwan</span><input value={form.singer} onChange={e=>update('singer',e.target.value)} /></label>
            <label><span>Release Year</span><input type="number" value={form.release_year} onChange={e=>update('release_year',e.target.value)} /></label>
            <label><span>Global Song Status</span><select value={form.status} onChange={e=>update('status',e.target.value)}><option value="PUBLISH">PUBLISH</option><option value="UNPUBLISH">UNPUBLISH</option></select></label>
          </div>

          <div className="admin-music-checks">
            <label><input type="checkbox" checked={form.is_cinema} onChange={e=>update('is_cinema',e.target.checked)} /> Cinema</label>
            <label><input type="checkbox" checked={form.is_carnatic} onChange={e=>update('is_carnatic',e.target.checked)} /> Carnatic</label>
            <label><input type="checkbox" checked={form.is_lyricist} onChange={e=>update('is_lyricist',e.target.checked)} /> Lyricist</label>
            <label><input type="checkbox" checked={form.is_raaga_shades} onChange={e=>update('is_raaga_shades',e.target.checked)} /> Raaga Shades</label>
          </div>

          <div className="admin-music-form-grid">
            <label className="admin-music-span2"><span>YouTube URL</span><input value={form.youtube_url} onChange={e=>update('youtube_url',e.target.value)} placeholder="https://www.youtube.com/watch?v=..." /></label>
            <div><span className="admin-music-label">Preview</span>{thumb ? <a href={form.youtube_url} target="_blank" rel="noopener noreferrer"><img className="admin-music-thumb is-lg" src={thumb} alt="" /></a> : <div className="admin-music-muted">No valid thumbnail preview</div>}</div>
          </div>

          <fieldset className="admin-music-fieldset">
            <legend>Rasi assignments (per-rasi publication)</legend>
            <div className="admin-music-rasi-grid">
              {filters.rasis.map(r => {
                const assigned = form.rasi_assignments.find(a => Number(a.rasi_id) === Number(r.id))
                return (
                  <div key={r.id} className={'admin-music-rasi-pick' + (assigned ? ' is-on' : '')}>
                    <label><input type="checkbox" checked={!!assigned} onChange={()=>toggleRasi(r.id)} /> {r.rasi_name_en}</label>
                    {assigned && <>
                      <select value={assigned.status} onChange={e=>setForm(f=>({...f,rasi_assignments:f.rasi_assignments.map(a=>Number(a.rasi_id)===Number(r.id)?{...a,status:e.target.value}:a)}))}><option value="PUBLISH">PUBLISH</option><option value="UNPUBLISH">UNPUBLISH</option></select>
                      <input type="number" min="0" value={assigned.display_order} onChange={e=>setForm(f=>({...f,rasi_assignments:f.rasi_assignments.map(a=>Number(a.rasi_id)===Number(r.id)?{...a,display_order:e.target.value}:a)}))} />
                    </>}
                  </div>
                )
              })}
            </div>
          </fieldset>

          <fieldset className="admin-music-fieldset">
            <legend>Raga associations</legend>
            {form.raga_associations.map((ra, i) => (
              <div key={i} className="admin-music-raga-row">
                <select value={ra.raga_id} onChange={e=>updateRaga(i,'raga_id',e.target.value)}><option value="">Select raga</option>{filters.ragas.map(r=><option key={r.id} value={r.id}>{displayName(r.raga_name_en,r.raga_name_ta)}</option>)}</select>
                <select value={ra.association_type} onChange={e=>updateRaga(i,'association_type',e.target.value)}><option value="CONFIRMED">CONFIRMED</option><option value="RECOMMENDED">RECOMMENDED</option></select>
                <select value={ra.status} onChange={e=>updateRaga(i,'status',e.target.value)}><option value="PUBLISH">PUBLISH</option><option value="UNPUBLISH">UNPUBLISH</option></select>
                <input type="number" min="0" value={ra.display_order} onChange={e=>updateRaga(i,'display_order',e.target.value)} />
                <button type="button" className="admin-row-action" onClick={()=>removeRaga(i)}>Remove</button>
              </div>
            ))}
            <button type="button" className="admin-row-action" onClick={addRaga}>+ Add raga association</button>
          </fieldset>

          <div className="admin-music-form-actions">
            <button type="button" className="admin-row-action" onClick={onClose}>Cancel</button>
            <button type="submit" className="admin-action-btn" disabled={saving}>{saving ? 'Saving...' : 'Save Song'}</button>
          </div>
        </form>
      </div>
    </div>
  )
}

function MastersTab({ rasis, ragas, onSaved, setStatus }) {
  const [selectedRasiId, setSelectedRasiId] = useState('')
  const [rasiForm, setRasiForm] = useState(null)
  const [ragaForm, setRagaForm] = useState({ id:null, raga_name_en:'', raga_name_ta:'', description_en:'', description_ta:'', arohanam:'', avarohanam:'', status:'PUBLISH' })
  const [saving, setSaving] = useState(false)

  const selectRasi = (id) => {
    setSelectedRasiId(String(id))
    const r = rasis.find(x => Number(x.id) === Number(id))
    if (!r) return setRasiForm(null)
    setRasiForm({
      ...r,
      swaram_en: r.swaram_en || '', swaram_ta: r.swaram_ta || '', description_en: r.description_en || '', description_ta: r.description_ta || '',
      recommended_ragas: (r.recommended_ragas || []).map(rr => ({ raga_id: rr.raga_id, status: rr.status || 'PUBLISH', display_order: rr.display_order ?? 0 }))
    })
  }

  const saveRasi = async (e) => {
    e.preventDefault(); if (!rasiForm) return
    setSaving(true)
    try {
      await updateMusicRasi(rasiForm.id, {
        rasi_name_en: rasiForm.rasi_name_en, rasi_name_ta: rasiForm.rasi_name_ta,
        swaram_en: rasiForm.swaram_en, swaram_ta: rasiForm.swaram_ta,
        description_en: rasiForm.description_en, description_ta: rasiForm.description_ta,
        display_order: Number(rasiForm.display_order || 0), status: rasiForm.status,
        recommended_ragas: (rasiForm.recommended_ragas || []).map(rr => ({ raga_id:Number(rr.raga_id), status: rr.status, display_order:Number(rr.display_order||0) }))
      })
      setStatus({ type:'success', message:'Rasi updated successfully.' }); await onSaved()
    } catch (err) { setStatus({ type:'error', message: err?.response?.data?.message || 'Unable to save Rasi.' }) }
    finally { setSaving(false) }
  }

  const editRaga = (r) => setRagaForm({ id:r.id, raga_name_en:r.raga_name_en||'', raga_name_ta:r.raga_name_ta||'', description_en:r.description_en||'', description_ta:r.description_ta||'', arohanam:r.arohanam||'', avarohanam:r.avarohanam||'', status:r.status||'PUBLISH' })
  const newRaga = () => setRagaForm({ id:null, raga_name_en:'', raga_name_ta:'', description_en:'', description_ta:'', arohanam:'', avarohanam:'', status:'PUBLISH' })
  const saveRaga = async (e) => {
    e.preventDefault(); setSaving(true)
    try {
      if (ragaForm.id) await updateMusicRaga(ragaForm.id, ragaForm)
      else await createMusicRaga(ragaForm)
      setStatus({ type:'success', message: ragaForm.id ? 'Raga updated.' : 'Raga created.' })
      newRaga(); await onSaved()
    } catch (err) { setStatus({ type:'error', message: err?.response?.data?.message || 'Unable to save raga.' }) }
    finally { setSaving(false) }
  }

  return (
    <section className="admin-panel">
      <div className="admin-panel-head"><div><p>Master data</p><h2>Rasi & Raga Master</h2></div></div>
      <div className="admin-music-master-grid">
        <div>
          <h3>Rasi Master (12)</h3>
          <select value={selectedRasiId} onChange={e=>selectRasi(e.target.value)}><option value="">Select Rasi to edit</option>{rasis.map(r=><option key={r.id} value={r.id}>{r.rasi_name_en}</option>)}</select>
          {rasiForm && (
            <form onSubmit={saveRasi} className="admin-music-form">
              <div className="admin-music-form-grid">
                <label><span>Rasi Code (read-only)</span><input value={rasiForm.code || ''} readOnly /></label>
                <label><span>Ruling Planet</span><input value={rasiForm.ruling_planet_en || ''} readOnly /></label>
                <label><span>Name English</span><input value={rasiForm.rasi_name_en} onChange={e=>setRasiForm(f=>({...f,rasi_name_en:e.target.value}))} /></label>
                <label><span>Name Tamil</span><input value={rasiForm.rasi_name_ta} onChange={e=>setRasiForm(f=>({...f,rasi_name_ta:e.target.value}))} /></label>
                <label><span>Swaram English</span><input value={rasiForm.swaram_en||''} onChange={e=>setRasiForm(f=>({...f,swaram_en:e.target.value}))} /></label>
                <label><span>Swaram Tamil</span><input value={rasiForm.swaram_ta||''} onChange={e=>setRasiForm(f=>({...f,swaram_ta:e.target.value}))} /></label>
                <label><span>Display Order</span><input type="number" value={rasiForm.display_order||0} onChange={e=>setRasiForm(f=>({...f,display_order:e.target.value}))} /></label>
                <label><span>Status</span><select value={rasiForm.status} onChange={e=>setRasiForm(f=>({...f,status:e.target.value}))}><option value="PUBLISH">PUBLISH</option><option value="UNPUBLISH">UNPUBLISH</option></select></label>
              </div>
              <fieldset className="admin-music-fieldset"><legend>Recommended Ragas</legend>
                {(rasiForm.recommended_ragas||[]).map((rr,i)=>(
                  <div key={i} className="admin-music-raga-row">
                    <select value={rr.raga_id} onChange={e=>setRasiForm(f=>({...f,recommended_ragas:f.recommended_ragas.map((x,idx)=>idx===i?{...x,raga_id:e.target.value}:x)}))}>{ragas.map(r=><option key={r.id} value={r.id}>{displayName(r.raga_name_en,r.raga_name_ta)}</option>)}</select>
                    <select value={rr.status} onChange={e=>setRasiForm(f=>({...f,recommended_ragas:f.recommended_ragas.map((x,idx)=>idx===i?{...x,status:e.target.value}:x)}))}><option value="PUBLISH">PUBLISH</option><option value="UNPUBLISH">UNPUBLISH</option></select>
                    <input type="number" value={rr.display_order} onChange={e=>setRasiForm(f=>({...f,recommended_ragas:f.recommended_ragas.map((x,idx)=>idx===i?{...x,display_order:e.target.value}:x)}))} />
                    <button type="button" className="admin-row-action" onClick={()=>setRasiForm(f=>({...f,recommended_ragas:f.recommended_ragas.filter((_,idx)=>idx!==i)}))}>Remove</button>
                  </div>
                ))}
                <button type="button" className="admin-row-action" onClick={()=>setRasiForm(f=>({...f,recommended_ragas:[...(f.recommended_ragas||[]),{raga_id:ragas[0]?.id||'',status:'PUBLISH',display_order:(f.recommended_ragas||[]).length}]}))}>+ Add recommended raga</button>
              </fieldset>
              <button type="submit" className="admin-action-btn" disabled={saving}>{saving?'Saving...':'Save Rasi'}</button>
            </form>
          )}
        </div>

        <div>
          <h3>Raga Master</h3>
          <form onSubmit={saveRaga} className="admin-music-form">
            <div className="admin-music-form-grid">
              <label><span>Raga Name English</span><input value={ragaForm.raga_name_en} onChange={e=>setRagaForm(f=>({...f,raga_name_en:e.target.value}))} required /></label>
              <label><span>Raga Name Tamil</span><input value={ragaForm.raga_name_ta} onChange={e=>setRagaForm(f=>({...f,raga_name_ta:e.target.value}))} /></label>
              <label><span>Arohanam</span><input value={ragaForm.arohanam} onChange={e=>setRagaForm(f=>({...f,arohanam:e.target.value}))} /></label>
              <label><span>Avarohanam</span><input value={ragaForm.avarohanam} onChange={e=>setRagaForm(f=>({...f,avarohanam:e.target.value}))} /></label>
              <label><span>Status</span><select value={ragaForm.status} onChange={e=>setRagaForm(f=>({...f,status:e.target.value}))}><option value="PUBLISH">PUBLISH</option><option value="UNPUBLISH">UNPUBLISH</option></select></label>
            </div>
            <div className="admin-music-form-actions"><button type="button" className="admin-row-action" onClick={newRaga}>New</button><button type="submit" className="admin-action-btn" disabled={saving}>{ragaForm.id?'Update Raga':'Add Raga'}</button></div>
          </form>
          <div className="admin-table-wrap admin-music-table-wrap"><table className="admin-table"><thead><tr><th>Name</th><th>Arohanam</th><th>Avarohanam</th><th>Songs</th><th>Rasis</th><th>Status</th><th></th></tr></thead><tbody>
            {ragas.map(r => <tr key={r.id}><td>{displayName(r.raga_name_en,r.raga_name_ta)}</td><td>{r.arohanam||'-'}</td><td>{r.avarohanam||'-'}</td><td>{r.song_usage_count}</td><td>{r.rasi_usage_count}</td><td>{r.status}</td><td><button type="button" className="admin-row-action" onClick={()=>editRaga(r)}>Edit</button></td></tr>)}
            {!ragas.length && <tr><td colSpan="7">No ragas found.</td></tr>}
          </tbody></table></div>
        </div>
      </div>
    </section>
  )
}

function DirectorsTab({ directors, onSaved, setStatus }) {
  const [form, setForm] = useState({ id:null, director_name_en:'', director_name_ta:'', description_en:'', description_ta:'', image_url:'', display_order:0, status:'PUBLISH' })
  const [saving, setSaving] = useState(false)
  const edit = (d) => setForm({ id:d.id, director_name_en:d.director_name_en||'', director_name_ta:d.director_name_ta||'', description_en:d.description_en||'', description_ta:d.description_ta||'', image_url:d.image_url||'', display_order:d.display_order||0, status:d.status||'PUBLISH' })
  const reset = () => setForm({ id:null, director_name_en:'', director_name_ta:'', description_en:'', description_ta:'', image_url:'', display_order:0, status:'PUBLISH' })
  const save = async (e) => {
    e.preventDefault(); setSaving(true)
    try {
      const payload = { ...form, display_order:Number(form.display_order||0) }
      if (form.id) await updateMusicDirector(form.id, payload); else await createMusicDirector(payload)
      setStatus({ type:'success', message: form.id ? 'Director updated.' : 'Director created.' }); reset(); await onSaved()
    } catch (err) { setStatus({ type:'error', message: err?.response?.data?.message || 'Unable to save director.' }) }
    finally { setSaving(false) }
  }
  return (
    <section className="admin-panel">
      <div className="admin-panel-head"><div><p>Master data</p><h2>Music Directors</h2></div></div>
      <form onSubmit={save} className="admin-music-form">
        <div className="admin-music-form-grid">
          <label><span>Director Name English</span><input value={form.director_name_en} onChange={e=>setForm(f=>({...f,director_name_en:e.target.value}))} required /></label>
          <label><span>Director Name Tamil</span><input value={form.director_name_ta} onChange={e=>setForm(f=>({...f,director_name_ta:e.target.value}))} /></label>
          <label><span>Image URL</span><input value={form.image_url} onChange={e=>setForm(f=>({...f,image_url:e.target.value}))} /></label>
          <label><span>Display Order</span><input type="number" value={form.display_order} onChange={e=>setForm(f=>({...f,display_order:e.target.value}))} /></label>
          <label><span>Status</span><select value={form.status} onChange={e=>setForm(f=>({...f,status:e.target.value}))}><option value="PUBLISH">PUBLISH</option><option value="UNPUBLISH">UNPUBLISH</option></select></label>
        </div>
        <div className="admin-music-form-actions"><button type="button" className="admin-row-action" onClick={reset}>New</button><button type="submit" className="admin-action-btn" disabled={saving}>{form.id?'Update Director':'Add Director'}</button></div>
      </form>
      <div className="admin-table-wrap admin-music-table-wrap"><table className="admin-table"><thead><tr><th>Name</th><th>Songs</th><th>Order</th><th>Status</th><th></th></tr></thead><tbody>
        {directors.map(d => <tr key={d.id}><td>{displayName(d.director_name_en,d.director_name_ta)}</td><td>{d.song_usage_count}</td><td>{d.display_order}</td><td>{d.status}</td><td><button type="button" className="admin-row-action" onClick={()=>edit(d)}>Edit</button></td></tr>)}
        {!directors.length && <tr><td colSpan="5">No directors found.</td></tr>}
      </tbody></table></div>
    </section>
  )
}

function MusicAnalyticsPanel() {
  const [period, setPeriod] = useState('last7')
  const [dateFrom, setDateFrom] = useState('')
  const [dateTo, setDateTo] = useState('')
  const [applied, setApplied] = useState({ period: 'last7', date_from: '', date_to: '' })
  const [data, setData] = useState(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [sortBy, setSortBy] = useState('total_views')
  const [sortDir, setSortDir] = useState('desc')

  useEffect(() => {
    let mounted = true
    setLoading(true); setError('')
    const params = { period: applied.period }
    if (applied.period === 'custom') { params.date_from = applied.date_from; params.date_to = applied.date_to }
    getMusicAnalytics(params)
      .then((res) => { if (mounted) setData(res.data || null) })
      .catch((e) => { if (mounted) setError(e?.response?.data?.message || 'Unable to load music analytics.') })
      .finally(() => { if (mounted) setLoading(false) })
    return () => { mounted = false }
  }, [applied])

  const rows = Array.isArray(data?.rasis) ? data.rasis : []
  const sorted = [...rows].sort((a, b) => {
    const av = Number(a?.[sortBy] || 0); const bv = Number(b?.[sortBy] || 0)
    if (av !== bv) return sortDir === 'asc' ? av - bv : bv - av
    return Number(a?.id || 0) - Number(b?.id || 0)
  })
  const maxTotal = Math.max(1, ...rows.map(r => Number(r.total_views || 0)))
  const hasData = Number(data?.total_views || 0) > 0 || Number(data?.music_page_views || 0) > 0

  const apply = () => {
    if (period === 'custom' && (!dateFrom || !dateTo)) { setError('Select both From and To dates for a custom range.'); return }
    setApplied({ period, date_from: dateFrom, date_to: dateTo })
  }

  const toggleSort = (key) => {
    if (sortBy === key) setSortDir(d => d === 'desc' ? 'asc' : 'desc')
    else { setSortBy(key); setSortDir('desc') }
  }

  const sortMark = (key) => sortBy === key ? (sortDir === 'desc' ? ' ▼' : ' ▲') : ''

  return (
    <section className="admin-panel" aria-label="Music analytics">
      <div className="admin-panel-head">
        <div>
          <p>Anonymous aggregate views (IST)</p>
          <h2>Music Analytics</h2>
        </div>
        <div className="admin-music-actions">
          <select value={period} onChange={e => setPeriod(e.target.value)} aria-label="Analytics period">
            <option value="today">Today</option>
            <option value="last7">Last 7 Days</option>
            <option value="week">This Week</option>
            <option value="month">This Month</option>
            <option value="custom">Custom Date Range</option>
          </select>
          {period === 'custom' && (
            <>
              <input type="date" value={dateFrom} onChange={e=>setDateFrom(e.target.value)} aria-label="From date" />
              <input type="date" value={dateTo} onChange={e=>setDateTo(e.target.value)} aria-label="To date" />
            </>
          )}
          <button type="button" className="admin-action-btn" onClick={apply}>Apply</button>
        </div>
      </div>

      {error ? <div className="admin-music-status is-error">{error}</div> : null}
      {loading ? <div className="admin-music-status">Loading analytics...</div> : null}

      <div className="admin-metrics admin-music-metrics" aria-label="Music analytics summary">
        {[
          ['Music Page Views', data?.music_page_views],
          ['Total Rasi Views', data?.total_views],
          ['Initial Rasi Views', data?.initial_views],
          ['Rasi Changes', data?.selection_views],
        ].map(([label, value]) => (
          <article key={label} className="admin-metric-card"><div className="admin-metric-copy"><span>{label}</span><strong>{value ?? '-'}</strong></div></article>
        ))}
      </div>
      <p className="admin-music-muted" style={{marginTop:0}}>Metrics show views (not unique visitors). Rasi tracking is separate from existing website traffic page-view tracking.</p>

      {!loading && data && !hasData ? (
        <div className="admin-music-status">No tracking data for the selected date range.</div>
      ) : null}

      <div className="admin-music-analytics-layout">
        <div className="admin-table-wrap admin-music-table-wrap">
          <table className="admin-table admin-music-table">
            <thead>
              <tr>
                <th>Zodiac</th>
                <th>Rasi</th>
                <th>Initial Views</th>
                <th><button type="button" className="admin-music-sort" onClick={()=>toggleSort('selection_views')}>Rasi Changes{sortMark('selection_views')}</button></th>
                <th><button type="button" className="admin-music-sort" onClick={()=>toggleSort('total_views')}>Total Views{sortMark('total_views')}</button></th>
                <th>% of total</th>
              </tr>
            </thead>
            <tbody>
              {sorted.map(r => (
                <tr key={r.id}>
                  <td>{r.zodiac_symbol || '-'}</td>
                  <td><strong>{displayName(r.name_en, r.name_ta)}</strong></td>
                  <td>{r.initial_views ?? 0}</td>
                  <td>{r.selection_views ?? 0}</td>
                  <td>{r.total_views ?? 0}</td>
                  <td>{Number(r.percentage || 0).toFixed(1)}%</td>
                </tr>
              ))}
              {!sorted.length && <tr><td colSpan="6">No Rasi data.</td></tr>}
            </tbody>
          </table>
        </div>

        <div className="admin-music-bars" aria-label="Rasi popularity chart">
          <h3 className="admin-music-bars-title">Rasi popularity (Total Views)</h3>
          {sorted.map(r => {
            const total = Number(r.total_views || 0)
            const pct = Math.max(0, Math.min(100, (total / maxTotal) * 100))
            return (
              <div key={r.id} className="admin-music-bar-row">
                <span className="admin-music-bar-label" title={displayName(r.name_en, r.name_ta)}>{r.zodiac_symbol || ''} {(r.name_en || '').slice(0,3)}</span>
                <div className="admin-music-bar-track"><div className="admin-music-bar-fill" style={{ width: pct + '%' }} /></div>
                <span className="admin-music-bar-value">{total}</span>
              </div>
            )
          })}
          {!sorted.length && <div className="admin-music-muted">No chart data.</div>}
        </div>
      </div>
    </section>
  )
}

function parseYouTubeId(input) {
  const raw = String(input || '').trim()
  if (!raw) return ''
  if (/^[A-Za-z0-9_-]{11}$/.test(raw)) return raw
  let url
  try { url = new URL(raw) } catch { return '' }
  const host = url.hostname.toLowerCase().replace(/^www\./, '')
  const parts = url.pathname.split('/').filter(Boolean)
  let id = ''
  if (host === 'youtu.be') id = parts[0] || ''
  else if (host === 'youtube.com' || host === 'm.youtube.com' || host === 'music.youtube.com' || host === 'youtube-nocookie.com') {
    if (url.pathname === '/watch') id = url.searchParams.get('v') || ''
    else if (parts[0] === 'embed' || parts[0] === 'shorts' || parts[0] === 'live' || parts[0] === 'v') id = parts[1] || ''
  }
  return /^[A-Za-z0-9_-]{11}$/.test(id) ? id : ''
}

function MusicEmbedTester() {
  const [url, setUrl] = useState('')
  const [testUrl, setTestUrl] = useState('')
  const [status, setStatus] = useState({ tone: 'idle', label: 'Paste a YouTube URL to test.', detail: '' })
  const [playerNonce, setPlayerNonce] = useState(0)
  const containerRef = useRef(null)
  const playerRef = useRef(null)
  const mountedRef = useRef(true)

  useEffect(() => () => {
    mountedRef.current = false
    try { playerRef.current?.destroy?.() } catch {}
    playerRef.current = null
  }, [])

  const destroyPlayer = () => {
    try { playerRef.current?.destroy?.() } catch {}
    playerRef.current = null
    if (containerRef.current) containerRef.current.innerHTML = ''
  }

  useEffect(() => {
    destroyPlayer()
    const videoId = parseYouTubeId(testUrl)
    if (!testUrl) { setStatus({ tone: 'idle', label: 'Paste a YouTube URL to test.', detail: '' }); return }
    if (!videoId) { setStatus({ tone: 'amber', label: 'Invalid YouTube URL.', detail: 'Use a standard watch, youtu.be, Shorts, or embed URL.' }); return }

    let cancelled = false
    setStatus({ tone: 'loading', label: 'Testing embed...', detail: 'Loading YouTube player and attempting playback.' })

    loadYouTubeIframeApi().then((YT) => {
      if (cancelled || !mountedRef.current || !containerRef.current) return
      destroyPlayer()
      const el = document.createElement('div')
      containerRef.current.appendChild(el)
      const player = new YT.Player(el, {
        width: '100%',
        height: '100%',
        videoId,
        host: 'https://www.youtube-nocookie.com',
        playerVars: { autoplay: 1, mute: 1, rel: 0, modestbranding: 1, playsinline: 1, origin: window.location.origin },
        events: {
          onReady: (e) => {
            if (cancelled) return
            setStatus({ tone: 'green', label: 'Embeddable – Player loaded.', detail: 'Playback was attempted. Autoplay may be blocked by the browser; this does not mean embedding is disabled.' })
            try { e.target.mute(); e.target.playVideo() } catch {}
          },
          onStateChange: (e) => {
            if (cancelled) return
            // PLAYING=1, BUFFERING=3, CUED=5
            if (e.data === 1 || e.data === 3) {
              setStatus({ tone: 'green', label: 'Embeddable – Playback verified.', detail: 'The YouTube player started playback for this video.' })
            } else if (e.data === 5) {
              setStatus({ tone: 'green', label: 'Embeddable – Player loaded.', detail: 'Video is cued in the embed player. Embedding is available.' })
            }
            // PAUSED/UNSTARTED are ignored to avoid mislabeling autoplay-block as non-embeddable.
          },
          onError: (e) => {
            if (cancelled) return
            const code = Number(e?.data)
            if (code === 101 || code === 150) {
              setStatus({ tone: 'red', label: 'Embedding disabled (error 101/150).', detail: 'The video owner has disabled embedding on other websites.' })
            } else {
              setStatus({ tone: 'amber', label: `Video unavailable or playback error (${code || 'unknown'}).`, detail: 'The video may be unavailable, private, removed, region-restricted, or affected by a referrer/origin playback error.' })
            }
          },
        },
      })
      playerRef.current = player
    }).catch((err) => {
      if (cancelled) return
      setStatus({ tone: 'amber', label: 'Unable to load YouTube IFrame API.', detail: err?.message || 'Check network access and try again.' })
    })

    return () => { cancelled = true; destroyPlayer() }
  }, [testUrl, playerNonce]) // eslint-disable-line react-hooks/exhaustive-deps

  const normalizedId = parseYouTubeId(url)
  const openUrl = normalizedId ? `https://www.youtube.com/watch?v=${normalizedId}` : (String(url).trim().startsWith('http') ? String(url).trim() : '')

  const submit = (e) => { e.preventDefault(); const v = url.trim(); setTestUrl(v); setPlayerNonce(n => n + 1) }
  const clear = () => { setUrl(''); setTestUrl(''); setPlayerNonce(n => n + 1); destroyPlayer(); setStatus({ tone: 'idle', label: 'Paste a YouTube URL to test.', detail: '' }) }
  const testAgain = () => { if (!url.trim()) return; setTestUrl(url.trim()); setPlayerNonce(n => n + 1) }

  return (
    <section className="admin-panel">
      <div className="admin-panel-head">
        <div><p>Music Management tool</p><h2>YouTube Embed Tester</h2></div>
      </div>
      <form className="admin-music-form" onSubmit={submit}>
        <label className="admin-music-field admin-music-span2">
          <span>YouTube video URL</span>
          <input
            type="text"
            value={url}
            onChange={e => {
              const v = e.target.value
              setUrl(v)
              const t = v.trim()
              if (!t) { if (testUrl) { setTestUrl(''); setPlayerNonce(n => n + 1) } return }
              const id = parseYouTubeId(t)
              if (id && t !== testUrl) { setTestUrl(t); setPlayerNonce(n => n + 1) }
            }}
            placeholder="https://www.youtube.com/watch?v=... / youtu.be/... / shorts/... / embed/..."
            autoComplete="off"
            spellCheck="false"
          />
        </label>
        <div className="admin-music-actions">
          <button type="submit" className="admin-action-btn">Test / Play</button>
          <button type="button" className="admin-row-action" onClick={testAgain} disabled={!url.trim()}>Test Again</button>
          <button type="button" className="admin-row-action" onClick={clear}>Clear</button>
          {openUrl ? <a className="admin-row-action" href={openUrl} target="_blank" rel="noopener noreferrer">Open on YouTube</a> : <span className="admin-music-muted">Open on YouTube</span>}
        </div>
      </form>

      <div className={`admin-music-embed-status is-${status.tone}`} role="status" aria-live="polite">
        <strong>{status.label}</strong>
        {status.detail ? <p>{status.detail}</p> : null}
      </div>

      <div className="admin-music-embed-frame">
        <div ref={containerRef} className="admin-music-embed-player" />
        {!testUrl && <div className="admin-music-embed-placeholder">Embedded player will appear here.</div>}
      </div>
      <p className="admin-music-muted">Uses YouTube IFrame Player API (no API key). A paused/blocked autoplay is not reported as non-embeddable.</p>
    </section>
  )
}
