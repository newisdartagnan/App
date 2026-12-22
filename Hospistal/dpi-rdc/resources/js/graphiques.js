/*
 * La bulle des graphiques.
 *
 * Le serveur dessine tout ; ce fichier n'ajoute que le détail au survol. Sans
 * lui, les graphiques s'affichent et « Voir les chiffres » donne chaque valeur.
 *
 * Souris : la bulle suit la marque, un clic ouvre les dossiers.
 * Doigt : un premier appui montre la bulle, qui porte elle-même le lien.
 * Clavier : une tabulation par graphique, puis les flèches.
 */

const bulle = document.createElement('div');
bulle.className = 'g-bulle dpi-sans-impression';
bulle.hidden = true;
let active = null;

/** Les noms viennent de la base : ils s'écrivent en texte, jamais en HTML. */
function noeud(balise, classe, texte) {
    const e = document.createElement(balise);
    if (classe) {
        e.className = classe;
    }
    if (texte !== undefined) {
        e.textContent = texte;
    }

    return e;
}

function remplir(marque, auDoigt) {
    const d = JSON.parse(marque.dataset.bulle);
    const adresse = marque.dataset.lien || d.u;
    bulle.replaceChildren(noeud('div', 'titre', d.t));

    d.l.forEach(([couleur, valeur, nom]) => {
        const ligne = noeud('div');
        if (couleur) {
            const cle = noeud('i');
            cle.style.background = couleur;
            ligne.append(cle);
        }
        ligne.append(noeud('strong', '', valeur), ` ${nom}`);
        bulle.append(ligne);
    });

    if (adresse && d.a) {
        if (auDoigt) {
            const lien = noeud('a', '', `${d.a} →`);
            lien.href = adresse;
            bulle.append(lien);
        } else {
            bulle.append(noeud('div', 'suite', `${d.a} : cliquez`));
        }
    }
}

/** Au-dessus de la marque, sans jamais sortir de l'écran. */
function placer(marque) {
    const m = marque.getBoundingClientRect();
    const b = bulle.getBoundingClientRect();
    const large = document.documentElement.clientWidth;
    const gauche = Math.min(Math.max(8, m.left + m.width / 2 - b.width / 2), large - b.width - 8);
    // Une zone de courbe fait toute la hauteur : la bulle se met alors à côté.
    const haute = m.height > 120;
    const cote = m.left + m.width / 2 + 14 + b.width < large - 8 ? m.left + m.width / 2 + 14 : m.left + m.width / 2 - b.width - 14;
    const haut = haute ? m.top + 8 : (m.top - b.height - 8 > 0 ? m.top - b.height - 8 : m.bottom + 8);

    bulle.style.left = `${(haute ? Math.max(8, cote) : gauche) + window.scrollX}px`;
    bulle.style.top = `${haut + window.scrollY}px`;
}

function montrer(marque, auDoigt = false) {
    if (active !== marque) {
        active?.classList.remove('actif');
        active = marque;
    }
    marque.classList.add('actif');
    remplir(marque, auDoigt);
    bulle.classList.toggle('touchee', auDoigt);
    if (!bulle.isConnected) {
        document.body.append(bulle);
    }
    bulle.hidden = false;
    placer(marque);
}

function cacher() {
    active?.classList.remove('actif');
    active = null;
    bulle.hidden = true;
}

if (document.querySelector('[data-bulle]')) {
    document.addEventListener('pointerover', (e) => {
        if (e.pointerType === 'touch') {
            return;
        }
        const marque = e.target.closest('[data-bulle]');
        marque ? montrer(marque) : cacher();
    });

    document.addEventListener('click', (e) => {
        if (bulle.contains(e.target)) {
            return;
        }
        const marque = e.target.closest('[data-bulle]');
        if (!marque) {
            cacher();
        } else if (e.pointerType === 'touch') {
            // Le nom d'une barre est un vrai lien : au doigt il s'ouvre aussitôt.
            if (!e.target.closest('a')) {
                montrer(marque, true);
            }
        } else if (marque.dataset.lien) {
            window.location.assign(marque.dataset.lien);
        }
    });

    document.addEventListener('focusin', (e) => {
        const marque = e.target.closest('[data-bulle]');
        if (marque && e.target.matches(':focus-visible')) {
            montrer(marque);
        }
    });
    document.addEventListener('focusout', (e) => {
        // Toucher le lien de la bulle déplace le curseur : elle doit rester là.
        if (!bulle.contains(e.relatedTarget) && !bulle.classList.contains('touchee')) {
            cacher();
        }
    });
    window.addEventListener('scroll', () => active && placer(active), { passive: true });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            cacher();

            return;
        }
        const marque = e.target.closest('[data-bulle]');
        const groupe = marque?.closest('[data-marques]');
        if (!groupe || !marque.hasAttribute('tabindex')) {
            return;
        }
        if (e.key === 'Enter' && marque.dataset.lien) {
            window.location.assign(marque.dataset.lien);

            return;
        }

        const toutes = [...groupe.querySelectorAll('[data-bulle]')];
        // Dans une grille, haut et bas changent de ligne.
        const rang = Number(groupe.dataset.marques) || 1;
        const saut = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: rang, ArrowUp: -rang, Home: -toutes.length, End: toutes.length }[e.key];
        if (!saut) {
            return;
        }
        e.preventDefault();
        const i = toutes.indexOf(marque) + saut;
        const suivante = toutes[Math.abs(saut) === toutes.length ? Math.min(Math.max(i, 0), toutes.length - 1) : i];
        if (suivante) {
            marque.tabIndex = -1;
            suivante.tabIndex = 0;
            suivante.focus();
        }
    });
}
