<script setup>
// Certificats médicaux du patient, en PDF (les siens seulement).
import { Head, Link } from '@inertiajs/vue3';
import Gabarit from '../../Composants/Gabarit.vue';
import EnTeteDePage from '../../Composants/Ui/EnTeteDePage.vue';

defineProps({ certificats: Array });
</script>

<template>
    <Head title="Mes certificats" />
    <Gabarit>
        <EnTeteDePage titre="Mes certificats" sous-titre="Remettez le PDF à votre employeur ou à l'école : ils peuvent le vérifier avec son QR code." pictogramme="ordonnance" />

        <p v-if="certificats.length === 0" class="mt-4 text-slate-600">Aucun certificat pour l'instant.</p>
        <a v-for="c in certificats" :key="c.id" :href="`/mes-certificats/${c.id}/pdf`" class="mt-3 block carte p-4">
            <span class="block font-semibold text-marque-800 underline">{{ c.type }}</span>
            <span class="block text-sm text-slate-600">n° {{ c.numero }} · <span class="first-letter:uppercase">{{ c.emis }}</span> · {{ c.medecin }}</span>
            <span v-if="c.periode" class="block text-sm text-slate-700">Repos {{ c.periode }}</span>
        </a>

        <Link href="/espace" class="bouton-secondaire mt-8">Retour à mon espace</Link>
    </Gabarit>
</template>
