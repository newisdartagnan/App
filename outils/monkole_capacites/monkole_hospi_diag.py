"""Monkole — Hospitalisés Evolucare : fichier des diagnostics à remplir (programme hors connexion).

Utilisation : déposer Visite_Evolucare_AAAAMMJJ-AAAAMMJJ.xlsx et Hospi_Evolucare_AAAAMMJJ-AAAAMMJJ.xlsx dans « entrees »,
puis lancer LANCER_HOSPI_DIAG.bat (ou : python monkole_hospi_diag.py [dossier_des_exports]).
Le fichier est écrit dans « sorties » : une ligne par séjour, colonne Diag à remplir à la main. Les saisies des fichiers
précédents sont reprises pour le même séjour.
"""
import os
import sys
import time

ICI = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, ICI)

try:
    import openpyxl  # noqa: F401  (vérifie seulement la présence du module)
except ImportError:
    print("Le module openpyxl manque. Installez-le avec :  py -m pip install openpyxl")
    sys.exit(1)

from monkole import classeur_brut, hospi_diag, lecture  # noqa: E402

VERSION = "1.0"


def main(argv):
    t0 = time.time()
    entrees = argv[1] if len(argv) > 1 else os.path.join(ICI, "entrees")
    sorties = os.path.join(ICI, "sorties")
    os.makedirs(sorties, exist_ok=True)
    print(f"Monkole — Hospitalisés Evolucare : diagnostics à remplir (v{VERSION})")
    print(f"Lecture des exports dans : {entrees}")
    try:
        chemins = hospi_diag.trouver(entrees)
        visites, hospi = hospi_diag.lire(chemins)
    except lecture.ErreurExport as e:
        print(f"\nERREUR : {e}")
        print("Les deux fichiers attendus : Visite_Evolucare_AAAAMMJJ-AAAAMMJJ.xlsx et Hospi_Evolucare_AAAAMMJJ-AAAAMMJJ.xlsx")
        return 2
    for k, lignes in (("visites_evo", visites), ("hospi_evo", hospi)):
        print(f"   {lecture.LIBELLES[k]:<28} {len(lignes):>7} lignes   {os.path.basename(chemins[k])}")
    for avis in classeur_brut.AVERTISSEMENTS:
        print(f"   NOTE : {avis}")
    try:
        R = hospi_diag.calculer(chemins, visites, hospi, sorties)
    except hospi_diag.ErreurSortie as e:
        print(f"\nERREUR : {e}")
        return 3
    for avis in R.avis:
        print(f"   ATTENTION : {avis}")
    for nom in R.ignores:
        print(f"   NOTE : {nom} ignoré pour la reprise des saisies (illisible ou sans colonnes « Date d'entrée » et « Diag »).")
    if R.debut:
        print(f"Période : du {R.debut:%d/%m/%Y} au {R.fin:%d/%m/%Y}")
    n = R.n
    if R.lot:
        print(f"\nSéjours : {n['sejours']}  (sortis : {n['sortis']} | encore hospitalisés à la dernière extraction du "
              f"{R.lot:%d/%m/%Y} : {n['en_cours']})")
    else:
        print(f"\nSéjours : {n['sejours']}")
    print(f"Site retrouvé : {n['CSMKL2'] + n['CHME']} (CSMKL2 {n['CSMKL2']}, CHME {n['CHME']}) | site vide : {n['site_vide']} "
          f"(aucune visite {n['aucune visite']}, deux sites {n['deux sites']}, établissement non renseigné "
          f"{n['établissement non renseigné']})")
    print(f"Date de naissance absente des exports : {n['sans_dob']} | sexe absent : {n['sans_sexe']}")
    print(f"UF : visites pendant le séjour {n['uf_sejour']} | autres visites du dossier {n['uf_autres']} | "
          f"absente {n['uf_absente']}")
    print(f"Diagnostics repris des fichiers précédents : {n['diag_repris']} | à remplir : {n['diag_a_remplir']}")
    try:
        hospi_diag.enregistrer(R)
    except PermissionError:
        print(f"\nERREUR : impossible d'écrire {R.nom}. Fermez ce fichier dans Excel puis relancez.")
        return 3
    if R.sauvegarde:
        print(f"\nAncien fichier conservé : {os.path.basename(R.sauvegarde)} ({len(R.perdus)} diagnostic(s) de séjours "
              "qui ne sont plus dans les exports).")
    print(f"\nFichier écrit : {R.chemin}  ({time.time() - t0:.0f} s)")
    print("À faire : remplir la colonne Diag (fond jaune) puis enregistrer. Relancer ne fait pas perdre la saisie.")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
