<script setup>
/*
 * Appel vidéo de la téléconsultation (TLC-01, TLC-02, TLC-04, TLC-06), commun
 * au patient et au médecin. WebRTC natif du navigateur, sans bibliothèque :
 * le son et l'image vont d'un navigateur à l'autre, chiffrés ; le serveur ne
 * relaie que la mise en relation (signalisation par interrogation HTTP, même
 * origine : la CSP connect-src 'self' est respectée).
 *
 * Déroulé : le médecin fait l'offre ; le patient attend dans la salle
 * d'attente et répond à la dernière offre reçue. « pret » demande une offre
 * au médecin (arrivée du patient, rechargement, coupure). Aucun
 * enregistrement : aucun enregistreur de média (TLC-06).
 *
 * Chaque offre porte l'identifiant de sa négociation (« session »), renvoyé
 * dans la réponse : une réponse en retard (réseau lent) ne s'applique jamais à
 * une offre plus récente. La vidéo est toujours négociée, même sans caméra :
 * le patient envoie son image à un médecin sans caméra, et une caméra
 * retrouvée part sans renégocier. Chacun annonce à l'autre (« etat ») son
 * micro, sa caméra, et s'il reçoit son image et son son : le médecin sait que
 * le patient le voit.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    role: { type: String, required: true },
    signaux: { type: String, required: true },
    iceServers: { type: Array, default: () => [] },
    dernierSignal: { type: Number, default: 0 },
    intervalleMs: { type: Number, default: 1500 },
    seuilVideoKbps: { type: Number, default: 150 },
    correspondant: { type: String, default: '' },
    // Présence réelle (RG-06, RG-07) : battement tant que la connexion WebRTC est établie.
    presence: { type: String, default: '' },
    presenceIntervalleMs: { type: Number, default: 15000 },
    // « relay » avec un serveur TURN : l'adresse IP de l'un n'est pas donnée à l'autre.
    iceTransportPolicy: { type: String, default: 'all' },
    statut: { type: String, default: 'en_attente' },
    secondesEnsemble: { type: Number, default: 0 },
    // Une offre par émetteur toutes les quelques secondes (borne du serveur).
    intervalleOffreMs: { type: Number, default: 3500 },
    attenteOffreMs: { type: Number, default: 0 },
});

/**
 * Sans connexion établie à ce terme après l'échange offre-réponse, on renégocie. Le patient
 * attend plus longtemps que le médecin : quand les deux sont là, la nouvelle offre du médecin
 * arrive avant sa demande, et une seule négociation repart.
 */
const DELAI_CONNEXION_MS = props.role === 'medecin' ? 20000 : 30000;
/** Coupure : reprise après ce délai si elle ne s'est pas rattrapée seule (même logique). */
const DELAI_COUPURE_MS = props.role === 'medecin' ? 4000 : 8000;
const DELAI_ECHEC_MS = props.role === 'medecin' ? 0 : 4000;
/** Au plus un état envoyé toutes les deux secondes (les changements rapprochés sont regroupés). */
const ETAT_INTERVALLE_MS = 2000;
const CONTRAINTES_VIDEO = { width: { ideal: 640 }, height: { ideal: 480 }, frameRate: { ideal: 15, max: 24 } };

const estMedecin = props.role === 'medecin';
const autre = computed(() => props.correspondant || (estMedecin ? 'le patient' : 'le médecin'));
const Autre = computed(() => `${autre.value.charAt(0).toUpperCase()}${autre.value.slice(1)}`);

const videoLocale = ref(null);
const videoDistante = ref(null);
const etat = ref('preparation'); // preparation, attente, connexion, connecte, reconnexion, quitte, close, erreur
const etatIce = ref('nouveau');
const message = ref('');
const micro = ref(true);
const camera = ref(true);
const cameraDisponible = ref(true);
const audioSeul = ref(false);
const raisonAudioSeul = ref('');
const envoiEnCours = ref(false);
const statutSalle = ref(props.statut);
const secondesEnsemble = ref(props.secondesEnsemble);
// Ce que l'autre annonce : son micro, sa caméra, et s'il reçoit notre image et notre son (null : pas encore dit).
const distant = ref({ micro: null, camera: null, video_recue: null, audio_recu: null });
// L'image de l'autre arrive-t-elle ici ? (images décodées)
const videoRecue = ref(false);
// Niveau du micro (0 à 1) : chacun voit que son micro capte le son.
const niveauMicro = ref(0);
// Le navigateur refuse de lancer le son et l'image sans un geste : un bouton le demande.
const lectureBloquee = ref(false);

let pc = null;
let fluxLocal = null;
let fluxDistant = null;
let expediteurVideo = null;
let sessionCourante = null;
let dernier = props.dernierSignal;
let actif = true;
let minuteurInterrogation = null;
let minuteurMesure = null;
let minuteurReconnexion = null;
let minuteurConnexion = null;
let minuteurPresence = null;
let minuteurEtat = null;
let offrePrevue = null;
let enPause = false;
let candidatsEnAttente = [];
// Offre envoyée juste avant un rechargement : le délai restant vient du serveur.
let derniereOffre = props.attenteOffreMs > 0 ? Date.now() - props.intervalleOffreMs + props.attenteOffreMs : 0;
let mesurePrecedente = null;
let echantillonsFaibles = 0;
// Réception mesurée ici, annoncée à l'autre : null tant que rien n'est mesuré, une perte
// retenue seulement à la deuxième mesure.
const reception = { video: null, audio: null };
let pertesVideo = 0;
let pertesAudio = 0;
let etatEnvoye = null;
let dernierEnvoiEtat = 0;
let contexteAudio = null;
let minuteurNiveau = null;

const envoieVideo = computed(() => cameraDisponible.value && camera.value && !audioSeul.value);

// --- Outils ---------------------------------------------------------------

const attendre = (ms) => new Promise((resoudre) => { setTimeout(resoudre, ms); });
const estConnecte = (connexion) => !!connexion && ['connected', 'completed'].includes(connexion.iceConnectionState);

/** UUID v4 ; crypto.randomUUID n'existe qu'en contexte sécurisé. */
const nouvelleCle = () => {
    const o = crypto.getRandomValues(new Uint8Array(16));
    o[6] = (o[6] & 0x0f) | 0x40;
    o[8] = (o[8] & 0x3f) | 0x80;
    const h = [...o].map((b) => b.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
};

const jetonXsrf = () => {
    const morceau = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
    return morceau ? decodeURIComponent(morceau.split('=')[1]) : '';
};

const entetes = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

const terminer = (nouvelEtat, texte) => {
    actif = false;
    clearTimeout(minuteurInterrogation);
    clearInterval(minuteurPresence);
    clearTimeout(minuteurConnexion);
    clearTimeout(minuteurReconnexion);
    clearTimeout(minuteurEtat);
    clearTimeout(offrePrevue);
    etat.value = nouvelEtat;
    message.value = texte;
    fermerConnexion();
    // Salle close : caméra et micro coupés tout de suite.
    fluxLocal?.getTracks().forEach((p) => p.stop());
    arreterEcoute();
};

// Fin de consultation (RG-06, RG-07) annoncée par la page : l'appel se ferme sans
// attendre que le serveur refuse le prochain signal.
defineExpose({ fermer: (texte) => terminer('close', texte ?? 'La consultation est close.') });

/** Envoie un signal ; la même clé est renvoyée en cas de nouvel essai (pas de doublon côté serveur). */
const envoyer = async (type, charge, essais = 4) => {
    const corps = JSON.stringify({ type, charge, cle: nouvelleCle() });
    for (let essai = 0; essai < essais && actif; essai += 1) {
        try {
            const reponse = await fetch(props.signaux, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { ...entetes, 'Content-Type': 'application/json', 'X-XSRF-TOKEN': jetonXsrf() },
                body: corps,
            });
            if (reponse.ok) return true;
            if (reponse.status === 403) {
                const donnees = await reponse.json().catch(() => ({}));
                terminer('close', donnees.message ?? 'La salle de consultation est fermée.');
                return false;
            }
            if (reponse.status === 422) return false;
        } catch {
            // Réseau coupé : nouvel essai, même clé.
        }
        if (essai + 1 < essais) await attendre(800 * (essai + 1));
    }
    return false;
};

// --- Connexion WebRTC -----------------------------------------------------

const fermerConnexion = () => {
    clearTimeout(minuteurConnexion);
    if (!pc) return;
    pc.onicecandidate = null;
    pc.ontrack = null;
    pc.oniceconnectionstatechange = null;
    pc.close();
    pc = null;
    expediteurVideo = null;
    fluxDistant = null;
    etatIce.value = 'ferme';
    if (videoDistante.value) videoDistante.value.srcObject = null;
};

/** Lance l'image et le son de l'autre ; sans geste de l'utilisateur, le navigateur peut refuser. */
const lireDistante = () => {
    const video = videoDistante.value;
    if (!video?.srcObject) return;
    video.play()?.then(() => { lectureBloquee.value = false; }).catch((erreur) => {
        if (erreur?.name === 'NotAllowedError') lectureBloquee.value = true;
    });
};

/** Nouvelle réception : rien n'est encore mesuré, et l'autre redira ce qu'il reçoit. */
const oublierReception = () => {
    reception.video = null;
    reception.audio = null;
    pertesVideo = 0;
    pertesAudio = 0;
    videoRecue.value = false;
    mesurePrecedente = null;
    echantillonsFaibles = 0;
    distant.value = { ...distant.value, video_recue: null, audio_recu: null };
};

const creerConnexion = () => {
    fermerConnexion();
    // Une reprise prévue pour la connexion précédente ne doit pas défaire la nouvelle.
    clearTimeout(minuteurReconnexion);
    const connexion = new RTCPeerConnection({ iceServers: props.iceServers, iceTransportPolicy: props.iceTransportPolicy });
    pc = connexion;
    candidatsEnAttente = [];
    oublierReception();

    for (const piste of fluxLocal.getTracks()) {
        const expediteur = connexion.addTrack(piste, fluxLocal);
        if (piste.kind === 'video') expediteurVideo = expediteur;
    }
    // Médecin sans caméra : il négocie quand même la vidéo (sinon le patient ne peut pas lui
    // envoyer son image), et une caméra retrouvée plus tard partira sans renégocier.
    if (estMedecin && !expediteurVideo) {
        expediteurVideo = connexion.addTransceiver('video', { direction: 'sendrecv', streams: [fluxLocal] }).sender;
    }
    if (expediteurVideo && !envoieVideo.value) expediteurVideo.replaceTrack(null);

    // Image et son de l'autre rassemblés dans un seul flux, quel que soit l'ordre d'arrivée des pistes.
    fluxDistant = new MediaStream();
    if (videoDistante.value) videoDistante.value.srcObject = fluxDistant;

    connexion.onicecandidate = (evenement) => {
        if (evenement.candidate && evenement.candidate.candidate) envoyer('candidat', evenement.candidate.toJSON());
    };
    connexion.ontrack = (evenement) => {
        if (connexion !== pc || !fluxDistant) return;
        if (!fluxDistant.getTracks().includes(evenement.track)) fluxDistant.addTrack(evenement.track);
        if (videoDistante.value && videoDistante.value.srcObject !== fluxDistant) videoDistante.value.srcObject = fluxDistant;
        lireDistante();
    };
    connexion.oniceconnectionstatechange = surEtatIce;

    return connexion;
};

/** Après l'échange offre-réponse : sans connexion établie dans le délai, on renégocie. */
const surveillerConnexion = (connexion) => {
    clearTimeout(minuteurConnexion);
    minuteurConnexion = setTimeout(() => {
        if (connexion !== pc || !actif || etat.value === 'quitte' || estConnecte(connexion)) return;
        if (etat.value !== 'reconnexion') etat.value = estMedecin ? 'connexion' : 'attente';
        relancer();
    }, DELAI_CONNEXION_MS);
};

const surEtatIce = () => {
    if (!pc) return;
    etatIce.value = pc.iceConnectionState;
    if (estConnecte(pc)) {
        clearTimeout(minuteurReconnexion);
        clearTimeout(minuteurConnexion);
        if (etat.value !== 'connecte') {
            etat.value = 'connecte';
            message.value = '';
            // Connexion (re)faite : chacun redit son état à l'autre, et la mesure repart.
            etatEnvoye = null;
            planifierEtat();
            mesurer();
        }
        battre(); // Présence signalée dès la connexion établie.
    } else if (['disconnected', 'failed'].includes(pc.iceConnectionState)) {
        // TLC-04 : une coupure brève se rattrape souvent seule ; sinon on relance. Une nouvelle
        // offre reçue entre-temps (connexion neuve) annule la reprise prévue.
        etat.value = 'reconnexion';
        clearTimeout(minuteurReconnexion);
        const connexion = pc;
        const delai = pc.iceConnectionState === 'failed' ? DELAI_ECHEC_MS : DELAI_COUPURE_MS;
        minuteurReconnexion = setTimeout(() => { if (connexion === pc) relancer(); }, delai);
    }
};

/** TLC-04 : nouvelle offre (médecin) ou demande d'offre (patient), sans quitter la consultation. */
const relancer = () => {
    if (!actif || etat.value === 'quitte') return;
    if (estConnecte(pc)) return;
    if (estMedecin) offreDes('relance');
    else envoyer('pret', {});
};

/**
 * Le serveur n'accepte qu'une offre toutes les quelques secondes par émetteur.
 * Relance : une offre toute récente fait déjà la reprise. Demande du patient
 * (« pret ») : l'offre part dès que possible, il en attend une.
 */
const offreDes = (raison) => {
    const attente = derniereOffre + props.intervalleOffreMs - Date.now();
    if (attente <= 0) {
        nouvelleOffre();
        return;
    }
    if (raison === 'relance') return;
    clearTimeout(offrePrevue);
    const demandeeA = Date.now();
    offrePrevue = setTimeout(() => {
        if (actif && etat.value !== 'quitte' && derniereOffre < demandeeA) nouvelleOffre();
    }, attente);
};

const nouvelleOffre = async () => {
    derniereOffre = Date.now();
    const connexion = creerConnexion();
    const session = nouvelleCle();
    sessionCourante = session;
    if (etat.value !== 'reconnexion') etat.value = 'attente';
    const offre = await connexion.createOffer();
    if (connexion !== pc) return;
    await connexion.setLocalDescription(offre);
    if (connexion !== pc) return;
    await envoyer('offre', { type: 'offer', sdp: connexion.localDescription.sdp, session });
};

const ajouterCandidat = async (charge) => {
    try {
        await pc.addIceCandidate(charge);
    } catch {
        // Candidat d'une connexion précédente : sans objet.
    }
};

const viderCandidats = async () => {
    const enAttente = candidatsEnAttente;
    candidatsEnAttente = [];
    for (const charge of enAttente) await ajouterCandidat(charge);
};

/** Patient : répond à l'offre du médecin, toujours sur une connexion neuve (il a pu recharger sa page). */
const repondre = async (charge) => {
    const connexion = creerConnexion();
    sessionCourante = charge.session ?? null;
    if (etat.value !== 'reconnexion') etat.value = 'connexion';
    await connexion.setRemoteDescription({ type: 'offer', sdp: charge.sdp });
    if (connexion !== pc) return;
    // Patient sans caméra : la vidéo reste ouverte dans les deux sens, une caméra retrouvée partira sans renégocier.
    if (!expediteurVideo) {
        const transceiver = connexion.getTransceivers().find((t) => t.receiver.track?.kind === 'video');
        if (transceiver) {
            transceiver.direction = 'sendrecv';
            expediteurVideo = transceiver.sender;
            transceiver.sender.setStreams?.(fluxLocal);
        }
    }
    const reponse = await connexion.createAnswer();
    await connexion.setLocalDescription(reponse);
    if (connexion !== pc) return;
    await envoyer('reponse', { type: 'answer', sdp: connexion.localDescription.sdp, session: sessionCourante });
    surveillerConnexion(connexion);
    surEtatIce();
};

const traiter = async (signal) => {
    const { type, charge } = signal;
    // Après « Raccrocher », rien ne rétablit l'appel à distance : il faut cliquer « Rejoindre de nouveau ».
    if (etat.value === 'quitte' && ['offre', 'pret', 'reponse', 'candidat'].includes(type)) return;
    if (type === 'offre' && !estMedecin) {
        await repondre(charge);
    } else if (type === 'reponse' && estMedecin) {
        // Réponse à une offre déjà remplacée (réseau lent, nouvelle offre entre-temps) : écartée.
        if (!pc || pc.signalingState !== 'have-local-offer' || (charge.session ?? null) !== sessionCourante) return;
        // Le patient a répondu à l'offre en cours : une nouvelle offre prévue pour lui est inutile.
        clearTimeout(offrePrevue);
        const connexion = pc;
        if (etat.value !== 'reconnexion') etat.value = 'connexion';
        await connexion.setRemoteDescription({ type: 'answer', sdp: charge.sdp });
        if (connexion !== pc) return;
        await viderCandidats();
        surveillerConnexion(connexion);
        // La connexion a pu s'établir pendant l'attente (réseau local) : l'état suit la connexion réelle.
        surEtatIce();
    } else if (type === 'candidat') {
        if (!pc) return;
        if (!pc.remoteDescription) candidatsEnAttente.push(charge);
        else await ajouterCandidat(charge);
    } else if (type === 'pret' && estMedecin) {
        // Le patient (re)venu attend une offre neuve ; elle part dès que le serveur l'accepte.
        offreDes('pret');
    } else if (type === 'raccroche') {
        fermerConnexion();
        oublierReception();
        etat.value = 'attente';
        message.value = `${Autre.value} a quitté l'appel. Vous pouvez attendre son retour ici.`;
    } else if (type === 'audio_seul') {
        await basculerAudioSeul(charge.actif, charge.raison, false);
    } else if (type === 'etat') {
        distant.value = { micro: charge.micro, camera: charge.camera, video_recue: charge.video_recue, audio_recu: charge.audio_recu };
    }
};

/** Ne garde, d'un lot de signaux, que ce qui suit la dernière offre (côté patient). */
const utiles = (signaux) => {
    if (estMedecin) return signaux;
    let depart = 0;
    signaux.forEach((s, i) => { if (s.type === 'offre') depart = i; });
    return signaux.filter((s, i) => i >= depart || !['offre', 'candidat'].includes(s.type));
};

const interroger = async () => {
    if (!actif || enPause) return;
    try {
        const reponse = await fetch(`${props.signaux}?apres=${dernier}`, { credentials: 'same-origin', headers: entetes });
        if (reponse.status === 403) {
            const donnees = await reponse.json().catch(() => ({}));
            terminer('close', donnees.message ?? 'La salle de consultation est fermée.');
            return;
        }
        if (reponse.ok) {
            const donnees = await reponse.json();
            if (donnees.close) {
                terminer('close', donnees.close);
                return;
            }
            if (donnees.signaux.length) dernier = donnees.signaux[donnees.signaux.length - 1].id;
            for (const signal of utiles(donnees.signaux)) {
                try {
                    await traiter(signal);
                } catch {
                    // Un signal inexploitable n'arrête pas l'appel.
                }
            }
        }
    } catch {
        // Réseau coupé : on réessaie au tour suivant.
    }
    // Même quand la réponse est pleine (« encore »), pas de relecture immédiate en boucle :
    // le reste arrive au tour suivant.
    if (actif && !enPause) {
        clearTimeout(minuteurInterrogation);
        minuteurInterrogation = setTimeout(interroger, props.intervalleMs);
    }
};

/** Avant de rejoindre : passe les signaux arrivés pendant l'absence, sans les traiter. */
const rattraper = async () => {
    for (let tour = 0; tour < 20 && actif; tour += 1) {
        const reponse = await fetch(`${props.signaux}?apres=${dernier}`, { credentials: 'same-origin', headers: entetes });
        if (reponse.status === 403) {
            const donnees = await reponse.json().catch(() => ({}));
            terminer('close', donnees.message ?? 'La salle de consultation est fermée.');
            return;
        }
        if (!reponse.ok) return;
        const donnees = await reponse.json();
        if (donnees.close) {
            terminer('close', donnees.close);
            return;
        }
        if (donnees.signaux.length) dernier = donnees.signaux[donnees.signaux.length - 1].id;
        if (!donnees.encore) return;
    }
};

/** Patient qui arrive : une offre déjà là (lue au premier tour) suffit, sinon il en demande une. */
const demanderOffre = async () => {
    await interroger();
    if (actif && !enPause && !pc) await envoyer('pret', {});
};

// --- Présence réelle (RG-06, RG-07) ---------------------------------------

/** Battement de présence : seulement tant que la connexion WebRTC est établie. */
const battre = async () => {
    if (!actif || !props.presence || etat.value === 'quitte') return;
    if (!estConnecte(pc)) return;
    try {
        const reponse = await fetch(props.presence, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { ...entetes, 'Content-Type': 'application/json', 'X-XSRF-TOKEN': jetonXsrf() },
            body: '{}',
        });
        if (reponse.status === 403) {
            const donnees = await reponse.json().catch(() => ({}));
            terminer('close', donnees.message ?? 'La salle de consultation est fermée.');
            return;
        }
        if (reponse.ok) {
            const donnees = await reponse.json();
            statutSalle.value = donnees.statut;
            secondesEnsemble.value = donnees.secondes_ensemble;
        }
    } catch {
        // Réseau coupé : le prochain battement réessaiera.
    }
};

// --- État annoncé à l'autre : micro, caméra, réception --------------------

const etatLocal = () => ({ micro: micro.value, camera: envoieVideo.value, video_recue: reception.video, audio_recu: reception.audio });

const envoyerEtat = async () => {
    if (!actif || etat.value !== 'connecte') return;
    const courant = etatLocal();
    const empreinte = JSON.stringify(courant);
    if (empreinte === etatEnvoye) return;
    etatEnvoye = empreinte;
    dernierEnvoiEtat = Date.now();
    // Un seul essai : l'état suivant le remplacera de toute façon.
    if (!(await envoyer('etat', courant, 1))) etatEnvoye = null;
};

const planifierEtat = () => {
    if (!actif) return;
    clearTimeout(minuteurEtat);
    minuteurEtat = setTimeout(envoyerEtat, Math.max(0, dernierEnvoiEtat + ETAT_INTERVALLE_MS - Date.now()));
};

/** Bonne nouvelle annoncée tout de suite ; « rien reçu » seulement à la deuxième mesure de suite (pas de clignotement). */
const noterReception = (video, audio) => {
    pertesVideo = video ? 0 : pertesVideo + 1;
    pertesAudio = audio ? 0 : pertesAudio + 1;
    const nouvelleVideo = video ? true : (pertesVideo >= 2 ? false : reception.video);
    const nouvelAudio = audio ? true : (pertesAudio >= 2 ? false : reception.audio);
    if (nouvelleVideo === reception.video && nouvelAudio === reception.audio) return;
    reception.video = nouvelleVideo;
    reception.audio = nouvelAudio;
    videoRecue.value = nouvelleVideo === true;
    planifierEtat();
};

/** La première image affichée compte tout de suite, sans attendre la mesure suivante. */
const imageAffichee = () => {
    if (!(videoDistante.value?.videoWidth > 0) || reception.video === true || etat.value !== 'connecte') return;
    pertesVideo = 0;
    reception.video = true;
    videoRecue.value = true;
    planifierEtat();
};

// --- TLC-02 : audio seul ---------------------------------------------------

const basculerAudioSeul = async (activer, raison, prevenir = true) => {
    if (activer === audioSeul.value) return;
    envoiEnCours.value = true;
    audioSeul.value = activer;
    raisonAudioSeul.value = activer ? raison : '';
    const pisteVideo = fluxLocal?.getVideoTracks()[0] ?? null;
    if (expediteurVideo) await expediteurVideo.replaceTrack(envoieVideo.value ? pisteVideo : null);
    echantillonsFaibles = 0;
    mesurePrecedente = null;
    if (prevenir) await envoyer('audio_seul', { actif: activer, raison });
    planifierEtat();
    envoiEnCours.value = false;
};

/**
 * Mesure (getStats) toutes les deux secondes : images et son reçus (annoncés à
 * l'autre), et débit vidéo reçu — sous le seuil trois mesures de suite, on
 * passe en audio seul.
 */
const mesurer = async () => {
    if (!pc || etat.value !== 'connecte') return;
    const connexion = pc;
    const rapport = await connexion.getStats();
    if (connexion !== pc) return;
    let octetsVideo = null;
    let images = 0;
    let paquetsAudio = 0;
    rapport.forEach((r) => {
        if (r.type !== 'inbound-rtp') return;
        if (r.kind === 'video') {
            octetsVideo = (octetsVideo ?? 0) + (r.bytesReceived ?? 0);
            images += r.framesDecoded ?? 0;
        } else if (r.kind === 'audio') {
            paquetsAudio += r.packetsReceived ?? 0;
        }
    });
    const instant = performance.now();
    if (mesurePrecedente) {
        noterReception(images > mesurePrecedente.images, paquetsAudio > mesurePrecedente.paquetsAudio);
        if (!audioSeul.value && octetsVideo !== null) {
            const kbps = ((octetsVideo - mesurePrecedente.octetsVideo) * 8) / (instant - mesurePrecedente.instant);
            // 0 : l'autre a coupé sa caméra, ce n'est pas une connexion faible.
            echantillonsFaibles = kbps > 0 && kbps < props.seuilVideoKbps ? echantillonsFaibles + 1 : 0;
            if (echantillonsFaibles >= 3) await basculerAudioSeul(true, 'debit');
        }
    }
    mesurePrecedente = { octetsVideo: octetsVideo ?? 0, images, paquetsAudio, instant };
};

// --- Niveau du micro --------------------------------------------------------

const arreterEcoute = () => {
    clearInterval(minuteurNiveau);
    contexteAudio?.close().catch(() => {});
    contexteAudio = null;
    niveauMicro.value = 0;
};

/** Petit indicateur de niveau : le micro capte-t-il le son ? (rien n'est enregistré ni envoyé ailleurs) */
const ecouterMicro = () => {
    arreterEcoute();
    const piste = fluxLocal?.getAudioTracks()[0];
    const Contexte = window.AudioContext || window.webkitAudioContext;
    if (!piste || !Contexte) return;
    try {
        contexteAudio = new Contexte();
        const analyseur = contexteAudio.createAnalyser();
        analyseur.fftSize = 512;
        contexteAudio.createMediaStreamSource(new MediaStream([piste])).connect(analyseur);
        const echantillons = new Uint8Array(analyseur.fftSize);
        minuteurNiveau = setInterval(() => {
            if (!micro.value || !contexteAudio) {
                niveauMicro.value = 0;
                return;
            }
            analyseur.getByteTimeDomainData(echantillons);
            let somme = 0;
            for (const v of echantillons) somme += ((v - 128) / 128) ** 2;
            niveauMicro.value = Math.min(1, Math.sqrt(somme / echantillons.length) * 5);
        }, 150);
        reveillerEcoute();
    } catch {
        contexteAudio = null;
    }
};

/** Le navigateur peut suspendre l'écoute, et la lecture de l'autre, tant que la page n'a pas été touchée. */
const reveillerEcoute = () => {
    if (contexteAudio?.state === 'suspended') contexteAudio.resume().catch(() => {});
    if (lectureBloquee.value) lireDistante();
};

// --- Commandes ------------------------------------------------------------

const basculerMicro = () => {
    micro.value = !micro.value;
    fluxLocal?.getAudioTracks().forEach((p) => { p.enabled = micro.value; });
    reveillerEcoute();
    planifierEtat();
};

const basculerCamera = async () => {
    camera.value = !camera.value;
    const pisteVideo = fluxLocal?.getVideoTracks()[0] ?? null;
    if (expediteurVideo) await expediteurVideo.replaceTrack(envoieVideo.value ? pisteVideo : null);
    planifierEtat();
};

/** Caméra indisponible au départ (occupée par une autre application, refusée) : nouvel essai. */
const reessayerCamera = async () => {
    envoiEnCours.value = true;
    try {
        const flux = await navigator.mediaDevices.getUserMedia({ video: CONTRAINTES_VIDEO });
        const piste = flux.getVideoTracks()[0];
        fluxLocal.getVideoTracks().forEach((p) => { fluxLocal.removeTrack(p); p.stop(); });
        fluxLocal.addTrack(piste);
        cameraDisponible.value = true;
        camera.value = true;
        if (videoLocale.value) videoLocale.value.srcObject = fluxLocal;
        if (expediteurVideo && envoieVideo.value) await expediteurVideo.replaceTrack(piste);
        message.value = '';
        planifierEtat();
    } catch {
        message.value = 'Caméra toujours indisponible : fermez les autres applications qui l\'utilisent, ou autorisez-la pour cette page.';
    }
    envoiEnCours.value = false;
};

/** Raccrocher : caméra et micro coupés, interrogation suspendue ; rien ne reprend sans « Rejoindre de nouveau ». */
const raccrocher = async () => {
    envoiEnCours.value = true;
    etat.value = 'quitte';
    enPause = true;
    clearTimeout(minuteurInterrogation);
    clearTimeout(minuteurReconnexion);
    clearTimeout(offrePrevue);
    clearTimeout(minuteurEtat);
    // Caméra et micro coupés tout de suite, avant même de prévenir l'autre.
    fermerConnexion();
    oublierReception();
    fluxLocal?.getTracks().forEach((p) => p.stop());
    arreterEcoute();
    if (videoLocale.value) videoLocale.value.srcObject = null;
    message.value = '';
    await envoyer('raccroche', {});
    envoiEnCours.value = false;
};

const rejoindre = async () => {
    envoiEnCours.value = true;
    message.value = '';
    try {
        fluxLocal = await obtenirMedias();
    } catch {
        message.value = 'Autorisez l\'accès au micro (et à la caméra) pour cette page.';
        envoiEnCours.value = false;
        return;
    }
    fluxLocal.getAudioTracks().forEach((p) => { p.enabled = micro.value; });
    if (videoLocale.value) videoLocale.value.srcObject = fluxLocal;
    ecouterMicro();
    await rattraper();
    if (!actif) return;
    enPause = false;
    etat.value = 'attente';
    if (estMedecin) {
        interroger();
        offreDes('pret');
    } else {
        // Les offres passées ont été sautées : le patient en demande une neuve.
        interroger();
        await envoyer('pret', {});
    }
    envoiEnCours.value = false;
};

// --- Cycle de vie ---------------------------------------------------------

const obtenirMedias = async () => {
    try {
        const flux = await navigator.mediaDevices.getUserMedia({ audio: true, video: CONTRAINTES_VIDEO });
        cameraDisponible.value = true;
        return flux;
    } catch {
        cameraDisponible.value = false;
        return navigator.mediaDevices.getUserMedia({ audio: true });
    }
};

onMounted(async () => {
    if (!window.RTCPeerConnection || !navigator.mediaDevices?.getUserMedia) {
        etat.value = 'erreur';
        message.value = 'Ce navigateur ne permet pas l\'appel vidéo. Utilisez Chrome ou Firefox à jour.';
        return;
    }
    try {
        fluxLocal = await obtenirMedias();
    } catch {
        etat.value = 'erreur';
        message.value = 'Autorisez l\'accès au micro (et à la caméra) pour cette page, puis rechargez-la.';
        return;
    }
    if (videoLocale.value) videoLocale.value.srcObject = fluxLocal;
    if (!cameraDisponible.value) message.value = 'Caméra indisponible : l\'appel se fait en audio. Si elle est utilisée par une autre application, fermez-la puis touchez « Réessayer la caméra ».';
    ecouterMicro();
    document.addEventListener('pointerdown', reveillerEcoute);

    minuteurMesure = setInterval(mesurer, 2000);
    minuteurPresence = setInterval(battre, props.presenceIntervalleMs);
    window.addEventListener('online', relancer);

    etat.value = 'attente';
    if (estMedecin) {
        interroger();
        offreDes('pret');
    } else {
        await demanderOffre();
    }
});

onBeforeUnmount(() => {
    actif = false;
    clearTimeout(minuteurInterrogation);
    clearTimeout(minuteurReconnexion);
    clearTimeout(minuteurConnexion);
    clearTimeout(minuteurEtat);
    clearTimeout(offrePrevue);
    clearInterval(minuteurMesure);
    clearInterval(minuteurPresence);
    window.removeEventListener('online', relancer);
    document.removeEventListener('pointerdown', reveillerEcoute);
    fermerConnexion();
    fluxLocal?.getTracks().forEach((p) => p.stop());
    arreterEcoute();
});

const bandeau = computed(() => ({
    preparation: 'Préparation du micro et de la caméra…',
    attente: estMedecin ? `En attente de ${autre.value}…` : 'Salle d\'attente : le médecin va vous rejoindre.',
    connexion: 'Connexion en cours…',
    connecte: '',
    reconnexion: 'Connexion perdue, reconnexion…',
    quitte: 'Vous avez quitté l\'appel.',
    close: '',
    erreur: '',
}[etat.value]));

/** Texte sur l'image de l'autre : pourquoi elle manque, s'il y a lieu. */
const surImage = computed(() => {
    if (etat.value !== 'connecte') return 'En attente de l\'image';
    if (audioSeul.value) return 'Audio seul';
    if (distant.value.camera === false) return `${Autre.value} n'envoie pas d'image (caméra coupée ou indisponible).`;
    if (!videoRecue.value) return `L'image de ${autre.value} arrive…`;
    return '';
});

/** Ce que l'autre reçoit de vous, d'après ce qu'il annonce : le médecin sait que le patient le voit et l'entend. */
const chezAutre = computed(() => {
    const d = distant.value;
    const image = (() => {
        if (!cameraDisponible.value) return { ok: false, texte: `Pas de caméra : ${autre.value} ne vous voit pas.` };
        if (audioSeul.value) return { ok: null, texte: `Audio seul : ${autre.value} ne vous voit pas.` };
        if (!camera.value) return { ok: null, texte: `Caméra coupée : ${autre.value} ne vous voit pas.` };
        if (d.video_recue === true) return { ok: true, texte: `${Autre.value} reçoit votre image.` };
        if (d.video_recue === false) return { ok: false, texte: `${Autre.value} ne reçoit pas encore votre image.` };
        return { ok: null, texte: `Vérification de votre image chez ${autre.value}…` };
    })();
    const son = (() => {
        if (!micro.value) return { ok: false, texte: `Micro coupé : ${autre.value} ne vous entend pas.` };
        if (d.audio_recu === true) return { ok: true, texte: `${Autre.value} reçoit votre son.` };
        if (d.audio_recu === false) return { ok: false, texte: `${Autre.value} ne reçoit pas encore votre son.` };
        return { ok: null, texte: `Vérification de votre son chez ${autre.value}…` };
    })();
    return [image, son];
});

const tonConfirmation = (ok) => (ok === true ? 'text-vert-700' : ok === false ? 'text-amber-800' : 'text-slate-600');
</script>

<template>
    <div class="appel" :data-etat="etat" :data-etat-ice="etatIce" :data-audio-seul="audioSeul ? 'oui' : 'non'"
         :data-statut-salle="statutSalle" :data-secondes-ensemble="secondesEnsemble"
         :data-video-recue="videoRecue ? 'oui' : 'non'"
         :data-autre-recoit-video="distant.video_recue === null ? '' : (distant.video_recue ? 'oui' : 'non')"
         :data-autre-recoit-son="distant.audio_recu === null ? '' : (distant.audio_recu ? 'oui' : 'non')">
        <!-- Grand écran : l'appel à gauche (il reste visible au défilement),
             dossier, note, ordonnance et messagerie à droite. -->
        <div :class="$slots.default ? 'lg:grid lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] lg:items-start lg:gap-6' : ''">
        <div :class="$slots.default ? 'lg:sticky lg:top-4' : ''">
        <p v-if="bandeau" class="rounded-lg px-4 py-3 text-sm font-medium" role="status" aria-live="polite"
           :class="etat === 'reconnexion' ? 'bg-amber-50 text-amber-900' : 'bg-marque-50 text-marque-900'">
            {{ bandeau }}
        </p>
        <p v-if="message" class="mt-2 rounded-lg px-4 py-3 text-sm" role="alert"
           :class="['close', 'erreur'].includes(etat) ? 'bg-red-50 text-red-800' : 'bg-slate-100 text-slate-800'">
            {{ message }}
        </p>
        <p v-if="audioSeul" class="mt-2 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
            Appel en audio seul{{ raisonAudioSeul === 'debit' ? ' : la connexion est trop faible pour la vidéo' : '' }}.
        </p>

        <div class="ecran-video relative mt-3 aspect-[4/3] overflow-hidden rounded-xl shadow-sm">
            <video ref="videoDistante" class="h-full w-full object-cover" autoplay playsinline aria-label="Image de votre correspondant"
                   @loadeddata="imageAffichee" @resize="imageAffichee" />
            <p v-if="surImage && !lectureBloquee" class="absolute inset-0 flex items-center justify-center bg-[#0b1220]/70 p-4 text-center">
                {{ surImage }}
            </p>
            <button v-if="lectureBloquee" type="button" class="absolute inset-0 flex items-center justify-center bg-[#0b1220]/70 p-4 text-center font-medium underline"
                    @click="lireDistante">
                Touchez ici pour voir et entendre {{ autre }}
            </button>
            <span v-if="etat === 'connecte' && distant.micro === false"
                  class="absolute top-2 left-2 rounded-md bg-[#0b1220]/80 px-2 py-1 text-xs font-medium" role="status">
                Micro de {{ autre }} coupé
            </span>
            <!-- Votre image, telle qu'elle part (en miroir, comme dans une glace). Toujours dans la page
                 (v-show) : la vidéo garde son flux après « Raccrocher » puis « Rejoindre de nouveau ». -->
            <div v-show="!['close', 'erreur', 'quitte'].includes(etat)"
                 class="absolute right-2 bottom-2 aspect-[4/3] w-1/3 overflow-hidden rounded-lg border-2 border-[#ffffff] bg-[#1e293b] shadow">
                <video v-show="envoieVideo" ref="videoLocale" class="h-full w-full -scale-x-100 object-cover"
                       autoplay playsinline muted aria-label="Votre image" />
                <p v-if="!envoieVideo" class="absolute inset-0 flex items-center justify-center p-1 text-center text-xs">
                    {{ !cameraDisponible ? 'Pas de caméra' : (audioSeul ? 'Audio seul' : 'Caméra coupée') }}
                </p>
                <span class="absolute top-1 left-1 rounded bg-[#0b1220]/70 px-1.5 text-[11px]">Vous</span>
            </div>
        </div>

        <!-- Ce que l'autre reçoit vraiment de vous (mesuré dans son navigateur). -->
        <ul v-if="etat === 'connecte'" class="mt-2 space-y-0.5 text-sm" aria-live="polite" aria-label="Ce que reçoit votre correspondant">
            <li v-for="(ligne, i) in chezAutre" :key="i" :class="tonConfirmation(ligne.ok)">
                <span aria-hidden="true">{{ ligne.ok === true ? '✓' : (ligne.ok === false ? '!' : '…') }}</span> {{ ligne.texte }}
            </li>
        </ul>

        <!-- Colonne étroite à côté du dossier (grand écran) : deux boutons par ligne, lisibles. -->
        <div v-if="!['close', 'erreur'].includes(etat)" class="mt-3 grid grid-cols-2 gap-2"
             :class="$slots.default ? 'sm:grid-cols-4 lg:grid-cols-2 2xl:grid-cols-4' : 'sm:grid-cols-4'">
            <button type="button" class="bouton-secondaire flex-col" :aria-pressed="!micro" :disabled="etat === 'quitte'" @click="basculerMicro">
                <span>{{ micro ? 'Couper le micro' : 'Activer le micro' }}</span>
                <!-- Niveau du micro : la barre bouge quand vous parlez. -->
                <span v-if="micro && etat !== 'quitte'" class="mt-1 block h-1.5 w-full overflow-hidden rounded bg-slate-200" aria-hidden="true">
                    <span class="block h-full rounded bg-vert-600" :style="{ width: `${Math.round(niveauMicro * 100)}%` }" />
                </span>
            </button>
            <button v-if="cameraDisponible" type="button" class="bouton-secondaire" :disabled="audioSeul || etat === 'quitte'" :aria-pressed="!camera" @click="basculerCamera">
                {{ camera ? 'Couper la caméra' : 'Activer la caméra' }}
            </button>
            <button v-else type="button" class="bouton-secondaire" :disabled="envoiEnCours || etat === 'quitte'" @click="reessayerCamera">
                Réessayer la caméra
            </button>
            <button type="button" class="bouton-secondaire" :disabled="envoiEnCours || etat === 'quitte'"
                    @click="basculerAudioSeul(!audioSeul, 'manuel')">
                {{ audioSeul ? 'Rétablir la vidéo' : 'Audio seul' }}
            </button>
            <button v-if="etat !== 'quitte'" type="button" class="bouton bg-red-700 hover:bg-red-800" :disabled="envoiEnCours" @click="raccrocher">
                Raccrocher
            </button>
            <button v-else type="button" class="bouton" :disabled="envoiEnCours" @click="rejoindre">Rejoindre de nouveau</button>
        </div>

        <p v-if="statutSalle === 'en_cours' && etat === 'connecte'" class="mt-2 text-sm text-vert-700" role="status">
            Consultation en cours<template v-if="secondesEnsemble >= 60"> · {{ Math.floor(secondesEnsemble / 60) }} min ensemble</template>.
        </p>

        <p class="mt-3 text-xs text-slate-500">
            Cet appel n'est jamais enregistré, ni le son ni l'image. Il passe directement entre vous et votre correspondant, chiffré.
        </p>

        </div>
        <!-- Dossier du patient, pièces jointes, messagerie (TLC-03), note,
             ordonnance et fin de consultation, fournis par la page. -->
        <div v-if="$slots.default" class="mt-4 flex min-w-0 flex-col gap-4 lg:mt-0">
            <slot />
        </div>
        </div>
    </div>
</template>
