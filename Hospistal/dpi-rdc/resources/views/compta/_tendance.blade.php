{{-- Douze mois de production, partagés entre ceux qui paient. --}}
@php $max = max(1, $tendance->max('net')); @endphp
<x-legende />
<div class="flex gap-2 mt-3">
    <div class="flex flex-col justify-between text-xs text-gray-500 text-right h-44" aria-hidden="true"><span>{{ \App\Support\Montant::court($max) }}</span><span>{{ \App\Support\Montant::court($max / 2) }}</span><span>0</span></div>
    <div class="flex-1 min-w-0">
        <div class="graph-colonnes">
            @foreach($tendance as $m)
            <div class="graph-colonne" tabindex="0" aria-label="{{ $m->libelle }} : {{ \App\Support\Montant::fc($m->net) }}">
                <div class="graph-bulle"><strong>{{ $m->libelle }}</strong><br>
                    <span class="graph-puce" style="background: var(--graph-assurance)"></span>Assurances {{ \App\Support\Montant::fc($m->assurance) }}<br>
                    <span class="graph-puce" style="background: var(--graph-ticket)"></span>Ticket modérateur {{ \App\Support\Montant::fc($m->ticket) }}<br>
                    <span class="graph-puce" style="background: var(--graph-payant)"></span>Patients payants {{ \App\Support\Montant::fc($m->payant) }}<br>Total {{ \App\Support\Montant::fc($m->net) }}</div>
                <div class="graph-pile" style="height: {{ round(max(0, $m->net) / $max * 100, 2) }}%">
                    @foreach(['payant', 'ticket', 'assurance'] as $s)
                    @if($m->{$s} > 0)<span style="flex: {{ round($m->{$s} / max(1, $m->net) * 100, 2) }}; background: var(--graph-{{ $s }})"></span>@endif
                    @endforeach
                </div>
            </div>
            @endforeach
        </div>
        <div class="flex gap-1.5 text-[11px] text-gray-500 mt-1" aria-hidden="true">@foreach($tendance as $m)<span class="flex-1 min-w-0 text-center truncate">{{ \Illuminate\Support\Str::before($m->libelle, ' ') }}</span>@endforeach</div>
    </div>
</div>
<details class="mt-2 text-sm"><summary class="text-blue-700 cursor-pointer">Voir les chiffres</summary>
    <div class="overflow-x-auto"><table class="dpi-tableau mt-2"><thead><tr><th>Mois</th><th class="num">Assurances</th><th class="num">Ticket modérateur</th><th class="num">Patients payants</th><th class="num">Total</th></tr></thead>
        <tbody>@foreach($tendance as $m)<tr><td>{{ $m->libelle }}</td><td class="num">@nb($m->assurance)</td><td class="num">@nb($m->ticket)</td><td class="num">@nb($m->payant)</td><td class="num">@nb($m->net)</td></tr>@endforeach</tbody></table></div>
</details>
