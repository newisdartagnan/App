// Vérification de la consultation du jour (non programmée) dans deux vrais navigateurs :
// le patient (téléphone Android) demande « aujourd'hui, au plus vite », le médecin de garde
// (ordinateur) voit la demande sans le nom ni le motif du patient et l'accepte ; la page
// d'attente du patient mène seule au rendez-vous à payer. SMS lus dans le journal (pilote « log »).
//
// Hors de la suite PHPUnit (il faut un navigateur). Prérequis : base de démonstration
// (`php artisan demo:preparer` : la généraliste est de garde, type « Certificat médical
// (voyage, visa) »), application lancée, SMS en mode « log », Playwright et Chromium
// (`npm install --no-save playwright && npx playwright install chromium`).
//
//   node tests/Navigateur/consultation-du-jour.mjs [dossier-des-captures]
//
// Avec Docker : ARTISAN="docker compose exec -T app php artisan" node tests/Navigateur/consultation-du-jour.mjs
import { execSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// require : Playwright installé dans le projet ou globalement (NODE_PATH), les deux marchent.
const { chromium, devices } = createRequire(import.meta.url)('playwright');

const RACINE = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const BASE = process.env.MEDIHOME_URL ?? 'http://localhost:8097';
const ARTISAN = process.env.ARTISAN ?? 'php artisan';
const JOURNAL = process.env.JOURNAL ?? path.join(RACINE, 'storage/logs/laravel.log');
const PATIENT = '0810000102'; // Jean-Paul MBALA (démonstration)
const NOM_PATIENT = 'MBALA';
const MOTIF = 'Certificat pour un visa, rendez-vous à l\'ambassade demain';
const MEDECIN = 'medecin.demo@doc-and-i.local';
const MOT_DE_PASSE = 'MediHome-demo-2026'; // comptes de démonstration (README)
const CAPTURES = process.argv[2] ?? null;

const pause = (ms) => new Promise((r) => { setTimeout(r, ms); });
const artisan = (commande) => execSync(`${ARTISAN} ${commande}`, { cwd: RACINE }).toString();
const journal = () => readFileSync(JOURNAL, 'utf8');
let echecs = 0;
const verifier = (condition, libelle) => {
    console.log(`${condition ? 'OK   ' : 'ÉCHEC'} ${libelle}`);
    if (!condition) echecs += 1;
};
const capture = async (page, nom) => {
    if (!CAPTURES) return;
    mkdirSync(CAPTURES, { recursive: true });
    await page.screenshot({ path: path.join(CAPTURES, `${nom}.png`), fullPage: true });
};

async function connexionPatient(page) {
    await page.goto(`${BASE}/connexion`);
    await page.locator('#telephone').fill(PATIENT);
    await page.getByRole('button', { name: 'Recevoir un code' }).click();
    await page.waitForSelector('#code');
    const codes = [...journal().matchAll(/votre code de connexion est (\d{6})/g)];
    await page.locator('#code').fill(codes.at(-1)[1]);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await page.waitForURL(/\/espace/);
}

function codePersonnel() {
    const m = artisan('demo:code').match(/(\d{6})\s+\(valable encore (\d+) s\)/);
    if (!m) throw new Error('demo:code ne donne pas de code');
    return { code: m[1], secondes: Number(m[2]) };
}

async function connexionMedecin(page) {
    await page.goto(`${BASE}/personnel/connexion`);
    await page.locator('#email').fill(MEDECIN);
    await page.locator('#password').fill(MOT_DE_PASSE);
    await page.getByRole('button', { name: 'Continuer' }).click();
    await page.waitForSelector('#code');
    let c = codePersonnel();
    if (c.secondes < 8) { await pause((c.secondes + 1) * 1000); c = codePersonnel(); }
    await page.locator('#code').fill(c.code);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await page.waitForURL((u) => !u.pathname.includes('/connexion'), { timeout: 20000 });
}

const navigateur = await chromium.launch();
try {
    // Essais précédents effacés (base de démonstration seulement) : une seule demande du jour en attente par patient.
    artisan(`tinker --execute="App\\Models\\DemandeDuJour::where('statut', 'en_attente')->each(fn (\\$d) => app(App\\Services\\RendezVous\\ConsultationDuJourService::class)->annuler(\\$d));"`);
    const ctxPatient = await navigateur.newContext({ ...devices['Pixel 7'], locale: 'fr-FR' });
    const ctxMedecin = await navigateur.newContext({ viewport: { width: 1280, height: 900 }, locale: 'fr-FR' });
    const patient = await ctxPatient.newPage();
    const medecin = await ctxMedecin.newPage();
    for (const [nom, page] of [['patient', patient], ['médecin', medecin]]) {
        page.on('pageerror', (e) => { verifier(false, `${nom} : erreur dans la page : ${e.message}`); });
    }

    // 1. Le patient décrit son besoin et choisit « Aujourd'hui, au plus vite ».
    await connexionPatient(patient);
    await patient.goto(`${BASE}/consultation/demande`);
    await patient.locator('#motif').fill(MOTIF);
    await patient.getByRole('button', { name: 'Continuer' }).click();
    for (const non of await patient.locator('input[type=radio][value=non]').all()) await non.check();
    await patient.getByRole('button', { name: 'Envoyer ma demande' }).click();
    await patient.waitForURL(/\/choix$/);
    await patient.getByRole('button', { name: /Médecine générale/ }).click();
    await patient.getByLabel(/Certificat médical \(voyage, visa\)/).check();
    verifier(await patient.getByText(/médecins? de garde en ce moment/).isVisible(), 'choix : le nombre de médecins de garde est affiché');
    await capture(patient, '1-patient-choix');
    await patient.getByRole('button', { name: 'Aujourd\'hui, au plus vite' }).click();
    await patient.waitForURL(/\/du-jour\?type=/);
    await patient.getByLabel(/Par téléphone/).check();
    await patient.getByLabel(/Dans les 2 heures/).check();
    await capture(patient, '2-patient-demande-du-jour');

    const smsAvant = journal().length;
    await patient.getByRole('button', { name: 'Envoyer ma demande' }).click();
    await patient.waitForURL(/\/consultation\/du-jour\/[0-9a-f-]{36}$/);
    verifier(await patient.getByText('Nous cherchons un médecin…').isVisible(), 'patient : page d\'attente');
    await capture(patient, '3-patient-attente');
    const smsMedecin = journal().slice(smsAvant);
    verifier(/nouvelle demande de consultation du jour, a commencer au plus tard a \d\d:\d\d/.test(smsMedecin), 'SMS au médecin de garde');
    verifier(!smsMedecin.includes('visa') && !smsMedecin.includes(NOM_PATIENT), 'SMS au médecin : ni motif ni nom du patient (NOT-02)');

    // 2. Le médecin de garde voit la demande, sans le nom ni le motif, et l'accepte.
    await connexionMedecin(medecin);
    await medecin.goto(`${BASE}/personnel/medecin/consultations-du-jour`);
    verifier(await medecin.getByText(/De garde jusqu'à/).first().isVisible(), 'médecin : garde affichée');
    verifier(await medecin.getByText('Certificat médical (voyage, visa)').first().isVisible(), 'médecin : la demande est listée');
    const contenu = await medecin.content();
    verifier(!contenu.includes(NOM_PATIENT) && !contenu.includes('ambassade'), 'médecin : ni le nom ni le motif du patient avant l\'acceptation');
    await capture(medecin, '4-medecin-demandes');
    const heure = (await medecin.locator('select[id^=heure-] option').first().textContent()).slice(0, 5);
    const smsAvantAcceptation = journal().length;
    await medecin.getByRole('button', { name: 'Accepter' }).first().click();
    verifier(await medecin.getByText(`Consultation acceptée pour ${heure}`).waitFor({ timeout: 10000 }).then(() => true, () => false),
        `médecin : consultation acceptée pour ${heure}`);
    await capture(medecin, '5-medecin-acceptee');
    verifier(journal().slice(smsAvantAcceptation).includes(`un medecin peut vous recevoir aujourd'hui a ${heure}`), 'SMS au patient : heure de la consultation et délai de paiement');

    // 3. La page d'attente du patient mène seule au rendez-vous à payer.
    await patient.waitForURL(/\/mes-rendez-vous\/[0-9a-f-]{36}$/, { timeout: 30000 }).catch(() => {});
    verifier(/\/mes-rendez-vous\/[0-9a-f-]{36}$/.test(patient.url()), 'patient : mené au rendez-vous sans recharger');
    verifier(await patient.getByText(heure).first().isVisible().catch(() => false), `patient : rendez-vous à ${heure}`);
    await capture(patient, '6-patient-rendez-vous-a-payer');
} finally {
    await navigateur.close();
}

console.log(echecs === 0 ? '\nTout est bon.' : `\n${echecs} vérification(s) en échec.`);
process.exit(echecs === 0 ? 0 : 1);
