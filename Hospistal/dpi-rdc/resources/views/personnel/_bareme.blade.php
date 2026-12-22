{{-- Primes et retenues d'un barème : celui d'une catégorie ou d'une classification. --}}
@php $R = \App\Models\RubriquePaie::class; $unites = ['fixe' => 'par mois', 'pourcentage' => '% du salaire', 'unite' => 'prix unitaire', 'par_enfant' => 'par enfant', 'par_jour' => 'par jour payé', 'par_annee' => '% du salaire par année de service']; @endphp
<p class="text-sm font-medium mb-2">{{ $titre }} <span class="font-normal text-gray-500">— laissez vide ce qui ne s'applique pas</span></p>
<div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
@foreach($rubriques as $r)
@php $b = $baremes?->firstWhere('rubrique_paie_id', $r->id); @endphp
<div><label for="br-{{ $r->id }}" class="block text-sm mb-1">{{ $r->libelle }} <span class="text-xs text-gray-500">{{ $r->sens === 'retenue' ? 'retenue, ' : '' }}{{ $unites[$r->mode] ?? '' }}</span></label><div class="flex gap-1"><input id="br-{{ $r->id }}" name="bareme[{{ $r->id }}][valeur]" type="number" min="0" step="any" value="{{ old("bareme.{$r->id}.valeur", $b ? (float) $b->valeur : '') }}" class="flex-1 min-w-0 min-h-[44px] border rounded-lg px-3 bg-white">@unless(in_array($r->mode, $R::EN_POURCENT, true))<label class="sr-only" for="bd-{{ $r->id }}">Devise</label><select id="bd-{{ $r->id }}" name="bareme[{{ $r->id }}][devise]" class="min-h-[44px] border rounded-lg px-2 bg-white">@foreach(['CDF', 'USD'] as $d)<option @selected(old("bareme.{$r->id}.devise", $b?->devise ?? 'CDF') === $d)>{{ $d }}</option>@endforeach</select>@endunless</div></div>
@endforeach
</div>
