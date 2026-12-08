"""Hospitalisés Evolucare : fichier des séjours à compléter avec le diagnostic d'hospitalisation.

Une ligne par séjour du fichier Hospi_Evolucare (même Num_Dossier et même Date_Entree). Colonnes dans l'ordre demandé :
Date d'entrée, Date Sortie, Patient, Date de Naissance, Sexe, Société, UF (tirée des visites), Diag, Site ; Num_Dossier
est ajouté à la fin pour retrouver le patient dans l'application de l'hôpital et reprendre la saisie lors d'une relance.
Les exports Evolucare ne contiennent pas le diagnostic d'hospitalisation : la colonne Diag est remplie à la main.
"""
import datetime as dt
import glob
import math
import os
import types
from collections import Counter, defaultdict

import openpyxl
from openpyxl.utils import get_column_letter
from openpyxl.worksheet.datavalidation import DataValidation

from . import lecture
from .centrage import centrer_feuille
from .styles import ALERTE_F, BLANC, GRIS, NAVY, ORANGE, TEAL, bandeau, ecrire, mise_en_page, note, style
from .texte import cle, date_heure, dossier, jour, texte, texte_brut

PREFIXE = "Hospitalises_Evolucare_Diag"
FEUILLE = "Hospitalisations"
COLONNES = ["Date d'entrée", "Date Sortie", "Patient", "Date de Naissance", "Sexe", "Société", "UF", "Diag", "Site",
            "Num_Dossier"]
LARGEURS = [16, 16, 32, 12, 8, 26, 22, 50, 10, 14]
# Noms acceptés à la relecture d'un fichier précédent (la première version écrivait « Date Entrée »)
ENTETES = {"Date d'entrée": ("Date d'entrée", "Date d’entrée", "Date Entrée")}
# Cases reprises d'un fichier précédent quand l'export ne les donne pas (Diag est toujours saisi à la main)
SAISIES = ["Diag", "Site", "Date de Naissance", "Sexe", "UF"]
# Cases à fond orange quand l'export ne donne pas la valeur
DEPUIS_EXPORTS = ["Date d'entrée", "Patient", "Date de Naissance", "Sexe", "Société", "UF", "Site"]
SITES = ("CSMKL2", "CHME")
DATE = "dd/mm/yyyy"
DATE_HEURE = "dd/mm/yyyy hh:mm"


class ErreurSortie(Exception):
    pass


# ----------------------------------------------------------------------------------------------------------- lecture
def trouver(entrees):
    if not os.path.isdir(entrees):
        raise lecture.ErreurExport(f"Dossier introuvable : {entrees}")
    return lecture.trouver_exports(entrees, ["visites_evo", "hospi_evo"])


def lire(chemins):
    visites = lecture.lire_export(chemins["visites_evo"], ["Num_Dossier"])
    hospi = lecture.lire_export(chemins["hospi_evo"], ["Num_Dossier", "Date_Entree", "Date_Sortie"])
    return visites, hospi


def _colonne(lignes, nom):
    """Nom réel d'une colonne facultative (majuscules, accents et espaces ignorés) ; None si absente."""
    k = cle(nom)
    for h in (lignes[0] if lignes else {}):
        if h != "_ligne" and cle(h) == k:
            return h
    return None


def _date(v):
    """Date (datetime) ; numéro de série Excel accepté ; texte non reconnu gardé tel quel ; None si vide."""
    if isinstance(v, (int, float)) and not isinstance(v, bool) and 3000 < v < 80000:
        return dt.datetime(1899, 12, 30) + dt.timedelta(days=float(v))
    return date_heure(v) or texte(v)


def _plus_frequent(valeurs):
    """Valeur la plus fréquente parmi des (date de visite, valeur) ; à égalité, celle de la visite la plus récente."""
    compte = Counter(v for _, v in valeurs)
    if not compte:
        return None
    haut = max(compte.values())
    for _, v in sorted(valeurs, key=lambda x: x[0] or dt.datetime.min, reverse=True):
        if compte[v] == haut:
            return v


def _cle_dossier(num):
    return (num.strip().lstrip("0") or "0") if num else None


def _cle_date(v):
    if isinstance(v, dt.datetime):     # arrondi à la seconde : une date relue dans Excel peut porter des microsecondes
        return (v + dt.timedelta(microseconds=500000)).replace(microsecond=0).isoformat()
    return texte(v)


def cle_sejour(num, patient, entree):
    """Un séjour : même Num_Dossier (zéros de tête ignorés) et même date d'entrée ; sans numéro, le nom du patient."""
    return (_cle_dossier(num) or "nom:" + cle(patient), _cle_date(entree))


# --------------------------------------------------------------------------------------------------------- séjours
def infos_visites(visites):
    """Par Num_Dossier : date de naissance, sexe, nom et PEC (valeur la plus fréquente), UF datées et sites des visites
    Evolucare."""
    cols = {n: _colonne(visites, n) for n in ("Date", "DOB", "Sexe", "Nom_patient", "PEC", "UF", "Etablissement")}
    par, sites, connus = defaultdict(lambda: defaultdict(list)), defaultdict(set), set()
    for r in visites:
        k = _cle_dossier(dossier(r["Num_Dossier"]))
        if k is None:
            continue
        connus.add(k)
        d = date_heure(r.get(cols["Date"])) if cols["Date"] else None
        for champ, lire_valeur in (("DOB", _date), ("Sexe", texte), ("Nom_patient", texte), ("PEC", texte),
                                   ("UF", texte)):
            v = lire_valeur(r.get(cols[champ])) if cols[champ] else None
            if v is not None:
                par[k][champ].append((d, v))
        # Même lecture du site que le classeur « Activités et capacités » (monkole/visites.py)
        etab = texte(r.get(cols["Etablissement"])) if cols["Etablissement"] else None
        if etab and etab.upper() in SITES:
            sites[k].add(etab.upper())
    infos = {k: {champ: _plus_frequent(v) for champ, v in p.items()} for k, p in par.items()}
    for k, p in par.items():
        infos[k]["ufs"] = p.get("UF", [])        # (date de visite, UF) : la UF d'un séjour se lit pendant le séjour
    return infos, sites, connus, cols


def uf_du_sejour(ufs, entree, fin):
    """UF la plus fréquente des visites datées du jour d'entrée au jour « fin » inclus (sans limite si fin est None) ;
    à défaut, la plus fréquente de toutes les visites du dossier. Renvoie (UF, origine)."""
    debut = jour(entree) if isinstance(entree, dt.datetime) else None
    pendant = [(d, u) for d, u in ufs if d is not None and (debut is None or jour(d) >= debut)
               and (fin is None or jour(d) <= fin)]
    if pendant:
        return _plus_frequent(pendant), "séjour"
    if ufs:
        return _plus_frequent(ufs), "autres visites"
    return None, "absente"


def construire_lignes(hospi, infos, sites, connus):
    cols = {n: _colonne(hospi, n) for n in ("Nom_patient", "PEC", "Derniere_extraction", "Derniere_extraction_lot")}
    lignes, lot_max = [], None
    for r in hospi:
        num = dossier(r["Num_Dossier"])
        k = _cle_dossier(num)
        info = infos.get(k, {})
        entree = _date(r["Date_Entree"])
        der = date_heure(r.get(cols["Derniere_extraction"])) if cols["Derniere_extraction"] else None
        lot = date_heure(r.get(cols["Derniere_extraction_lot"])) if cols["Derniere_extraction_lot"] else None
        # Même règle que monkole/hospi.py : la disparition de la liste des hospitalisés (extraction de 8 h) donne la sortie
        # réelle ; la Date_Sortie d'Evolucare (proposée à 4 jours dès l'admission) n'est reprise que sans ces colonnes.
        if der and lot:
            lot_max = max(lot_max, lot) if lot_max else lot
            sortie, statut = (jour(der), "sorti") if der < lot else (None, "en cours")
        else:
            sortie, statut = _date(r["Date_Sortie"]), "date Evolucare"
        ss = sites.get(k, set())
        if len(ss) == 1:
            site, motif_site = next(iter(ss)), "retrouvé"
        elif k is None or k not in connus:
            site, motif_site = None, "aucune visite"
        elif not ss:
            site, motif_site = None, "établissement non renseigné"
        else:
            site, motif_site = None, "deux sites"
        patient = (texte(r.get(cols["Nom_patient"])) if cols["Nom_patient"] else None) or info.get("Nom_patient")
        # Fin du séjour pour lire la UF des visites : jour de sortie ; sans limite si encore hospitalisé
        fin = jour(sortie) if isinstance(sortie, dt.datetime) and statut != "en cours" else None
        uf, origine_uf = uf_du_sejour(info.get("ufs", []), entree, fin)
        l = {"Date d'entrée": entree, "Date Sortie": sortie, "Patient": patient,
             "Date de Naissance": info.get("DOB"), "Sexe": info.get("Sexe"),
             "Société": (texte(r.get(cols["PEC"])) if cols["PEC"] else None) or info.get("PEC"),
             "UF": uf, "Diag": None, "Site": site, "Num_Dossier": num,
             "statut": statut, "motif_site": motif_site, "origine_uf": origine_uf, "repris": set()}
        l["manquants"] = {c for c in DEPUIS_EXPORTS if l[c] is None}
        l["cle"] = cle_sejour(num, patient, entree)
        lignes.append(l)
    return lignes, lot_max, cols


# ------------------------------------------------------------------------------------ reprise des saisies précédentes
def _valeur_saisie(col, v):
    if col == "Diag":
        return texte_brut(v)
    if col == "Date de Naissance":
        return _date(v)
    t = texte(v)
    return t.upper() if (t and col == "Site" and t.upper() in SITES) else t


def _position(index, nom):
    """Index d'une colonne d'un fichier précédent, sous son nom actuel ou un ancien nom (ENTETES) ; None si absente."""
    for n in ENTETES.get(nom, (nom,)):
        if cle(n) in index:
            return index[cle(n)]
    return None


def _entete(rows):
    """(position de la ligne d'en-tête, {clé de colonne: index}) parmi les 5 premières lignes ; (None, None) sinon."""
    for n, row in enumerate(rows[:5]):
        index = {cle(v): i for i, v in enumerate(row) if v is not None}
        if _position(index, "Date d'entrée") is not None and cle("Diag") in index:
            return n, index
    return None, None


def _normal(chemin):
    return os.path.normcase(os.path.abspath(chemin))


def lire_saisies(sorties):
    """Cases remplies dans les fichiers précédents du dossier sorties, par séjour et par colonne : pour chaque case, la
    valeur du fichier enregistré le plus récemment l'emporte. Renvoie (saisies, séjours diagnostiqués par fichier,
    fichiers illisibles)."""
    fichiers = [f for f in glob.glob(os.path.join(sorties, PREFIXE + "*.xlsx")) if not os.path.basename(f).startswith("~$")]
    fichiers.sort(key=os.path.getmtime, reverse=True)
    saisies, diag_par_fichier, illisibles = {}, {}, []
    for f in fichiers:
        try:
            wb = openpyxl.load_workbook(f, read_only=True, data_only=True)
            try:
                ws = wb[FEUILLE] if FEUILLE in wb.sheetnames else wb.worksheets[0]
                rows = [list(r) for r in ws.iter_rows(values_only=True)]
            finally:
                wb.close()
        except Exception:
            illisibles.append(f)
            continue
        n, index = _entete(rows)
        if index is None:
            illisibles.append(f)
            continue

        def val(row, nom):
            i = _position(index, nom)
            return row[i] if i is not None and i < len(row) else None

        diag = set()
        for row in rows[n + 1:]:
            k = cle_sejour(dossier(val(row, "Num_Dossier")), texte(val(row, "Patient")), _date(val(row, "Date d'entrée")))
            for col in SAISIES:
                v = _valeur_saisie(col, val(row, col))
                if v is None:
                    continue
                if col == "Diag":
                    diag.add(k)
                saisies.setdefault(k, {}).setdefault(col, v)
        diag_par_fichier[_normal(f)] = diag
    return saisies, diag_par_fichier, illisibles


def appliquer_saisies(lignes, saisies):
    for l in lignes:
        s = saisies.get(l["cle"], {})
        for col in SAISIES:
            if l[col] is None and col in s:
                l[col] = s[col]
                l["repris"].add(col)


# ---------------------------------------------------------------------------------------------------------- calcul
def periode(chemins, visites, hospi):
    """Période lue dans le nom du fichier Hospi_Evolucare (sinon des visites, sinon dans les dates des visites)."""
    p_h, p_v = (lecture.periode_depuis_nom(chemins[k]) for k in ("hospi_evo", "visites_evo"))
    avis = ("les deux exports n'ont pas la même période dans leur nom : période du fichier Hospi_Evolucare retenue."
            if p_h and p_v and p_h != p_v else None)
    if p_h or p_v:
        return p_h or p_v, avis
    c = _colonne(visites, "Date")
    dates = [d for d in (jour(r.get(c)) for r in visites) if d] if c else []
    if not dates:
        dates = [jour(r["Date_Entree"]) for r in hospi if jour(r["Date_Entree"])]
    return ((min(dates), max(dates)) if dates else None), avis


def calculer(chemins, visites, hospi, sorties):
    R = types.SimpleNamespace(chemins=chemins, avis=[])
    infos, sites, connus, R.cols_visites = infos_visites(visites)
    R.lignes, R.lot, R.cols_hospi = construire_lignes(hospi, infos, sites, connus)
    p, avis = periode(chemins, visites, hospi)
    if avis:
        R.avis.append(avis)
    R.debut, R.fin = p if p else (None, None)
    R.nom = f"{PREFIXE}_{R.debut:%Y%m%d}-{R.fin:%Y%m%d}.xlsx" if p else f"{PREFIXE}.xlsx"
    R.chemin = os.path.join(sorties, R.nom)

    saisies, diag_par_fichier, illisibles = lire_saisies(sorties)
    cible = _normal(R.chemin)
    if cible in {_normal(f) for f in illisibles}:
        raise ErreurSortie(f"{R.nom} existe déjà mais ne peut pas être relu (colonnes « Date d'entrée » et « Diag » "
                           "introuvables ou fichier abîmé) : il n'est pas remplacé, pour ne pas perdre la saisie. "
                           "Renommez-le (sans commencer par « " + PREFIXE + " ») puis relancez.")
    R.ignores = [os.path.basename(f) for f in illisibles]
    appliquer_saisies(R.lignes, saisies)
    # Diagnostics du fichier remplacé dont le séjour n'est plus dans les exports : l'ancien fichier est conservé à part
    R.perdus = diag_par_fichier.get(cible, set()) - {l["cle"] for l in R.lignes}
    R.sauvegarde = (os.path.join(sorties, R.nom[:-5] + f"_sauvegarde_{dt.datetime.now():%Y%m%d-%H%M%S}.xlsx")
                    if R.perdus else None)

    def rang(l):
        e = l["Date d'entrée"]
        date = isinstance(e, dt.datetime)
        return (not date, e if date else dt.datetime.max, cle(l["Patient"]), l["Num_Dossier"] or "")
    R.lignes.sort(key=rang)

    L = R.lignes
    R.n = {
        "sejours": len(L),
        "sortis": sum(l["statut"] == "sorti" for l in L),
        "en_cours": sum(l["statut"] == "en cours" for l in L),
        "date_evo": sum(l["statut"] == "date Evolucare" for l in L),
        "sans_entree": sum("Date d'entrée" in l["manquants"] for l in L),
        "CSMKL2": sum(l["motif_site"] == "retrouvé" and l["Site"] == "CSMKL2" for l in L),
        "CHME": sum(l["motif_site"] == "retrouvé" and l["Site"] == "CHME" for l in L),
        "aucune visite": sum(l["motif_site"] == "aucune visite" for l in L),
        "établissement non renseigné": sum(l["motif_site"] == "établissement non renseigné" for l in L),
        "deux sites": sum(l["motif_site"] == "deux sites" for l in L),
        "sans_dob": sum("Date de Naissance" in l["manquants"] for l in L),
        "sans_sexe": sum("Sexe" in l["manquants"] for l in L),
        "uf_sejour": sum(l["origine_uf"] == "séjour" for l in L),
        "uf_autres": sum(l["origine_uf"] == "autres visites" for l in L),
        "uf_absente": sum(l["origine_uf"] == "absente" for l in L),
        "diag_repris": sum("Diag" in l["repris"] for l in L),
        "autres_repris": sum(bool(l["repris"] - {"Diag"}) for l in L),
        "diag_a_remplir": sum(l["Diag"] is None for l in L),
    }
    R.n["site_vide"] = R.n["aucune visite"] + R.n["établissement non renseigné"] + R.n["deux sites"]
    absentes = [f"{c} (visites)" for c in ("DOB", "Sexe", "UF", "Etablissement") if not R.cols_visites[c]]
    absentes += [f"{c} (hospitalisations)" for c in ("Nom_patient", "PEC") if not R.cols_hospi[c]]
    if absentes:
        R.avis.append("colonne(s) absente(s) des exports, cases laissées vides : " + ", ".join(absentes) + ".")
    if R.n["date_evo"]:
        R.avis.append(f"{R.n['date_evo']} séjour(s) sans colonnes d'extraction (Derniere_extraction, Derniere_extraction_lot) : "
                      "Date_Sortie d'Evolucare reprise telle quelle. Passer par LANCER_CONVERSION_CSV.bat pour la sortie réelle.")
    return R


# ------------------------------------------------------------------------------------------------------- écriture
def enregistrer(R):
    wb = openpyxl.Workbook()
    _feuille_sejours(wb.active, R)
    _notez_bien(wb.create_sheet("Notez bien"), R)
    if R.sauvegarde and os.path.exists(R.chemin):
        os.replace(R.chemin, R.sauvegarde)
    wb.save(R.chemin)


def _feuille_sejours(ws, R):
    ws.title = FEUILLE
    for j, (nom, larg) in enumerate(zip(COLONNES, LARGEURS), start=1):
        ecrire(ws, (1, j), nom, gras=True, couleur=BLANC, fond=NAVY, h="center")
        ws.column_dimensions[get_column_letter(j)].width = larg
    ws.row_dimensions[1].height = 30
    for i, l in enumerate(R.lignes, start=2):
        for j, nom in enumerate(COLONNES, start=1):
            v = l[nom]
            c = ws.cell(row=i, column=j, value=v)
            fmt = None
            if isinstance(v, dt.datetime):
                avec_heure = nom in ("Date d'entrée", "Date Sortie") and (v.hour, v.minute, v.second) != (0, 0, 0)
                fmt = DATE_HEURE if avec_heure else DATE
            elif nom == "Num_Dossier":
                fmt = "@"
            fond = ALERTE_F if nom == "Diag" else (ORANGE if nom in l["manquants"] else None)
            style(c, fond=fond, fmt=fmt, wrap=(nom == "Diag"))
    derniere = max(2, len(R.lignes) + 1)
    col_site = get_column_letter(COLONNES.index("Site") + 1)
    dv = DataValidation(type="list", formula1='"' + ",".join(SITES) + '"', allow_blank=True, showErrorMessage=True,
                        errorStyle="warning", errorTitle="Site", error="Sites attendus : " + " ou ".join(SITES) + ".")
    dv.add(f"{col_site}2:{col_site}{derniere}")
    ws.add_data_validation(dv)
    mise_en_page(ws, TEAL, zoom=100, figer="A2")
    ws.sheet_view.showGridLines = True
    ws.auto_filter.ref = f"A1:{get_column_letter(len(COLONNES))}{derniere}"
    ws.print_title_rows = "1:1"
    centrer_feuille(ws)


def _hauteur(t, largeur):
    """Hauteur de ligne pour un texte renvoyé à la ligne dans une case d'environ « largeur » caractères."""
    return max(18, 14 * sum(max(1, math.ceil(len(p) / largeur)) for p in str(t).split("\n")) + 4)


def _notez_bien(ws, R):
    mise_en_page(ws, GRIS, zoom=90)
    for col, w in zip("ABC", (38, 12, 100)):
        ws.column_dimensions[col].width = w
    n, k = R.n, [1]

    def ligne():
        k[0] += 1
        return k[0] - 1

    def section(titre):
        k[0] += 1
        bandeau(ws, ligne(), titre, 3, taille=10, fond=TEAL, hauteur=20)

    def texte_large(t, alerte=False):
        note(ws, k[0], t, 3, alerte=alerte, hauteur=_hauteur(t, 125))
        ligne()

    def tableau(entetes, lignes):
        r = ligne()
        ecrire(ws, (r, 1), entetes[0], gras=True, couleur=BLANC, fond=NAVY)
        if len(entetes) == 2:
            ws.merge_cells(start_row=r, start_column=2, end_row=r, end_column=3)
            ecrire(ws, (r, 2), entetes[1], gras=True, couleur=BLANC, fond=NAVY)
        else:
            ecrire(ws, (r, 2), entetes[1], gras=True, couleur=BLANC, fond=NAVY, h="center")
            ecrire(ws, (r, 3), entetes[2], gras=True, couleur=BLANC, fond=NAVY)
        for cellules in lignes:
            r = ligne()
            ecrire(ws, (r, 1), cellules[0], gras=True)
            if len(cellules) == 2:
                ws.merge_cells(start_row=r, start_column=2, end_row=r, end_column=3)
                ecrire(ws, (r, 2), cellules[1])
                ws.row_dimensions[r].height = _hauteur(cellules[1], 110)
            else:
                ecrire(ws, (r, 2), cellules[1], h="center")
                ecrire(ws, (r, 3), cellules[2], couleur=GRIS)
                ws.row_dimensions[r].height = max(_hauteur(cellules[0], 38), _hauteur(cellules[2], 100))

    bandeau(ws, ligne(), "HOSPITALISÉS EVOLUCARE / DIAGNOSTICS À COMPLÉTER", 3, taille=12)
    per = f"Période du {R.debut:%d/%m/%Y} au {R.fin:%d/%m/%Y}" if R.debut else "Période non lue dans le nom des fichiers"
    texte_large(f"{per} | Exports : {os.path.basename(R.chemins['hospi_evo'])} et "
                f"{os.path.basename(R.chemins['visites_evo'])} | Produit le {dt.datetime.now():%d/%m/%Y à %H:%M}")
    for avis in R.avis:
        texte_large("ATTENTION : " + avis[0].upper() + avis[1:], alerte=True)

    lot = f" du {R.lot:%d/%m/%Y}" if R.lot else ""
    section("COLONNES DU FICHIER")
    tableau(["Colonne", "D'où vient la valeur"], [
        ("Date d'entrée", "« Date_Entree » du fichier Hospi_Evolucare. Une ligne par séjour : même Num_Dossier et même "
                          "date d'entrée (les extractions quotidiennes sont déjà fusionnées par LANCER_CONVERSION_CSV.bat)."),
        ("Date Sortie", "Sortie réelle : dernier jour où le patient figure dans l'extraction de 8 h (il n'y est plus le "
                        f"lendemain). Vide : encore hospitalisé à la dernière extraction{lot}. La « Date_Sortie » saisie "
                        "dans Evolucare (sortie proposée à 4 jours dès l'admission) n'est reprise que si le fichier n'a "
                        "pas les colonnes d'extraction. Un jour sans extraction peut avancer la sortie d'un jour."),
        ("Patient", "« Nom_patient » du fichier Hospi_Evolucare (à défaut, celui des visites du même Num_Dossier)."),
        ("Date de Naissance", "« DOB » des visites Evolucare du même Num_Dossier (valeur la plus fréquente)."),
        ("Sexe", "« Sexe » des visites Evolucare du même Num_Dossier."),
        ("Société", "« PEC » (prise en charge) du fichier Hospi_Evolucare (à défaut, celle des visites)."),
        ("UF", "« UF » des visites Evolucare du même Num_Dossier datées pendant le séjour (du jour d'entrée au jour de "
               "sortie ; sans limite de fin si le patient est encore hospitalisé) : la plus fréquente, à égalité la plus "
               "récente. À défaut, la plus fréquente de toutes ses visites du fichier."),
        ("Diag", "À remplir à la main d'après l'application de l'hôpital : les exports Evolucare ne contiennent pas le "
                 "diagnostic d'hospitalisation."),
        ("Site", "« Etablissement » des visites Evolucare du même Num_Dossier, seulement s'il est unique (CSMKL2 ou "
                 "CHME), comme dans le classeur « Activités et capacités » (qui consulte aussi les actes Evolucare). "
                 "Vide : aucune visite du dossier, ou visites sur les deux sites."),
        ("Num_Dossier", "Ajouté en dernière colonne : pour retrouver le patient dans l'application et reprendre la "
                        "saisie lors d'une relance."),
    ])

    section("CHIFFRES")
    sorties = [("Sortis", n["sortis"], f"Absents de l'extraction suivante, avant la dernière extraction{lot}.")] if R.lot else []
    sorties += [("Encore hospitalisés", n["en_cours"], f"Présents à la dernière extraction{lot} : Date Sortie vide.")] if R.lot else []
    sorties += [("Date de sortie Evolucare", n["date_evo"], "Fichier sans colonnes d'extraction : Date_Sortie reprise "
                                                            "telle quelle (vide si non saisie).")] if n["date_evo"] else []
    tableau(["Indicateur", "Nombre", "Précision"], [
        ("Séjours (une ligne chacun)", n["sejours"], "Lignes du fichier Hospi_Evolucare."),
        *sorties,
        ("Sans date d'entrée", n["sans_entree"], "Date d'entrée vide dans l'export."),
        ("Site retrouvé", n["CSMKL2"] + n["CHME"], f"CSMKL2 : {n['CSMKL2']} ; CHME : {n['CHME']}."),
        ("Site vide : aucune visite Evolucare", n["aucune visite"],
         "Dossier absent du fichier des visites (par exemple, aucune visite pendant sa période)."),
        ("Site vide : établissement non renseigné", n["établissement non renseigné"],
         "Visites du dossier sans « Etablissement » CSMKL2 ou CHME."),
        ("Site vide : visites sur les deux sites", n["deux sites"], "Le séjour peut être dans l'un ou l'autre : à compléter."),
        ("Date de naissance absente des exports", n["sans_dob"], "Case à fond orange."),
        ("Sexe absent des exports", n["sans_sexe"], "Case à fond orange."),
        ("UF : visites pendant le séjour", n["uf_sejour"], "UF des visites datées du jour d'entrée au jour de sortie."),
        ("UF : autres visites du dossier", n["uf_autres"], "Aucune visite pendant le séjour : UF la plus fréquente de ses "
                                                           "autres visites du fichier."),
        ("UF absente des exports", n["uf_absente"], "Aucune visite Evolucare du dossier : case à fond orange."),
        ("Diagnostics repris d'un fichier précédent", n["diag_repris"],
         f"Même séjour dans un fichier « {PREFIXE}_… » du dossier sorties."),
        ("Autres cases reprises (site, naissance, sexe, UF)", n["autres_repris"], "Séjours dont au moins une case complétée "
                                                                                  "à la main a été reprise."),
        ("Diagnostics à remplir", n["diag_a_remplir"], "Cases Diag encore vides."),
        *([("Ancien fichier conservé", len(R.perdus), f"{os.path.basename(R.sauvegarde)} : diagnostics de séjours qui ne "
                                                      "sont plus dans les exports.")] if R.sauvegarde else []),
        *([("Fichiers ignorés", len(R.ignores), "Illisibles ou sans colonnes « Date d'entrée » et « Diag » : "
                                                + ", ".join(R.ignores) + ".")] if R.ignores else []),
    ])

    section("SAISIE ET RELANCE")
    for t in (
        "1. Remplir la colonne Diag (fond jaune) avec le diagnostic d'hospitalisation lu dans l'application de l'hôpital "
        "(rechercher le patient par son Num_Dossier, dernière colonne). Compléter si besoin les cases à fond orange, puis "
        "enregistrer.",
        "2. Relancer LANCER_HOSPI_DIAG.bat (nouvelles extractions, nouvelle période) ne fait pas perdre la saisie : les cases "
        f"Diag, Site, Date de Naissance, Sexe et UF remplies dans les fichiers « {PREFIXE}_… » du dossier sorties sont reprises "
        "pour le même séjour (même Num_Dossier et même date d'entrée), y compris d'une période à l'autre. Si deux fichiers "
        "donnent des valeurs différentes, celle du fichier enregistré le plus récemment est retenue.",
        "3. Continuer la saisie dans le fichier le plus récent et garder les anciens dans le dossier sorties (un fichier "
        "renommé ou déplacé n'est plus repris). Ne pas modifier les colonnes Num_Dossier et Date d'entrée : elles "
        "identifient le séjour.",
        "4. Pour corriger un diagnostic, écrire le bon à la place : une case vidée est de nouveau remplie à la relance si un "
        "autre fichier contient encore l'ancienne valeur.",
        "5. Fermer le fichier dans Excel avant de relancer. Si un séjour déjà diagnostiqué n'est plus dans les exports, "
        "l'ancien fichier est d'abord conservé sous le nom « …_sauvegarde_<date>.xlsx ».",
    ):
        texte_large(t)

    section("COULEURS")
    for fond, nom, t in ((ALERTE_F, "Fond jaune", "Colonne Diag : à remplir à la main."),
                         (ORANGE, "Fond orange", "Valeur absente des exports : à compléter si besoin (la case garde ce fond "
                                                 "une fois remplie).")):
        r = ligne()
        ecrire(ws, (r, 1), nom, gras=True, fond=fond)
        ws.merge_cells(start_row=r, start_column=2, end_row=r, end_column=3)
        ecrire(ws, (r, 2), t)

    section("CONFIDENTIALITÉ")
    texte_large("Ce fichier contient des noms de patients et des numéros de dossiers : il reste dans le dossier sorties, qui "
                "n'est pas versionné. Ne pas l'envoyer à Claude ; seuls les chiffres de cette feuille peuvent être partagés.")
