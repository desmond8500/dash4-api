/*
 * Pont Dash4 ↔ DashCAD. Chargé après DashCAD (fichier d'origine intact, voir dashcad/README.md), dans une iframe
 * de dash4-web (servie par l'API) ou de dash4-mobile (copie locale, hors ligne).
 *
 * Messages (window.postMessage, champ `dash4: 1`) :
 *   DashCAD → Dash4 : ready { version } · dirty · save { doc, name, render, markers } · pick-equipment { index, code, tag, current }
 *   Dash4 → DashCAD : open { doc, name, readOnly, equipment: [{ id, label }] } · linked { index, equipment | null }
 *                     saved { revision } · save-failed { message } · request-save
 * `doc` : le projet DashCAD (texte JSON, comme un fichier .dashcad). `render` : image JPEG du plan (data URL) pour le DOE.
 * `markers` : symboles liés à un équipement Dash4 ({ equipment_id, label, x, y } avec x, y de 0 à 1).
 */
;(function () {
  'use strict'
  if (window.parent === window) return // DashCAD ouvert seul : rien à faire
  const VERSION = (document.title.match(/\d+\.\d+\.\d+/) || [''])[0]
  let hostOrigin = null // fixé par le premier message « open » (l'API limite les pages qui peuvent afficher DashCAD)
  let loading = false
  let dirty = false
  let readOnly = false
  let saving = false
  let equipmentNames = new Map()

  const post = (msg) => window.parent.postMessage({ dash4: 1, ...msg }, hostOrigin || '*')

  // --- Barre Dash4 : bouton Enregistrer et état ------------------------------------------------------
  const bar = document.createElement('span')
  bar.id = 'dash4Bar'
  bar.innerHTML = '<button id="dash4Save" title="Enregistrer dans Dash4 (Ctrl + S)" aria-label="Enregistrer dans Dash4"><svg aria-hidden="true" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><path d="M4 3H17L21 7V21H4ZM8 3V9H16V3M8 21V14H16V21"/></svg><span>Enregistrer</span></button><small id="dash4State" aria-live="polite"></small>'
  const style = document.createElement('style')
  style.textContent = '#dash4Bar{display:flex;align-items:center;gap:4px}#dash4Save{background:#42e7a5;color:#06281e;font-weight:bold;display:flex;align-items:center;gap:5px;padding:7px 10px}#dash4Save:disabled{opacity:.5}#dash4Save[hidden]{display:none}#save.dash4Download{background:transparent;color:inherit;font-weight:normal;border-color:var(--edge)}#dash4State{margin-right:0;white-space:nowrap}#dash4State.dirty{color:#f3c969}#dash4State.error{color:#ff8a8a}#dash4Link{margin:8px 0;padding:8px;border:1px solid var(--edge);border-radius:8px;display:flex;flex-wrap:wrap;align-items:center;gap:6px}#dash4Link b{font-size:13px;margin:0}@media(max-width:820px){#dash4Save span{display:none}#dash4State{font-size:0}#dash4State.dirty::after{content:"●";font-size:14px}}'
  document.head.append(style)
  // Le bouton « Enregistrer » de DashCAD télécharge un fichier .dashcad : renommé pour ne pas le confondre
  const download = document.getElementById('save')
  if (download) {
    download.classList.add('dash4Download')
    download.title = 'Télécharger le fichier .dashcad'
    download.setAttribute('aria-label', 'Télécharger le fichier .dashcad')
    for (const n of download.childNodes) if (n.nodeType === 3 && n.textContent.trim()) n.textContent = 'Télécharger'
    for (const n of download.querySelectorAll('span')) if (n.textContent.trim() === 'Enregistrer') n.textContent = 'Télécharger'
  }
  const docname = document.getElementById('docname')
  docname.after(bar)
  const saveButton = document.getElementById('dash4Save')
  const state = document.getElementById('dash4State')
  saveButton.disabled = true
  saveButton.addEventListener('click', () => save())

  function setState(text, kind = '') {
    state.textContent = text
    state.className = kind
  }
  function markDirty() {
    if (loading || readOnly) return
    if (!dirty) post({ type: 'dirty' })
    dirty = true
    setState('Modifié', 'dirty')
  }

  // Toute modification passe par la copie de secours de DashCAD (queueBackup) : c'est là qu'on la repère
  const originalBackup = window.queueBackup
  window.queueBackup = function () {
    markDirty()
    return originalBackup.apply(this, arguments)
  }

  // Ctrl + S : enregistrer dans Dash4 (avant les raccourcis de DashCAD)
  window.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
      e.preventDefault()
      e.stopImmediatePropagation()
      save()
    }
  }, true)

  // --- Fiche d'un équipement : lien vers l'équipement Dash4 -----------------------------------------
  const card = document.getElementById('card')
  const link = document.createElement('div')
  link.id = 'dash4Link'
  link.innerHTML = '<b>Équipement Dash4 :</b> <span id="dash4LinkName"></span> <button type="button" id="dash4Pick">Choisir…</button> <button type="button" id="dash4Unlink">Délier</button>'
  card.querySelector('button.on').before(link)
  const linkName = document.getElementById('dash4LinkName')
  const pickButton = document.getElementById('dash4Pick')
  const unlinkButton = document.getElementById('dash4Unlink')
  const selectedEquipment = () => [...selected].filter((i) => equipment(data[i]))
  function refreshLink() {
    const items = selectedEquipment()
    link.hidden = !hostOrigin
    if (items.length !== 1) {
      linkName.textContent = items.length ? 'un seul équipement à la fois' : ''
      pickButton.disabled = unlinkButton.disabled = true
      return
    }
    const id = attr(data[items[0]]).equipment
    linkName.textContent = id ? equipmentNames.get(Number(id)) || `n° ${id}` : 'aucun'
    pickButton.disabled = readOnly || !modifiable(data[items[0]])
    unlinkButton.disabled = readOnly || !id || !modifiable(data[items[0]])
  }
  const originalOpenCard = window.openCard
  window.openCard = function () {
    const r = originalOpenCard.apply(this, arguments)
    refreshLink()
    return r
  }
  pickButton.addEventListener('click', () => {
    const [index] = selectedEquipment()
    if (index === undefined) return
    const o = data[index]
    post({ type: 'pick-equipment', index, code: codeOf(o), tag: labelFor(index), current: attr(o).equipment ? Number(attr(o).equipment) : null })
  })
  unlinkButton.addEventListener('click', () => {
    const [index] = selectedEquipment()
    if (index === undefined) return
    applyLink(index, null)
  })

  function applyLink(index, eq) {
    const o = data[index]
    if (!equipment(o)) return
    saveState()
    const next = { ...attr(o) }
    if (eq) {
      next.equipment = String(eq.id)
      if (!next.tag && eq.label) next.tag = String(eq.label).slice(0, 120)
      if (!next.article && eq.article_id) next.article = String(eq.article_id)
      equipmentNames.set(eq.id, eq.label || `n° ${eq.id}`)
    } else {
      delete next.equipment
    }
    o.attrs = next
    refreshLink()
    ui()
  }

  // --- Enregistrement --------------------------------------------------------------------------------
  /** Image du plan (première feuille de mise en page, sinon un A3 paysage) pour le DOE et les PDF. */
  async function renderPlan() {
    if (!data.length) return null
    try {
      const paper = book.pages[0] ? structuredClone(book.pages[0]) : Object.assign(newPaper(), { format: 'A3', orient: 'Paysage' })
      const { svg, w, h } = composePaper(paper, 0)
      const url = URL.createObjectURL(svg)
      const im = new Image()
      try {
        im.src = url
        await im.decode()
      } finally {
        URL.revokeObjectURL(url)
      }
      const res = Math.min(6, 3000 / Math.max(w, h))
      const c = document.createElement('canvas')
      c.width = Math.round(w * res)
      c.height = Math.round(h * res)
      const g = c.getContext('2d')
      g.fillStyle = '#fff'
      g.fillRect(0, 0, c.width, c.height)
      g.drawImage(im, 0, 0, c.width, c.height)
      return { url: c.toDataURL('image/jpeg', 0.9), width: c.width, height: c.height, bounds: paperBounds(paper) }
    } catch (e) {
      console.warn('DashCAD → Dash4 : aperçu impossible', e)
      return null
    }
  }

  /** Symboles liés à un équipement Dash4, avec leur position relative dans le dessin. */
  function linkedMarkers(bounds) {
    const [l, r, u, v] = bounds || [0, 1, 0, 1]
    const rel = (value, a, b) => (b > a ? Math.min(1, Math.max(0, (value - a) / (b - a))) : 0.5)
    const seen = new Set()
    const out = []
    data.forEach((o, i) => {
      const id = Number(attr(o).equipment)
      if (!equipment(o) || !Number.isInteger(id) || id <= 0 || seen.has(id)) return
      seen.add(id)
      out.push({ equipment_id: id, label: labelFor(i).slice(0, 120), x: rel(o.p[0], l, r), y: rel(o.p[1], u, v) })
    })
    return out
  }

  async function save() {
    if (readOnly || saving || !hostOrigin) return
    if (drag || pointers.size) return
    saving = true
    saveButton.disabled = true
    setState('Enregistrement…')
    try {
      syncWires()
      const doc = JSON.stringify(planSnapshot())
      const render = await renderPlan()
      post({ type: 'save', doc, name: docname.textContent.trim().slice(0, 255), render: render && { url: render.url, width: render.width, height: render.height }, markers: linkedMarkers(render?.bounds) })
    } catch (e) {
      saving = false
      saveButton.disabled = false
      setState('Échec', 'error')
      alert('Enregistrement impossible : ' + e.message)
    }
  }

  // --- Messages de Dash4 -----------------------------------------------------------------------------
  function open(msg) {
    readOnly = !!msg.readOnly
    equipmentNames = new Map((msg.equipment || []).map((e) => [Number(e.id), e.label || `n° ${e.id}`]))
    const name = (msg.name || 'Plan').slice(0, 120)
    const text = msg.doc || JSON.stringify({ version: 2, data: [], unitName: 'm', layers: defaults(), activeLayer: -1, fieldsVisible: true, sheet: null, book: { pages: [], logo: '' }, planGuard: false })
    const ask = window.confirm
    loading = true
    window.confirm = () => true // remplacement du plan d'exemple sans question
    data = [] // le plan d'exemple n'est pas gardé
    Promise.resolve(loadProject({ name, text: async () => text }))
      .then(() => {
        docname.textContent = name
        if (readOnly) {
          planGuard = true
          refreshGuard()
        }
        fit()
        ui()
      })
      .finally(() => {
        window.confirm = ask
        loading = false
        dirty = false
        saveButton.hidden = readOnly
        saveButton.disabled = readOnly
        setState(readOnly ? 'Lecture seule' : 'Enregistré')
        post({ type: 'opened' })
      })
  }

  window.addEventListener('message', (e) => {
    if (e.source !== window.parent) return
    const msg = e.data
    if (!msg || msg.dash4 !== 1) return
    if (hostOrigin === null) {
      if (msg.type !== 'open') return
      hostOrigin = e.origin === 'null' ? '*' : e.origin
    } else if (e.origin !== hostOrigin && hostOrigin !== '*') {
      return
    }
    switch (msg.type) {
      case 'open':
        open(msg)
        break
      case 'linked':
        if (Number.isInteger(msg.index)) applyLink(msg.index, msg.equipment || null)
        break
      case 'saved':
        saving = false
        dirty = false
        saveButton.disabled = false
        setState('Enregistré')
        break
      case 'save-failed':
        saving = false
        saveButton.disabled = false
        setState('Non enregistré', 'error')
        break
      case 'request-save':
        save()
        break
    }
  })

  post({ type: 'ready', version: VERSION })
})()
