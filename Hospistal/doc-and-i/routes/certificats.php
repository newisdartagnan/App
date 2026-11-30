<?php

/*
| Certificats médicaux, côté patient : inclus depuis routes/web.php dans le
| groupe auth + role:patient + profil.complet + consentement ; seulement les
| siens. Vérification publique (QR code) : voir routes/web.php.
*/

use App\Http\Controllers\Dossier\MesCertificatsController;
use Illuminate\Support\Facades\Route;

Route::name('certificats.')->group(function () {
    Route::get('/mes-certificats', [MesCertificatsController::class, 'index'])->name('index');
    Route::get('/mes-certificats/{certificat}/pdf', [MesCertificatsController::class, 'pdf'])
        ->whereUuid('certificat')->middleware('throttle:30,1,cm-pdf-patient')->name('pdf');
});
