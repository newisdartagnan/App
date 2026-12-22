<script setup>
// Consultations par téléphone ou à domicile que le patient conteste : l'appel,
// la venue du médecin, ou l'absence que le médecin a notée.
// Les honoraires du médecin sont bloqués jusqu'à la décision : maintenir
// (vérification faite auprès du médecin) ou demander le remboursement du
// patient (validé ensuite par un second agent). Motif obligatoire.
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import GabaritPersonnel from '../../../Composants/GabaritPersonnel.vue';
import EnTeteDePage from '../../../Composants/Ui/EnTeteDePage.vue';

defineProps({ contestations: Array });

const ouvert = ref(null);
const form = useForm({ decision: '', motif: '' });

function ouvrir(id) {
    ouvert.value = id;
    form.reset();
    form.clearErrors();
}

function trancher(id) {
    const texte = form.decision === 'rembourser'
        ? 'Demander le remboursement intégral du patient ? Un second agent devra le valider.'
        : 'Maintenir les honoraires du médecin ?';
    if (!window.confirm(texte)) return;
    form.post(`/personnel/caisse/appels-contestes/${id}`, { preserveScroll: true, onSuccess: () => { ouvert.value = null; } });
}
</script>

<template>
    <Head title="Appels contestés" />
    <GabaritPersonnel navigation>
        <EnTeteDePage titre="Appels contestés" sous-titre="Appel, venue du médecin ou absence contestés par le patient : les honoraires attendent votre décision." pictogramme="telephone" />

        <p v-if="contestations.length === 0" class="mt-4 text-slate-600">Aucune contestation à traiter.</p>

        <article v-for="c in contestations" :key="c.rendezVous" class="mt-3 carte p-4 text-sm">
            <p class="font-semibold">{{ c.patient }} · {{ c.medecin }}</p>
            <p class="text-slate-700">{{ c.mode }} · rendez-vous du {{ c.rendezVousLe }}.</p>
            <p class="text-slate-700">Contesté par le patient : <strong>{{ c.conteste }}</strong>.</p>
            <p v-if="c.termineeLe" class="text-slate-700">Début noté par le médecin à {{ c.declareLe }}, fin à {{ c.termineeLe }}.</p>
            <p v-else class="text-slate-700">Absence du patient notée par le médecin à {{ c.declareLe }}.</p>
            <p class="text-slate-600">Contesté le {{ c.contesteeLe }}.</p>

            <button v-if="ouvert !== c.rendezVous" type="button" class="bouton-secondaire mt-3 w-auto" @click="ouvrir(c.rendezVous)">Traiter</button>
            <form v-else class="mt-3 space-y-2" @submit.prevent="trancher(c.rendezVous)">
                <fieldset>
                    <legend class="etiquette">Décision</legend>
                    <label class="mr-4"><input v-model="form.decision" type="radio" value="maintenir" required> Maintenir les honoraires</label>
                    <label><input v-model="form.decision" type="radio" value="rembourser"> Rembourser le patient</label>
                    <p v-if="form.errors.decision" class="erreur">{{ form.errors.decision }}</p>
                </fieldset>
                <div>
                    <label :for="`motif-${c.rendezVous}`" class="etiquette">Motif (vérification faite)</label>
                    <textarea :id="`motif-${c.rendezVous}`" v-model="form.motif" class="champ" rows="2" maxlength="500" required />
                    <p v-if="form.errors.motif" class="erreur">{{ form.errors.motif }}</p>
                </div>
                <p v-if="form.errors.contestation" class="erreur" role="alert">{{ form.errors.contestation }}</p>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" class="bouton w-auto" :disabled="form.processing || !form.decision">Valider la décision</button>
                    <button type="button" class="bouton-secondaire w-auto" :disabled="form.processing" @click="ouvert = null">Annuler</button>
                </div>
            </form>
        </article>
    </GabaritPersonnel>
</template>
