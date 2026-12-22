{{-- D'où viennent ces écritures, et de quand elles datent. --}}
<div class="flex flex-wrap items-center justify-between gap-2 text-sm text-gray-600 mb-3 dpi-sans-impression">
    <p>Tiré des factures, encaissements, dépenses et paies. {{ $derniere ? 'Mis à jour le '.$derniere->format('d/m/Y à H:i').'.' : 'Jamais mis à jour.' }} Un mois reste provisoire jusqu'à sa clôture.</p>
    @if(auth()->user()->can('compta.ecrire') || auth()->user()->hasAnyRole(['super_admin', 'directeur']))<form method="POST" action="{{ route('compta.comptabiliser') }}">@csrf<x-bouton petit genre="clair">↻ Mettre à jour</x-bouton></form>@endif
</div>
