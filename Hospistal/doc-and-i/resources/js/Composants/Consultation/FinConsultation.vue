<script setup>
// RG-06, RG-07 : fin de consultation et absences. Les boutons proposés
// viennent du serveur (rôle et état de la salle, délai de 10 minutes).
// prefixe : « /consultation » (patient) ou « /personnel/medecin/consultation » (médecin).
// mode : « video », « telephone » ou « domicile », pour des boutons qui parlent de la bonne chose.
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { messageErreur, requete } from './requete';

const props = defineProps({
    rendezVousId: { type: String, required: true },
    prefixe: { type: String, required: true },
    intervalleMs: { type: Number, default: 15000 },
    mode: { type: String, default: 'video' },
});
const emit = defineEmits(['close']);

const base = `${props.prefixe}/${props.rendezVousId}`;
const etat = ref(null);
const erreur = ref(null);
const succes = ref(null);
const envoi = ref(false);
let minuterie = null;

const BASE = {
    appel_repondu: { libelle: 'Le patient a répondu', chemin: 'appel-repondu', confirmation: 'Le patient a décroché : noter le début de la consultation ?', classe: 'bouton' },
    arrivee: { libelle: 'Je suis chez le patient', chemin: 'arrivee', confirmation: 'Vous êtes chez le patient : noter le début de la consultation ?', classe: 'bouton' },
    terminer: { libelle: 'Terminer la consultation', chemin: 'terminer', confirmation: 'Terminer la consultation ? Elle ne pourra plus reprendre.', classe: 'bouton' },
    interrompre: { libelle: 'Consultation interrompue', chemin: 'interruption', confirmation: 'L\'appel est coupé pour de bon ou l\'échange n\'a pas pu avoir lieu ? Le patient sera remboursé intégralement et pourra reprendre un créneau.', classe: 'bouton-secondaire' },
    patient_absent: { libelle: 'Constater l\'absence du patient (injoignable)', chemin: 'patient-absent', confirmation: 'Le patient n\'est pas venu : constater son absence ? Il ne sera pas remboursé.', classe: 'bouton-secondaire' },
    medecin_absent: { libelle: 'Le médecin n\'est pas venu ou ne m\'a pas appelé', chemin: 'medecin-absent', confirmation: 'Signaler que le médecin n\'est pas venu ou ne vous a pas appelé ? Vous serez remboursé intégralement.', classe: 'bouton-secondaire' },
};
// Textes propres au mode ; le serveur décide seul des actions permises.
const PAR_MODE = {
    telephone: {
        patient_absent: { libelle: 'Le patient ne répond pas', confirmation: 'Le patient n\'a pas répondu à vos appels : constater son absence ? Il sera prévenu par SMS et ne sera pas remboursé.' },
        medecin_absent: { libelle: 'Le médecin ne m\'a pas appelé', confirmation: 'Signaler que le médecin ne vous a pas appelé ? Vous serez remboursé intégralement.' },
    },
    domicile: {
        interrompre: { libelle: 'Visite interrompue', confirmation: 'La visite n\'a pas pu avoir lieu jusqu\'au bout ? Le patient sera remboursé intégralement, déplacement compris, et pourra reprendre un créneau.' },
        patient_absent: { libelle: 'Le patient n\'est pas là', confirmation: 'Personne à l\'adresse indiquée : constater l\'absence du patient ? Il sera prévenu par SMS et ne sera pas remboursé.' },
        medecin_absent: { libelle: 'Le médecin n\'est pas venu', confirmation: 'Signaler que le médecin n\'est pas venu chez vous ? Vous serez remboursé intégralement, déplacement compris.' },
    },
};
const ACTIONS = computed(() => Object.fromEntries(Object.entries(BASE).map(
    ([cle, action]) => [cle, { ...action, ...(PAR_MODE[props.mode]?.[cle] ?? {}) }],
)));

const FINAUX = ['terminee', 'interrompue', 'patient_absent', 'medecin_absent'];

function mettreAJour(nouvel) {
    etat.value = nouvel;
    if (FINAUX.includes(nouvel.statut)) {
        window.clearInterval(minuterie);
        emit('close', nouvel);
    }
}

async function charger() {
    const { ok, donnees } = await requete(`${base}/fin`);
    if (ok) {
        mettreAJour(donnees);
    } else {
        erreur.value = messageErreur(donnees);
    }
}

async function agir(cle) {
    const action = ACTIONS.value[cle];
    if (!window.confirm(action.confirmation)) {
        return;
    }
    envoi.value = true;
    erreur.value = null;
    const { ok, donnees } = await requete(`${base}/${action.chemin}`, { methode: 'POST' });
    envoi.value = false;
    if (ok) {
        succes.value = donnees.message;
        mettreAJour(donnees);
    } else {
        erreur.value = messageErreur(donnees);
        await charger();
    }
}

onMounted(() => {
    charger();
    minuterie = window.setInterval(charger, props.intervalleMs);
});
onBeforeUnmount(() => window.clearInterval(minuterie));
</script>

<template>
    <section v-if="etat" class="space-y-2" aria-label="Fin de la consultation">
        <p class="text-sm text-slate-700">Consultation : <strong>{{ etat.libelle }}</strong></p>
        <p v-if="succes" class="rounded-lg border border-vert-200 bg-vert-50 px-3 py-2 text-sm text-vert-900" role="status">{{ succes }}</p>
        <div v-if="etat.actions.length" class="flex flex-wrap gap-2">
            <button v-for="cle in etat.actions" :key="cle" type="button" :class="[ACTIONS[cle].classe, 'w-auto']" :disabled="envoi" @click="agir(cle)">
                {{ ACTIONS[cle].libelle }}
            </button>
        </div>
        <p v-if="etat.terminerDansSecondes" class="text-sm text-slate-600">
            La consultation pourra être terminée après encore {{ Math.ceil(etat.terminerDansSecondes / 60) }} minute(s) d'échange.
        </p>
        <!-- Au téléphone, le serveur donne une aide qui parle d'appel ; en vidéo, l'aide générale. -->
        <p v-else-if="etat.absenceAide" class="text-sm text-slate-600">{{ etat.absenceAide }}</p>
        <p v-else-if="!etat.actions.length && etat.absenceDisponibleA" class="text-sm text-slate-600">
            Si l'autre participant n'arrive pas, son absence pourra être constatée à partir de {{ etat.absenceDisponibleA }}.
        </p>
        <p v-if="erreur" class="erreur" role="alert">{{ erreur }}</p>
    </section>
</template>
