<script setup>
// Vérification publique d'un certificat médical (QR code). Le patient
// n'apparaît que par ses initiales ; un code inconnu reçoit une réponse neutre.
import { Head } from '@inertiajs/vue3';
import Gabarit from '../../Composants/Gabarit.vue';
import EnTeteDePage from '../../Composants/Ui/EnTeteDePage.vue';

defineProps({ verification: Object });
</script>

<template>
    <Head title="Vérification de certificat" />
    <Gabarit>
        <EnTeteDePage titre="Vérification de certificat" pictogramme="bouclier" />

        <div v-if="!verification" class="mt-6 carte p-4">
            <p class="font-semibold">Aucun certificat ne correspond à ce code.</p>
            <p class="mt-1 text-sm text-slate-600">Vérifiez que le QR code a été scanné en entier, ou demandez le PDF du certificat.</p>
        </div>

        <template v-else>
            <p v-if="verification.statut === 'authentique'" class="mt-6 rounded-xl border border-vert-200 bg-vert-50 p-4 font-semibold text-vert-900" role="status">
                Certificat authentique : son contenu est celui signé par le médecin.
            </p>
            <p v-else class="mt-6 rounded-xl border border-red-300 bg-red-50 p-4 font-semibold text-red-800" role="alert">
                Certificat altéré : son contenu ne correspond plus à la signature du médecin. Ne l'acceptez pas.
            </p>

            <dl class="mt-4 space-y-1 carte p-4 text-sm">
                <div class="flex justify-between gap-2"><dt class="text-slate-600">Document</dt><dd class="font-semibold">{{ verification.type }}</dd></div>
                <div class="flex justify-between gap-2"><dt class="text-slate-600">Numéro</dt><dd>{{ verification.numero }}</dd></div>
                <div class="flex justify-between gap-2"><dt class="text-slate-600">Établi le</dt><dd>{{ verification.date }}</dd></div>
                <div class="flex justify-between gap-2"><dt class="text-slate-600">Consultation</dt><dd>{{ verification.consultation }}</dd></div>
                <div v-if="verification.periode" class="flex justify-between gap-2"><dt class="text-slate-600">Repos</dt><dd>{{ verification.periode }}</dd></div>
                <div v-if="verification.objet" class="flex justify-between gap-2"><dt class="text-slate-600">Objet</dt><dd>{{ verification.objet }}</dd></div>
                <div v-if="verification.conclusion" class="flex justify-between gap-2"><dt class="text-slate-600">Conclusion</dt><dd>{{ verification.conclusion }}</dd></div>
                <div class="flex justify-between gap-2"><dt class="text-slate-600">Médecin</dt><dd>{{ verification.medecin }}</dd></div>
                <div class="flex justify-between gap-2"><dt class="text-slate-600">N° d'Ordre</dt><dd>{{ verification.numeroOrdre }}</dd></div>
                <div class="flex justify-between gap-2"><dt class="text-slate-600">Patient</dt><dd>{{ verification.patient }}</dd></div>
            </dl>
        </template>
    </Gabarit>
</template>
