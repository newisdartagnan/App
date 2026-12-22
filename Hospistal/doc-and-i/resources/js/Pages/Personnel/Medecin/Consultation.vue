<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppelVideo from '../../../Composants/AppelVideo.vue';
import DossierPatient from '../../../Composants/Consultation/DossierPatient.vue';
import FinConsultation from '../../../Composants/Consultation/FinConsultation.vue';
import Messagerie from '../../../Composants/Consultation/Messagerie.vue';
import NoteConsultation from '../../../Composants/Consultation/NoteConsultation.vue';
import Ordonnance from '../../../Composants/Consultation/Ordonnance.vue';
import BonExamen from '../../../Composants/Consultation/BonExamen.vue';
import CertificatMedical from '../../../Composants/Consultation/CertificatMedical.vue';
import ResumePatient from '../../../Composants/Consultation/ResumePatient.vue';
import GabaritPersonnel from '../../../Composants/GabaritPersonnel.vue';
import Carte from '../../../Composants/Ui/Carte.vue';
import EnTeteDePage from '../../../Composants/Ui/EnTeteDePage.vue';

const props = defineProps({ rendezVous: Object, appel: Object });

// Au téléphone : pas d'appel vidéo, le médecin appelle le numéro du patient ; à domicile, il est chez lui.
// Même panneau de consultation dans les deux cas, sans vidéo ni messagerie.
const auTelephone = computed(() => props.rendezVous.mode === 'telephone');
const aDomicile = computed(() => props.rendezVous.mode === 'domicile');
const sansVideo = computed(() => auTelephone.value || aDomicile.value);
const enveloppe = computed(() => (sansVideo.value ? 'div' : AppelVideo));
const proprietesAppel = computed(() => (sansVideo.value ? { class: 'space-y-4' } : {
    role: props.appel.role, signaux: props.appel.signaux, iceServers: props.appel.iceServers,
    dernierSignal: props.appel.dernierSignal, intervalleMs: props.appel.intervalleMs,
    seuilVideoKbps: props.appel.seuilVideoKbps, presence: props.appel.presence,
    presenceIntervalleMs: props.appel.presenceIntervalleMs, iceTransportPolicy: props.appel.iceTransportPolicy,
    statut: props.appel.statut, secondesEnsemble: props.appel.secondesEnsemble,
    intervalleOffreMs: props.appel.intervalleOffreMs, attenteOffreMs: props.appel.attenteOffreMs, correspondant: props.rendezVous.patient,
}));

const appelVideo = ref(null);
const salleClose = () => appelVideo.value?.fermer?.();
</script>

<template>
    <Head title="Consultation" />
    <GabaritPersonnel navigation large>
        <EnTeteDePage :titre="`Consultation : ${rendezVous.patient}`" :sous-titre="`${rendezVous.heure}, heure de Kinshasa.`"
                      :pictogramme="aDomicile ? 'maison' : (auTelephone ? 'telephone' : 'video')" retour="/personnel/medecin/agenda" retour-libelle="Agenda" />

        <section v-if="auTelephone" class="mb-4 rounded-xl border border-marque-200 bg-marque-50 p-4" aria-label="Appel téléphonique">
            <p class="font-semibold text-marque-900">Consultation par téléphone : appelez le patient.</p>
            <a :href="`tel:${rendezVous.telephone}`" class="bouton mt-3 w-auto">Appeler le {{ rendezVous.telephone }}</a>
            <p class="mt-2 text-sm text-slate-700">Quand le patient répond, touchez « Le patient a répondu ». S'il ne répond pas, rappelez ; après 10 minutes, vous pourrez le noter injoignable.</p>
        </section>
        <section v-if="aDomicile" class="mb-4 rounded-xl border border-marque-200 bg-marque-50 p-4" aria-label="Visite à domicile">
            <p class="font-semibold text-marque-900">Visite à domicile</p>
            <p class="mt-1 whitespace-pre-line">{{ rendezVous.domicile.adresse }}</p>
            <p>{{ rendezVous.domicile.commune }}, Kinshasa</p>
            <p v-if="rendezVous.domicile.repere" class="mt-1 text-sm text-slate-700">Repère : {{ rendezVous.domicile.repere }}</p>
            <a :href="`tel:${rendezVous.telephone}`" class="bouton-secondaire mt-3 w-auto">Appeler le patient au {{ rendezVous.telephone }}</a>
            <p class="mt-2 text-sm text-slate-700">Arrivé chez le patient, touchez « Je suis chez le patient ». S'il n'est pas là, appelez-le avant de noter son absence.</p>
        </section>

        <component :is="enveloppe" ref="appelVideo" v-bind="proprietesAppel">
            <!-- TLC-05 : dossier du patient ; TLC-03 : messagerie ; RG-06, RG-07 : fin et absences ;
                 DOS-02 : note de consultation ; PRE-01 : ordonnances. -->
            <FinConsultation @close="salleClose" :rendez-vous-id="rendezVous.id" prefixe="/personnel/medecin/consultation" :mode="rendezVous.mode" />
            <Carte titre="Dossier du patient" pictogramme="dossier">
                <DossierPatient :rendez-vous-id="rendezVous.id" prefixe="/personnel/medecin/consultation" />
            </Carte>
            <Carte>
                <NoteConsultation :rendez-vous-id="rendezVous.id" prefixe="/personnel/medecin/consultation" />
            </Carte>
            <Carte>
                <Ordonnance :rendez-vous-id="rendezVous.id" prefixe="/personnel/medecin/consultation" />
            </Carte>
            <Carte>
                <BonExamen :rendez-vous-id="rendezVous.id" prefixe="/personnel/medecin/consultation" />
            </Carte>
            <Carte>
                <CertificatMedical :rendez-vous-id="rendezVous.id" prefixe="/personnel/medecin/consultation" />
            </Carte>
            <Carte>
                <ResumePatient :rendez-vous-id="rendezVous.id" prefixe="/personnel/medecin/consultation" />
            </Carte>
            <Carte v-if="!sansVideo" titre="Messagerie" pictogramme="message">
                <Messagerie :rendez-vous-id="rendezVous.id" prefixe="/personnel/medecin/consultation" />
            </Carte>
        </component>

        <Link href="/personnel/medecin/agenda" class="bouton-secondaire mt-6">Retour à l'agenda</Link>
    </GabaritPersonnel>
</template>
