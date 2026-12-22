{{-- Une étiquette sur deux disparaît au téléphone, faute de place. --}}
@php $pas = $g->pasEtiquettes(($g->plus['large'] ?? false) ? 16 : 8); $n = count($g->etiquettes); @endphp
<div class="g-abscisses" aria-hidden="true">@foreach($g->etiquettes as $i => $x)@if($i % $pas === 0)<span class="{{ intdiv($i, $pas) % (($g->plus['large'] ?? false) ? 3 : 2) ? 'ecran' : '' }}" style="left: {{ round(($i + 0.5) / $n * 100, 2) }}%">{{ $x['court'] }}</span>@endif @endforeach</div>
