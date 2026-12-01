<?php

namespace App\Services\Dossier;

use App\Models\CertificatMedical;
use App\Models\RendezVous;
use App\Models\User;
use App\Services\Paiement\FacturationService;
use App\Services\RendezVous\Affichage;
use App\Services\RendezVous\CreneauxService;
use App\Services\Teleconsultation\AccesRefuse;
use App\Sms\EnvoyeurSms;
use App\Support\Empreinte;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Certificats médicaux : attestation de consultation, repos médical,
 * aptitude. Émis par le médecin du rendez-vous, pendant la consultation ou
 * après (mêmes règles que l'ordonnance, RedactionConsultation).
 *
 * « Signer et émettre », dans UNE transaction, sous verrou du rendez-vous :
 * numéro CM-AAAA-NNNNNN sans trou, identités figées, sceau HMAC, code du
 * QR code. Ensuite rien ne change : une erreur se corrige par un nouveau
 * certificat. Une même clé de formulaire rend le même (double clic).
 *
 * Repos : jamais antidaté (pas avant le jour de la consultation), début au
 * plus 7 jours après, durée bornée (config, 15 jours par défaut) : au-delà
 * le patient doit être revu.
 */
final class CertificatService
{
    public const DEBUT_MAX_JOURS_APRES = 7;

    public function __construct(
        private readonly RedactionConsultation $redaction,
        private readonly FacturationService $facturation,
        private readonly JournalAccesDossier $journal,
    ) {}

    /** @throws AccesRefuse|ValidationException */
    public function emettre(User $medecin, RendezVous $rdv, array $saisie): CertificatMedical
    {
        $this->redaction->exigerLecteur($medecin, $rdv);
        $donnees = self::valider($saisie, self::jourConsultation($rdv));

        try {
            [$certificat, $nouveau] = DB::transaction(function () use ($medecin, $rdv, $donnees) {
                $rdv = RendezVous::whereKey($rdv->id)->lockForUpdate()->firstOrFail();
                $this->redaction->exigerRedacteur($medecin, $rdv);

                if ($existant = CertificatMedical::where('cle_idempotence', $donnees['cle'])->first()) {
                    return [$this->memeCertificat($existant, $rdv), false];
                }

                return [$this->creer($rdv, $donnees), true];
            });
        } catch (UniqueConstraintViolationException $e) {
            $existant = CertificatMedical::where('cle_idempotence', $donnees['cle'])->first() ?? throw $e;

            return $this->memeCertificat($existant, $rdv);
        }

        if ($nouveau) {
            $this->prevenirPatient($certificat);
        }

        return $certificat;
    }

    /** Les certificats du rendez-vous, pour son médecin. @throws AccesRefuse */
    public function duRendezVous(User $medecin, RendezVous $rdv): array
    {
        $this->redaction->exigerLecteur($medecin, $rdv);
        $this->journal->noter($medecin, $rdv->patient_id, 'certificats', $rdv->id);

        return [
            'certificats' => CertificatMedical::where('rendez_vous_id', $rdv->id)
                ->orderBy('signee_le')->orderBy('numero')->get()
                ->map(fn (CertificatMedical $c) => self::presenter($c))->all(),
            'redigeable' => $this->redaction->peutRediger($rdv),
            'reposJoursMax' => self::reposJoursMax(),
        ];
    }

    public static function contenuSigne(CertificatMedical $c): array
    {
        $brut = $c->getAttributes();

        return [
            'numero' => $c->numero,
            'type' => $c->type,
            'rendez_vous_id' => $c->rendez_vous_id,
            'medecin_id' => $c->medecin_id,
            'patient_id' => $c->patient_id,
            'consultation_le' => self::date($brut['consultation_le'] ?? null),
            'date_debut' => self::date($brut['date_debut'] ?? null),
            'date_fin' => self::date($brut['date_fin'] ?? null),
            'objet' => $c->objet,
            'conclusion' => $c->conclusion,
            'observations' => $c->observations,
            'patient_nom' => $c->patient_nom,
            'patient_naissance' => self::date($brut['patient_naissance'] ?? null),
            'medecin_nom' => $c->medecin_nom,
            'medecin_numero_ordre' => $c->medecin_numero_ordre,
            'signature_version' => (int) $c->signature_version,
            'signee_le' => $c->signee_le->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    public static function estAuthentique(CertificatMedical $c): bool
    {
        return Empreinte::verifier(self::contenuSigne($c), $c->empreinte);
    }

    public static function presenter(CertificatMedical $c): array
    {
        return [
            'id' => $c->id,
            'numero' => $c->numero,
            'type' => $c->type,
            'libelle' => CertificatMedical::TYPES[$c->type],
            'signeLe' => Affichage::dateHeure($c->signee_le),
            'jours' => $c->jours(),
            'periode' => DocumentCertificat::periode($c),
            'objet' => $c->objet,
            'conclusion' => $c->conclusion ? CertificatMedical::CONCLUSIONS[$c->conclusion] : null,
            'observations' => $c->observations,
        ];
    }

    public static function reposJoursMax(): int
    {
        return max(1, (int) config('doc-and-i.dossier.certificat_repos_jours_max', 15));
    }

    /** Jour de la consultation, heure de Kinshasa. */
    public static function jourConsultation(RendezVous $rdv): CarbonImmutable
    {
        return CreneauxService::local($rdv->debut)->startOfDay();
    }

    /** @throws ValidationException */
    public static function valider(array $saisie, CarbonImmutable $jourConsultation): array
    {
        $texte = fn (mixed $v) => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $type = is_string($saisie['type'] ?? null) ? $saisie['type'] : null;
        $donnees = [
            'cle' => $saisie['cle'] ?? null,
            'type' => $type,
            // Seuls les champs du type entrent dans le document signé.
            'date_debut' => $type === 'repos' ? $texte($saisie['date_debut'] ?? null) : null,
            'date_fin' => $type === 'repos' ? $texte($saisie['date_fin'] ?? null) : null,
            'objet' => $type === 'aptitude' ? $texte(preg_replace('/ +/', ' ', (string) ($saisie['objet'] ?? ''))) : null,
            'conclusion' => $type === 'aptitude' ? $texte($saisie['conclusion'] ?? null) : null,
            'observations' => $texte($saisie['observations'] ?? null),
        ];

        $premier = $jourConsultation->format('Y-m-d');
        $dernierDebut = $jourConsultation->addDays(self::DEBUT_MAX_JOURS_APRES)->format('Y-m-d');
        $max = self::reposJoursMax();

        $validateur = Validator::make($donnees, [
            'cle' => ['required', 'uuid'],
            'type' => ['required', Rule::in(array_keys(CertificatMedical::TYPES))],
            'date_debut' => ['required_if:type,repos', 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.$premier, 'before_or_equal:'.$dernierDebut],
            'date_fin' => ['required_if:type,repos', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_debut'],
            'objet' => ['required_if:type,aptitude', 'nullable', 'string', 'min:2', 'max:200', 'not_regex:/[\x00-\x1F\x7F]/'],
            'conclusion' => ['required_if:type,aptitude', 'nullable', Rule::in(array_keys(CertificatMedical::CONCLUSIONS))],
            'observations' => ['nullable', 'string', 'max:1000'],
        ], [
            'cle.required' => 'Formulaire incomplet : rechargez la page.',
            'cle.uuid' => 'Formulaire incomplet : rechargez la page.',
            'type.required' => 'Choisissez le type de certificat.',
            'type.in' => 'Choisissez le type de certificat.',
            'date_debut.after_or_equal' => 'Un certificat ne s\'antidate pas : le repos commence au plus tôt le jour de la consultation.',
            'date_debut.before_or_equal' => 'Le repos commence au plus tard '.self::DEBUT_MAX_JOURS_APRES.' jours après la consultation.',
            'date_fin.after_or_equal' => 'La fin du repos ne peut pas précéder son début.',
            'required_if' => 'Le champ :attribute est obligatoire.',
        ], [
            'date_debut' => 'début du repos', 'date_fin' => 'fin du repos', 'objet' => 'objet', 'conclusion' => 'conclusion',
        ]);
        $validateur->after(function ($v) use ($donnees, $max) {
            if ($v->errors()->isNotEmpty() || $donnees['type'] !== 'repos') {
                return;
            }
            $jours = CarbonImmutable::parse($donnees['date_debut'])->diffInDays(CarbonImmutable::parse($donnees['date_fin'])) + 1;
            if ($jours > $max) {
                $v->errors()->add('date_fin', "Un repos dépasse {$max} jours : revoir le patient pour le prolonger.");
            }
        });
        $validateur->validate();

        return $donnees;
    }

    private function creer(RendezVous $rdv, array $donnees): CertificatMedical
    {
        $certificat = (new CertificatMedical)->forceFill([
            'numero' => $this->facturation->numeroSuivant('CM'),
            'type' => $donnees['type'],
            'rendez_vous_id' => $rdv->id,
            'medecin_id' => $rdv->medecin_id,
            'patient_id' => $rdv->patient_id,
            'consultation_le' => self::jourConsultation($rdv)->format('Y-m-d'),
            'date_debut' => $donnees['date_debut'],
            'date_fin' => $donnees['date_fin'],
            'objet' => $donnees['objet'],
            'conclusion' => $donnees['conclusion'],
            'observations' => $donnees['observations'],
            'patient_nom' => OrdonnanceService::nomPatient($rdv->patient),
            'patient_naissance' => $rdv->patient->date_naissance?->format('Y-m-d'),
            'medecin_nom' => Affichage::medecin($rdv->medecin->loadMissing('user')),
            'medecin_numero_ordre' => (string) $rdv->medecin->numero_ordre,
            'signee_le' => CarbonImmutable::now()->startOfSecond(),
            'signature_version' => Empreinte::VERSION,
            'code_verification' => Str::random(32),
            'cle_idempotence' => $donnees['cle'],
        ]);
        $certificat->empreinte = Empreinte::de(self::contenuSigne($certificat));
        $certificat->save();

        return $certificat;
    }

    private function memeCertificat(CertificatMedical $existant, RendezVous $rdv): CertificatMedical
    {
        if ($existant->rendez_vous_id !== $rdv->id) {
            throw new AccesRefuse('Ce formulaire a déjà servi. Rechargez la page.');
        }

        return $existant;
    }

    private static function date(mixed $valeur): ?string
    {
        return $valeur === null ? null : CarbonImmutable::parse($valeur)->format('Y-m-d');
    }

    /** NOT-02 : un SMS sans contenu médical ; une panne SMS ne défait rien. */
    private function prevenirPatient(CertificatMedical $certificat): void
    {
        try {
            app(EnvoyeurSms::class)->envoyer($certificat->patient->telephone, OrdonnanceService::SMS_EMISSION);
        } catch (Throwable $erreur) {
            Log::warning('SMS de certificat non envoyé', ['certificat' => $certificat->id, 'erreur' => $erreur::class]);
        }
    }
}
