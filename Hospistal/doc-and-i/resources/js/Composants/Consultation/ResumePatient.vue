<script setup>
// Résumé de fin de consultation pour le patient : en mots simples, ce qu'il
// doit retenir. Signé à l'envoi, non modifiable ; une correction est un
// nouveau résumé. Le patient le lit sur la page de son rendez-vous.
import { onMounted, reactive, ref } from 'vue';
import { messageErreur, nouvelleCle, requete } from './requete';

const props = defineProps({
    rendezVousId: { type: String, required: true },
    prefixe: { type: String, default: '/personnel/medecin/consultation' },
});

const base = `${props.prefixe}/${props.rendezVousId}/resumes`;
const resumes = ref([]);
const redigeable = ref(false);
const charge = ref(false);
const erreur = ref(null);
const succes = ref(null);
const envoi = ref(false);
const ouvert = ref(false);

const vide = () => ({ cle: nouvelleCle(), synthese: '', conseils: '', signes_alerte: '', controle: '' });
const formulaire = reactive(vide());

function appliquer(donnees) {
    resumes.value = donnees.resumes;
    redigeable.value = donnees.redigeable;
}

async function charger() {
    const { ok, donnees } = await requete(base);
    charge.value = true;
    if (ok) appliquer(donnees);
    else erreur.value = messageErreur(donnees);
}

async function envoyer() {
    if (!window.confirm('Envoyer ce résumé au patient ? Il ne pourra plus être modifié.')) {
        return;
    }
    envoi.value = true;
    erreur.value = null;
    succes.value = null;
    const { ok, donnees } = await requete(base, { methode: 'POST', corps: formulaire });
    envoi.value = false;
    if (ok) {
        appliquer(donnees);
        succes.value = donnees.message;
        Object.assign(formulaire, vide());
        ouvert.value = false;
    } else {
        erreur.value = messageErreur(donnees);
    }
}

onMounted(charger);
</script>

<template>
    <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-3 text-sm" aria-label="Résumé pour le patient">
        <h3 class="text-base font-semibold">Résumé pour le patient</h3>
        <p v-if="!charge" class="text-slate-500">Chargement…</p>
        <p v-if="succes" class="rounded-lg border border-vert-200 bg-vert-50 px-3 py-2 text-vert-900" role="status">{{ succes }}</p>

        <article v-for="r in resumes" :key="r.id" class="space-y-1 rounded border border-slate-200 p-2">
            <p class="text-xs text-slate-600 first-letter:uppercase">Envoyé {{ r.signeLe }}</p>
            <p class="whitespace-pre-wrap">{{ r.synthese }}</p>
            <p v-if="r.conseils" class="whitespace-pre-wrap"><strong>À faire :</strong> {{ r.conseils }}</p>
            <p v-if="r.signesAlerte" class="whitespace-pre-wrap text-red-800"><strong>Reconsulter si :</strong> {{ r.signesAlerte }}</p>
            <p v-if="r.controle"><strong>Contrôle :</strong> {{ r.controle }}</p>
        </article>
        <p v-if="charge && !resumes.length && !erreur" class="text-slate-500">Aucun résumé envoyé.</p>

        <button v-if="redigeable && !ouvert" type="button" class="bouton-secondaire w-auto" @click="ouvert = true">
            {{ resumes.length ? 'Envoyer un résumé corrigé' : 'Rédiger le résumé' }}
        </button>

        <form v-if="redigeable && ouvert" class="space-y-3" @submit.prevent="envoyer">
            <p class="text-xs text-slate-600">Phrases courtes, sans jargon : le patient lit ce texte seul, sur son téléphone.</p>
            <div>
                <label for="rs-synthese" class="etiquette">Ce que nous avons vu ensemble</label>
                <textarea id="rs-synthese" v-model="formulaire.synthese" class="champ" rows="3" maxlength="3000" required />
            </div>
            <div>
                <label for="rs-conseils" class="etiquette">Ce que vous devez faire (facultatif)</label>
                <textarea id="rs-conseils" v-model="formulaire.conseils" class="champ" rows="3" maxlength="3000" />
            </div>
            <div>
                <label for="rs-alerte" class="etiquette">Reconsultez ou allez aux urgences si… (facultatif)</label>
                <textarea id="rs-alerte" v-model="formulaire.signes_alerte" class="champ" rows="2" maxlength="1000" />
            </div>
            <div>
                <label for="rs-controle" class="etiquette">Prochain contrôle (facultatif)</label>
                <input id="rs-controle" v-model="formulaire.controle" class="champ" maxlength="200" placeholder="ex. dans 7 jours si la fièvre continue">
            </div>
            <p v-if="erreur" class="erreur" role="alert">{{ erreur }}</p>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="bouton w-auto" :disabled="envoi">Envoyer au patient</button>
                <button type="button" class="bouton-secondaire w-auto" :disabled="envoi" @click="ouvert = false">Fermer</button>
            </div>
        </form>
        <p v-else-if="erreur" class="erreur" role="alert">{{ erreur }}</p>
    </section>
</template>
