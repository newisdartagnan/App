<script setup>
// Certificats médicaux du rendez-vous, côté médecin : attestation de
// consultation, repos, aptitude. « Signer et émettre » numérote et fige le
// certificat ; une erreur se corrige par un nouveau. Les règles (pas
// d'antidate, durée maximale du repos) sont vérifiées par le serveur.
import { computed, onMounted, reactive, ref } from 'vue';
import { messageErreur, nouvelleCle, requete } from './requete';

const props = defineProps({
    rendezVousId: { type: String, required: true },
    prefixe: { type: String, default: '/personnel/medecin/consultation' },
});

const base = `${props.prefixe}/${props.rendezVousId}/certificats`;
const certificats = ref([]);
const redigeable = ref(false);
const reposJoursMax = ref(15);
const charge = ref(false);
const erreur = ref(null);
const erreurs = ref({});
const succes = ref(null);
const envoi = ref(false);
const ouvert = ref(false);

// Aucune valeur par défaut médicale : type et conclusion sont à choisir.
const vide = () => ({ cle: nouvelleCle(), type: '', date_debut: '', date_fin: '', objet: '', conclusion: '', observations: '' });
const formulaire = reactive(vide());
const estRepos = computed(() => formulaire.type === 'repos');
const estAptitude = computed(() => formulaire.type === 'aptitude');

function appliquer(donnees) {
    certificats.value = donnees.certificats;
    redigeable.value = donnees.redigeable;
    reposJoursMax.value = donnees.reposJoursMax;
}

async function charger() {
    const { ok, donnees } = await requete(base);
    charge.value = true;
    if (ok) appliquer(donnees);
    else erreur.value = messageErreur(donnees);
}

async function emettre() {
    if (!window.confirm('Signer et émettre ce certificat ? Il ne pourra plus être modifié ; une erreur se corrigera par un nouveau certificat.')) {
        return;
    }
    envoi.value = true;
    erreur.value = null;
    erreurs.value = {};
    succes.value = null;
    const { ok, donnees } = await requete(base, { methode: 'POST', corps: formulaire });
    envoi.value = false;
    if (ok) {
        appliquer(donnees);
        succes.value = donnees.message;
        Object.assign(formulaire, vide());
        ouvert.value = false;
    } else {
        erreurs.value = donnees.errors ?? {};
        erreur.value = messageErreur(donnees);
    }
}

onMounted(charger);
</script>

<template>
    <section class="space-y-3 rounded-lg border border-slate-200 bg-white p-3 text-sm" aria-label="Certificats médicaux">
        <h3 class="text-base font-semibold">Certificats médicaux</h3>
        <p v-if="!charge" class="text-slate-500">Chargement…</p>
        <p v-if="succes" class="rounded-lg border border-vert-200 bg-vert-50 px-3 py-2 text-vert-900" role="status">{{ succes }}</p>

        <ul v-if="certificats.length" class="space-y-2">
            <li v-for="c in certificats" :key="c.id" class="rounded border border-slate-200 p-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-semibold">{{ c.libelle }} · {{ c.numero }}</span>
                    <a :href="`/personnel/medecin/certificats/${c.id}/pdf`" class="text-marque-700 underline">PDF</a>
                </div>
                <p class="text-xs text-slate-600 first-letter:uppercase">{{ c.signeLe }}</p>
                <p v-if="c.periode" class="text-slate-800">Repos {{ c.periode }}</p>
                <p v-if="c.objet" class="text-slate-800">{{ c.objet }} : {{ c.conclusion }}</p>
            </li>
        </ul>
        <p v-else-if="charge && !erreur" class="text-slate-500">Aucun certificat pour ce rendez-vous.</p>

        <button v-if="redigeable && !ouvert" type="button" class="bouton-secondaire w-auto" @click="ouvert = true">Rédiger un certificat</button>

        <form v-if="redigeable && ouvert" class="space-y-3" @submit.prevent="emettre">
            <div>
                <label for="cm-type" class="etiquette">Type de certificat</label>
                <select id="cm-type" v-model="formulaire.type" class="champ" required>
                    <option value="" disabled>Choisir…</option>
                    <option value="consultation">Attestation de consultation</option>
                    <option value="repos">Repos médical</option>
                    <option value="aptitude">Aptitude</option>
                </select>
            </div>

            <div v-if="estRepos" class="grid grid-cols-2 gap-2">
                <div>
                    <label for="cm-debut" class="etiquette">Du</label>
                    <input id="cm-debut" v-model="formulaire.date_debut" type="date" class="champ" required>
                    <p v-if="erreurs.date_debut" class="erreur">{{ erreurs.date_debut[0] }}</p>
                </div>
                <div>
                    <label for="cm-fin" class="etiquette">Au (inclus)</label>
                    <input id="cm-fin" v-model="formulaire.date_fin" type="date" class="champ" required>
                    <p v-if="erreurs.date_fin" class="erreur">{{ erreurs.date_fin[0] }}</p>
                </div>
                <p class="col-span-2 text-xs text-slate-600">Au plus tôt le jour de la consultation, {{ reposJoursMax }} jours au plus.</p>
            </div>

            <template v-if="estAptitude">
                <div>
                    <label for="cm-objet" class="etiquette">Aptitude à</label>
                    <input id="cm-objet" v-model="formulaire.objet" class="champ" maxlength="200" placeholder="ex. pratique du football en club" required>
                </div>
                <fieldset>
                    <legend class="etiquette">Conclusion</legend>
                    <label class="mr-4"><input v-model="formulaire.conclusion" type="radio" value="apte" required> Apte</label>
                    <label class="mr-4"><input v-model="formulaire.conclusion" type="radio" value="apte_avec_restrictions"> Apte avec restrictions</label>
                    <label><input v-model="formulaire.conclusion" type="radio" value="inapte"> Inapte</label>
                </fieldset>
            </template>

            <div v-if="formulaire.type">
                <label for="cm-observations" class="etiquette">Mentions (facultatif)</label>
                <textarea id="cm-observations" v-model="formulaire.observations" class="champ" rows="2" maxlength="1000" />
                <p class="text-xs text-amber-800">Ce certificat est remis à des tiers (employeur, école) : n'y écrivez aucun diagnostic.</p>
            </div>

            <p v-if="erreur" class="erreur" role="alert">{{ erreur }}</p>
            <div class="flex flex-wrap gap-2">
                <button type="submit" class="bouton w-auto" :disabled="envoi || !formulaire.type">Signer et émettre</button>
                <button type="button" class="bouton-secondaire w-auto" :disabled="envoi" @click="ouvert = false">Fermer</button>
            </div>
        </form>
        <p v-else-if="erreur" class="erreur" role="alert">{{ erreur }}</p>
    </section>
</template>
