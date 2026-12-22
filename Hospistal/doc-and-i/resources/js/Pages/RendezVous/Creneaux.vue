<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import Gabarit from '../../Composants/Gabarit.vue';
import ListeCreneaux from '../../Composants/ListeCreneaux.vue';
import EnTeteDePage from '../../Composants/Ui/EnTeteDePage.vue';

const props = defineProps({
    demande: Object,
    type: Object,
    medecin: Object,
    jours: Array,
    delaiPaiementMinutes: Number,
    attenteEnCours: String,
    // Visite à domicile : communes ouvertes (frais, prix total) et temps de trajet ; null sans offre.
    domicile: { type: Object, default: null },
    // À domicile, moins d'heures : le médecin garde le temps du trajet entre deux rendez-vous.
    joursDomicile: { type: Array, default: () => [] },
});

const choisi = ref(null);
const form = useForm({
    medecin_id: null, type_consultation_id: props.type.id, debut: null, mode: 'video',
    commune: '', adresse: '', repere: '',
});
const premierDisponible = computed(() => props.medecin === null);
const aDomicile = computed(() => form.mode === 'domicile');
const joursAffiches = computed(() => (aDomicile.value ? props.joursDomicile : props.jours));
const zone = computed(() => props.domicile?.zones.find((z) => z.commune === form.commune) ?? null);

const choisir = (creneau) => {
    choisi.value = creneau;
    form.medecin_id = creneau.medecin_id;
    form.debut = creneau.debut;
};
// Les heures proposées changent avec le mode : une heure qui n'est plus dans la liste est oubliée.
watch(() => form.mode, () => {
    const encoreLa = choisi.value && joursAffiches.value.some((j) => j.creneaux.some(
        (c) => c.debut === choisi.value.debut && c.medecin_id === choisi.value.medecin_id,
    ));
    if (!encoreLa) {
        choisi.value = null;
        form.medecin_id = null;
        form.debut = null;
    }
});
// L'adresse ne part au serveur que pour une visite à domicile.
const reserver = () => form
    .transform((d) => (d.mode === 'domicile' ? d : { ...d, commune: undefined, adresse: undefined, repere: undefined }))
    .post(`/consultation/demandes/${props.demande.id}/reservation`, { preserveScroll: true });
</script>

<template>
    <Head title="Choisir un créneau" />
    <Gabarit>
        <EnTeteDePage titre="Choisissez l'heure" pictogramme="horloge" />
        <p class="mt-2 text-slate-700">
            {{ type.nom }} ({{ type.duree_minutes }} min) · {{ type.prix }}<br>
            {{ medecin ? medecin.nom : 'Premier médecin disponible' }}
        </p>
        <p class="mt-1 text-sm text-slate-500">Heures de Kinshasa.</p>

        <p v-if="attenteEnCours" class="mt-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
            Vous avez déjà un créneau en attente de paiement.
            <Link :href="`/mes-rendez-vous/${attenteEnCours}`" class="underline">Le voir</Link>
        </p>
        <p v-if="form.errors.creneau" class="erreur mt-4 rounded-xl border border-red-200 bg-red-50 p-3" role="alert">{{ form.errors.creneau }}</p>

        <fieldset class="mt-4 carte p-4">
            <legend class="sr-only">Mode de consultation</legend>
            <p class="font-semibold text-slate-800">Comment voulez-vous être consulté ?</p>
            <label class="mt-2 flex items-start gap-2">
                <input v-model="form.mode" type="radio" value="video" class="mt-1">
                <span>En vidéo, dans l'application</span>
            </label>
            <label class="mt-1 flex items-start gap-2">
                <input v-model="form.mode" type="radio" value="telephone" class="mt-1">
                <span>Par téléphone : le médecin vous appelle sur votre numéro (utile si internet est faible)</span>
            </label>
            <label v-if="domicile" class="mt-1 flex items-start gap-2">
                <input v-model="form.mode" type="radio" value="domicile" class="mt-1">
                <span>À domicile : le médecin vient chez vous (frais de déplacement selon la commune)</span>
            </label>
            <p v-if="form.errors.mode" class="erreur">{{ form.errors.mode }}</p>

            <div v-if="aDomicile" class="mt-4 space-y-3 border-t border-slate-200 pt-4">
                <div>
                    <label for="commune" class="etiquette">Votre commune</label>
                    <select id="commune" v-model="form.commune" class="champ">
                        <option value="" disabled>Choisissez</option>
                        <option v-for="z in domicile.zones" :key="z.commune" :value="z.commune">{{ z.commune }} · déplacement {{ z.frais }}</option>
                    </select>
                    <p v-if="form.errors.commune" class="erreur">{{ form.errors.commune }}</p>
                    <p class="mt-1 text-sm text-slate-600">Votre commune n'est pas dans la liste ? Le médecin ne s'y rend pas encore : choisissez la vidéo ou le téléphone.</p>
                </div>
                <div>
                    <label for="adresse" class="etiquette">Adresse (avenue, numéro, quartier)</label>
                    <textarea id="adresse" v-model="form.adresse" rows="2" maxlength="500" class="champ" autocomplete="street-address"></textarea>
                    <p v-if="form.errors.adresse" class="erreur">{{ form.errors.adresse }}</p>
                </div>
                <div>
                    <label for="repere" class="etiquette">Un repère pour trouver la maison (facultatif)</label>
                    <input id="repere" v-model="form.repere" maxlength="255" class="champ" placeholder="Portail bleu, près de l'église…">
                    <p v-if="form.errors.repere" class="erreur">{{ form.errors.repere }}</p>
                </div>
                <p class="text-sm text-slate-600">
                    Seul le médecin de ce rendez-vous verra votre adresse. Il peut vous appeler s'il ne trouve pas la maison.
                    Il lui faut {{ domicile.trajetMinutes }} minutes de route entre deux rendez-vous : moins d'heures sont proposées.
                </p>
            </div>
        </fieldset>

        <ListeCreneaux :jours="joursAffiches" :choisi="choisi" :afficher-medecin="premierDisponible" @choisir="choisir" />

        <div v-if="choisi" class="sticky bottom-0 mt-6 border-t border-slate-200 bg-slate-50 py-3">
            <p class="text-sm text-slate-700">
                {{ choisi.heure }}<template v-if="choisi.medecin"> avec {{ choisi.medecin }}</template>.
                Le créneau vous est gardé {{ delaiPaiementMinutes }} minutes, le temps de payer.
            </p>
            <p v-if="aDomicile && zone" class="mt-1 text-sm font-medium text-slate-800">
                À payer : {{ zone.total }} (dont déplacement {{ zone.frais }}).
            </p>
            <p v-else-if="aDomicile" class="mt-1 text-sm text-slate-700">Indiquez votre commune et votre adresse, plus haut.</p>
            <button type="button" class="bouton mt-2" :disabled="form.processing" @click="reserver">Réserver ce créneau</button>
        </div>

        <Link :href="`/consultation/demandes/${demande.id}/choix`" class="bouton-secondaire mt-6">Changer de médecin</Link>
    </Gabarit>
</template>
