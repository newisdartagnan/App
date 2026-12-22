<script setup>
// Visites à domicile : chaque commune de Kinshasa, ses frais de déplacement
// et son ouverture. Une commune ne s'ouvre qu'avec des frais (zéro : offert).
// Le serveur revalide tout et note chaque changement au journal.
import { Head, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import GabaritPersonnel from '../../../Composants/GabaritPersonnel.vue';
import EnTeteDePage from '../../../Composants/Ui/EnTeteDePage.vue';

const props = defineProps({ zones: Array, trajetMinutes: Number, retardMinutes: Number });

const ouvertes = computed(() => props.zones.filter((z) => z.active).length);

// Un seul formulaire ouvert à la fois ; bouton désactivé pendant l'envoi.
const edition = ref(null);
const form = useForm({ frais: '', devise: 'USD', active: false });
const ouvrir = (zone) => {
    form.defaults({ frais: zone.frais ?? '', devise: zone.devise, active: zone.active });
    form.reset();
    form.clearErrors();
    edition.value = zone.id;
};
const enregistrer = (zone) => form.put(`/personnel/admin/zones-domicile/${zone.id}`, {
    preserveScroll: true,
    onSuccess: () => { edition.value = null; },
});
</script>

<template>
    <Head title="Visites à domicile" />
    <GabaritPersonnel navigation espace="admin">
        <EnTeteDePage titre="Visites à domicile" sous-titre="Communes desservies et frais de déplacement" pictogramme="maison" />
        <p class="mt-2 text-sm text-slate-700">
            Le patient ne peut demander une visite que dans une commune ouverte, chez un médecin qui se déplace
            (case à cocher sur la fiche du médecin). Les frais s'ajoutent au prix de la consultation, dans la même devise.
            Un changement vaut pour les prochaines réservations : les visites déjà réservées gardent leurs frais.
        </p>
        <p class="mt-2 text-sm text-slate-600">
            Réglages du serveur, à confirmer avec le client : {{ trajetMinutes }} minutes de trajet gardées libres
            autour de chaque visite ; absence constatée {{ retardMinutes }} minutes après l'heure.
        </p>
        <p class="mt-2 text-sm font-medium">{{ ouvertes }} commune(s) ouverte(s) sur {{ zones.length }}.</p>

        <ul class="mt-4 carte divide-y divide-slate-200">
            <li v-for="z in zones" :key="z.id" class="px-4 py-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span>
                        <span class="font-semibold">{{ z.commune }}</span>
                        <span v-if="z.active" class="ml-2 rounded bg-vert-50 px-2 py-0.5 text-xs font-medium text-vert-900">Ouverte</span>
                        <span v-else class="ml-2 rounded bg-slate-200 px-2 py-0.5 text-xs font-medium text-slate-700">Fermée</span>
                        <span class="block text-sm text-slate-600">
                            {{ z.frais_affiche === null ? 'Frais non fixés' : (z.frais === '0.00' ? 'Déplacement offert' : `Frais : ${z.frais_affiche}`) }}
                        </span>
                    </span>
                    <button v-if="edition !== z.id" type="button" class="bouton-secondaire w-auto" @click="ouvrir(z)">Modifier</button>
                </div>

                <form v-if="edition === z.id" class="mt-3 grid gap-3 sm:grid-cols-3" @submit.prevent="enregistrer(z)">
                    <div>
                        <label :for="`frais-${z.id}`" class="etiquette">Frais de déplacement</label>
                        <input :id="`frais-${z.id}`" v-model="form.frais" class="champ" inputmode="decimal" maxlength="20" placeholder="5 ou 5.50">
                        <p v-if="form.errors.frais" class="erreur">{{ form.errors.frais }}</p>
                    </div>
                    <div>
                        <label :for="`devise-${z.id}`" class="etiquette">Devise</label>
                        <select :id="`devise-${z.id}`" v-model="form.devise" class="champ">
                            <option value="USD">USD</option>
                            <option value="CDF">CDF</option>
                        </select>
                        <p v-if="form.errors.devise" class="erreur">{{ form.errors.devise }}</p>
                    </div>
                    <label class="flex items-center gap-2 self-end pb-2">
                        <input v-model="form.active" type="checkbox"> Commune ouverte aux visites
                    </label>
                    <p v-if="form.errors.active" class="erreur sm:col-span-3">{{ form.errors.active }}</p>
                    <div class="flex flex-wrap gap-2 sm:col-span-3">
                        <button type="submit" class="bouton w-auto" :disabled="form.processing">Enregistrer</button>
                        <button type="button" class="bouton-secondaire w-auto" :disabled="form.processing" @click="edition = null">Annuler</button>
                    </div>
                </form>
            </li>
        </ul>
    </GabaritPersonnel>
</template>
