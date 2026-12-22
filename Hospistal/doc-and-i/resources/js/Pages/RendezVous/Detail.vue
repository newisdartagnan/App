<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import Gabarit from '../../Composants/Gabarit.vue';
import FinConsultation from '../../Composants/Consultation/FinConsultation.vue';

const props = defineProps({
    rendezVous: Object, demande: Object, actions: Object, paiements: Array, apres: Object,
    telephone: { type: String, default: null },
    // Visite à domicile : l'adresse donnée par le patient et la part du déplacement dans le prix.
    domicile: { type: Object, default: null },
    // Au téléphone ou à domicile : la question posée au patient (appel, venue ou absence), textes du serveur.
    confirmationAppel: { type: Object, default: null },
});
const reponseAppel = useForm({ reponse: '' });
const repondreAppel = (reponse) => {
    if (reponse === 'conteste' && !window.confirm(props.confirmationAppel.avertissement)) return;
    reponseAppel.reponse = reponse;
    reponseAppel.post(`/mes-rendez-vous/${props.rendezVous.id}/appel`, { preserveScroll: true });
};
const documents = computed(() => props.apres.ordonnances.length + props.apres.certificats.length);
const paiementEnCours = computed(() => props.paiements.find((p) => p.en_cours) ?? null);

// Compte à rebours depuis la durée donnée par le serveur : l'horloge du téléphone peut être fausse.
const restantes = ref(props.rendezVous.secondes_restantes);
let minuterie = null;
onMounted(() => {
    if (restantes.value === null) return;
    minuterie = setInterval(() => {
        restantes.value = Math.max(0, restantes.value - 1);
        if (restantes.value === 0) {
            clearInterval(minuterie);
            router.reload();
        }
    }, 1000);
});
onBeforeUnmount(() => clearInterval(minuterie));
const minutesSecondes = computed(() => {
    const s = restantes.value ?? 0;
    return `${Math.floor(s / 60)} min ${String(s % 60).padStart(2, '0')} s`;
});

const confirmation = ref(false);
const form = useForm({ motif: '' });
const annuler = () => form.post(`/mes-rendez-vous/${props.rendezVous.id}/annulation`, {
    preserveScroll: true,
    onSuccess: () => { confirmation.value = false; },
});
const texteRemboursement = computed(() => {
    const taux = props.actions.taux_si_annulation;
    if (taux === null || taux === undefined) return 'Rien n\'a encore été payé.';
    if (taux === 100) return 'Si vous annulez maintenant, vous serez remboursé en entier.';
    if (taux === 0) return 'Si vous annulez maintenant (moins de 2 heures avant), vous ne serez pas remboursé.';
    return `Si vous annulez maintenant, ${taux} % du prix vous sera remboursé.`;
});
</script>

<template>
    <Head title="Mon rendez-vous" />
    <Gabarit>
        <h1 class="text-2xl font-bold first-letter:uppercase">{{ rendezVous.quand }}</h1>
        <p class="mt-1 text-slate-700">{{ rendezVous.medecin }} · {{ rendezVous.type }} ({{ rendezVous.duree_minutes }} min) · {{ rendezVous.mode_libelle }}</p>
        <p class="mt-1 text-slate-700">Prix : {{ rendezVous.prix }}<template v-if="domicile"> (dont déplacement {{ domicile.frais }})</template></p>
        <p class="mt-1 text-sm text-slate-500">Heure de Kinshasa.</p>
        <section v-if="domicile" class="mt-3 carte p-4" aria-label="Adresse de la visite">
            <h2 class="font-semibold">Le médecin vient à cette adresse</h2>
            <p class="mt-1 whitespace-pre-line">{{ domicile.adresse }}</p>
            <p class="text-slate-700">{{ domicile.commune }}, Kinshasa</p>
            <p v-if="domicile.repere" class="mt-1 text-sm text-slate-600">Repère : {{ domicile.repere }}</p>
        </section>

        <div v-if="rendezVous.en_attente" class="mt-4 rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-900" role="status">
            <p class="font-semibold">En attente de paiement</p>
            <p v-if="restantes > 0" class="mt-1">Créneau gardé encore {{ minutesSecondes }}. Payez pour confirmer le rendez-vous.</p>
            <p v-else class="mt-1">Le délai est dépassé : le créneau va être libéré.</p>
            <Link v-if="paiementEnCours" :href="`/paiements/${paiementEnCours.id}`" class="bouton mt-3">Suivre mon paiement</Link>
            <Link v-else-if="actions.payer && restantes > 0" :href="`/mes-rendez-vous/${rendezVous.id}/paiement`" class="bouton mt-3">
                Payer {{ rendezVous.prix }}
            </Link>
        </div>
        <p v-else class="mt-4 rounded-lg bg-white p-3 font-medium shadow-sm">{{ rendezVous.statut_libelle }}</p>
        <p v-if="$page.props.errors.paiement" class="erreur mt-4 rounded-xl border border-red-200 bg-red-50 p-3" role="alert">{{ $page.props.errors.paiement }}</p>

        <div v-if="actions.rejoindre" class="mt-4 rounded-xl border border-vert-200 bg-vert-50 p-4">
            <p class="font-semibold text-vert-900">La salle de consultation est ouverte.</p>
            <Link :href="`/consultation/${rendezVous.id}`" class="bouton mt-3">Rejoindre la consultation</Link>
        </div>
        <!-- Au téléphone : le patient n'ouvre rien, le médecin l'appelle sur son numéro vérifié. -->
        <div v-if="actions.suivre_appel" class="mt-4 rounded-xl border border-vert-200 bg-vert-50 p-4">
            <p class="font-semibold text-vert-900">Le médecin va vous appeler au {{ telephone }}.</p>
            <p class="mt-1 text-sm text-slate-700">Gardez votre téléphone près de vous et répondez, même à un numéro inconnu.</p>
            <FinConsultation class="mt-3" :rendez-vous-id="rendezVous.id" prefixe="/consultation" mode="telephone" />
        </div>
        <p v-else-if="rendezVous.mode === 'telephone' && rendezVous.a_venir && !rendezVous.en_attente" class="mt-4 rounded-lg bg-white p-3 text-sm shadow-sm">
            À l'heure du rendez-vous, le médecin vous appellera au {{ telephone }}.
        </p>
        <!-- À domicile : le patient n'ouvre rien non plus, il attend le médecin à l'adresse donnée. -->
        <div v-if="actions.suivre_visite" class="mt-4 rounded-xl border border-vert-200 bg-vert-50 p-4">
            <p class="font-semibold text-vert-900">Le médecin vient chez vous.</p>
            <p class="mt-1 text-sm text-slate-700">Gardez votre téléphone allumé : il peut vous appeler s'il ne trouve pas la maison.</p>
            <FinConsultation class="mt-3" :rendez-vous-id="rendezVous.id" prefixe="/consultation" mode="domicile" />
        </div>
        <p v-else-if="rendezVous.mode === 'domicile' && rendezVous.a_venir && !rendezVous.en_attente" class="mt-4 rounded-lg bg-white p-3 text-sm shadow-sm">
            À l'heure du rendez-vous, le médecin viendra à l'adresse indiquée. Gardez votre téléphone allumé.
        </p>
        <p v-if="$page.props.errors.consultation" class="erreur mt-4 rounded-xl border border-red-200 bg-red-50 p-3" role="alert">{{ $page.props.errors.consultation }}</p>

        <!-- Au téléphone ou à domicile, consultation finie : le patient confirme ou conteste l'appel, la venue
             du médecin ou l'absence notée par le médecin (une fois, 72 h). -->
        <section v-if="confirmationAppel && (confirmationAppel.question || confirmationAppel.reponse)" class="mt-4 carte p-4">
            <template v-if="confirmationAppel.question">
                <h2 class="font-semibold">{{ confirmationAppel.titre }}</h2>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button type="button" class="bouton w-auto" :disabled="reponseAppel.processing" @click="repondreAppel('confirme')">{{ confirmationAppel.oui }}</button>
                    <button type="button" class="bouton-secondaire w-auto" :disabled="reponseAppel.processing" @click="repondreAppel('conteste')">{{ confirmationAppel.non }}</button>
                </div>
            </template>
            <p v-else class="text-slate-700">{{ confirmationAppel.reponse }}</p>
            <p v-if="$page.props.errors.appel" class="erreur mt-2" role="alert">{{ $page.props.errors.appel }}</p>
        </section>

        <!-- Après la consultation : le résumé du médecin et les documents émis. -->
        <section v-if="apres.resumes.length || documents" class="mt-4 carte p-4">
            <h2 class="font-semibold">Après la consultation</h2>
            <article v-for="r in apres.resumes" :key="r.id" class="mt-3 space-y-2 border-t border-slate-200 pt-3 first:border-0 first:pt-0">
                <p class="text-sm text-slate-600"><span class="first-letter:uppercase">{{ r.signeLe }}</span> · {{ r.medecin }}</p>
                <p class="whitespace-pre-wrap">{{ r.synthese }}</p>
                <div v-if="r.conseils">
                    <p class="font-semibold">Ce que vous devez faire</p>
                    <p class="whitespace-pre-wrap">{{ r.conseils }}</p>
                </div>
                <div v-if="r.signesAlerte" class="rounded-lg border border-red-200 bg-red-50 p-3 text-red-900">
                    <p class="font-semibold">Reconsultez ou allez aux urgences si :</p>
                    <p class="whitespace-pre-wrap">{{ r.signesAlerte }}</p>
                </div>
                <p v-if="r.controle"><span class="font-semibold">Prochain contrôle :</span> {{ r.controle }}</p>
            </article>
            <p v-if="apres.resumes.length > 1" class="mt-2 text-xs text-slate-600">Le dernier résumé remplace les précédents.</p>
            <ul v-if="documents" class="mt-3 space-y-1">
                <li v-for="o in apres.ordonnances" :key="o.id">
                    <a :href="`/mes-ordonnances/${o.id}/pdf`" class="text-marque-800 underline">Ordonnance {{ o.numero }}</a>
                </li>
                <li v-for="c in apres.certificats" :key="c.id">
                    <a :href="`/mes-certificats/${c.id}/pdf`" class="text-marque-800 underline">{{ c.type }} {{ c.numero }}</a>
                    <span v-if="c.periode" class="text-sm text-slate-600"> · repos {{ c.periode }}</span>
                </li>
            </ul>
        </section>

        <section v-if="paiements.some((p) => p.statut === 'reussi')" class="mt-4 carte p-4">
            <h2 class="font-semibold">Paiement</h2>
            <template v-for="p in paiements" :key="p.id">
                <div v-if="p.statut === 'reussi'" class="mt-2">
                    <p class="text-vert-700">{{ p.montant }} — {{ p.statut_libelle }}</p>
                    <a v-if="p.facture" :href="`/factures/${p.facture.id}`" class="text-sm text-marque-800 underline">Reçu {{ p.facture.numero }}</a>
                    <p v-for="(r, i) in p.remboursements" :key="i" class="mt-1 text-sm text-slate-700">
                        Remboursement de {{ r.montant }} ({{ r.motif }}) : {{ r.statut }}
                    </p>
                </div>
            </template>
        </section>

        <p v-if="rendezVous.taux_remboursement !== null" class="mt-3 text-slate-700">
            Remboursement prévu : {{ rendezVous.taux_remboursement }} % du prix.
        </p>
        <p v-if="rendezVous.motif_annulation" class="mt-1 text-slate-700">Motif : {{ rendezVous.motif_annulation }}</p>

        <p v-if="form.errors.annulation" class="erreur mt-4 rounded-xl border border-red-200 bg-red-50 p-3" role="alert">{{ form.errors.annulation }}</p>
        <p v-if="$page.props.errors.creneau" class="erreur mt-4 rounded-xl border border-red-200 bg-red-50 p-3" role="alert">{{ $page.props.errors.creneau }}</p>

        <div class="mt-6 space-y-3">
            <Link v-if="actions.reporter" :href="`/mes-rendez-vous/${rendezVous.id}/report`" class="bouton-secondaire">
                Changer l'heure
            </Link>
            <p v-else-if="actions.reports_epuises" class="text-sm text-slate-600">
                Ce rendez-vous a déjà été déplacé plusieurs fois : il ne peut plus l'être.
            </p>
            <p v-else-if="actions.report_tardif" class="text-sm text-slate-600">
                À moins de 2 heures du rendez-vous, vous l'avez déjà déplacé une fois : ce n'est plus possible.
            </p>

            <template v-if="actions.annuler">
                <button v-if="!confirmation" type="button" class="bouton-secondaire" @click="confirmation = true">
                    Annuler ce rendez-vous
                </button>
                <form v-else class="carte p-4" @submit.prevent="annuler">
                    <p class="font-medium">{{ texteRemboursement }}</p>
                    <label for="motif" class="etiquette mt-3">Pourquoi annulez-vous ? (facultatif)</label>
                    <input id="motif" v-model="form.motif" class="champ" maxlength="255">
                    <p v-if="form.errors.motif" class="erreur">{{ form.errors.motif }}</p>
                    <button type="submit" class="bouton mt-3 bg-red-700 hover:bg-red-800" :disabled="form.processing">
                        Oui, annuler
                    </button>
                    <button type="button" class="bouton-secondaire mt-2" :disabled="form.processing" @click="confirmation = false">
                        Non, garder
                    </button>
                </form>
            </template>

            <Link v-if="demande.peut_reserver" :href="`/consultation/demandes/${demande.id}/choix`" class="bouton">
                Choisir un autre créneau
            </Link>
        </div>

        <section class="mt-8 carte p-4">
            <h2 class="font-semibold">Votre demande</h2>
            <p class="mt-2">{{ demande.motif }}</p>
            <p v-if="demande.depuis" class="mt-1 text-sm text-slate-600">{{ demande.depuis }}</p>
            <p v-if="demande.symptomes" class="mt-2 whitespace-pre-line text-slate-700">{{ demande.symptomes }}</p>
            <ul v-if="demande.pieces.length" class="mt-3 space-y-1">
                <li v-for="p in demande.pieces" :key="p.id">
                    <a :href="`/consultation/pieces-jointes/${p.id}`" class="text-marque-700 underline">{{ p.nom }}</a>
                </li>
            </ul>
        </section>

        <Link href="/mes-rendez-vous" class="bouton-secondaire mt-6">Mes rendez-vous</Link>
    </Gabarit>
</template>
