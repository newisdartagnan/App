<script setup>
// Consultation du jour, côté médecin : la garde (un SMS à chaque nouvelle
// demande de sa spécialité), les demandes en attente et l'acceptation à une
// heure libre de son agenda. Avant l'acceptation, ni le nom ni le motif du
// patient : ils apparaissent dans l'agenda une fois la consultation prise.
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import GabaritPersonnel from '../../../Composants/GabaritPersonnel.vue';
import Alerte from '../../../Composants/Ui/Alerte.vue';
import Badge from '../../../Composants/Ui/Badge.vue';
import Carte from '../../../Composants/Ui/Carte.vue';
import EnTeteDePage from '../../../Composants/Ui/EnTeteDePage.vue';
import EtatVide from '../../../Composants/Ui/EtatVide.vue';
import Pictogramme from '../../../Composants/Ui/Pictogramme.vue';

const props = defineProps({
    garde: Object,
    reservable: Boolean,
    demandes: Array,
    accepteesParMoi: Array,
    delaiPaiementMinutes: Number,
});

const formGarde = useForm({ heures: props.garde.durees.includes(4) ? 4 : props.garde.durees[0] });
const arretGarde = useForm({});
const acceptation = useForm({ debut: '' });
const enCours = ref(null);

// Heure choisie par demande ; la première heure libre par défaut, gardée tant qu'elle est proposée.
const heures = reactive({});
const garderChoix = () => {
    for (const d of props.demandes) {
        const valeurs = d.heures.map((h) => h.valeur);
        if (!valeurs.includes(heures[d.id])) heures[d.id] = valeurs[0] ?? '';
    }
};
garderChoix();
watch(() => props.demandes, garderChoix);

const prendreGarde = () => formGarde.post('/personnel/medecin/garde', { preserveScroll: true });
const arreterGarde = () => arretGarde.delete('/personnel/medecin/garde', { preserveScroll: true });
const accepter = (demande) => {
    enCours.value = demande.id;
    acceptation.debut = heures[demande.id];
    acceptation.post(`/personnel/medecin/consultations-du-jour/${demande.id}/acceptation`, {
        preserveScroll: true,
        onFinish: () => { enCours.value = null; },
    });
};

// Nouvelles demandes sans recharger la page (toutes les 30 secondes, page visible).
let minuterie = null;
const actualiser = () => {
    if (document.hidden || acceptation.processing || formGarde.processing || arretGarde.processing) return;
    router.reload({ only: ['demandes', 'accepteesParMoi', 'garde'] });
};
onMounted(() => { minuterie = window.setInterval(actualiser, 30000); });
onBeforeUnmount(() => window.clearInterval(minuterie));

const tonStatut = (statut) => ({ confirme: 'succes', en_attente_paiement: 'attention' }[statut] ?? 'neutre');
</script>

<template>
    <Head title="Consultations du jour" />
    <GabaritPersonnel navigation>
        <EnTeteDePage titre="Consultations du jour" pictogramme="horloge"
                      sous-titre="Patients qui doivent consulter aujourd'hui (voyage, visa…), sans rendez-vous. Heures de Kinshasa." />

        <Alerte v-if="!reservable" ton="attention" class="mb-5">
            Vous n'êtes pas encore proposé aux patients : vous ne pouvez ni prendre de garde ni accepter de consultation.
        </Alerte>

        <Carte titre="Ma garde" pictogramme="telephone">
            <template #action>
                <Badge v-if="garde.active" ton="succes"><Pictogramme nom="coche" :taille="14" /> De garde jusqu'à {{ garde.jusqu_a }}</Badge>
                <Badge v-else ton="neutre">Pas de garde</Badge>
            </template>
            <p class="text-sm text-slate-700">
                De garde, vous recevez un SMS à chaque nouvelle demande de votre spécialité. Sans garde, les demandes restent visibles ici.
            </p>
            <p v-if="formGarde.errors.garde || formGarde.errors.heures" class="erreur mt-2">{{ formGarde.errors.garde || formGarde.errors.heures }}</p>
            <div v-if="garde.active" class="mt-3">
                <button type="button" class="bouton-secondaire" :disabled="arretGarde.processing" @click="arreterGarde">Arrêter ma garde</button>
            </div>
            <form v-else class="mt-3 flex flex-wrap items-end gap-3" @submit.prevent="prendreGarde">
                <div>
                    <label for="heures" class="etiquette">Durée</label>
                    <select id="heures" v-model.number="formGarde.heures" class="champ" :disabled="!reservable">
                        <option v-for="h in garde.durees" :key="h" :value="h">{{ h === 1 ? '1 heure' : `${h} heures` }}</option>
                    </select>
                </div>
                <button type="submit" class="bouton" :disabled="formGarde.processing || !reservable">Prendre la garde</button>
            </form>
        </Carte>

        <h2 class="mt-8 mb-3 text-lg font-semibold">Demandes en attente</h2>
        <Alerte v-if="acceptation.errors.acceptation || acceptation.errors.debut" ton="erreur" class="mb-3">
            {{ acceptation.errors.acceptation || acceptation.errors.debut }}
        </Alerte>

        <EtatVide v-if="demandes.length === 0" pictogramme="horloge" titre="Aucune demande pour l'instant"
                  texte="La page se met à jour seule. De garde, vous êtes aussi prévenu par SMS." />

        <ul v-else class="space-y-3">
            <li v-for="d in demandes" :key="d.id" class="carte p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <p class="font-semibold">{{ d.type }} <span class="font-normal text-slate-600">({{ d.duree_minutes }} min)</span></p>
                        <p class="text-sm text-slate-700">
                            <Pictogramme :nom="d.mode === 'telephone' ? 'telephone' : 'video'" :taille="16" class="inline align-text-bottom" />
                            {{ d.mode_libelle }} · {{ d.prix }}
                        </p>
                    </div>
                    <Badge ton="attention">Au plus tard à {{ d.au_plus_tard }}</Badge>
                </div>

                <p v-if="d.heures.length === 0" class="mt-3 text-sm text-slate-600">
                    Aucune heure libre dans votre agenda avant {{ d.au_plus_tard }} (rendez-vous ou absence).
                </p>
                <form v-else class="mt-3 flex flex-wrap items-end gap-3" @submit.prevent="accepter(d)">
                    <div class="min-w-48">
                        <label :for="`heure-${d.id}`" class="etiquette">Heure de la consultation</label>
                        <select :id="`heure-${d.id}`" v-model="heures[d.id]" class="champ">
                            <option v-for="h in d.heures" :key="h.valeur" :value="h.valeur">{{ h.libelle }}</option>
                        </select>
                    </div>
                    <button type="submit" class="bouton" :disabled="acceptation.processing || !reservable">
                        {{ enCours === d.id ? 'Acceptation…' : 'Accepter' }}
                    </button>
                </form>
            </li>
        </ul>
        <p class="mt-3 text-sm text-slate-600">
            Le premier médecin qui accepte reçoit la consultation. Le patient a ensuite {{ delaiPaiementMinutes }} minutes pour payer ;
            vous recevez un SMS quand elle est confirmée.
        </p>

        <template v-if="accepteesParMoi.length">
            <h2 class="mt-8 mb-3 text-lg font-semibold">Acceptées aujourd'hui</h2>
            <ul class="divide-y divide-slate-200 carte">
                <li v-for="r in accepteesParMoi" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
                    <span><strong>{{ r.heure }}</strong> · {{ r.type }} · {{ r.mode_libelle }}</span>
                    <Badge :ton="tonStatut(r.statut)">{{ r.statut_libelle }}</Badge>
                </li>
            </ul>
            <Link href="/personnel/medecin/agenda" class="bouton-secondaire mt-3">Voir mon agenda</Link>
        </template>
    </GabaritPersonnel>
</template>
