<?php

namespace App\Services;

use App\Models\Grossesse;
use App\Models\Medicament;
use App\Models\Patient;
use App\Models\ReferentielMedical;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Aides cliniques locales : des règles écrites, lisibles et vérifiables,
 * qui tournent sur le serveur de l'établissement. Rien ne part sur Internet.
 *
 * Elles proposent, elles ne décident pas : le médecin garde la main, et
 * chaque proposition dit sur quoi elle s'appuie.
 */
class AideCliniqueService
{
    /**
     * Tableaux cliniques fréquents en RDC : signes évocateurs → diagnostic,
     * code CIM-11, examens à demander. Un signe « alerte » signale une
     * maladie à déclaration immédiate.
     */
    public const TABLEAUX = [
        ['Paludisme simple', '1F40', ['fièvre', 'frisson', 'céphalée', 'courbature', 'sueur', 'vomissement'], 'Goutte épaisse ou TDR paludisme', false],
        ['Paludisme grave', '1F45', ['fièvre', 'convulsion', 'prostration', 'coma', 'anémie', 'ictère', 'urine foncée', 'détresse respiratoire'], 'Goutte épaisse, hémoglobine, glycémie', false],
        ['Fièvre typhoïde', '1A07', ['fièvre', 'douleur abdominale', 'céphalée', 'constipation', 'diarrhée', 'langue saburrale'], 'Hémoculture, Widal (avec prudence)', false],
        ['Pneumonie', 'CA40', ['toux', 'fièvre', 'dyspnée', 'douleur thoracique', 'tirage', 'polypnée', 'crachat'], 'Radiographie du thorax, NFS', false],
        ['Tuberculose pulmonaire', '1B10', ['toux chronique', 'toux depuis deux semaines', 'amaigrissement', 'sueur nocturne', 'hémoptysie', 'fièvre'], 'GeneXpert, crachats BAAR', false],
        ['Gastro-entérite infectieuse', '1A40', ['diarrhée', 'vomissement', 'douleur abdominale', 'fièvre', 'déshydratation'], 'Coproculture si sang ou persistance', false],
        ['Choléra', '1A00', ['diarrhée aqueuse', 'eau de riz', 'déshydratation', 'vomissement', 'crampe'], 'TDR choléra, coproculture — isolement', true],
        ['Infection urinaire', 'GC08', ['brûlure mictionnelle', 'pollakiurie', 'urine trouble', 'douleur lombaire', 'fièvre', 'dysurie'], 'ECBU, bandelette urinaire', false],
        ['Méningite', '1D01', ['fièvre', 'céphalée', 'raideur nuque', 'photophobie', 'convulsion', 'vomissement en jet', 'fontanelle bombée'], 'Ponction lombaire — urgence', true],
        ['Rougeole', '1F03', ['fièvre', 'éruption', 'conjonctivite', 'toux', 'rhinite', 'koplik'], 'Sérologie rougeole — isolement, déclaration', true],
        ['Fièvre hémorragique virale (Ebola, Marburg)', '1D60', ['fièvre', 'saignement', 'hémorragie', 'diarrhée', 'vomissement', 'contact malade', 'asthénie intense'], 'Isolement immédiat, prélèvement selon protocole national', true],
        ['Variole simienne (mpox)', '1E71', ['éruption', 'pustule', 'vésicule', 'fièvre', 'adénopathie'], 'PCR mpox — isolement, déclaration', true],
        ['Hypertension artérielle', 'BA00', ['tension élevée', 'hta', 'céphalée', 'vertige', 'acouphène', 'bourdonnement'], 'Prise de TA répétée, créatinine, ECG', false],
        ['Diabète de type 2', '5A11', ['polyurie', 'polydipsie', 'amaigrissement', 'glycémie élevée', 'asthénie', 'polyphagie'], 'Glycémie à jeun, HbA1c', false],
        ['Appendicite aiguë', 'DB10', ['douleur fosse iliaque droite', 'douleur abdominale', 'fièvre', 'vomissement', 'défense'], 'NFS, échographie abdominale — avis chirurgical', false],
        ['Anémie', '3A9Z', ['pâleur', 'asthénie', 'essoufflement', 'vertige', 'tachycardie'], 'Hémoglobine, frottis', false],
        ['Asthme', 'CA23', ['sifflement', 'dyspnée', 'toux nocturne', 'oppression thoracique'], 'Débit expiratoire de pointe', false],
        ['Malnutrition aiguë', '5B71', ['amaigrissement', 'œdème', 'perte d\'appétit', 'muac', 'retard de croissance'], 'Mesure du PB, poids/taille', false],
        ['Drépanocytose (crise)', '3A51', ['douleur osseuse', 'crise douloureuse', 'ictère', 'anémie', 'drépanocytaire'], 'Électrophorèse de l\'hémoglobine, NFS', false],
        ['Hépatite virale aiguë', '1E50', ['ictère', 'urine foncée', 'asthénie', 'nausée', 'douleur hypochondre droit'], 'Transaminases, AgHBs, anticorps VHC', false],
    ];

    /**
     * Interactions médicamenteuses majeures, recherchées dans la dénomination
     * des produits (molécules en minuscules, sans accent).
     */
    public const INTERACTIONS = [
        [['warfarine', 'acenocoumarol'], ['aspirine', 'acide acetylsalicylique', 'ibuprofene', 'diclofenac', 'ketoprofene', 'naproxene'], 'Risque hémorragique majeur (anticoagulant + aspirine ou anti-inflammatoire).'],
        [['warfarine', 'acenocoumarol'], ['fluconazole', 'metronidazole', 'cotrimoxazole', 'sulfamethoxazole'], 'L\'anticoagulant est potentialisé : surveiller l\'INR, risque de saignement.'],
        [['quinine'], ['mefloquine', 'halofantrine'], 'Association d\'antipaludiques à risque cardiaque (allongement du QT).'],
        [['rifampicine'], ['nevirapine', 'lopinavir', 'atazanavir', 'dolutegravir'], 'La rifampicine diminue fortement l\'efficacité de l\'antirétroviral.'],
        [['rifampicine'], ['ethinylestradiol', 'levonorgestrel', 'contraceptif'], 'Contraception orale inefficace sous rifampicine.'],
        [['enalapril', 'captopril', 'lisinopril', 'ramipril'], ['spironolactone', 'amiloride', 'potassium'], 'Risque d\'hyperkaliémie (IEC + épargneur de potassium).'],
        [['enalapril', 'captopril', 'lisinopril', 'ramipril'], ['ibuprofene', 'diclofenac', 'ketoprofene', 'naproxene'], 'Risque d\'insuffisance rénale aiguë (IEC + anti-inflammatoire).'],
        [['methotrexate'], ['cotrimoxazole', 'sulfamethoxazole', 'trimethoprime'], 'Toxicité médullaire grave du méthotrexate.'],
        [['ciprofloxacine'], ['theophylline', 'aminophylline'], 'Surdosage en théophylline (convulsions).'],
        [['tramadol'], ['fluoxetine', 'sertraline', 'amitriptyline'], 'Risque de syndrome sérotoninergique et de convulsions.'],
        [['metronidazole'], ['disulfirame'], 'Association contre-indiquée (troubles psychiques).'],
        [['ibuprofene', 'diclofenac', 'ketoprofene', 'naproxene', 'aspirine'], ['ibuprofene', 'diclofenac', 'ketoprofene', 'naproxene', 'aspirine'], 'Deux anti-inflammatoires associés : risque digestif et rénal sans bénéfice.'],
    ];

    /** Molécules à éviter pendant la grossesse. */
    public const CONTRE_INDICATIONS_GROSSESSE = [
        'misoprostol' => 'abortif',
        'isotretinoine' => 'malformations graves',
        'warfarine' => 'embryopathie',
        'methotrexate' => 'abortif et tératogène',
        'valproate' => 'malformations, troubles du développement',
        'acide valproique' => 'malformations, troubles du développement',
        'doxycycline' => 'atteinte dentaire et osseuse du fœtus',
        'tetracycline' => 'atteinte dentaire et osseuse du fœtus',
        'enalapril' => 'atteinte rénale fœtale (IEC)',
        'captopril' => 'atteinte rénale fœtale (IEC)',
        'lisinopril' => 'atteinte rénale fœtale (IEC)',
        'ciprofloxacine' => 'à éviter : préférer une autre classe',
        'ibuprofene' => 'contre-indiqué à partir du 6e mois',
        'diclofenac' => 'contre-indiqué à partir du 6e mois',
    ];

    public static function normaliser(string $texte): string
    {
        $texte = Str::of($texte)->lower()->ascii()->replaceMatches('/[^a-z0-9 ]+/', ' ')->squish()->value();

        return $texte;
    }

    /**
     * Diagnostics évoqués par les signes décrits, du plus au moins probable.
     *
     * @return Collection<int, array{libelle: string, code: string, signes: array, examens: string, alerte: bool, score: float}>
     */
    public function suggererDiagnostics(string $texte, int $max = 5): Collection
    {
        $t = ' '.self::normaliser($texte).' ';
        if (trim($t) === '') {
            return collect();
        }

        $referentiel = ReferentielMedical::where('type', 'diagnostic')->where('est_actif', true)->get(['libelle', 'code']);

        return collect(self::TABLEAUX)
            ->map(function ($tab) use ($t, $referentiel) {
                [$libelle, $code, $signes, $examens, $alerte] = $tab;
                // Les signes s'écrivent avec leurs accents ; on les compare
                // sans accents, comme le texte saisi.
                $trouves = array_values(array_filter($signes, fn ($s) => $this->contient($t, self::normaliser($s))));
                if ($trouves === []) {
                    return null;
                }
                // Un signe très spécifique compte double (au moins deux mots).
                $poids = array_sum(array_map(fn ($s) => str_contains($s, ' ') ? 2 : 1, $trouves));
                // Le code du référentiel de l'établissement prime s'il existe.
                $ref = $referentiel->first(fn ($r) => $r->code === $code)
                    ?? $referentiel->first(fn ($r) => self::normaliser($r->libelle) === self::normaliser($libelle));

                return [
                    'libelle' => $ref?->libelle ?? $libelle,
                    'code' => $ref?->code ?? $code,
                    'signes' => $trouves,
                    'examens' => $examens,
                    'alerte' => $alerte,
                    'score' => round($poids / max(3, count($signes)), 2),
                ];
            })
            ->filter()
            // Un seul signe banal (fièvre seule) ne suffit pas à évoquer une
            // maladie grave : on exige deux signes, ou un signe spécifique.
            ->filter(fn ($s) => count($s['signes']) >= 2 || str_contains($s['signes'][0], ' '))
            ->sortByDesc('score')
            ->take($max)
            ->values();
    }

    /**
     * Contrôle d'une ordonnance avant enregistrement : allergies connues,
     * interactions majeures, contre-indications de grossesse, doublons.
     *
     * @param  array<int, string>  $medicamentIds
     * @return array<int, array{type: string, message: string}>
     */
    public function controlerPrescription(Patient $patient, array $medicamentIds): array
    {
        $alertes = [];

        foreach (app(DossierMedicalService::class)->alertesAllergie($patient, $medicamentIds) as $a) {
            $alertes[] = ['type' => 'allergie', 'message' => "{$a['medicament']} — allergie connue : {$a['allergie']}".($a['severite'] ? " ({$a['severite']})" : '')];
        }

        $medicaments = Medicament::whereIn('id', array_values(array_filter($medicamentIds)))->get();
        $noms = $medicaments->mapWithKeys(fn ($m) => [$m->id => self::normaliser($m->denomination_commune.' '.($m->nom_commercial ?? ''))]);

        // Le même produit prescrit deux fois.
        $dci = $medicaments->groupBy(fn ($m) => self::normaliser($m->denomination_commune));
        foreach ($dci as $groupe) {
            if ($groupe->count() > 1 || collect($medicamentIds)->filter(fn ($id) => $id === $groupe->first()->id)->count() > 1) {
                $alertes[] = ['type' => 'doublon', 'message' => trim($groupe->first()->denomination_commune).' figure deux fois sur l\'ordonnance.'];
            }
        }

        // Interactions entre deux produits distincts.
        $liste = $noms->values()->all();
        $vues = [];
        foreach (self::INTERACTIONS as [$a, $b, $message]) {
            for ($i = 0; $i < count($liste); $i++) {
                for ($j = 0; $j < count($liste); $j++) {
                    if ($i === $j) {
                        continue;
                    }
                    $ma = $this->premiereMolecule($liste[$i], $a);
                    $mb = $this->premiereMolecule($liste[$j], $b);
                    if ($ma && $mb && $ma !== $mb) {
                        $cle = collect([$ma, $mb])->sort()->implode('+').$message;
                        if (! isset($vues[$cle])) {
                            $vues[$cle] = true;
                            $alertes[] = ['type' => 'interaction', 'message' => ucfirst($ma).' + '.$mb.' : '.$message];
                        }
                    }
                }
            }
        }

        // Grossesse en cours.
        if ($patient->sexe === 'F' && Grossesse::where('patient_id', $patient->id)->where('statut', 'en_cours')->exists()) {
            foreach ($liste as $nom) {
                foreach (self::CONTRE_INDICATIONS_GROSSESSE as $molecule => $raison) {
                    if ($this->contient(' '.$nom.' ', $molecule)) {
                        $alertes[] = ['type' => 'grossesse', 'message' => 'Patiente enceinte — '.ucfirst($molecule).' : '.$raison.'.'];
                    }
                }
            }
        }

        return $alertes;
    }

    private function premiereMolecule(string $nom, array $molecules): ?string
    {
        foreach ($molecules as $m) {
            if ($this->contient(' '.$nom.' ', $m)) {
                return $m;
            }
        }

        return null;
    }

    /** Le texte contient-il ce signe (mot ou expression entière, au singulier ou au pluriel) ? */
    private function contient(string $texte, string $signe): bool
    {
        $motif = '/\b'.str_replace(' ', 's?\s+', preg_quote($signe, '/')).'s?\b/';

        return (bool) preg_match($motif, $texte);
    }
}
