<?php

namespace App\Http\Controllers;

use App\Support\Menu;
use Illuminate\View\View;

/** La page d'une rubrique du menu : ses écrans, avec une ligne d'explication. */
class RubriqueController extends Controller
{
    public function show(string $rubrique): View
    {
        $rubriques = Menu::pour(auth()->user());
        abort_unless(isset($rubriques[$rubrique]), 404);

        return view('rubriques.show', ['cle' => $rubrique, 'rubrique' => $rubriques[$rubrique]]);
    }
}
