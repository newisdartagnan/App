@extends('layouts.app')
@section('title', 'Consultation')
@section('content')
<div class="max-w-4xl mx-auto px-4 py-6">
    <div class="flex items-center gap-3 mb-6">
        <a href="{{ route('consultations.index') }}" class="text-blue-700 hover:underline text-sm">← File d'attente</a>
        <h2 class="text-2xl font-bold text-gray-800">Consultation — {{ $patient->nom_complet }}</h2>
        <span class="text-sm text-gray-500 bg-gray-100 px-3 py-1 rounded-full">{{ $patient->dossier_number }}</span>
    </div>

    @if ($errors->any())
    <div class="bg-red-50 border border-red-200 text-red-800 rounded-lg px-4 py-3 mb-4 text-sm">
        @foreach ($errors->all() as $err)<p>{{ $err }}</p>@endforeach
    </div>
    @endif

    {{-- Contexte de la visite + triage infirmier --}}
    <div class="bg-blue-50 rounded-xl p-4 mb-4 text-sm">
        <div class="flex flex-wrap gap-x-6 gap-y-1">
            <span class="font-semibold text-blue-800">
                {{ $visit->type === 'urgence' ? '🚨 Urgence' : ($visit->typeConsultation?->libelle ?? 'Ambulatoire') }}
                @if($visit->typeConsultation?->specialite) ({{ $visit->typeConsultation->specialite }}) @endif
            </span>
            <span>{{ $visit->gratuite ? '🆓 Contrôle gratuit (< 7 jours)' : '✅ Payée à la caisse' }}</span>
            <span>{{ $visit->estTriee() ? '✓ Trié par ' . ($visit->triagePar?->prenom ?? 'infirmier(ère)') : '⏳ Triage non fait' }}</span>
        </div>
        @if($visit->motif_consultation)<p class="mt-1"><strong>Motif :</strong> {{ $visit->motif_consultation }}</p>@endif
        @if($visit->estTriee())
        <p class="mt-1 text-gray-600">
            @if($visit->poids_kg) Poids {{ $visit->poids_kg + 0 }} kg · @endif
            @if($visit->taille_cm) Taille {{ $visit->taille_cm + 0 }} cm · @endif
            @if($visit->temperature) T° {{ $visit->temperature + 0 }} °C · @endif
            @if($visit->tension_systolique) TA {{ $visit->tension_systolique }}/{{ $visit->tension_diastolique }} · @endif
            @if($visit->frequence_cardiaque) FC {{ $visit->frequence_cardiaque }} bpm · @endif
            @if($visit->saturation_o2) SpO₂ {{ $visit->saturation_o2 + 0 }} % @endif
        </p>
        @else
        <a href="{{ route('visites.triage', $visit) }}" class="text-blue-700 underline text-xs">Faire le triage d'abord →</a>
        @endif
    </div>

    @if(count($visit->alertesVitales()) > 0)
    <div class="bg-red-50 border border-red-300 rounded-xl p-4 mb-4">
        <h4 class="font-semibold text-red-800 mb-1">🚨 Valeurs critiques</h4>
        @foreach($visit->alertesVitales() as $alerte)<p class="text-sm text-red-700">{{ $alerte }}</p>@endforeach
    </div>
    @endif

    <form method="POST" action="{{ route('visites.consultation.store', $visit) }}" class="space-y-4">
        @csrf

        <div class="bg-white rounded-xl shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-700 pb-2 border-b">Anamnèse</h3>
            <div>
                <label for="histoire_maladie" class="block text-sm font-medium text-gray-700 mb-1">Histoire de la maladie</label>
                <textarea id="histoire_maladie" name="histoire_maladie" rows="3" class="w-full rounded-lg border border-gray-300 px-4 py-2">{{ old('histoire_maladie') }}</textarea>
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label for="antecedents_personnels" class="block text-sm font-medium text-gray-700 mb-1">Antécédents personnels</label>
                    <textarea id="antecedents_personnels" name="antecedents_personnels" rows="2" class="w-full rounded-lg border border-gray-300 px-4 py-2">{{ old('antecedents_personnels') }}</textarea>
                </div>
                <div>
                    <label for="antecedents_familiaux" class="block text-sm font-medium text-gray-700 mb-1">Antécédents familiaux</label>
                    <textarea id="antecedents_familiaux" name="antecedents_familiaux" rows="2" class="w-full rounded-lg border border-gray-300 px-4 py-2">{{ old('antecedents_familiaux') }}</textarea>
                </div>
                <div>
                    <label for="allergies" class="block text-sm font-medium text-gray-700 mb-1">Allergies</label>
                    <textarea id="allergies" name="allergies" rows="2" class="w-full rounded-lg border border-gray-300 px-4 py-2">{{ old('allergies') }}</textarea>
                </div>
                <div>
                    <label for="traitements" class="block text-sm font-medium text-gray-700 mb-1">Traitements en cours</label>
                    <textarea id="traitements" name="traitements_en_cours" rows="2" class="w-full rounded-lg border border-gray-300 px-4 py-2">{{ old('traitements_en_cours') }}</textarea>
                </div>
            </div>
        </div>

        <div class="bg-white rounded-xl shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-700 pb-2 border-b">Examen clinique</h3>
            <div>
                <label for="examen_general" class="block text-sm font-medium text-gray-700 mb-1">Examen général et physique</label>
                <textarea id="examen_general" name="examen_general" rows="4" class="w-full rounded-lg border border-gray-300 px-4 py-2">{{ old('examen_general') }}</textarea>
            </div>
        </div>

        <div class="bg-white rounded-xl shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-700 pb-2 border-b">Diagnostics</h3>

            {{-- Les diagnostics courants en RDC, avec leur code CIM-11.
                 Le navigateur les propose au fil de la frappe, sans script. --}}
            <datalist id="cim11-diagnostics">
                @foreach($referentielDiagnostics as $entree)
                <option value="{{ $entree['valeur'] }}">{{ $entree['aide'] }}</option>
                @endforeach
            </datalist>

            <p class="text-xs text-gray-500">
                Tapez les premières lettres — « palu », « TB », « HTA » — la liste
                propose le libellé et son code CIM-11. Ce qui n'y figure pas
                s'écrit librement : le dossier le garde tel quel.
            </p>
            {{-- Aide au diagnostic de l'assistant local : il lit l'histoire de
                 la maladie et l'examen, propose des pistes ; le médecin choisit. --}}
            <div class="rounded-lg border border-indigo-200 bg-indigo-50/60 p-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-sm text-indigo-900">💡 L'assistant peut proposer des diagnostics à partir de l'histoire de la maladie et de l'examen (calcul local, sans Internet).</p>
                    <button type="button" id="btn-suggerer" data-url="{{ route('assistant.diagnostics') }}"
                            class="min-h-[40px] px-4 rounded-lg bg-indigo-700 hover:bg-indigo-800 text-white text-sm font-semibold">Suggérer des diagnostics</button>
                </div>
                <div id="suggestions-diag" class="mt-2 space-y-2 text-sm" aria-live="polite"></div>
            </div>
            <script>
            (function () {
                var btn = document.getElementById('btn-suggerer'), zone = document.getElementById('suggestions-diag');
                if (!btn) return;
                function echapper(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
                btn.addEventListener('click', function () {
                    var texte = ['histoire_maladie', 'examen_general', 'conclusion'].map(function (id) { var el = document.getElementById(id); return el ? el.value : ''; }).join(' ');
                    zone.innerHTML = '<p class="text-indigo-800">Analyse…</p>';
                    fetch(btn.dataset.url, { method: 'POST', credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                        body: JSON.stringify({ texte: texte }) })
                        .then(function (r) { return r.json(); })
                        .then(function (d) {
                            if (!d.suggestions || !d.suggestions.length) { zone.innerHTML = '<p class="text-gray-600">Aucune piste : décrivez davantage les signes (fièvre, toux, diarrhée…).</p>'; return; }
                            zone.innerHTML = '';
                            d.suggestions.forEach(function (s) {
                                var ligne = document.createElement('div');
                                ligne.className = 'flex flex-wrap items-center justify-between gap-2 bg-white border rounded-lg px-3 py-2';
                                ligne.innerHTML = '<span>' + (s.alerte ? '⚠️ ' : '') + '<strong>' + echapper(s.libelle) + '</strong> (' + echapper(s.code) + ')<span class="block text-xs text-gray-600">Signes : ' + echapper(s.signes.join(', ')) + ' — À faire : ' + echapper(s.examens) + '</span></span>';
                                var b = document.createElement('button'); b.type = 'button'; b.textContent = 'Utiliser';
                                b.className = 'min-h-[36px] px-3 rounded-lg border border-indigo-300 text-indigo-800 text-xs font-semibold hover:bg-indigo-50';
                                b.addEventListener('click', function () {
                                    for (var i = 0; i < 3; i++) { var c = document.getElementById('diag-lib-' + i); if (c && !c.value.trim()) { c.value = s.libelle + ' (' + s.code + ')'; c.focus(); return; } }
                                    alert('Les trois diagnostics sont déjà remplis.');
                                });
                                ligne.appendChild(b); zone.appendChild(ligne);
                            });
                            zone.insertAdjacentHTML('beforeend', '<p class="text-xs text-gray-600">Des pistes, pas un diagnostic : l\'examen clinique et les résultats tranchent.</p>');
                        })
                        .catch(function () { zone.innerHTML = '<p class="text-red-700">Le serveur ne répond pas.</p>'; });
                });
            })();
            </script>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                @for($i = 0; $i < 3; $i++)
                <div class="border rounded-lg p-3 {{ $i === 0 ? 'border-blue-300 bg-blue-50/40' : 'border-gray-200' }}">
                    <p class="text-xs font-semibold {{ $i === 0 ? 'text-blue-700' : 'text-gray-500' }} mb-2">
                        {{ $i === 0 ? 'Diagnostic principal' : 'Diagnostic associé ' . $i }}
                    </p>
                    {{--
                        Un seul champ, avec la liste des diagnostics courants
                        en suggestion. Le code se lit entre parenthèses et le
                        serveur le sépare du libellé : deux champs à remplir
                        pour une seule idée, c'était un de trop.

                        La liste ne ferme rien : ce qui n'y figure pas
                        s'écrit à la main et se garde tel quel, sans code. Un
                        catalogue incomplet ne doit jamais empêcher de poser
                        un diagnostic.
                    --}}
                    <label for="diag-lib-{{ $i }}" class="sr-only">Diagnostic</label>
                    <input id="diag-lib-{{ $i }}" name="diagnostics[{{ $i }}][libelle]" type="text"
                        list="cim11-diagnostics" autocomplete="off"
                        value="{{ old('diagnostics.' . $i . '.libelle') }}"
                        placeholder="Chercher ou écrire (ex : palu, TB, HTA…)"
                        class="w-full min-h-[40px] rounded border border-gray-300 px-3 py-1.5 text-sm">
                    <label for="diag-nature-{{ $i }}" class="sr-only">Nature du diagnostic</label>
                    <select id="diag-nature-{{ $i }}" name="diagnostics[{{ $i }}][nature]"
                            class="mt-2 w-full min-h-[40px] rounded border border-gray-300 px-2 text-sm">
                        @foreach(\App\Models\Consultation::NATURES_DIAGNOSTIC as $cle => $libNature)
                        <option value="{{ $cle }}" @selected(old('diagnostics.'.$i.'.nature', 'certitude') === $cle)>{{ $libNature }}</option>
                        @endforeach
                    </select>
                </div>
                @endfor
            </div>
        </div>

        <div class="bg-white rounded-xl shadow p-6 space-y-4">
            <h3 class="font-semibold text-gray-700 pb-2 border-b">Conclusion & plan</h3>
            <div>
                <label for="conclusion" class="block text-sm font-medium text-gray-700 mb-1">Conclusion</label>
                <textarea id="conclusion" name="conclusion" rows="2" class="w-full rounded-lg border border-gray-300 px-4 py-2">{{ old('conclusion') }}</textarea>
            </div>
            <div>
                <label for="conduite" class="block text-sm font-medium text-gray-700 mb-1">Conduite à tenir</label>
                <textarea id="conduite" name="conduite_a_tenir" rows="2" class="w-full rounded-lg border border-gray-300 px-4 py-2">{{ old('conduite_a_tenir') }}</textarea>
            </div>
        </div>

        {{--
            Ce que devient le patient.

            La consultation s'arrêtait sur une conduite à tenir en toutes
            lettres : personne ne savait, en la lisant, si le patient rentrait
            chez lui ou s'il fallait lui trouver un lit. Le service
            l'apprenait quand le patient se présentait à sa porte — s'il s'y
            présentait.
        --}}
        <div class="bg-white rounded-xl shadow p-6 space-y-4 border-l-4 border-blue-500">
            <h3 class="font-semibold text-gray-700 pb-2 border-b">Orientation du patient</h3>

            <div class="grid gap-4 md:grid-cols-2">
                <div>
                    <label for="orientation" class="block text-sm font-medium text-gray-700 mb-1">
                        Que devient le patient ?
                    </label>
                    <select id="orientation" name="orientation"
                            class="w-full min-h-[44px] rounded-lg border border-gray-300 px-3 py-2">
                        <option value="">— à préciser —</option>
                        @foreach(\App\Models\Consultation::ORIENTATIONS as $cle => $libelle)
                        <option value="{{ $cle }}" @selected(old('orientation') === $cle)>{{ $libelle }}</option>
                        @endforeach
                    </select>
                    <p class="text-xs text-gray-500 mt-1">
                        « En attente de résultats » est une décision : on la reprend
                        quand les examens reviennent.
                    </p>
                </div>

                <div>
                    <label for="service_oriente" class="block text-sm font-medium text-gray-700 mb-1">
                        Service d'hospitalisation
                        <span class="text-gray-400 font-normal text-xs">— si le patient est interné</span>
                    </label>
                    <select id="service_oriente" name="service_oriente_id"
                            class="w-full min-h-[44px] rounded-lg border border-gray-300 px-3 py-2">
                        <option value="">— aucun —</option>
                        @foreach($servicesHospitalisation as $service)
                        <option value="{{ $service->id }}" @selected(old('service_oriente_id') === $service->id)>
                            {{ $service->nom }}
                        </option>
                        @endforeach
                    </select>
                    <p class="text-xs text-gray-500 mt-1">
                        Le patient apparaîtra aussitôt dans ce service, en attente de
                        lit. C'est le service qui l'attribue.
                    </p>
                </div>
            </div>
        </div>

        <div class="flex justify-end gap-3">
            <a href="{{ route('consultations.index') }}" class="min-h-[44px] px-5 py-2 border border-gray-300 text-gray-700 rounded-lg hover:bg-gray-50 inline-flex items-center">Annuler</a>
            <button type="submit" class="min-h-[44px] px-6 py-2 bg-blue-700 hover:bg-blue-800 text-white font-semibold rounded-lg">
                ✓ Enregistrer la consultation
            </button>
        </div>
    </form>
</div>
@endsection
