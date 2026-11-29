@extends('layouts.app')
@section('title', 'Assistant')
@section('content')
<div class="max-w-3xl mx-auto space-y-4">
    <div class="flex items-center gap-3">
        <span class="text-4xl" aria-hidden="true">🤖</span>
        <div>
            <h2 class="text-2xl font-bold text-gray-800">Assistant</h2>
            <p class="text-sm text-gray-500">Il fonctionne entièrement sur le serveur de l'établissement : aucune question, aucune donnée ne part sur Internet.</p>
        </div>
    </div>

    <div id="assistant-fil" class="space-y-3" aria-live="polite">
        @if($question !== '')
        <div class="flex justify-end"><p class="max-w-[80%] rounded-2xl rounded-br-sm bg-blue-700 text-white px-4 py-2 text-sm">{{ $question }}</p></div>
        @endif
        @include('assistant._reponse', ['r' => $reponse])
    </div>

    <form id="assistant-form" method="GET" action="{{ route('assistant.index') }}" class="sticky bottom-2 bg-white border rounded-2xl shadow p-2 flex gap-2">
        <label for="assistant-q" class="sr-only">Votre question</label>
        <input id="assistant-q" name="q" autocomplete="off" required maxlength="500" placeholder="Posez votre question… (ex. : où facturer une consultation ?)"
               class="flex-1 min-h-[48px] rounded-xl border border-gray-300 px-4">
        <button class="min-h-[48px] px-5 rounded-xl bg-blue-700 hover:bg-blue-800 text-white font-semibold">Demander</button>
    </form>
    <div class="flex flex-wrap gap-2 text-sm">
        @foreach(['Où enregistrer un nouveau patient ?', 'Combien de lits libres ?', 'Mes tâches', 'Produits périmés', 'Fièvre, frissons et céphalées'] as $exemple)
        <a href="{{ route('assistant.index', ['q' => $exemple]) }}" class="js-exemple px-3 py-1.5 rounded-full border bg-white text-blue-700 hover:bg-blue-50">{{ $exemple }}</a>
        @endforeach
    </div>
</div>

<script>
(function () {
    var form = document.getElementById('assistant-form'), fil = document.getElementById('assistant-fil'), champ = document.getElementById('assistant-q');
    var url = @json(route('assistant.demander')), jeton = document.querySelector('meta[name="csrf-token"]').content;
    function echapper(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
    function bulleQuestion(q) { fil.insertAdjacentHTML('beforeend', '<div class="flex justify-end"><p class="max-w-[80%] rounded-2xl rounded-br-sm bg-blue-700 text-white px-4 py-2 text-sm">' + echapper(q) + '</p></div>'); }
    function bulleReponse(r) {
        var h = '<div class="flex"><div class="max-w-[90%] rounded-2xl rounded-bl-sm bg-white border px-4 py-3 text-sm space-y-2"><p>' + echapper(r.texte) + '</p>';
        if (r.lignes && r.lignes.length) { h += '<ul class="list-disc list-inside space-y-1">'; r.lignes.forEach(function (l) { h += '<li>' + echapper(l) + '</li>'; }); h += '</ul>'; }
        if (r.liens && r.liens.length) { h += '<div class="flex flex-wrap gap-2 pt-1">'; r.liens.forEach(function (l) { h += '<a href="' + echapper(l[1]) + '" class="inline-flex items-center min-h-[36px] px-3 rounded-lg bg-blue-50 text-blue-800 font-semibold hover:bg-blue-100">' + echapper(l[0]) + ' →</a>'; }); h += '</div>'; }
        fil.insertAdjacentHTML('beforeend', h + '</div></div>');
        window.scrollTo(0, document.body.scrollHeight);
    }
    function demander(q) {
        bulleQuestion(q);
        fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': jeton }, body: JSON.stringify({ question: q }) })
            .then(function (r) { return r.json(); }).then(bulleReponse)
            .catch(function () { bulleReponse({ texte: 'Le serveur de l\'établissement ne répond pas. Réessayez dans un instant.' }); });
    }
    form.addEventListener('submit', function (e) { e.preventDefault(); var q = champ.value.trim(); if (!q) return; champ.value = ''; demander(q); });
    document.querySelectorAll('.js-exemple').forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); demander(a.textContent.trim()); }); });
})();
</script>
@endsection
