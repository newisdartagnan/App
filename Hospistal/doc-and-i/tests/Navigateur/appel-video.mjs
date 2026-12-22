// Vérification de l'appel vidéo dans deux vrais navigateurs (patient et médecin), caméra et micro
// factices de Chromium. Non-régression des pannes d'appel corrigées (TLC-01, TLC-02, TLC-04) :
//   - réponse en retard appliquée à une offre plus récente (écran noir des deux côtés) ;
//   - médecin sans caméra : la vidéo du patient n'était jamais négociée ;
//   - médecin bloqué sur « Connexion en cours… » alors que l'appel était établi ;
// et des boutons : micro (barre de niveau, micro coupé annoncé), caméra, audio seul, raccrocher.
//
// Hors de la suite PHPUnit (il faut un navigateur). Prérequis : base de démonstration
// (`php artisan demo:preparer`), application lancée, SMS en mode « log », Playwright et Chromium
// (`npm install --no-save playwright && npx playwright install chromium`).
//
//   node tests/Navigateur/appel-video.mjs <rendez-vous> [normal|medecin-sans-camera|reponse-retardee|mobile]
//
// <rendez-vous> : identifiant de la consultation vidéo du jour du patient de démonstration
// (dans l'adresse de la page du médecin : /personnel/medecin/consultation/<rendez-vous>).
// Avec Docker : ARTISAN="docker compose exec -T app php artisan" node tests/Navigateur/appel-video.mjs …
import { execSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// require : Playwright installé dans le projet ou globalement (NODE_PATH), les deux marchent.
const { chromium, devices } = createRequire(import.meta.url)('playwright');

const RACINE = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const BASE = process.env.MEDIHOME_URL ?? 'http://localhost:8097';
const ARTISAN = process.env.ARTISAN ?? 'php artisan';
const JOURNAL = process.env.JOURNAL ?? path.join(RACINE, 'storage/logs/laravel.log');
const PATIENT = '0810000101';
const MEDECIN = 'medecin.demo@doc-and-i.local';
const MOT_DE_PASSE = 'MediHome-demo-2026'; // comptes de démonstration (README)

const [rdv, scenario = 'normal'] = process.argv.slice(2);
if (!/^[0-9a-f-]{36}$/.test(rdv ?? '')) {
    console.error('Usage : node tests/Navigateur/appel-video.mjs <rendez-vous> [normal|medecin-sans-camera|reponse-retardee|mobile]');
    process.exit(2);
}

const pause = (ms) => new Promise((r) => { setTimeout(r, ms); });
const artisan = (commande) => execSync(`${ARTISAN} ${commande}`, { cwd: RACINE }).toString();
let echecs = 0;
const verifier = (condition, libelle) => {
    console.log(`${condition ? 'OK   ' : 'ÉCHEC'} ${libelle}`);
    if (!condition) echecs += 1;
};

// --- Connexions de démonstration ---------------------------------------------

async function connexionPatient(page) {
    await page.goto(`${BASE}/connexion`);
    await page.locator('#telephone').fill(PATIENT);
    await page.getByRole('button', { name: 'Recevoir un code' }).click();
    await page.waitForSelector('#code');
    const codes = [...readFileSync(JOURNAL, 'utf8').matchAll(/votre code de connexion est (\d{6})/g)];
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

// Caméra prise par une autre application (autre navigateur du même ordinateur) tant que
// window.__cameraOccupee est vrai : la vidéo est refusée, le micro marche.
const cameraOccupee = () => {
    window.__cameraOccupee = true;
    const original = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
    navigator.mediaDevices.getUserMedia = (c) => (c && c.video && window.__cameraOccupee
        ? Promise.reject(new DOMException('Could not start video source', 'NotReadableError'))
        : original(c));
};

// --- Lecture de l'appel --------------------------------------------------------

const attendreQue = (page, fn, arg, ms = 20000) => page.waitForFunction(fn, arg, { timeout: ms, polling: 250 }).then(() => true, () => false);
const donnee = (page, nom, valeur, ms) => attendreQue(page, ([n, v]) => document.querySelector('.appel')?.dataset[n] === v, [nom, valeur], ms);
const texteVisible = (page, bout, ms) => attendreQue(page, (b) => document.querySelector('.appel')?.innerText.includes(b), bout, ms);
const texteAbsent = (page, bout, ms) => attendreQue(page, (b) => !document.querySelector('.appel')?.innerText.includes(b), bout, ms);
const badgeMicroCoupe = (page, present, ms) => attendreQue(page, (p) => [...document.querySelectorAll('.appel span[role=status]')]
    .some((s) => /^Micro de .* coupé$/.test(s.textContent.trim())) === p, present, ms);
const pistesAudioActives = (page) => page.evaluate(() => document.querySelector('video[aria-label="Votre image"]').srcObject.getAudioTracks().map((t) => t.enabled));
const autoVue = (page) => page.evaluate(() => {
    const v = document.querySelector('video[aria-label="Votre image"]');
    return { visible: !!v && v.offsetParent !== null && getComputedStyle(v).display !== 'none', video: !!v?.srcObject?.getVideoTracks().some((t) => t.readyState === 'live') };
});

async function niveauMaxMicro(page) {
    let max = 0;
    for (let i = 0; i < 16; i += 1) {
        max = Math.max(max, await page.evaluate(() => parseFloat(document.querySelector('.appel button span.bg-vert-600')?.style.width || '0')));
        await pause(150);
    }
    return max;
}

async function deuxCotesConnectes(patient, medecin, moment, imageVersPatient = true) {
    verifier(await donnee(patient, 'etat', 'connecte', 35000), `${moment} : patient connecté`);
    verifier(await donnee(medecin, 'etat', 'connecte', 35000), `${moment} : médecin connecté (pas bloqué sur « Connexion en cours… »)`);
    verifier(await donnee(medecin, 'videoRecue', 'oui', 15000), `${moment} : le médecin voit le patient`);
    if (imageVersPatient) verifier(await donnee(patient, 'videoRecue', 'oui', 15000), `${moment} : le patient voit le médecin`);
    verifier(await donnee(medecin, 'autreRecoitSon', 'oui', 15000), `${moment} : le médecin lit que le patient l'entend`);
    verifier(await donnee(patient, 'autreRecoitSon', 'oui', 15000), `${moment} : le patient lit que le médecin l'entend`);
}

// --- Scénario --------------------------------------------------------------------

const navigateur = await chromium.launch({ args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required'] });
try {
    // Signaux des essais précédents effacés (base de démonstration seulement) : plafonds intacts.
    artisan(`tinker --execute="App\\Models\\SignalConsultation::whereIn('consultation_id', App\\Models\\Consultation::where('rendez_vous_id', '${rdv}')->select('id'))->delete();"`);
    const ordinateur = { viewport: { width: 1280, height: 900 }, locale: 'fr-FR', permissions: ['camera', 'microphone'] };
    const ctxPatient = await navigateur.newContext(scenario === 'mobile'
        ? { ...devices['Pixel 7'], locale: 'fr-FR', permissions: ['camera', 'microphone'] } : ordinateur);
    const ctxMedecin = await navigateur.newContext(ordinateur);
    const sansCamera = scenario === 'medecin-sans-camera';
    if (sansCamera) await ctxMedecin.addInitScript(cameraOccupee);
    const patient = await ctxPatient.newPage();
    const medecin = await ctxMedecin.newPage();
    for (const [nom, page] of [['patient', patient], ['médecin', medecin]]) {
        page.on('dialog', (d) => d.accept());
        page.on('pageerror', (e) => { verifier(false, `${nom} : erreur dans la page : ${e.message}`); });
    }

    await connexionPatient(patient);
    await connexionMedecin(medecin);

    if (scenario === 'reponse-retardee') {
        // Réseau lent côté patient : ses réponses partent 4 s en retard, ses demandes d'offre 1,5 s.
        await patient.route('**/signaux', async (route) => {
            const corps = route.request().method() === 'POST' ? (route.request().postData() ?? '') : '';
            if (corps.includes('"type":"reponse"')) await pause(4000);
            if (corps.includes('"type":"pret"')) await pause(1500);
            await route.continue();
        });
        await patient.goto(`${BASE}/consultation/${rdv}`);
        await pause(500);
        await medecin.goto(`${BASE}/personnel/medecin/consultation/${rdv}`);
    } else {
        await medecin.goto(`${BASE}/personnel/medecin/consultation/${rdv}`);
        await pause(1000);
        await patient.goto(`${BASE}/consultation/${rdv}`);
    }

    await deuxCotesConnectes(patient, medecin, 'arrivée', !sansCamera);
    if (!sansCamera) {
        verifier(await donnee(medecin, 'autreRecoitVideo', 'oui', 15000), 'le médecin lit « … reçoit votre image » : le patient le voit');
        verifier(await donnee(patient, 'autreRecoitVideo', 'oui', 15000), 'le patient lit « … reçoit votre image »');
    }
    verifier((await autoVue(medecin)).visible === !sansCamera, sansCamera ? 'médecin sans caméra : « Pas de caméra » à la place de son image' : 'le médecin se voit');
    verifier((await autoVue(patient)).visible, 'le patient se voit');

    if (sansCamera) {
        verifier(await texteVisible(patient, 'n\'envoie pas d\'image', 5000), 'le patient lit que le médecin n\'envoie pas d\'image (pas d\'écran noir muet)');
        verifier(await texteVisible(medecin, 'Pas de caméra : ', 5000), 'le médecin lit « Pas de caméra : … ne vous voit pas »');
        await medecin.getByRole('button', { name: 'Réessayer la caméra' }).click();
        verifier(await texteVisible(medecin, 'Caméra toujours indisponible', 5000), 'caméra toujours prise : message clair');
        await medecin.evaluate(() => { window.__cameraOccupee = false; });
        await medecin.getByRole('button', { name: 'Réessayer la caméra' }).click();
        verifier(await donnee(patient, 'videoRecue', 'oui', 15000), 'caméra libérée : le patient voit le médecin, sans couper l\'appel');
        verifier(await donnee(medecin, 'autreRecoitVideo', 'oui', 15000), 'le médecin lit « … reçoit votre image »');
    }

    if (!['reponse-retardee', 'mobile'].includes(scenario)) {
        // Micro, des deux côtés : la barre bouge, la piste est coupée puis rétablie, l'autre est prévenu.
        for (const [nom, page, autre, nomAutre] of [['patient', patient, medecin, 'médecin'], ['médecin', medecin, patient, 'patient']]) {
            verifier(await niveauMaxMicro(page) > 0, `${nom} : la barre du micro bouge`);
            await page.getByRole('button', { name: 'Couper le micro' }).click();
            verifier((await pistesAudioActives(page)).join() === 'false', `${nom} : micro coupé (piste désactivée)`);
            verifier(await texteVisible(page, 'Micro coupé : ', 3000), `${nom} : lit « Micro coupé : … ne vous entend pas »`);
            verifier(await badgeMicroCoupe(autre, true, 8000), `le ${nomAutre} voit « Micro de … coupé »`);
            await page.getByRole('button', { name: 'Activer le micro' }).click();
            verifier((await pistesAudioActives(page)).join() === 'true', `${nom} : micro rétabli`);
            verifier(await badgeMicroCoupe(autre, false, 8000), `le ${nomAutre} ne voit plus « Micro de … coupé »`);
        }

        await patient.getByRole('button', { name: 'Couper la caméra' }).click();
        verifier(await texteVisible(medecin, 'n\'envoie pas d\'image', 8000), 'caméra du patient coupée : le médecin lit pourquoi l\'image manque');
        verifier(await texteVisible(patient, 'Caméra coupée : ', 3000), 'le patient lit « Caméra coupée : … ne vous voit pas »');
        await patient.getByRole('button', { name: 'Activer la caméra' }).click();
        verifier(await texteAbsent(medecin, 'n\'envoie pas d\'image', 10000), 'caméra rétablie : l\'image revient chez le médecin');
        verifier(await donnee(medecin, 'videoRecue', 'oui', 10000), 'le médecin reçoit de nouveau des images');

        await medecin.getByRole('button', { name: 'Audio seul' }).click();
        verifier(await donnee(patient, 'audioSeul', 'oui', 8000), 'audio seul demandé par le médecin : le patient passe aussi en audio seul');
        await medecin.getByRole('button', { name: 'Rétablir la vidéo' }).click();
        verifier(await donnee(patient, 'audioSeul', 'non', 8000), 'vidéo rétablie des deux côtés');

        await patient.getByRole('button', { name: 'Raccrocher' }).click();
        verifier(await texteVisible(medecin, 'a quitté l\'appel', 8000), 'le médecin est prévenu que le patient a quitté l\'appel');
        verifier(await patient.evaluate(() => document.querySelector('video[aria-label="Votre image"]').srcObject === null), 'après « Raccrocher », caméra et micro du patient libérés');
        await pause(1500);
        await patient.getByRole('button', { name: 'Rejoindre de nouveau' }).click();
        await deuxCotesConnectes(patient, medecin, 'retour');
        const vue = await autoVue(patient);
        verifier(vue.visible && vue.video, 'après le retour, le patient se voit de nouveau');
    }
} finally {
    await navigateur.close();
}
console.log(echecs ? `${echecs} vérification(s) en échec` : 'Appel vidéo : tout est bon.');
process.exit(echecs ? 1 : 0);
