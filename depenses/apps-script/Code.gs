/**
 * Suivi des dépenses – Bons de commande
 * Projet Apps Script indépendant (script.google.com), chez la personne qui maintient l'application.
 * Le classeur et le dossier des photos sont dans le Drive du directeur financier ; l'application
 * agit avec le compte Google de la personne qui l'utilise (déploiement « Utilisateur qui accède »).
 *
 * Il sert d'API à l'application mobile (dossier depenses/app) :
 *   - lit les bons, les lignes et le budget pour le tableau de bord ;
 *   - lit la photo d'un bon grâce à une IA (Claude ou Gemini) ;
 *   - enregistre un nouveau bon (feuilles Bons et Lignes) et range sa photo dans Drive ;
 *   - change le statut d'un bon et le budget du trimestre.
 *
 * Les secrets ne sont PAS dans ce fichier. Ils vont dans
 * Paramètres du projet (⚙️) > Propriétés du script :
 *   CODE_APP          code d'accès saisi dans l'application (obligatoire)
 *   CLASSEUR_ID       identifiant du classeur (dans son adresse, entre /d/ et /edit) (obligatoire)
 *   DOSSIER_PHOTOS_ID identifiant du dossier des photos (dans son adresse, après /folders/) (obligatoire)
 *   IA                "claude" ou "gemini" (par défaut : claude si une clé Claude existe, sinon gemini)
 *   ANTHROPIC_API_KEY clé Claude (console.anthropic.com)          – si IA = claude
 *   GEMINI_API_KEY    clé Gemini (aistudio.google.com, gratuite)  – si IA = gemini
 *   CLAUDE_MODELE     facultatif, par défaut claude-opus-5-5
 *   GEMINI_MODELE     facultatif, par défaut gemini-3.5-flash-lite
 */

const FEUILLE_BONS = 'Bons';
const FEUILLE_LIGNES = 'Lignes';
const FEUILLE_SYNTHESE = 'Synthèse';
const FEUILLE_OPTIONS = 'Options des listes déroulantes';
const LIGNE_ENTETE_BONS = 5;      // en-têtes des bons en ligne 5
const PREMIERE_LIGNE_BONS = 6;    // premier bon en ligne 6
const DOSSIER_PHOTOS = 'Bons de commande – photos';
const STATUTS = ['En attente', 'Validé', 'Livré', 'Payé', 'Annulé'];

function classeur_() {
  const actif = SpreadsheetApp.getActive();   // seulement si le script est attaché au classeur
  if (actif) return actif;
  const id = PropertiesService.getScriptProperties().getProperty('CLASSEUR_ID');
  if (!id) throw new Error('CLASSEUR_ID n\'est pas défini dans les propriétés du script.');
  try {
    return SpreadsheetApp.openById(id);
  } catch (e) {
    throw new Error('Le compte Google ' + compte_() + ' n\'a pas accès au classeur. ' +
      'Demandez au propriétaire du classeur de le partager avec ce compte (Éditeur).');
  }
}

/** Adresse du compte Google qui utilise l'application (vide si Google ne la donne pas). */
function compte_() {
  try { return Session.getActiveUser().getEmail() || 'utilisé'; } catch (e) { return 'utilisé'; }
}

// Colonnes de la feuille Bons (1 = A)
const C = { NUM: 1, DATE: 2, FOURN: 3, MONTANT: 4, STATUT: 5, DATE_VAL: 6, LIGNE_BUDG: 7,
            DEMANDEUR: 8, SERVICE: 9, OBJET: 10, REMARQUES: 11, PHOTO: 12, SAISI_LE: 13, DOC_NUM: 14, MONTANT_EUR: 15, MONTANT_FC: 16 };
const NB_COL_BONS = 16;
// Taux saisi par le DAF en haut de la feuille Bons (1 EUR = ? USD). Les bons en euros ont en colonne D
// la formule « montant en EUR × taux » : changer le taux met à jour tous les montants en USD.
const CELLULE_TAUX_EUR = 'E1';   // les formules écrites par enregistrerBon_ utilisent $E$1
// De même pour les francs congolais : 1 USD = ? FC en E2, montant en FC en colonne P.
const CELLULE_TAUX_FC = 'E2';    // formules : $E$2
const NB_COL_LIGNES = 11;   // J : prix unitaire en EUR, K : prix unitaire en FC

/* ───────────────────────── Menu du classeur ───────────────────────── */

function onOpen() {
  SpreadsheetApp.getUi().createMenu('Dépenses')
    .addItem('1. Préparer le classeur', 'preparerClasseur')
    .addItem('2. Tester la lecture IA', 'testerIA')
    .addItem('Afficher la configuration', 'afficherConfiguration')
    .addToUi();
}

/** À lancer une fois : ajoute les colonnes, la liste des statuts et une synthèse dynamique. */
/**
 * Adapte une formule écrite avec des virgules à la langue du classeur : un classeur en français
 * attend des points-virgules (sinon #ERROR!). Les virgules entre guillemets ne sont pas touchées.
 */
function fx_(ss, formule) {
  const langue = String(ss.getSpreadsheetLocale() || 'en').slice(0, 2).toLowerCase();
  if (['en', 'ja', 'zh', 'ko', 'th', 'he', 'hi', 'ms', 'tl', 'ga', 'sw'].indexOf(langue) >= 0) return formule;
  let dansTexte = false, out = '';
  for (const c of formule) {
    if (c === '"') dansTexte = !dansTexte;
    out += (c === ',' && !dansTexte) ? ';' : c;
  }
  return out;
}

function preparerClasseur() {
  const ss = classeur_();
  const F = f => fx_(ss, f);
  const bons = ss.getSheetByName(FEUILLE_BONS);
  const lignes = ss.getSheetByName(FEUILLE_LIGNES);
  if (!bons || !lignes) throw new Error('Feuilles « Bons » et « Lignes » introuvables. Attachez le script au bon classeur.');

  // Colonnes supplémentaires
  if (bons.getMaxColumns() < NB_COL_BONS) bons.insertColumnsAfter(bons.getMaxColumns(), NB_COL_BONS - bons.getMaxColumns());
  bons.getRange(LIGNE_ENTETE_BONS, C.PHOTO, 1, 5).setValues([['Photo du bon', 'Saisi le', 'N° sur le document', 'Montant en EUR', 'Montant en FC']])
    .setFontWeight('bold');
  if (lignes.getMaxColumns() < NB_COL_LIGNES) lignes.insertColumnsAfter(lignes.getMaxColumns(), NB_COL_LIGNES - lignes.getMaxColumns());
  lignes.getRange(1, 10, 1, 2).setValues([['Prix unitaire en EUR', 'Prix unitaire en FC']]).setFontWeight('bold');

  // Taux de conversion EUR → USD, saisi par le DAF (la valeur existante est conservée)
  bons.getRange('D1').setValue('Taux : 1 EUR = ? USD').setFontWeight('bold');
  bons.getRange(CELLULE_TAUX_EUR).setBackground('#fff3a0').setFontWeight('bold').setNumberFormat('0.0000');
  bons.getRange('F1').setFormula(F('=IF(AND(E1="",COUNT(O6:O)>0),"⚠ Saisir le taux en E1 : les montants en euros valent 0 tant qu\'il est vide","")'))
    .setFontColor('#c01a1a').setFontWeight('bold');
  bons.getRange('D2').setValue('Taux : 1 USD = ? FC').setFontWeight('bold');
  bons.getRange(CELLULE_TAUX_FC).setBackground('#fff3a0').setFontWeight('bold').setNumberFormat('#,##0.00');
  bons.getRange('F2').setFormula(F('=IF(AND(E2="",COUNT(P6:P)>0),"⚠ Saisir le taux en E2 : les montants en francs valent 0 tant qu\'il est vide","")'))
    .setFontColor('#c01a1a').setFontWeight('bold');

  // Totaux en haut, sans plage figée à 1 048 576 lignes
  bons.getRange('B2').setFormula(F('=SUM(D6:D)-SUMIFS(D6:D,E6:E,"Annulé")-SUMIFS(D6:D,E6:E,"En attente")'));
  bons.getRange('B3').setFormula(F('=IF(B1="","Saisir le budget en B1",B1-B2)'));

  // Liste déroulante des statuts sur toute la colonne
  let opt = ss.getSheetByName(FEUILLE_OPTIONS);
  if (!opt) opt = ss.insertSheet(FEUILLE_OPTIONS);
  opt.getRange(1, 1, STATUTS.length, 1).setValues(STATUTS.map(s => [s]));
  const regle = SpreadsheetApp.newDataValidation().requireValueInRange(opt.getRange(1, 1, STATUTS.length, 1), true)
    .setAllowInvalid(false).build();
  bons.getRange(PREMIERE_LIGNE_BONS, C.STATUT, bons.getMaxRows() - PREMIERE_LIGNE_BONS + 1, 1).setDataValidation(regle);

  // Formats
  bons.getRange(PREMIERE_LIGNE_BONS, C.DATE, bons.getMaxRows() - 5, 1).setNumberFormat('dd/mm/yyyy');
  bons.getRange(PREMIERE_LIGNE_BONS, C.DATE_VAL, bons.getMaxRows() - 5, 1).setNumberFormat('dd/mm/yyyy');
  bons.getRange(PREMIERE_LIGNE_BONS, C.MONTANT, bons.getMaxRows() - 5, 1).setNumberFormat('#,##0.00');
  bons.getRange(PREMIERE_LIGNE_BONS, C.SAISI_LE, bons.getMaxRows() - 5, 1).setNumberFormat('dd/mm/yyyy hh:mm');
  bons.getRange(PREMIERE_LIGNE_BONS, C.LIGNE_BUDG, bons.getMaxRows() - 5, 1).setNumberFormat('@');

  // Synthèse dynamique : de nouveaux fournisseurs y apparaissent tout seuls
  let syn = ss.getSheetByName(FEUILLE_SYNTHESE);
  if (!syn) syn = ss.insertSheet(FEUILLE_SYNTHESE);
  syn.clear();
  syn.getRange('A1').setValue('Dépenses par fournisseur (feuille Lignes)').setFontWeight('bold');
  syn.getRange('A2:C2').setValues([['Total', '=SUM(Lignes!E2:E)', '']]).setFontWeight('bold');
  syn.getRange('A4:C4').setValues([['Fournisseur', 'Montant (USD)', 'Part']]).setFontWeight('bold');
  syn.getRange('A5').setFormula(F('=IFERROR(SORT(UNIQUE(FILTER(Lignes!F2:F,Lignes!F2:F<>""))),"")'));
  syn.getRange('B5').setFormula(F('=ARRAYFORMULA(IF(A5:A="",,SUMIF(Lignes!F2:F,A5:A,Lignes!E2:E)))'));
  syn.getRange('C5').setFormula(F('=ARRAYFORMULA(IF(A5:A="",,IF($B$2=0,0,B5:B/$B$2)))'));
  syn.getRange('E1').setValue('Engagé par statut (feuille Bons)').setFontWeight('bold');
  syn.getRange('E4:F4').setValues([['Statut', 'Montant (USD)']]).setFontWeight('bold');
  syn.getRange(5, 5, STATUTS.length, 2).setValues(STATUTS.map((s, i) => [s, F('=SUMIF(Bons!E6:E,E' + (5 + i) + ',Bons!D6:D)')]));
  syn.getRange('H1').setValue('Par ligne budgétaire').setFontWeight('bold');
  syn.getRange('H4:I4').setValues([['Ligne', 'Montant (USD)']]).setFontWeight('bold');
  syn.getRange('H5').setFormula(F('=IFERROR(QUERY(Bons!A6:G,"select G, sum(D) where A is not null and E <> \'Annulé\' and E <> \'En attente\' group by G label sum(D) \'\'",0),"")'));
  syn.getRange('K1').setValue('Contrôle').setFontWeight('bold');
  syn.getRange('K2:L4').setValues([
    ['Total des bons (feuille Bons)', '=SUM(Bons!D6:D)'],
    ['Total des lignes (feuille Lignes)', '=SUM(Lignes!E2:E)'],
    ['Écart (doit être 0)', '=L2-L3']]);
  syn.getRange('B:B').setNumberFormat('#,##0.00');
  syn.getRange('F:F').setNumberFormat('#,##0.00');
  syn.getRange('I:I').setNumberFormat('#,##0.00');
  syn.getRange('L:L').setNumberFormat('#,##0.00');
  syn.getRange('C:C').setNumberFormat('0.0%');

  dossierPhotos_();
  const msg = 'Classeur prêt. Colonnes Photo / Saisi le / N° sur le document ajoutées, synthèse rendue automatique.';
  Logger.log(msg);
  try { SpreadsheetApp.getUi().alert(msg); } catch (e) { /* lancé depuis l'éditeur */ }
}

function afficherConfiguration() {
  const p = PropertiesService.getScriptProperties().getProperties();
  const lignes = [
    'CODE_APP : ' + (p.CODE_APP ? 'défini' : '⚠️ MANQUANT'),
    'IA utilisée : ' + fournisseurIA_(),
    'ANTHROPIC_API_KEY : ' + (p.ANTHROPIC_API_KEY ? 'définie' : '—'),
    'GEMINI_API_KEY : ' + (p.GEMINI_API_KEY ? 'définie' : '—'),
    'Compte : ' + compte_(),
    'Classeur : ' + (() => { try { const c = classeur_(); return c.getName() + ' – ' + c.getUrl(); } catch (e) { return '⚠️ ' + e.message; } })(),
    'Dossier photos : ' + (() => { try { return DriveApp.getFolderById(dossierPhotos_()).getUrl(); } catch (e) { return '⚠️ ' + e.message; } })(),
    'URL de l\'API : ' + (ScriptApp.getService().getUrl() || 'pas encore déployée (Déployer > Nouveau déploiement)')
  ];
  Logger.log(lignes.join('\n'));
  try { SpreadsheetApp.getUi().alert(lignes.join('\n')); } catch (e) { /* éditeur */ }
}

/** Test : lit la dernière image déposée dans le dossier photos. */
function testerIA() {
  const it = DriveApp.getFolderById(dossierPhotos_()).getFiles();
  let f = null;
  while (it.hasNext()) { const x = it.next(); if (!f || x.getDateCreated() > f.getDateCreated()) f = x; }
  let msg;
  if (!f) msg = 'Déposez une photo de bon dans le dossier « ' + DOSSIER_PHOTOS + ' » de votre Drive, puis relancez.';
  else {
    const r = extraireBon_(Utilities.base64Encode(f.getBlob().getBytes()), f.getMimeType());
    msg = 'Fichier : ' + f.getName() + '\n\n' + JSON.stringify(r, null, 2);
  }
  Logger.log(msg);
  try { SpreadsheetApp.getUi().alert(msg.slice(0, 1500)); } catch (e) { /* éditeur */ }
}

/* ───────────────────────── API Web ───────────────────────── */

/** L'application elle-même (fichier Index.html du projet), à ouvrir sur le téléphone. */
function doGet() {
  return HtmlService.createHtmlOutputFromFile('Index')
    .setTitle('Dépenses')
    .addMetaTag('viewport', 'width=device-width, initial-scale=1')
    .addMetaTag('mobile-web-app-capable', 'yes');
}

/** Appelée par l'application servie par doGet (google.script.run). */
function appel(req) {
  return traiter_(req || {});
}

/**
 * L'application envoie un POST en text/plain (pas de pré-vérification CORS) :
 * { code, action, ...paramètres }
 */
function doPost(e) {
  let req;
  try { req = JSON.parse(e.postData.contents); } catch (err) { return json_({ ok: false, erreur: 'Requête illisible.' }); }
  return json_(traiter_(req));
}

function traiter_(req) {
  const json_ = o => o;   // les réponses sont des objets ; doPost les met en JSON
  const attendu = PropertiesService.getScriptProperties().getProperty('CODE_APP');
  if (!attendu) return json_({ ok: false, erreur: 'CODE_APP n\'est pas défini dans les propriétés du script.' });
  // Protection contre les essais de code à répétition : 10 erreurs bloquent l'accès 15 minutes.
  const cache = CacheService.getScriptCache();
  const echecs = Number(cache.get('echecs_code') || 0);
  if (echecs >= 10) return json_({ ok: false, erreur: 'Trop de codes incorrects. Réessayez dans 15 minutes.' });
  if (String(req.code || '') !== attendu) {
    cache.put('echecs_code', String(echecs + 1), 900);
    return json_({ ok: false, erreur: 'Code d\'accès incorrect.', code_refuse: true });
  }

  try {
    switch (req.action) {
      case 'ping': return json_({ ok: true, classeur: classeur_().getName(), ia: fournisseurIA_(), compte: compte_() });
      case 'lire': return json_(Object.assign({ ok: true }, lireDonnees_()));
      case 'extraire': return json_({ ok: true, bon: extraireBon_(req.image, req.mime || 'image/jpeg') });
      case 'enregistrer': return json_(Object.assign({ ok: true }, enregistrerBon_(req)));
      case 'statut': return json_(Object.assign({ ok: true }, changerStatut_(req.numero, req.statut, req.date_validation)));
      case 'budget': return json_(Object.assign({ ok: true }, changerBudget_(req.montant)));
      case 'photo': return json_(Object.assign({ ok: true }, lirePhoto_(req.id)));
      default: return json_({ ok: false, erreur: 'Action inconnue : ' + req.action });
    }
  } catch (err) {
    console.error(err && err.stack || err);
    return json_({ ok: false, erreur: String(err && err.message || err) });
  }
}

function json_(o) {
  return ContentService.createTextOutput(JSON.stringify(o)).setMimeType(ContentService.MimeType.JSON);
}

/* ───────────────────────── Lecture ───────────────────────── */

function lireDonnees_() {
  const ss = classeur_();
  const tz = ss.getSpreadsheetTimeZone();
  const sh = ss.getSheetByName(FEUILLE_BONS);
  const budget = sh.getRange('B1').getValue();
  const last = sh.getLastRow();
  const bons = [];
  if (last >= PREMIERE_LIGNE_BONS) {
    const nbCol = Math.min(sh.getMaxColumns(), NB_COL_BONS);
    const v = sh.getRange(PREMIERE_LIGNE_BONS, 1, last - PREMIERE_LIGNE_BONS + 1, nbCol).getValues();
    v.forEach((r, i) => {
      if (!r[C.NUM - 1]) return;
      bons.push({
        ligne: PREMIERE_LIGNE_BONS + i,
        numero: String(r[C.NUM - 1]),
        date: dateIso_(r[C.DATE - 1], tz),
        fournisseur: String(r[C.FOURN - 1] || ''),
        montant: Number(r[C.MONTANT - 1]) || 0,
        statut: String(r[C.STATUT - 1] || ''),
        date_validation: dateIso_(r[C.DATE_VAL - 1], tz),
        ligne_budgetaire: String(r[C.LIGNE_BUDG - 1] || ''),
        demandeur: String(r[C.DEMANDEUR - 1] || ''),
        service: String(r[C.SERVICE - 1] || ''),
        objet: String(r[C.OBJET - 1] || ''),
        remarques: String(r[C.REMARQUES - 1] || ''),
        photo: idPhoto_(r[C.PHOTO - 1]),
        saisi_le: dateIso_(r[C.SAISI_LE - 1], tz, true),
        numero_document: String(r[C.DOC_NUM - 1] || ''),
        montant_eur: Number(r[C.MONTANT_EUR - 1]) || null,
        montant_fc: Number(r[C.MONTANT_FC - 1]) || null
      });
    });
  }
  const lg = ss.getSheetByName(FEUILLE_LIGNES);
  const lignes = [];
  if (lg.getLastRow() >= 2) {
    lg.getRange(2, 1, lg.getLastRow() - 1, 9).getValues().forEach(r => {
      if (!r[0]) return;
      lignes.push({ numero: String(r[0]), designation: String(r[1] || ''), qte: Number(r[2]) || 0,
        prix_unitaire: Number(r[3]) || 0, prix_total: Number(r[4]) || 0, fournisseur: String(r[5] || ''),
        reference: String(r[6] || ''), conditionnement: String(r[7] || ''), stock: r[8] === '' ? '' : String(r[8]) });
    });
  }
  const taux = sh.getRange(CELLULE_TAUX_EUR).getValue();
  const tauxFc = sh.getRange(CELLULE_TAUX_FC).getValue();
  return { budget: typeof budget === 'number' ? budget : null, bons: bons, lignes: lignes, statuts: STATUTS,
           taux_eur: typeof taux === 'number' && taux > 0 ? taux : null,
           taux_fc: typeof tauxFc === 'number' && tauxFc > 0 ? tauxFc : null,
           compte: compte_(),
           maj: Utilities.formatDate(new Date(), tz, "yyyy-MM-dd'T'HH:mm:ss"),
           classeur: { nom: ss.getName(), url: ss.getUrl(),
                       xlsx: 'https://docs.google.com/spreadsheets/d/' + ss.getId() + '/export?format=xlsx' } };
}

function dateIso_(v, tz, avecHeure) {
  if (v instanceof Date && !isNaN(v)) return Utilities.formatDate(v, tz, avecHeure ? "yyyy-MM-dd'T'HH:mm" : 'yyyy-MM-dd');
  return v ? String(v) : '';
}

function idPhoto_(v) {
  const m = String(v || '').match(/[-\w]{25,}/);
  return m ? m[0] : '';
}

function lirePhoto_(id) {
  if (!id) throw new Error('Aucune photo pour ce bon.');
  const f = DriveApp.getFileById(id);
  const parents = f.getParents();
  const dossier = dossierPhotos_();
  let ok = false;
  while (parents.hasNext()) if (parents.next().getId() === dossier) ok = true;
  if (!ok) throw new Error('Cette photo n\'est pas dans le dossier des bons.');
  const b = f.getBlob();
  return { mime: b.getContentType(), data: Utilities.base64Encode(b.getBytes()), nom: f.getName() };
}

/* ───────────────────────── Écriture ───────────────────────── */

function enregistrerBon_(req) {
  const b = req.bon || {};
  const lignes = Array.isArray(req.lignes) ? req.lignes : [];
  if (!b.fournisseur) throw new Error('Le fournisseur est obligatoire.');
  const montant = Number(b.montant);
  const montantEur = b.devise === 'EUR' ? num_(b.montant_origine, 0) : 0;
  const montantFc = b.devise === 'CDF' ? num_(b.montant_origine, 0) : 0;
  if (!(montant > 0) && !(montantEur > 0) && !(montantFc > 0)) throw new Error('Le montant doit être un nombre positif.');
  const statut = STATUTS.indexOf(b.statut) >= 0 ? b.statut : 'En attente';

  const lock = LockService.getScriptLock();
  lock.waitLock(20000);
  try {
    const ss = classeur_();
    const sh = ss.getSheetByName(FEUILLE_BONS);
    const lg = ss.getSheetByName(FEUILLE_LIGNES);
    const F = f => fx_(ss, f);

    // Numéro BC-NN suivant
    const last = sh.getLastRow();
    const nums = last >= PREMIERE_LIGNE_BONS ? sh.getRange(PREMIERE_LIGNE_BONS, 1, last - PREMIERE_LIGNE_BONS + 1, 1).getValues() : [];
    let max = 0, ligneLibre = PREMIERE_LIGNE_BONS;
    nums.forEach((r, i) => {
      if (r[0] !== '') ligneLibre = PREMIERE_LIGNE_BONS + i + 1;
      const m = String(r[0]).trim().match(/^BC-(\d+)$/i);   // ignore « Facture … », « BC Examen externe », etc.
      if (m) max = Math.max(max, Number(m[1]));
    });
    const numero = (b.numero && String(b.numero).trim()) || ('BC-' + String(max + 1).padStart(2, '0'));
    if (nums.some(r => String(r[0]).trim() === numero)) throw new Error('Le numéro ' + numero + ' existe déjà.');

    // Photo dans Drive
    let lienPhoto = '';
    if (req.photo && req.photo.data) {
      const ext = (req.photo.mime || '').indexOf('pdf') >= 0 ? 'pdf' : 'jpg';
      const nom = numero + ' – ' + String(b.fournisseur).replace(/[\\/:*?"<>|]/g, ' ') + '.' + ext;
      const blob = Utilities.newBlob(Utilities.base64Decode(req.photo.data), req.photo.mime || 'image/jpeg', nom);
      const f = DriveApp.getFolderById(dossierPhotos_()).createFile(blob);
      lienPhoto = f.getUrl();
    }

    const d = parseDate_(b.date);
    const dv = parseDate_(b.date_validation);
    const ligne = [numero, d || '', b.fournisseur,
      montantEur > 0 ? '=O' + ligneLibre + '*$E$1' : montantFc > 0 ? F('=IF($E$2>0,P' + ligneLibre + '/$E$2,0)') : montant,
      statut, dv || '', String(b.ligne_budgetaire || ''),
      b.demandeur || '', b.service || '', b.objet || '', b.remarques || '', lienPhoto, new Date(), b.numero_document || '',
      montantEur > 0 ? montantEur : '', montantFc > 0 ? montantFc : ''];
    if (sh.getMaxRows() < ligneLibre) sh.insertRowsAfter(sh.getMaxRows(), 10);
    if (sh.getMaxColumns() < NB_COL_BONS) sh.insertColumnsAfter(sh.getMaxColumns(), NB_COL_BONS - sh.getMaxColumns());
    sh.getRange(ligneLibre, 1, 1, NB_COL_BONS).setValues([ligne]);

    // Lignes de détail (le prix total reste une formule)
    const valides = lignes.filter(l => l && String(l.designation || '').trim());
    if (valides.length) {
      const debut = Math.max(lg.getLastRow() + 1, 2);
      if (lg.getMaxRows() < debut + valides.length) lg.insertRowsAfter(lg.getMaxRows(), valides.length + 10);
      const rows = valides.map((l, i) => {
        const r = debut + i;
        const puOrig = num_(l.prix_unitaire_origine, 0);
        return [numero, String(l.designation).trim(), num_(l.qte, 1),
          montantEur > 0 ? '=J' + r + '*Bons!$E$1'
            : montantFc > 0 ? F('=IF(Bons!$E$2>0,K' + r + '/Bons!$E$2,0)') : num_(l.prix_unitaire, 0),
          '=C' + r + '*D' + r,
          l.fournisseur || b.fournisseur, l.reference || '', l.conditionnement || '', '',
          montantEur > 0 ? puOrig : '', montantFc > 0 ? puOrig : ''];
      });
      if (lg.getMaxColumns() < NB_COL_LIGNES) lg.insertColumnsAfter(lg.getMaxColumns(), NB_COL_LIGNES - lg.getMaxColumns());
      lg.getRange(debut, 1, rows.length, NB_COL_LIGNES).setValues(rows);
    }
    SpreadsheetApp.flush();
    return { numero: numero, ligne: ligneLibre, photo: idPhoto_(lienPhoto), nb_lignes: valides.length };
  } finally {
    lock.releaseLock();
  }
}

function changerStatut_(numero, statut, dateValidation) {
  if (STATUTS.indexOf(statut) < 0) throw new Error('Statut inconnu : ' + statut);
  const sh = classeur_().getSheetByName(FEUILLE_BONS);
  const last = sh.getLastRow();
  const v = sh.getRange(PREMIERE_LIGNE_BONS, 1, Math.max(1, last - PREMIERE_LIGNE_BONS + 1), 1).getValues();
  for (let i = 0; i < v.length; i++) {
    if (String(v[i][0]).trim() === String(numero).trim()) {
      const r = PREMIERE_LIGNE_BONS + i;
      sh.getRange(r, C.STATUT).setValue(statut);
      if (statut === 'Validé' && !sh.getRange(r, C.DATE_VAL).getValue())
        sh.getRange(r, C.DATE_VAL).setValue(parseDate_(dateValidation) || stripTime_(new Date()));
      return { numero: numero, statut: statut };
    }
  }
  throw new Error('Bon ' + numero + ' introuvable.');
}

function changerBudget_(montant) {
  const m = Number(montant);
  if (!(m >= 0)) throw new Error('Budget invalide.');
  classeur_().getSheetByName(FEUILLE_BONS).getRange('B1').setValue(m);
  return { budget: m };
}

function parseDate_(s) {
  if (!s) return null;
  const m = String(s).match(/^(\d{4})-(\d{2})-(\d{2})/);
  return m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : null;
}
function stripTime_(d) { return new Date(d.getFullYear(), d.getMonth(), d.getDate()); }
function num_(v, def) { const n = Number(String(v).replace(',', '.')); return isFinite(n) && v !== '' && v != null ? n : def; }

// Le dossier est fixé par DOSSIER_PHOTOS_ID : aucun dossier n'est créé ailleurs en cachette,
// les photos restent dans le Drive du directeur financier.
function dossierPhotos_() {
  const id = PropertiesService.getScriptProperties().getProperty('DOSSIER_PHOTOS_ID');
  if (!id) throw new Error('DOSSIER_PHOTOS_ID n\'est pas défini dans les propriétés du script.');
  try { DriveApp.getFolderById(id).getName(); } catch (e) {
    throw new Error('Le compte Google ' + compte_() + ' n\'a pas accès au dossier « ' + DOSSIER_PHOTOS + ' ». ' +
      'Demandez à son propriétaire de le partager avec ce compte (Éditeur).');
  }
  return id;
}

/* ───────────────────────── Lecture du bon par IA ───────────────────────── */

const SCHEMA_BON = {
  type: 'object',
  additionalProperties: false,
  required: ['numero_document', 'date', 'fournisseur', 'montant_total', 'devise', 'ligne_budgetaire', 'demandeur',
             'service', 'objet', 'date_validation', 'lignes', 'remarques', 'lisibilite'],
  properties: {
    numero_document: { type: 'string', description: 'Numéro imprimé ou écrit sur le bon, sinon chaîne vide.' },
    date: { type: 'string', description: 'Date du bon au format AAAA-MM-JJ, sinon chaîne vide.' },
    fournisseur: { type: 'string' },
    montant_total: { type: ['number', 'null'], description: 'Total général du bon, sans séparateur de milliers.' },
    devise: { type: 'string', description: 'USD, CDF, EUR… tel qu\'indiqué sur le bon.' },
    ligne_budgetaire: { type: 'string' },
    demandeur: { type: 'string' },
    service: { type: 'string' },
    objet: { type: 'string', description: 'Résumé court de l\'achat (une ligne).' },
    date_validation: { type: 'string', description: 'Date de visa / validation AAAA-MM-JJ, sinon chaîne vide.' },
    lignes: {
      type: 'array',
      items: {
        type: 'object',
        additionalProperties: false,
        required: ['designation', 'qte', 'prix_unitaire', 'prix_total', 'reference', 'conditionnement'],
        properties: {
          designation: { type: 'string' },
          qte: { type: ['number', 'null'] },
          prix_unitaire: { type: ['number', 'null'] },
          prix_total: { type: ['number', 'null'] },
          reference: { type: 'string' },
          conditionnement: { type: 'string' }
        }
      }
    },
    remarques: { type: 'string', description: 'Ce qui est illisible, douteux, raturé ou manquant.' },
    lisibilite: { type: 'string', enum: ['bonne', 'moyenne', 'mauvaise'] }
  }
};

function consigne_() {
  let fournisseurs = [];
  try {
    const d = lireDonnees_();
    fournisseurs = Array.from(new Set(d.bons.map(b => b.fournisseur).filter(String))).slice(0, 80);
  } catch (e) { /* classeur vide */ }
  return [
    'Tu lis la photo (ou le PDF) d\'un bon de commande d\'un hôpital en RDC, pour le directeur financier.',
    'Recopie fidèlement ce qui est écrit, sans rien inventer. Si un champ est absent ou illisible, laisse une chaîne vide (ou null pour un nombre) et signale-le dans "remarques".',
    'Montants : nombres simples avec un point décimal (ex. 4463.93). Les séparateurs de milliers (espace, point ou virgule) doivent disparaître.',
    'Dates : format AAAA-MM-JJ. Les dates écrites sur le bon sont au format jour/mois/année.',
    'montant_total : le total général du bon (TTC s\'il existe). Si aucun total n\'est écrit, la somme des lignes.',
    'lignes : une entrée par article, dans l\'ordre du bon.',
    'ligne_budgetaire : le code ou l\'imputation budgétaire, s\'il figure sur le bon (ex. 1242).',
    fournisseurs.length ? 'Fournisseurs déjà connus (réutilise exactement ce nom si c\'est le même) : ' + fournisseurs.join(' ; ') + '.' : '',
    'Réponds uniquement avec l\'objet JSON demandé.'
  ].filter(String).join('\n');
}

function fournisseurIA_() {
  const p = PropertiesService.getScriptProperties();
  const choix = String(p.getProperty('IA') || '').toLowerCase();
  if (choix === 'claude' || choix === 'gemini') return choix;
  return p.getProperty('ANTHROPIC_API_KEY') ? 'claude' : 'gemini';
}

function extraireBon_(base64, mime) {
  if (!base64) throw new Error('Aucune image reçue.');
  mime = mime || 'image/jpeg';
  const res = fournisseurIA_() === 'claude' ? extraireClaude_(base64, mime) : extraireGemini_(base64, mime);
  return nettoyer_(res);
}

function extraireClaude_(base64, mime) {
  const p = PropertiesService.getScriptProperties();
  const cle = p.getProperty('ANTHROPIC_API_KEY');
  if (!cle) throw new Error('ANTHROPIC_API_KEY manquante dans les propriétés du script.');
  const bloc = mime === 'application/pdf'
    ? { type: 'document', source: { type: 'base64', media_type: 'application/pdf', data: base64 } }
    : { type: 'image', source: { type: 'base64', media_type: mime, data: base64 } };
  const corps = {
    model: p.getProperty('CLAUDE_MODELE') || 'claude-opus-5-5',
    max_tokens: 16000,
    fallbacks: 'default',
    output_config: { effort: 'medium', format: { type: 'json_schema', schema: SCHEMA_BON } },
    messages: [{ role: 'user', content: [bloc, { type: 'text', text: consigne_() }] }]
  };
  const r = UrlFetchApp.fetch('https://api.anthropic.com/v1/messages', {
    method: 'post', contentType: 'application/json', muteHttpExceptions: true,
    headers: { 'x-api-key': cle, 'anthropic-version': '2026-10-21', 'anthropic-beta': 'server-side-fallback-2026-07-01' },
    payload: JSON.stringify(corps)
  });
  const code = r.getResponseCode();
  const rep = JSON.parse(r.getContentText() || '{}');
  if (code !== 200) throw new Error('Claude a répondu ' + code + ' : ' + ((rep.error && rep.error.message) || r.getContentText().slice(0, 300)));
  if (rep.stop_reason === 'refusal') throw new Error('Claude a refusé de lire ce document.');
  if (rep.stop_reason === 'max_tokens') throw new Error('Bon trop long : réponse coupée. Photographiez-le en plusieurs parties.');
  const texte = (rep.content || []).filter(b => b.type === 'text').map(b => b.text).join('');
  return JSON.parse(texte);
}

const GEMINI_MODELE_DEFAUT = 'gemini-3.5-flash-lite';

function extraireGemini_(base64, mime) {
  const p = PropertiesService.getScriptProperties();
  const cle = p.getProperty('GEMINI_API_KEY');
  if (!cle) throw new Error('Aucune clé IA : ajoutez ANTHROPIC_API_KEY ou GEMINI_API_KEY dans les propriétés du script.');
  const modele = p.getProperty('GEMINI_MODELE') || GEMINI_MODELE_DEFAUT;
  try {
    return appelGemini_(cle, modele, base64, mime);
  } catch (e) {
    // Google retire régulièrement d'anciens modèles et indique le remplaçant dans son message d'erreur :
    // on réessaie une fois avec ce modèle et on le mémorise pour les fois suivantes.
    const m = String(e.message).match(/use models\/([\w.\-]+)/i);
    if (!m || m[1] === modele) throw e;
    const resultat = appelGemini_(cle, m[1], base64, mime);
    try { p.setProperty('GEMINI_MODELE', m[1]); } catch (e) { /* propriété réservée au propriétaire du script */ }
    return resultat;
  }
}

function appelGemini_(cle, modele, base64, mime) {
  const corps = {
    contents: [{ role: 'user', parts: [
      { inline_data: { mime_type: mime, data: base64 } },
      { text: consigne_() + '\nFormat attendu (JSON) : ' + JSON.stringify(exempleVide_()) }
    ] }],
    generationConfig: { response_mime_type: 'application/json', temperature: 0 }
  };
  const r = UrlFetchApp.fetch('https://generativelanguage.googleapis.com/v1beta/models/' + encodeURIComponent(modele) + ':generateContent', {
    method: 'post', contentType: 'application/json', muteHttpExceptions: true,
    headers: { 'x-goog-api-key': cle }, payload: JSON.stringify(corps)
  });
  const code = r.getResponseCode();
  const rep = JSON.parse(r.getContentText() || '{}');
  if (code !== 200) throw new Error('Gemini a répondu ' + code + ' : ' + ((rep.error && rep.error.message) || '').slice(0, 300));
  const parts = ((((rep.candidates || [])[0] || {}).content || {}).parts || []).filter(x => !x.thought);
  const texte = parts.map(x => x.text || '').join('').replace(/^```(json)?|```$/g, '').trim();
  return JSON.parse(texte);
}

function exempleVide_() {
  return { numero_document: '', date: 'AAAA-MM-JJ', fournisseur: '', montant_total: 0, devise: 'USD', ligne_budgetaire: '',
    demandeur: '', service: '', objet: '', date_validation: '', remarques: '', lisibilite: 'bonne|moyenne|mauvaise',
    lignes: [{ designation: '', qte: 0, prix_unitaire: 0, prix_total: 0, reference: '', conditionnement: '' }] };
}

/** Normalise la réponse de l'IA et calcule quelques contrôles utiles à l'écran de vérification. */
function nettoyer_(o) {
  o = o || {};
  const n = v => (v === null || v === undefined || v === '' || isNaN(Number(v))) ? null : Number(v);
  const s = v => (v === null || v === undefined) ? '' : String(v).trim();
  const lignes = (Array.isArray(o.lignes) ? o.lignes : []).map(l => ({
    designation: s(l.designation), qte: n(l.qte), prix_unitaire: n(l.prix_unitaire), prix_total: n(l.prix_total),
    reference: s(l.reference), conditionnement: s(l.conditionnement)
  })).filter(l => l.designation);
  const somme = lignes.reduce((t, l) => t + (l.prix_total != null ? l.prix_total : (l.qte || 0) * (l.prix_unitaire || 0)), 0);
  const total = n(o.montant_total);
  const date = /^\d{4}-\d{2}-\d{2}$/.test(s(o.date)) ? s(o.date) : '';
  const dv = /^\d{4}-\d{2}-\d{2}$/.test(s(o.date_validation)) ? s(o.date_validation) : '';
  return {
    numero_document: s(o.numero_document), date: date, fournisseur: s(o.fournisseur),
    montant_total: total != null ? total : (somme || null), devise: s(o.devise).toUpperCase() || 'USD',
    ligne_budgetaire: s(o.ligne_budgetaire), demandeur: s(o.demandeur), service: s(o.service), objet: s(o.objet),
    date_validation: dv, lignes: lignes, remarques: s(o.remarques), lisibilite: s(o.lisibilite) || 'moyenne',
    controle: { somme_lignes: Math.round(somme * 100) / 100,
                ecart: total != null ? Math.round((total - somme) * 100) / 100 : null }
  };
}
