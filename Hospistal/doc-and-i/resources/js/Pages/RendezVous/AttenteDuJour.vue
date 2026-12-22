<script setup>
// Consultation du jour : le patient attend qu'un médecin de garde accepte.
// La page se met à jour seule ; dès qu'un médecin accepte, le serveur mène
// au rendez-vous (paiement). Annulation possible tant que personne n'a accepté.
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted } from 'vue';
import Gabarit from '../../Composants/Gabarit.vue';
import Alerte from '../../Composants/Ui/Alerte.vue';
import EnTeteDePage from '../../Composants/Ui/EnTeteDePage.vue';

const props = defineProps({ demandeDuJour: Object, delaiPaiementMinutes: Number });

const annulation = useForm({});
const enAttente = computed(() => props.demandeDuJour.statut === 'en_attente');
const medecins = computed(() => {
    const n = props.demandeDuJour.medecins_alertes;
    return n === 1 ? '1 médecin de garde' : `${n} médecins de garde`;
});

let minuterie = null;
const actualiser = () => {
    if (!enAttente.value || document.hidden) return;
    router.reload({ only: ['demandeDuJour'] });
};
onMounted(() => { minuterie = window.setInterval(actualiser, 15000); });
onBeforeUnmount(() => window.clearInterval(minuterie));

const annuler = () => annulation.post(`/consultation/du-jour/${props.demandeDuJour.id}/annulation`, { preserveScroll: true });
</script>

<template>
    <Head title="Consultation aujourd'hui" />
    <Gabarit>
        <EnTeteDePage titre="Consultation aujourd'hui" pictogramme="horloge" />
        <p class="text-slate-700">{{ demandeDuJour.type }} · {{ demandeDuJour.mode_libelle }} · <strong>{{ demandeDuJour.prix }}</strong></p>

        <Alerte v-if="annulation.errors.du_jour" ton="erreur" class="mt-4">{{ annulation.errors.du_jour }}</Alerte>

        <template v-if="enAttente">
            <section class="mt-4 carte p-5 text-center" aria-live="polite">
                <span class="mx-auto block h-10 w-10 animate-spin rounded-full border-4 border-marque-100 border-t-marque-600 motion-reduce:animate-none" aria-hidden="true" />
                <p class="mt-3 text-lg font-semibold text-slate-900">Nous cherchons un médecin…</p>
                <p class="mt-1 text-slate-700">
                    Demande envoyée <template v-if="demandeDuJour.medecins_alertes > 0">à {{ medecins }}</template>.
                    Consultation au plus tard à <strong>{{ demandeDuJour.au_plus_tard }}</strong>.
                </p>
                <p class="mt-3 text-sm text-slate-600">
                    Dès qu'un médecin accepte, vous recevez un SMS et cette page vous mène au paiement
                    ({{ delaiPaiementMinutes }} minutes pour payer). Vous pouvez fermer l'application en attendant.
                </p>
            </section>

            <button type="button" class="bouton-secondaire mt-4 w-full" :disabled="annulation.processing" @click="annuler">
                {{ annulation.processing ? 'Annulation…' : 'Annuler ma demande' }}
            </button>
        </template>

        <template v-else>
            <Alerte v-if="demandeDuJour.statut === 'expiree'" ton="attention" titre="Aucun médecin n'a pu accepter à temps" class="mt-4">
                Vous n'avez rien payé. Vous pouvez choisir un créneau avec un médecin.
            </Alerte>
            <Alerte v-else ton="info" class="mt-4">Cette demande est annulée. Vous n'avez rien payé.</Alerte>

            <Link v-if="demandeDuJour.peut_choisir" :href="`/consultation/demandes/${demandeDuJour.demande_id}/choix`" class="bouton mt-4">
                Choisir un créneau
            </Link>
        </template>

        <Link href="/mes-rendez-vous" class="bouton-secondaire mt-4">Mes rendez-vous</Link>
    </Gabarit>
</template>
