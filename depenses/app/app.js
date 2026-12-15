/* Suivi des dépenses – application mobile (PWA). Aucun outil de construction : fichiers servis tels quels. */
(() => {
  'use strict';

  /* ───────── État ───────── */
  const CLE_CONF = 'depenses.conf';
  const CLE_CACHE = 'depenses.cache';
  const conf = Object.assign({ url: '', code: '', demo: false }, lireJSON(CLE_CONF));
  // Servie par Google Apps Script (HtmlService) : l'API est appelée sans adresse, par google.script.run.
  const GAS = !!(window.google && google.script && google.script.run);
  const branche = () => GAS || !!conf.url;
  let donnees = lireJSON(CLE_CACHE);      // { budget, bons, lignes, statuts, maj }
  let horsLigne = false;
  let periode = 'tout';
  let filtreStatut = '';
  let recherche = '';
  let brouillon = null;                    // bon en cours de saisie

  const $vue = document.getElementById('vue');
  const $titre = document.getElementById('titre');
  const $etat = document.getElementById('etat');

  function lireJSON(k) { try { return JSON.parse(localStorage.getItem(k)) || null; } catch (e) { return null; } }
  function ecrireJSON(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch (e) { /* stockage plein */ } }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
  const fmt = new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
  function usd(n) { return n == null || isNaN(n) ? '—' : fmt.format(n) + ' $'; }
  function dateFr(s) { if (!s) return '—'; const m = String(s).match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? `${m[3]}/${m[2]}/${m[1]}` : s; }
  function aujourdhui() { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }

  function toast(msg, ms = 3000) {
    const t = document.getElementById('toast');
    t.textContent = msg; t.hidden = false;
    clearTimeout(toast._t); toast._t = setTimeout(() => { t.hidden = true; }, ms);
  }

  /* ───────── API (Apps Script) ───────── */
  async function api(action, params = {}) {
    if (conf.demo) return apiDemo(action, params);
    if (GAS) return new Promise((ok, ko) => google.script.run
      .withSuccessHandler(j => {
        if (j && j.ok) return ok(j);
        const err = new Error((j && j.erreur) || 'Erreur inconnue.'); err.codeRefuse = j && j.code_refuse; ko(err);
      })
      .withFailureHandler(e => ko(new Error('Connexion au serveur impossible : ' + ((e && e.message) || e))))
      .appel(Object.assign({ code: conf.code, action }, params)));
    if (!conf.url) throw new Error('Renseignez l’adresse de l’API dans Réglages.');
    const r = await fetch(conf.url, {
      method: 'POST',
      headers: { 'Content-Type': 'text/plain;charset=utf-8' },   // évite la pré-vérification CORS
      body: JSON.stringify(Object.assign({ code: conf.code, action }, params))
    });
    if (!r.ok) throw new Error('Le serveur a répondu ' + r.status + '.');
    let j;
    try { j = await r.json(); } catch (e) { throw new Error('Réponse inattendue : vérifiez l’adresse de l’API et l’accès « Tout le monde » du déploiement.'); }
    if (!j.ok) { const err = new Error(j.erreur || 'Erreur inconnue.'); err.codeRefuse = j.code_refuse; throw err; }
    return j;
  }

  function apiDemo(action, p) {
    const D = window.DEMO;
    const attendre = ms => new Promise(r => setTimeout(r, ms));
    switch (action) {
      case 'ping': return Promise.resolve({ ok: true, classeur: 'Démonstration', ia: 'démo' });
      case 'lire': return Promise.resolve({ ok: true, budget: D.budget, bons: D.bons, lignes: D.lignes, statuts: D.statuts, maj: new Date().toISOString() });
      case 'extraire': return attendre(1500).then(() => ({ ok: true, bon: JSON.parse(JSON.stringify(D.lecture)) }));
      case 'enregistrer': {
        const n = 'BC-' + String(D.bons.length + 1).padStart(2, '0');
        D.bons.push(Object.assign({}, p.bon, { numero: n, photo: '' }));
        (p.lignes || []).forEach(l => D.lignes.push(Object.assign({ numero: n, fournisseur: p.bon.fournisseur, prix_total: (l.qte || 0) * (l.prix_unitaire || 0) }, l)));
        return attendre(600).then(() => ({ ok: true, numero: n }));
      }
      case 'statut': { const b = D.bons.find(x => x.numero === p.numero); if (b) { b.statut = p.statut; if (p.statut === 'Validé' && !b.date_validation) b.date_validation = aujourdhui(); } return Promise.resolve({ ok: true }); }
      case 'budget': D.budget = Number(p.montant); return Promise.resolve({ ok: true, budget: D.budget });
      case 'photo': return Promise.reject(new Error('Pas de photo en mode démonstration.'));
    }
    return Promise.reject(new Error('Action inconnue'));
  }

  // Les données déjà connues s'affichent tout de suite ; la mise à jour se fait en arrière-plan.
  // charger._t = 0 force une lecture complète (après un enregistrement, par exemple).
  async function charger(forcer) {
    if (!forcer && donnees && charger._t) {
      if (Date.now() - charger._t > 60000) rafraichirFond();
      return donnees;
    }
    return telecharger();
  }
  let lectureEnCours = null;
  function telecharger() {
    if (!lectureEnCours) lectureEnCours = lireServeur().finally(() => { lectureEnCours = null; });
    return lectureEnCours;
  }
  function rafraichirFond() {
    if (lectureEnCours) return;
    const avant = JSON.stringify(donnees);
    telecharger().then(d => {
      const nom = (hashActuel() || 'tableau').split('/')[0];
      if (JSON.stringify(d) !== avant && ['tableau', 'bons', 'bon'].includes(nom)) { const y = window.scrollY; route(); window.scrollTo(0, y); }
    }).catch(() => {});
  }
  async function lireServeur() {
    try {
      const j = await api('lire');
      donnees = { budget: j.budget, bons: j.bons, lignes: j.lignes, statuts: j.statuts, maj: j.maj, classeur: j.classeur || null, taux_eur: j.taux_eur || null, taux_fc: j.taux_fc || null, compte: j.compte || '' };
      if (!conf.demo) ecrireJSON(CLE_CACHE, donnees);
      charger._t = Date.now();
      horsLigne = false;
    } catch (e) {
      if (e.codeRefuse) { conf.code = ''; ecrireJSON(CLE_CONF, conf); }
      if (!donnees) throw e;
      horsLigne = true;
      toast('Hors ligne : affichage des dernières données (' + (donnees.maj || '').replace('T', ' ').slice(0, 16) + ').', 4000);
    }
    majEtat();
    return donnees;
  }

  function majEtat() {
    if (conf.demo) { $etat.hidden = false; $etat.textContent = 'Démo'; }
    else if (horsLigne) { $etat.hidden = false; $etat.textContent = 'Hors ligne'; }
    else $etat.hidden = true;
  }

  /* ───────── Routage ───────── */
  const VUES = { tableau: vueTableau, bons: vueBons, bon: vueBon, nouveau: vueNouveau, reglages: vueReglages };

  // Dans Google Apps Script, la page vit dans un cadre où l'adresse (#…) n'est pas fiable :
  // la navigation est alors gardée en mémoire.
  let hashInterne = '';
  function hashActuel() { return GAS ? hashInterne : location.hash.slice(1); }
  function aller(h) {
    if (GAS) { hashInterne = h; route(); }
    else if (location.hash.slice(1) === h) route();
    else location.hash = h;
  }
  document.addEventListener('click', e => {
    const a = e.target.closest && e.target.closest('a[href^="#"]');
    if (!a) return;
    e.preventDefault();
    aller(a.getAttribute('href').slice(1));
  });

  function route() {
    const [nom, arg] = (hashActuel() || 'tableau').split('/');
    const configure = conf.demo || (branche() && conf.code);
    const cible = !configure && nom !== 'reglages' ? 'reglages' : (VUES[nom] ? nom : 'tableau');
    document.querySelectorAll('.onglets a').forEach(a => a.classList.toggle('actif', a.dataset.vue === (cible === 'bon' ? 'bons' : cible)));
    window.scrollTo(0, 0);
    Promise.resolve(VUES[cible](arg ? decodeURIComponent(arg) : '')).catch(erreurVue);
  }
  window.addEventListener('hashchange', route);
  document.getElementById('btn-actualiser').addEventListener('click', () => {
    if (!(conf.demo || (branche() && conf.code))) return route();
    chargement('Actualisation…');
    charger._t = 0;
    route();
  });

  function chargement(msg) { $vue.innerHTML = `<div class="chargement"><span class="rouage"></span><p>${esc(msg || 'Chargement…')}</p></div>`; }
  function erreurVue(e) {
    $vue.innerHTML = `<div class="alerte erreur"><b>Impossible d’afficher la page.</b><br>${esc(e.message || e)}</div>
      <a class="btn second" href="#reglages">Vérifier les réglages</a>`;
  }

  /* ───────── Calculs ───────── */
  function dansPeriode(b) {
    if (periode === 'tout' || !b.date) return periode === 'tout';
    const d = new Date(b.date + 'T00:00:00'), n = new Date();
    if (periode === 'mois') return d.getFullYear() === n.getFullYear() && d.getMonth() === n.getMonth();
    if (periode === 'trimestre') return d.getFullYear() === n.getFullYear() && Math.floor(d.getMonth() / 3) === Math.floor(n.getMonth() / 3);
    if (periode === 'annee') return d.getFullYear() === n.getFullYear();
    return true;
  }
  // Même règle que la cellule B2 du classeur : ni « Annulé » ni « En attente ».
  const engage = b => b.statut !== 'Annulé' && b.statut !== 'En attente';

  function grouper(bons, cle) {
    const m = new Map();
    bons.forEach(b => { const k = (b[cle] || '').trim() || 'Non renseigné'; m.set(k, (m.get(k) || 0) + (b.montant || 0)); });
    return [...m.entries()].sort((a, b) => b[1] - a[1]);
  }

  function barres(paires, max = 6) {
    if (!paires.length) return '<p class="sous">Aucune dépense sur la période.</p>';
    let rows = paires;
    if (paires.length > max) {
      const autres = paires.slice(max - 1).reduce((t, p) => t + p[1], 0);
      rows = paires.slice(0, max - 1).concat([['Autres (' + (paires.length - max + 1) + ')', autres]]);
    }
    const haut = Math.max(...rows.map(r => r[1])) || 1;
    return '<div class="barres" role="list">' + rows.map(([nom, v]) => {
      const pct = Math.max(1, Math.round(v / haut * 100));
      // la valeur est placée après la barre, ou dedans à droite si la barre est longue
      const pos = pct > 70 ? `right:${100 - pct}%;padding-right:6px;color:var(--surface-1)` : `left:${pct}%`;
      return `<div class="barre-l" role="listitem" title="${esc(nom)} : ${esc(usd(v))}" tabindex="0">
        <span class="nom">${esc(nom)}</span>
        <span class="piste"><div class="rempli" style="width:${pct}%"></div><span class="val" style="${pos}">${esc(usd(v))}</span></span>
      </div>`;
    }).join('') + '</div>';
  }

  function badge(s) { return `<span class="statut" data-s="${esc(s)}">${esc(s || '—')}</span>`; }

  function puces(choix, actuel, attr) {
    return '<div class="puces" role="group">' + choix.map(([v, l]) =>
      `<button class="puce ${v === actuel ? 'actif' : ''}" data-${attr}="${esc(v)}" aria-pressed="${v === actuel}">${esc(l)}</button>`).join('') + '</div>';
  }

  /* ───────── Vue : tableau de bord ───────── */
  async function vueTableau() {
    $titre.textContent = 'Tableau de bord';
    if (!donnees) chargement();
    const d = await charger();
    const bons = d.bons.filter(dansPeriode);
    const eng = bons.filter(engage);
    const totalEng = eng.reduce((t, b) => t + b.montant, 0);
    const attente = bons.filter(b => b.statut === 'En attente');
    const budget = d.budget;
    const pct = budget ? Math.min(100, totalEng / budget * 100) : 0;
    const parStatut = (d.statuts || []).map(s => {
      const l = bons.filter(b => b.statut === s);
      return [s, l.length, l.reduce((t, b) => t + b.montant, 0)];
    });
    const derniers = bons.slice().sort((a, b) => (b.saisi_le || b.date || '').localeCompare(a.saisi_le || a.date || '')).slice(0, 5);

    $vue.innerHTML = `
      ${puces([['tout', 'Tout'], ['mois', 'Ce mois'], ['trimestre', 'Ce trimestre'], ['annee', 'Cette année']], periode, 'periode')}
      <section class="carte hero" aria-label="Budget">
        <span class="sous">Total engagé (validé, livré, payé)</span>
        <span class="valeur">${usd(totalEng)}</span>
        ${budget ? `<div class="jauge ${totalEng > budget ? 'depasse' : ''}" role="meter" aria-valuemin="0" aria-valuemax="${budget}" aria-valuenow="${totalEng}" aria-label="Part du budget engagée"><div style="width:${pct}%"></div></div>
          <span class="sous">${Math.round(totalEng / budget * 100)} % du budget du trimestre${periode !== 'trimestre' && periode !== 'tout' ? ' (période filtrée)' : ''}</span>` : ''}
        <div class="trio">
          <div>Budget<b>${budget ? usd(budget) : '<a href="#reglages">À saisir</a>'}</b></div>
          <div>Solde<b>${budget ? usd(budget - totalEng) : '—'}</b></div>
          <div>En attente<b>${usd(attente.reduce((t, b) => t + b.montant, 0))}</b></div>
        </div>
      </section>

      <section class="carte">
        <h2>Bons par statut</h2>
        <div class="tuiles">${parStatut.map(([s, n, m]) => `
          <button class="tuile" data-statut="${esc(s)}">${badge(s)}<div class="n">${n}</div><div class="m">${usd(m)}</div></button>`).join('')}
        </div>
      </section>

      <section class="carte"><h2>Engagé par fournisseur</h2>${barres(grouper(eng, 'fournisseur'))}</section>
      <section class="carte"><h2>Engagé par service</h2>${barres(grouper(eng, 'service'))}</section>
      <section class="carte"><h2>Engagé par ligne budgétaire</h2>${barres(grouper(eng, 'ligne_budgetaire'))}</section>

      <section class="carte">
        <h2>Derniers bons</h2>
        <div class="liste">${derniers.map(carteBon).join('') || '<p class="sous">Aucun bon.</p>'}</div>
        <details><summary>Voir les chiffres en tableau</summary>${tableauChiffres(eng)}</details>
      </section>
      <p class="sous">Mis à jour : ${esc((d.maj || '').replace('T', ' ').slice(0, 16))}</p>`;

    $vue.querySelectorAll('[data-periode]').forEach(b => b.onclick = () => { periode = b.dataset.periode; vueTableau(); });
    $vue.querySelectorAll('.tuile').forEach(b => b.onclick = () => { filtreStatut = b.dataset.statut; aller('bons'); });
  }

  function tableauChiffres(eng) {
    const ligne = ([k, v]) => `<tr><td>${esc(k)}</td><td class="n">${usd(v)}</td></tr>`;
    return `<table><thead><tr><th>Fournisseur</th><th class="n">Engagé</th></tr></thead><tbody>${grouper(eng, 'fournisseur').map(ligne).join('')}</tbody></table>
      <br><table><thead><tr><th>Service</th><th class="n">Engagé</th></tr></thead><tbody>${grouper(eng, 'service').map(ligne).join('')}</tbody></table>`;
  }

  function carteBon(b) {
    return `<a class="bon" href="#bon/${encodeURIComponent(b.numero)}">
      <span class="f">${esc(b.fournisseur)}</span><span class="mt">${usd(b.montant)}</span>
      <span class="sous">${esc(b.numero)} · ${dateFr(b.date)}</span><span>${badge(b.statut)}</span>
      <span class="o">${esc(b.objet || b.service || '')}</span></a>`;
  }

  /* ───────── Vue : liste des bons ───────── */
  async function vueBons() {
    $titre.textContent = 'Bons de commande';
    if (!donnees) chargement();
    const d = await charger();
    const dessiner = () => {
      const q = recherche.toLowerCase();
      const l = d.bons.filter(b => (!filtreStatut || b.statut === filtreStatut) &&
        (!q || [b.numero, b.fournisseur, b.objet, b.service, b.demandeur, b.ligne_budgetaire, b.numero_document].join(' ').toLowerCase().includes(q)))
        .sort((a, b) => (b.date || '').localeCompare(a.date || ''));
      const total = l.reduce((t, b) => t + b.montant, 0);
      document.getElementById('res').innerHTML = `<p class="sous">${l.length} bon(s) · ${usd(total)}</p>` + (l.map(carteBon).join('') || '<p class="sous">Aucun bon ne correspond.</p>');
    };
    $vue.innerHTML = `
      <label for="q" class="cache">Rechercher</label>
      <input id="q" type="search" placeholder="Rechercher : fournisseur, objet, n°…" value="${esc(recherche)}">
      <div style="height:10px"></div>
      ${puces([['', 'Tous']].concat((d.statuts || []).map(s => [s, s])), filtreStatut, 'filtre')}
      <div id="res" class="liste"></div>`;
    $vue.querySelector('#q').oninput = e => { recherche = e.target.value; dessiner(); };
    $vue.querySelectorAll('[data-filtre]').forEach(b => b.onclick = () => {
      filtreStatut = b.dataset.filtre;
      $vue.querySelectorAll('[data-filtre]').forEach(x => { x.classList.toggle('actif', x === b); x.setAttribute('aria-pressed', x === b); });
      dessiner();
    });
    dessiner();
  }

  /* ───────── Vue : détail d'un bon ───────── */
  async function vueBon(numero) {
    $titre.textContent = numero;
    const d = await charger();
    const b = d.bons.find(x => x.numero === numero);
    if (!b) { $vue.innerHTML = '<div class="alerte erreur">Bon introuvable.</div><a class="btn second" href="#bons">Retour</a>'; return; }
    const lignes = d.lignes.filter(l => l.numero === numero);
    const somme = lignes.reduce((t, l) => t + (l.prix_total || 0), 0);
    $vue.innerHTML = `
      <section class="carte">
        <div style="display:flex;justify-content:space-between;align-items:start;gap:10px">
          <div><div class="sous">${esc(b.numero)}${b.numero_document ? ' · doc. ' + esc(b.numero_document) : ''}</div>
          <h2 style="margin:4px 0">${esc(b.fournisseur)}</h2></div>${badge(b.statut)}
        </div>
        <div class="hero"><span class="valeur">${usd(b.montant)}</span></div>
        ${b.montant_eur ? `<p class="sous">Bon en euros : ${fmt.format(b.montant_eur)} €, converti avec le taux du classeur (case E1).</p>` : ''}
        ${b.montant_fc ? `<p class="sous">Bon en francs congolais : ${fmt.format(b.montant_fc)} FC, converti avec le taux du classeur (case E2).</p>` : ''}
        <dl class="infos">
          <dt>Date du bon</dt><dd>${dateFr(b.date)}</dd>
          <dt>Validation</dt><dd>${dateFr(b.date_validation)}</dd>
          <dt>Ligne budg.</dt><dd>${esc(b.ligne_budgetaire || '—')}</dd>
          <dt>Demandeur</dt><dd>${esc(b.demandeur || '—')}</dd>
          <dt>Service</dt><dd>${esc(b.service || '—')}</dd>
          <dt>Objet</dt><dd>${esc(b.objet || '—')}</dd>
          ${b.remarques ? `<dt>Remarques</dt><dd>${esc(b.remarques)}</dd>` : ''}
        </dl>
      </section>
      <section class="carte">
        <h2>Changer le statut</h2>
        ${puces((d.statuts || []).map(s => [s, s]), b.statut, 'nouveau-statut')}
      </section>
      <section class="carte">
        <h2>Articles (${lignes.length})</h2>
        ${lignes.length ? `<table><thead><tr><th>Désignation</th><th class="n">Qté</th><th class="n">P.U.</th><th class="n">Total</th></tr></thead><tbody>
          ${lignes.map(l => `<tr><td>${esc(l.designation)}${l.reference ? `<br><span class="sous">${esc(l.reference)}</span>` : ''}</td><td class="n">${fmt.format(l.qte)}</td><td class="n">${usd(l.prix_unitaire)}</td><td class="n">${usd(l.prix_total)}</td></tr>`).join('')}
          </tbody><tfoot><tr><th colspan="3">Somme des articles</th><th class="n">${usd(somme)}</th></tr></tfoot></table>
          ${Math.abs(somme - b.montant) > 0.01 ? `<div class="alerte">Écart de ${usd(b.montant - somme)} entre le montant du bon et la somme des articles.</div>` : ''}`
        : '<p class="sous">Aucun article détaillé.</p>'}
      </section>
      ${b.photo ? `<section class="carte"><h2>Photo du bon</h2><div id="photo"><button class="btn second large" id="voir-photo">Afficher la photo</button></div></section>` : ''}
      <a class="btn second large" href="#bons">← Retour à la liste</a>`;

    $vue.querySelectorAll('[data-nouveau-statut]').forEach(btn => btn.onclick = async () => {
      const s = btn.dataset.nouveauStatut;
      if (s === b.statut) return;
      if (!confirm(`Passer ${b.numero} de « ${b.statut} » à « ${s} » ?`)) return;
      try { await api('statut', { numero: b.numero, statut: s }); toast('Statut mis à jour.'); charger._t = 0; await charger(true); vueBon(numero); }
      catch (e) { toast(e.message, 5000); }
    });
    const vp = $vue.querySelector('#voir-photo');
    if (vp) vp.onclick = async () => {
      const zone = $vue.querySelector('#photo');
      zone.innerHTML = '<div class="chargement"><span class="rouage"></span></div>';
      try {
        const p = await api('photo', { id: b.photo });
        const url = 'data:' + p.mime + ';base64,' + p.data;
        zone.innerHTML = p.mime.includes('pdf') ? `<a class="btn second large" download="${esc(p.nom)}" href="${url}">Ouvrir le PDF</a>`
          : `<img class="apercu" alt="Photo du bon ${esc(b.numero)}" src="${url}">`;
      } catch (e) { zone.innerHTML = `<div class="alerte erreur">${esc(e.message)}</div>`; }
    };
  }

  /* ───────── Vue : nouveau bon (capture → lecture IA → vérification → enregistrement) ───────── */
  function vueNouveau() {
    $titre.textContent = 'Nouveau bon';
    if (brouillon && brouillon.etape === 'verifier') return vueVerifier();
    $vue.innerHTML = `
      <section class="carte">
        <h2>1. Photographier le bon</h2>
        <p class="sous">Posez le bon à plat, bien éclairé, cadré en entier. Un PDF est aussi accepté.</p>
        <div class="actions">
          <label class="btn large" style="margin:0">📷 Prendre une photo
            <input id="cam" class="cache" type="file" accept="image/*" capture="environment"></label>
          <label class="btn second large" style="margin:0">🖼️ Choisir une image ou un PDF
            <input id="fic" class="cache" type="file" accept="image/*,application/pdf"></label>
        </div>
        <div id="apercu"></div>
      </section>
      <button class="btn second large" id="manuel">Saisir sans photo</button>`;
    const surFichier = async e => {
      const f = e.target.files && e.target.files[0];
      if (!f) return;
      const zone = $vue.querySelector('#apercu');
      zone.innerHTML = '<div class="chargement"><span class="rouage"></span><p>Préparation de la photo…</p></div>';
      await new Promise(ok => requestAnimationFrame(() => setTimeout(ok, 30)));   // laisse l'indicateur s'afficher
      try {
        const p = await preparerFichier(f);
        brouillon = { etape: 'photo', photo: p };
        afficherApercu();
      } catch (err) { zone.innerHTML = ''; toast(err.message, 5000); }
    };
    $vue.querySelector('#cam').onchange = surFichier;
    $vue.querySelector('#fic').onchange = surFichier;
    $vue.querySelector('#manuel').onclick = () => { brouillon = { etape: 'verifier', photo: null, bon: bonVide(), lecture: null }; vueVerifier(); };
    if (brouillon && brouillon.photo) afficherApercu();
  }

  function afficherApercu() {
    const p = brouillon.photo;
    const zone = $vue.querySelector('#apercu');
    zone.innerHTML = `<div style="height:12px"></div>
      ${p.mime.includes('pdf') ? `<div class="alerte ok">PDF prêt : ${esc(p.nom)} (${Math.round(p.taille / 1024)} Ko)</div>` : `<img class="apercu" alt="Aperçu du bon" src="data:${p.mime};base64,${p.data}">`}
      <div class="actions"><button class="btn large" id="lire">🔎 Lire le bon automatiquement</button>
      <button class="btn second large" id="sans-ia">Remplir moi-même avec cette photo</button></div>`;
    zone.querySelector('#lire').onclick = lireBon;
    zone.querySelector('#sans-ia').onclick = () => { brouillon.etape = 'verifier'; brouillon.bon = bonVide(); vueVerifier(); };
  }

  async function lireBon() {
    chargement('Lecture du bon en cours… (10 à 30 secondes)');
    try {
      const r = await api('extraire', { image: brouillon.photo.data, mime: brouillon.photo.mime });
      const l = r.bon;
      brouillon.lecture = l;
      brouillon.bon = {
        date: l.date || aujourdhui(), fournisseur: l.fournisseur, montant: l.montant_total, devise: l.devise || 'USD', taux: '',
        statut: 'En attente', date_validation: l.date_validation, ligne_budgetaire: l.ligne_budgetaire, demandeur: l.demandeur,
        service: l.service, objet: l.objet, remarques: l.remarques, numero_document: l.numero_document,
        lignes: (l.lignes || []).map(x => ({ designation: x.designation, qte: x.qte != null ? x.qte : 1,
          prix_unitaire: x.prix_unitaire != null ? x.prix_unitaire : (x.prix_total != null && x.qte ? x.prix_total / x.qte : ''),
          reference: x.reference, conditionnement: x.conditionnement }))
      };
      brouillon.etape = 'verifier';
      vueVerifier();
    } catch (e) {
      vueNouveau();
      toast('Lecture impossible : ' + e.message, 6000);
    }
  }

  function bonVide() {
    return { date: aujourdhui(), fournisseur: '', montant: '', devise: 'USD', taux: '', statut: 'En attente', date_validation: '',
      ligne_budgetaire: '', demandeur: '', service: '', objet: '', remarques: '', numero_document: '', lignes: [] };
  }

  async function vueVerifier() {
    $titre.textContent = 'Vérifier le bon';
    const d = donnees || await charger().catch(() => null);
    const b = brouillon.bon;
    if (b.devise === 'FC') b.devise = 'CDF';
    // Taux saisis par le DAF en haut de la feuille Bons ; le classeur fait lui-même la conversion.
    const tauxEur = (d && d.taux_eur) || null;   // E1 : 1 EUR = ? USD
    const tauxFc = (d && d.taux_fc) || null;     // E2 : 1 USD = ? FC
    const auto = () => b.devise === 'EUR' || b.devise === 'CDF';
    const tauxManuel = () => b.devise !== 'USD' && !auto();
    function infoAuto() {
      const eur = b.devise === 'EUR', t = eur ? tauxEur : tauxFc;
      if (!auto()) return '';
      return t
        ? `<div class="alerte ok">Conversion automatique avec le taux du classeur : <b>${eur ? `1 € = ${fmt.format(t)} $` : `1 $ = ${fmt.format(t)} FC`}</b> (case ${eur ? 'E1' : 'E2'} de la feuille Bons). Le montant d’origine est gardé dans la colonne « Montant en ${eur ? 'EUR' : 'FC'} ».</div>`
        : `<div class="alerte">Le taux ${eur ? 'EUR → USD' : 'USD → FC'} n’est pas encore saisi dans le classeur (case ${eur ? 'E1' : 'E2'} de la feuille Bons). Le bon peut être enregistré : son montant en USD s’affichera dès que le taux sera saisi.</div>`;
    }
    const listes = cle => [...new Set(((d && d.bons) || []).map(x => x[cle]).filter(Boolean))].sort();
    const options = (id, cle) => `<datalist id="${id}">${listes(cle).map(v => `<option value="${esc(v)}">`).join('')}</datalist>`;
    const l = brouillon.lecture;

    $vue.innerHTML = `
      ${l ? `<div class="alerte ${l.lisibilite === 'bonne' ? 'ok' : ''}">Bon lu automatiquement (lisibilité : ${esc(l.lisibilite)}). <b>Vérifiez chaque champ avant d’enregistrer.</b>${l.remarques ? '<br>Note de lecture : ' + esc(l.remarques) : ''}</div>` : ''}
      <form id="form" class="carte" novalidate>
        <h2>2. Informations du bon</h2>
        <label for="f-fournisseur">Fournisseur *</label>
        <input id="f-fournisseur" name="fournisseur" list="dl-f" required value="${esc(b.fournisseur)}">${options('dl-f', 'fournisseur')}
        <div class="deux">
          <div><label for="f-montant">Montant total *</label><input id="f-montant" name="montant" inputmode="decimal" required value="${esc(b.montant)}"></div>
          <div><label for="f-devise">Devise</label><select id="f-devise" name="devise">${['USD', 'CDF', 'EUR'].map(x => `<option ${x === b.devise ? 'selected' : ''}>${x}</option>`).join('')}${['USD', 'CDF', 'EUR'].includes(b.devise) ? '' : `<option selected>${esc(b.devise)}</option>`}</select></div>
        </div>
        <div id="zone-taux" ${b.devise === 'USD' ? 'hidden' : ''}>
          <div id="info-auto" ${auto() ? '' : 'hidden'}>${infoAuto()}</div>
          <div id="saisie-taux" ${auto() ? 'hidden' : ''}>
            <label for="f-taux">Taux : 1 USD = ? <span id="lib-devise">${esc(b.devise)}</span></label>
            <input id="f-taux" name="taux" inputmode="decimal" value="${esc(b.taux)}" placeholder="ex. 2850">
            <p class="sous">Le classeur est en USD : les montants seront convertis avec ce taux, et le montant d’origine noté en remarque.</p>
          </div>
        </div>
        <div class="deux">
          <div><label for="f-date">Date du bon</label><input id="f-date" name="date" type="date" value="${esc(b.date)}"></div>
          <div><label for="f-statut">Statut</label><select id="f-statut" name="statut">${((d && d.statuts) || window.DEMO.statuts).map(s => `<option ${s === b.statut ? 'selected' : ''}>${esc(s)}</option>`).join('')}</select></div>
        </div>
        <div class="deux">
          <div><label for="f-lb">Ligne budgétaire</label><input id="f-lb" name="ligne_budgetaire" list="dl-lb" value="${esc(b.ligne_budgetaire)}">${options('dl-lb', 'ligne_budgetaire')}</div>
          <div><label for="f-dv">Date de validation</label><input id="f-dv" name="date_validation" type="date" value="${esc(b.date_validation)}"></div>
        </div>
        <div class="deux">
          <div><label for="f-dem">Demandeur</label><input id="f-dem" name="demandeur" list="dl-dem" value="${esc(b.demandeur)}">${options('dl-dem', 'demandeur')}</div>
          <div><label for="f-serv">Service</label><input id="f-serv" name="service" list="dl-serv" value="${esc(b.service)}">${options('dl-serv', 'service')}</div>
        </div>
        <label for="f-objet">Objet</label><input id="f-objet" name="objet" value="${esc(b.objet)}">
        <label for="f-doc">N° inscrit sur le document</label><input id="f-doc" name="numero_document" value="${esc(b.numero_document)}">
        <label for="f-rem">Remarques</label><textarea id="f-rem" name="remarques">${esc(b.remarques)}</textarea>
      </form>

      <section class="carte">
        <h2>3. Articles</h2>
        <table class="tab-lignes"><thead><tr><th>Désignation</th><th style="width:16%">Qté</th><th style="width:24%">P.U.</th><th style="width:8%"></th></tr></thead>
          <tbody id="lignes"></tbody></table>
        <button class="btn second large" id="ajout-ligne" style="margin-top:10px">+ Ajouter un article</button>
        <div id="controle"></div>
      </section>

      <div class="actions">
        <button class="btn large" id="enregistrer">✅ Enregistrer dans le classeur</button>
        <button class="btn second large" id="annuler">Abandonner ce bon</button>
      </div>`;

    const form = $vue.querySelector('#form');
    const tbody = $vue.querySelector('#lignes');
    const dessinerLignes = () => {
      tbody.innerHTML = b.lignes.map((x, i) => `<tr>
        <td><input aria-label="Désignation" data-i="${i}" data-k="designation" value="${esc(x.designation)}"></td>
        <td><input aria-label="Quantité" inputmode="decimal" data-i="${i}" data-k="qte" value="${esc(x.qte)}"></td>
        <td><input aria-label="Prix unitaire" inputmode="decimal" data-i="${i}" data-k="prix_unitaire" value="${esc(x.prix_unitaire)}"></td>
        <td><button class="suppr" aria-label="Supprimer l’article" data-suppr="${i}">✕</button></td></tr>`).join('');
      controler();
    };
    const controler = () => {
      lireForm();
      const somme = b.lignes.reduce((t, x) => t + nombre(x.qte) * nombre(x.prix_unitaire), 0);
      const mt = nombre(b.montant);
      const msgs = [];
      if (b.lignes.length && Math.abs(somme - mt) > 0.01) msgs.push(`Somme des articles : <b>${fmt.format(somme)} ${esc(b.devise)}</b>, montant du bon : <b>${fmt.format(mt)} ${esc(b.devise)}</b>. Écart : ${fmt.format(mt - somme)}.`);
      const doublons = ((d && d.bons) || []).filter(x => x.fournisseur.toLowerCase() === String(b.fournisseur).trim().toLowerCase() && Math.abs(x.montant - montantUSD()) < 0.01);
      if (doublons.length) msgs.push(`Possible doublon : ${doublons.map(x => esc(x.numero) + ' du ' + dateFr(x.date)).join(', ')} (même fournisseur, même montant).`);
      if (tauxManuel() && !(nombre(b.taux) > 0)) msgs.push('Indiquez le taux de change pour convertir en USD.');
      $vue.querySelector('#controle').innerHTML = msgs.map(m => `<div class="alerte">${m}</div>`).join('') ||
        (b.lignes.length ? '<div class="alerte ok">La somme des articles correspond au montant du bon.</div>' : '');
    };
    function lireForm() {
      const fd = new FormData(form);
      ['fournisseur', 'montant', 'devise', 'taux', 'date', 'statut', 'ligne_budgetaire', 'date_validation', 'demandeur', 'service', 'objet', 'numero_document', 'remarques']
        .forEach(k => { b[k] = (fd.get(k) || '').toString(); });
    }
    function montantUSD() {
      const m = nombre(b.montant);
      if (b.devise === 'USD') return m;
      if (b.devise === 'EUR') return tauxEur ? m * tauxEur : NaN;
      if (b.devise === 'CDF') return tauxFc ? m / tauxFc : NaN;
      return nombre(b.taux) > 0 ? m / nombre(b.taux) : NaN;
    }

    tbody.oninput = e => { const t = e.target; if (t.dataset.i != null) { b.lignes[t.dataset.i][t.dataset.k] = t.value; controler(); } };
    tbody.onclick = e => { const i = e.target.dataset.suppr; if (i != null) { e.preventDefault(); b.lignes.splice(Number(i), 1); dessinerLignes(); } };
    form.oninput = () => {
      controler();
      $vue.querySelector('#zone-taux').hidden = b.devise === 'USD';
      const ia = $vue.querySelector('#info-auto');
      ia.hidden = !auto(); ia.innerHTML = infoAuto();
      $vue.querySelector('#saisie-taux').hidden = auto();
      $vue.querySelector('#lib-devise').textContent = b.devise;
    };
    $vue.querySelector('#ajout-ligne').onclick = () => { b.lignes.push({ designation: '', qte: 1, prix_unitaire: '', reference: '', conditionnement: '' }); dessinerLignes(); tbody.querySelector('tr:last-child input').focus(); };
    $vue.querySelector('#annuler').onclick = () => { if (confirm('Abandonner ce bon ? Rien ne sera enregistré.')) { brouillon = null; vueNouveau(); } };
    $vue.querySelector('#enregistrer').onclick = async () => {
      lireForm();
      if (!b.fournisseur.trim()) return toast('Le fournisseur est obligatoire.');
      if (!(nombre(b.montant) > 0)) return toast('Le montant doit être un nombre positif.');
      if (tauxManuel() && !(nombre(b.taux) > 0)) return toast('Indiquez le taux de change.');
      const orig = auto();
      // EUR et FC : le classeur convertit lui-même avec ses cases E1 / E2 ; ici, seulement une valeur indicative.
      const enUSD = n => b.devise === 'USD' ? n : b.devise === 'EUR' ? (tauxEur ? n * tauxEur : 0)
        : b.devise === 'CDF' ? (tauxFc ? n / tauxFc : 0) : n / nombre(b.taux);
      const arrondi = n => Math.round(n * 100) / 100;
      const remarques = [b.remarques, tauxManuel() ? `Montant d’origine : ${fmt.format(nombre(b.montant))} ${b.devise} (taux ${fmt.format(nombre(b.taux))})` : ''].filter(Boolean).join(' · ');
      const bouton = $vue.querySelector('#enregistrer');
      bouton.disabled = true; bouton.textContent = 'Enregistrement…';
      try {
        const r = await api('enregistrer', {
          bon: Object.assign({}, b, { montant: arrondi(enUSD(nombre(b.montant))), remarques, lignes: undefined, taux: undefined,
            devise: orig ? b.devise : undefined, montant_origine: orig ? nombre(b.montant) : undefined }),
          lignes: b.lignes.filter(x => String(x.designation).trim()).map(x => ({ designation: x.designation, qte: nombre(x.qte) || 1,
            prix_unitaire: arrondi(enUSD(nombre(x.prix_unitaire))), prix_unitaire_origine: orig ? nombre(x.prix_unitaire) : undefined,
            reference: x.reference || '', conditionnement: x.conditionnement || '' })),
          photo: brouillon.photo ? { data: brouillon.photo.data, mime: brouillon.photo.mime } : null
        });
        brouillon = null;
        charger._t = 0;
        toast('Bon ' + r.numero + ' enregistré.');
        await charger(true).catch(() => {});
        aller('bon/' + encodeURIComponent(r.numero));
      } catch (e) {
        bouton.disabled = false; bouton.textContent = '✅ Enregistrer dans le classeur';
        toast('Échec : ' + e.message, 6000);
      }
    };
    dessinerLignes();
  }

  function nombre(v) {
    if (typeof v === 'number') return v;
    let s = String(v == null ? '' : v).replace(/[\s  $]/g, '');
    if (s.includes(',') && s.includes('.')) s = s.lastIndexOf(',') > s.lastIndexOf('.') ? s.replace(/\./g, '').replace(',', '.') : s.replace(/,/g, '');
    else s = s.replace(',', '.');
    const n = parseFloat(s);
    return isNaN(n) ? 0 : n;
  }

  /** Réduit la photo (max 1600 px, JPEG) pour un envoi rapide ; les PDF passent tels quels. */
  async function preparerFichier(f) {
    const enBase64 = blob => new Promise((ok, ko) => { const r = new FileReader(); r.onload = () => ok(String(r.result).split(',')[1]); r.onerror = ko; r.readAsDataURL(blob); });
    if (f.type === 'application/pdf') {
      if (f.size > 15 * 1024 * 1024) throw new Error('PDF trop lourd (15 Mo maximum).');
      return { mime: 'application/pdf', data: await enBase64(f), nom: f.name, taille: f.size };
    }
    if (!f.type.startsWith('image/')) throw new Error('Choisissez une image ou un PDF.');
    const img = await new Promise((ok, ko) => { const i = new Image(); i.onload = () => ok(i); i.onerror = () => ko(new Error('Image illisible (format non pris en charge ?).')); i.src = URL.createObjectURL(f); });
    const max = 1600, k = Math.min(1, max / Math.max(img.naturalWidth, img.naturalHeight));
    const c = document.createElement('canvas');
    c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
    c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
    URL.revokeObjectURL(img.src);
    const blob = await new Promise(ok => c.toBlob(ok, 'image/jpeg', 0.85));
    return { mime: 'image/jpeg', data: await enBase64(blob), nom: f.name, taille: blob.size };
  }

  /* ───────── Vue : réglages ───────── */
  function vueReglages() {
    $titre.textContent = 'Réglages';
    $vue.innerHTML = `
      ${!(branche() && conf.code) && !conf.demo ? `<div class="alerte">Première utilisation : ${GAS ? 'saisissez le code d’accès qui vous a été remis.' : 'collez l’adresse de l’API et le code d’accès fournis lors de l’installation, ou essayez le mode démonstration.'}</div>` : ''}
      <form id="f-conf" class="carte">
        <h2>Connexion au classeur</h2>
        ${GAS ? '' : `<label for="c-url">Adresse de l’API (se termine par /exec)</label>
        <input id="c-url" type="url" inputmode="url" autocomplete="off" placeholder="https://script.google.com/macros/s/…/exec" value="${esc(conf.url)}">`}
        <label for="c-code">Code d’accès</label>
        <input id="c-code" type="password" autocomplete="current-password" value="${esc(conf.code)}">
        <div class="actions"><button class="btn large" type="submit">Se connecter</button></div>
        <div id="c-res"></div>
      </form>
      ${(branche() && conf.code) || conf.demo ? `
      <form id="f-budget" class="carte">
        <h2>Budget du trimestre (USD)</h2>
        <input id="b-mt" inputmode="decimal" value="${esc(donnees && donnees.budget != null ? donnees.budget : '')}" placeholder="ex. 60000">
        <div class="actions"><button class="btn second large" type="submit">Enregistrer le budget</button></div>
      </form>` : ''}
      <section class="carte">
        <h2>Mode démonstration</h2>
        <p class="sous">Données fictives, rien n’est envoyé au classeur.</p>
        <button class="btn second large" id="demo">${conf.demo ? 'Quitter le mode démonstration' : 'Essayer avec des données fictives'}</button>
      </section>
      ${!conf.demo && donnees && donnees.classeur ? `<section class="carte">
        <h2>Le classeur</h2>
        <p class="sous">Toutes les données de l’application sont dans le classeur « ${esc(donnees.classeur.nom)} » (feuilles Bons, Lignes et Synthèse).</p>
        ${donnees.compte && donnees.compte !== 'utilisé' ? `<p class="sous">Vous êtes connecté avec le compte Google <b>${esc(donnees.compte)}</b> : les bons et les photos sont enregistrés à ce nom.</p>` : ''}
        <div class="actions">
          <a class="btn large" href="${esc(donnees.classeur.url)}" target="_blank" rel="noopener">📗 Ouvrir dans Google Sheets</a>
          <a class="btn second large" href="${esc(donnees.classeur.xlsx)}" target="_blank" rel="noopener">⬇️ Télécharger en Excel (.xlsx)</a>
        </div>
        <p class="sous">Il faut être connecté au compte Google avec lequel le classeur a été partagé.</p>
      </section>` : ''}
      <section class="carte">
        <h2>Installer sur le téléphone</h2>
        ${GAS ? `<ol class="sous etapes">
          <li>Ouvrez cette page dans <b>Chrome</b>.</li>
          <li>Touchez le menu <b>⋮</b> (en haut à droite).</li>
          <li>Choisissez <b>« Ajouter à l’écran d’accueil »</b>, puis <b>« Ajouter »</b> (ou « Créer un raccourci »).</li>
          <li>L’icône <b>Dépenses</b> apparaît sur l’écran d’accueil : c’est elle qu’il faut utiliser ensuite. Le code d’accès reste mémorisé.</li>
        </ol>` : `<p class="sous">Dans Chrome : menu ⋮ puis « Ajouter à l’écran d’accueil » (ou « Installer l’application »). L’icône « Dépenses » apparaît alors avec les autres applications.</p>`}
        <button class="btn second large" id="installer" hidden>Installer l’application</button>
      </section>
      ${branche() && conf.code ? '<button class="btn second large" id="deco">Se déconnecter de cet appareil</button>' : ''}`;

    $vue.querySelector('#f-conf').onsubmit = async e => {
      e.preventDefault();
      const res = $vue.querySelector('#c-res');
      const url = GAS ? '' : $vue.querySelector('#c-url').value.trim();
      const code = $vue.querySelector('#c-code').value.trim();
      if (!GAS && !/^https:\/\/script\.google(usercontent)?\.com\/.+/.test(url)) { res.innerHTML = '<div class="alerte erreur">L’adresse doit commencer par https://script.google.com/</div>'; return; }
      const ancien = Object.assign({}, conf);
      Object.assign(conf, { url, code, demo: false });
      res.innerHTML = '<div class="chargement"><span class="rouage"></span></div>';
      try {
        if (!code) throw new Error('Saisissez le code d’accès.');
        const r = await api('ping');
        ecrireJSON(CLE_CONF, conf);
        donnees = null; localStorage.removeItem(CLE_CACHE); charger._t = 0;
        res.innerHTML = `<div class="alerte ok">Connecté au classeur « ${esc(r.classeur)} ». Lecture des bons : ${esc(r.ia)}.</div>`;
        majEtat();
        setTimeout(() => aller('tableau'), 900);
      } catch (err) {
        Object.assign(conf, ancien);
        res.innerHTML = `<div class="alerte erreur">${esc(err.message)}</div>`;
      }
    };
    const fb = $vue.querySelector('#f-budget');
    if (fb) fb.onsubmit = async e => {
      e.preventDefault();
      const m = nombre($vue.querySelector('#b-mt').value);
      try { await api('budget', { montant: m }); if (donnees) donnees.budget = m; toast('Budget enregistré.'); }
      catch (err) { toast(err.message, 5000); }
    };
    $vue.querySelector('#demo').onclick = () => {
      conf.demo = !conf.demo; ecrireJSON(CLE_CONF, conf);
      donnees = conf.demo ? null : lireJSON(CLE_CACHE); charger._t = 0; majEtat();
      aller(conf.demo ? 'tableau' : 'reglages');
    };
    const deco = $vue.querySelector('#deco');
    if (deco) deco.onclick = () => {
      if (!confirm('Effacer l’adresse, le code et les données gardées sur ce téléphone ?')) return;
      localStorage.removeItem(CLE_CONF); localStorage.removeItem(CLE_CACHE);
      Object.assign(conf, { url: '', code: '', demo: false }); donnees = null; majEtat(); vueReglages();
    };
    const bi = $vue.querySelector('#installer');
    if (invitInstall) { bi.hidden = false; bi.onclick = async () => { invitInstall.prompt(); await invitInstall.userChoice; invitInstall = null; bi.hidden = true; }; }
  }

  /* ───────── Installation (PWA) ───────── */
  let invitInstall = null;
  window.addEventListener('beforeinstallprompt', e => { e.preventDefault(); invitInstall = e; });
  if ('serviceWorker' in navigator && location.protocol === 'https:') navigator.serviceWorker.register('sw.js').catch(() => {});

  // Au lancement, afficher tout de suite les dernières données connues puis les mettre à jour.
  if (donnees && !conf.demo) charger._t = 1;
  majEtat();
  route();
  window.__depensesOK = true;
})();
