<script setup>
// Consultation du jour, non programmée : le patient doit être reçu
// aujourd'hui (certificat pour un voyage, un visa…). Il choisit la vidéo ou
// le téléphone et l'heure limite ; les médecins de garde sont prévenus, le
// premier qui accepte fixe l'heure, puis le patient paie.
import { Head, Link, useForm } from '@inertiajs/vue3';
import Gabarit from '../../Composants/Gabarit.vue';
import Alerte from '../../Composants/Ui/Alerte.vue';
import EnTeteDePage from '../../Composants/Ui/EnTeteDePage.vue';

const props = defineProps({
    demande: Object,
    type: Object,
    delais: Array,
    medecinsDeGarde: Number,
    delaiPaiementMinutes: Number,
    telephone: { type: String, default: null },
});

const form = useForm({
    type_consultation_id: props.type.id,
    mode: 'video',
    delai_minutes: props.delais[1]?.minutes ?? props.delais[0]?.minutes ?? null,
});

const envoyer = () => form.post(`/consultation/demandes/${props.demande.id}/du-jour`, { preserveScroll: true });
</script>

<template>
    <Head title="Consultation aujourd'hui" />
    <Gabarit>
        <EnTeteDePage titre="Être reçu aujourd'hui" pictogramme="horloge" />

        <p class="text-slate-700">{{ type.nom }} ({{ type.duree_minutes }} min) · <strong>{{ type.prix }}</strong></p>
        <p class="mt-1 text-sm text-slate-600">Pour un besoin d'aujourd'hui : certificat pour un voyage, un visa…</p>

        <Alerte v-if="medecinsDeGarde === 0" ton="attention" class="mt-4">
            Aucun médecin n'est de garde en ce moment pour cette consultation. Choisissez plutôt un créneau.
        </Alerte>
        <Alerte v-if="form.errors.du_jour" ton="erreur" class="mt-4">{{ form.errors.du_jour }}</Alerte>

        <form class="mt-4 space-y-4" @submit.prevent="envoyer">
            <fieldset class="carte p-4">
                <legend class="sr-only">Mode de consultation</legend>
                <p class="font-semibold text-slate-800">Comment voulez-vous être consulté ?</p>
                <label class="mt-2 flex min-h-11 items-start gap-2">
                    <input v-model="form.mode" type="radio" value="video" class="mt-1">
                    <span>En vidéo, dans l'application</span>
                </label>
                <label class="mt-1 flex min-h-11 items-start gap-2">
                    <input v-model="form.mode" type="radio" value="telephone" class="mt-1">
                    <span>
                        Par téléphone : le médecin vous appelle
                        <template v-if="telephone"> au <strong class="whitespace-nowrap">{{ telephone }}</strong></template>
                    </span>
                </label>
                <p v-if="form.errors.mode" class="erreur">{{ form.errors.mode }}</p>
            </fieldset>

            <fieldset class="carte p-4">
                <legend class="sr-only">Heure limite</legend>
                <p class="font-semibold text-slate-800">Avant quelle heure devez-vous être reçu ?</p>
                <label v-for="d in delais" :key="d.minutes" class="mt-2 flex min-h-11 items-start gap-2">
                    <input v-model="form.delai_minutes" type="radio" :value="d.minutes" class="mt-1">
                    <span>{{ d.libelle }} <span class="text-slate-600">— au plus tard à {{ d.heure }}</span></span>
                </label>
                <p v-if="form.errors.delai_minutes" class="erreur">{{ form.errors.delai_minutes }}</p>
                <p class="mt-2 text-sm text-slate-500">Heures de Kinshasa.</p>
            </fieldset>

            <Alerte ton="info" titre="Comment ça se passe">
                <ol class="mt-1 list-decimal space-y-1 pl-5">
                    <li>Les médecins de garde reçoivent votre demande (sans votre nom ni votre motif).</li>
                    <li>Le premier qui accepte fixe l'heure. Vous êtes prévenu par SMS.</li>
                    <li>Vous avez {{ delaiPaiementMinutes }} minutes pour payer : la consultation est alors confirmée.</li>
                    <li>Si aucun médecin n'accepte à temps, vous ne payez rien.</li>
                </ol>
            </Alerte>

            <button type="submit" class="bouton w-full" :disabled="form.processing || medecinsDeGarde === 0">
                {{ form.processing ? 'Envoi…' : 'Envoyer ma demande' }}
            </button>
        </form>

        <Link :href="`/consultation/demandes/${demande.id}/choix`" class="bouton-secondaire mt-4">Choisir plutôt un créneau</Link>
    </Gabarit>
</template>
