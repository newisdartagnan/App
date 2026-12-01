<?php

namespace App\Services\Dossier;

use App\Models\RendezVous;
use App\Models\ResumeConsultation;
use App\Models\User;
use App\Services\RendezVous\Affichage;
use App\Services\Teleconsultation\AccesRefuse;
use App\Sms\EnvoyeurSms;
use App\Support\Empreinte;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Résumé de fin de consultation, pour le patient : ce qui a été fait, quoi
 * faire, les signes qui doivent le faire revenir ou aller aux urgences,
 * quand revenir. En mots simples, distinct de la note (DOS-02) qui reste
 * le document médical. Mêmes règles de rédaction que la note et
 * l'ordonnance ; scellé et non modifiable, une correction est un nouveau
 * résumé ; une même clé de formulaire rend le même (double clic).
 */
final class ResumeService
{
    public function __construct(
        private readonly RedactionConsultation $redaction,
        private readonly JournalAccesDossier $journal,
    ) {}

    /** @throws AccesRefuse|ValidationException */
    public function envoyer(User $medecin, RendezVous $rdv, array $saisie): ResumeConsultation
    {
        $this->redaction->exigerLecteur($medecin, $rdv);
        $donnees = self::valider($saisie);

        try {
            [$resume, $nouveau] = DB::transaction(function () use ($medecin, $rdv, $donnees) {
                $rdv = RendezVous::whereKey($rdv->id)->lockForUpdate()->firstOrFail();
                $this->redaction->exigerRedacteur($medecin, $rdv);

                if ($existant = ResumeConsultation::where('cle_idempotence', $donnees['cle'])->first()) {
                    return [$this->memeResume($existant, $rdv), false];
                }

                return [$this->creer($rdv, $donnees), true];
            });
        } catch (UniqueConstraintViolationException $e) {
            $existant = ResumeConsultation::where('cle_idempotence', $donnees['cle'])->first() ?? throw $e;

            return $this->memeResume($existant, $rdv);
        }

        if ($nouveau) {
            try {
                app(EnvoyeurSms::class)->envoyer($resume->patient->telephone, OrdonnanceService::SMS_EMISSION);
            } catch (Throwable $erreur) {
                Log::warning('SMS de résumé non envoyé', ['resume' => $resume->id, 'erreur' => $erreur::class]);
            }
        }

        return $resume;
    }

    /** @throws AccesRefuse */
    public function duRendezVous(User $medecin, RendezVous $rdv): array
    {
        $this->redaction->exigerLecteur($medecin, $rdv);
        $this->journal->noter($medecin, $rdv->patient_id, 'resumes', $rdv->id);

        return [
            'resumes' => self::duRdv($rdv),
            'redigeable' => $this->redaction->peutRediger($rdv),
        ];
    }

    /** Les résumés d'un rendez-vous, du plus ancien au plus récent (sans contrôle d'accès : à l'appelant). */
    public static function duRdv(RendezVous $rdv): array
    {
        return ResumeConsultation::where('rendez_vous_id', $rdv->id)->orderBy('signe_le')->orderBy('created_at')->get()
            ->map(fn (ResumeConsultation $r) => self::presenter($r))->all();
    }

    public static function presenter(ResumeConsultation $r): array
    {
        return [
            'id' => $r->id,
            'signeLe' => Affichage::dateHeure($r->signe_le),
            'medecin' => $r->medecin_nom,
            'synthese' => $r->synthese,
            'conseils' => $r->conseils,
            'signesAlerte' => $r->signes_alerte,
            'controle' => $r->controle,
        ];
    }

    public static function contenuSigne(ResumeConsultation $r): array
    {
        return [
            'rendez_vous_id' => $r->rendez_vous_id,
            'medecin_id' => $r->medecin_id,
            'patient_id' => $r->patient_id,
            'synthese' => $r->synthese,
            'conseils' => $r->conseils,
            'signes_alerte' => $r->signes_alerte,
            'controle' => $r->controle,
            'medecin_nom' => $r->medecin_nom,
            'signature_version' => (int) $r->signature_version,
            'signe_le' => $r->signe_le->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    public static function estAuthentique(ResumeConsultation $r): bool
    {
        return Empreinte::verifier(self::contenuSigne($r), $r->empreinte);
    }

    /** @throws ValidationException */
    public static function valider(array $saisie): array
    {
        $texte = fn (mixed $v) => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $donnees = ['cle' => $saisie['cle'] ?? null];
        foreach (ResumeConsultation::CHAMPS as $champ) {
            $donnees[$champ] = $texte($saisie[$champ] ?? null);
        }

        Validator::make($donnees, [
            'cle' => ['required', 'uuid'],
            'synthese' => ['required', 'string', 'min:10', 'max:3000'],
            'conseils' => ['nullable', 'string', 'max:3000'],
            'signes_alerte' => ['nullable', 'string', 'max:1000'],
            'controle' => ['nullable', 'string', 'max:200', 'not_regex:/[\x00-\x1F\x7F]/'],
        ], [
            'cle.required' => 'Formulaire incomplet : rechargez la page.',
            'cle.uuid' => 'Formulaire incomplet : rechargez la page.',
            'synthese.required' => 'Écrivez ce que le patient doit retenir de la consultation.',
            'synthese.min' => 'Écrivez ce que le patient doit retenir de la consultation.',
        ], [
            'synthese' => 'résumé', 'conseils' => 'conseils', 'signes_alerte' => 'signes d\'alerte', 'controle' => 'contrôle',
        ])->validate();

        return $donnees;
    }

    private function creer(RendezVous $rdv, array $donnees): ResumeConsultation
    {
        $resume = (new ResumeConsultation)->forceFill([
            'rendez_vous_id' => $rdv->id,
            'medecin_id' => $rdv->medecin_id,
            'patient_id' => $rdv->patient_id,
            'synthese' => $donnees['synthese'],
            'conseils' => $donnees['conseils'],
            'signes_alerte' => $donnees['signes_alerte'],
            'controle' => $donnees['controle'],
            'medecin_nom' => Affichage::medecin($rdv->medecin->loadMissing('user')),
            'signe_le' => CarbonImmutable::now()->startOfSecond(),
            'signature_version' => Empreinte::VERSION,
            'cle_idempotence' => $donnees['cle'],
        ]);
        $resume->empreinte = Empreinte::de(self::contenuSigne($resume));
        $resume->save();

        return $resume;
    }

    private function memeResume(ResumeConsultation $existant, RendezVous $rdv): ResumeConsultation
    {
        if ($existant->rendez_vous_id !== $rdv->id) {
            throw new AccesRefuse('Ce formulaire a déjà servi. Rechargez la page.');
        }

        return $existant;
    }
}
